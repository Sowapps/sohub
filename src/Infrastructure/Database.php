<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use PDOException;
use PDOStatement;
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\Uid\Uuid;

final readonly class Database implements \Sowapps\SoHub\Application\Transaction
{
    public function __construct(private PDO $pdo)
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    }

    public function run(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    // A standalone operation may also participate in the registry's transaction.
    public function within(callable $work): mixed
    {
        return $this->pdo->inTransaction() ? $work() : $this->transaction($work);
    }

    /**
     * Repeat a whole operation that lost a lock race. Only for one that gives the same result when run
     * again, and never inside a wider transaction, which must fail as a whole.
     */
    public function patient(callable $work, int $attempts = 5): mixed
    {
        $started = hrtime(true);
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $work();
            } catch (Fault $fault) {
                if ($fault->status !== 503 || $attempt >= $attempts || $this->pdo->inTransaction()
                    || hrtime(true) - $started > 10e9) {
                    throw $fault;
                }
                usleep(random_int(20_000, 80_000));
            }
        }
    }

    /**
     * Run the whole work or nothing. A slow disk can hold a shared row, such as the audit journal, for a moment. Nothing
     * of an attempt refused by a lock remains, so try again within 2.5 seconds instead of showing an interruption.
     */
    public function transaction(callable $work): mixed
    {
        $started = hrtime(true);
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $this->attempt($work);
            } catch (PDOException $error) {
                if (!in_array($error->getCode(), ['55P03', '40P01', '40001'], true)) {
                    throw $error;
                }
                if ($attempt >= 3 || hrtime(true) - $started > 2.5e9) {
                    throw Fault::unavailable();
                }
                usleep(random_int(20_000, 80_000));
            }
        }
    }

    private function attempt(callable $work): mixed
    {
        try {
            $this->pdo->beginTransaction();
            $this->pdo->exec("SET LOCAL TIME ZONE 'UTC'");
            $this->pdo->exec("SET LOCAL statement_timeout = '4s'");
            $this->pdo->exec("SET LOCAL lock_timeout = '1s'");
            // Bound the PostgreSQL join search on wide access and history
            // queries. Keep this local to the application transaction.
            $this->pdo->exec('SET LOCAL join_collapse_limit = 4; SET LOCAL from_collapse_limit = 4');
            $result = $work();
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($e instanceof PDOException && in_array($e->getCode(), ['57014'], true)) {
                throw Fault::unavailable();
            }
            throw $e;
        }
    }

    // Retry only collisions on a server-assigned primary key. Caller keys
    // are handled separately and must never be replaced.
    public function insert(string $sql, array $values): string
    {
        for ($i = 0; $i < 3; ++$i) {
            $id = (string) Uuid::v7();
            $saved = $this->run($sql.' ON CONFLICT (id) DO NOTHING RETURNING id', ['id' => $id] + $values);
            if ($saved->fetchColumn() !== false) {
                return $id;
            }
        }
        throw Fault::unavailable();
    }
}

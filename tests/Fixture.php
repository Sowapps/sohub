<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\Registry;
use Sowapps\SoHub\Http\Api;
use Sowapps\SoHub\Http\IdentityProvider;
use Sowapps\SoHub\Infrastructure\FilesystemImages;
use Sowapps\SoHub\Infrastructure\Services;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

final class Fixture implements IdentityProvider, \Sowapps\SoHub\Infrastructure\AuditKeys
{
    public readonly Registry $registry;
    public readonly Api $api;
    public array $ids = [];
    public int $checks = 0;

    public function __construct(public readonly PDO $db)
    {
        $this->registry = Services::registry($db, $this, new FilesystemImages());
        $this->api = new Api($this->registry, $this);
    }

    // Public, deterministic fixture data for independent test processes only.
    public const string AUDIT_TEST_BYTES = '12345678901234567890123456789012';

    public function forOrganization(string $organization): string
    {
        return hash_hkdf('sha256',self::AUDIT_TEST_BYTES,32,'sohub.audit.v1.'.$organization);
    }

    public function id(string $key): string
    {
        return $this->ids[$key] ??= (string) Uuid::v7();
    }

    public function authenticate(Request $request, string $audience): ?string
    {
        foreach (['phone', 'agent', 'other', 'limited', 'outsider', 'host', 'mobile-link'] as $name) {
            if ($request->headers->get('Authorization') === "Bearer test-$audience-$name") {
                return $this->id($name);
            }
        }
        return null;
    }

    public function sql(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    public function seed(): void
    {
        $this->db->beginTransaction();
        $this->sql('INSERT INTO installation (id, registration_closed, device_addition_closed) VALUES (?, false, false)',
            [$this->id('installation')]);
        foreach (['person', 'second', 'foreign'] as $name) {
            $this->sql('INSERT INTO person_access VALUES (?, true, ?)', [$this->id($name), $name === 'person' ? 'true' : 'false']);
        }
        foreach (['home', 'away'] as $org) {
            $this->sql('INSERT INTO organization (id) VALUES (?)', [$this->id($org)]);
        }
        foreach (['person', 'service', 'second', 'foreign'] as $name) {
            $this->sql('INSERT INTO membership (organization_id, actor_id) VALUES (?, ?)', [
                $this->id($name === 'foreign' ? 'away' : 'home'), $this->id($name),
            ]);
        }
        foreach (['home' => 'person', 'away' => 'foreign'] as $org => $actor) {
            $this->sql('INSERT INTO organization_administrator VALUES (?, ?)', [$this->id($org), $this->id($actor)]);
        }
        $this->db->commit();
        foreach (['mobile' => 'person', 'shared' => null, 'private' => 'second', 'remote' => 'foreign'] as $device => $owner) {
            $this->sql('INSERT INTO device (id, organization_id, owner_id, name) VALUES (?, ?, ?, ?)', [
                $this->id($device), $this->id($owner === 'foreign' ? 'away' : 'home'),
                $owner ? $this->id($owner) : null, ucfirst($device),
            ]);
        }
        foreach ([
            'phone' => ['person', 'mobile'], 'agent' => ['service', 'shared'],
            'other' => ['second', 'private'], 'outsider' => ['foreign', 'remote'],
        ] as $name => [$actor, $device]) {
            $org = $this->id($actor === 'foreign' ? 'away' : 'home');
            $this->sql(<<<'SQL'
                INSERT INTO contact_point (id, organization_id, actor_id, device_id, instance_id, name, capabilities)
                VALUES (?, ?, ?, ?, ?, ?, '["text.receive.v1","text.reply.v1"]')
                SQL, [$this->id($name.'.point'), $org, $this->id($actor), $this->id($device),
                    $this->id($name.'.run'), $name === 'phone' ? 'Mobile' : 'Assistant']);
            $this->context($name, $org, $actor, $name.'.point', Operation::cases());
        }
        $this->context('host', $this->id('home'), 'service', null, Operation::cases());
        $this->sql('INSERT INTO host_binding (organization_id, context_id, target_id, instance_id) VALUES (?, ?, ?, ?)', [
            $this->id('home'), $this->id('host'), $this->id('agent.point'), $this->id('agent.run'),
        ]);
        // Separate simulated inbound driver. Never give its grant to the browser or agent.
        $this->context('mobile-link', $this->id('home'), 'service', null, Operation::cases());
        $this->sql('INSERT INTO host_binding (organization_id, context_id, target_id, instance_id) VALUES (?, ?, ?, ?)', [
            $this->id('home'), $this->id('mobile-link'), $this->id('phone.point'), $this->id('phone.run'),
        ]);
        $this->context('limited', $this->id('home'), 'person', null, [Operation::Devices]);
        foreach (['phone', 'agent', 'other', 'limited'] as $name) {
            foreach ($name === 'limited' ? ['mobile'] : ['mobile', 'shared', 'private'] as $device) {
                $this->sql('INSERT INTO allowed_device VALUES (?, ?, ?)', [
                    $this->id('home'), $this->id($name), $this->id($device),
                ]);
            }
        }
        foreach (['phone' => 'agent', 'agent' => 'phone', 'other' => 'agent'] as $name => $target) {
            $this->sql('INSERT INTO allowed_contact VALUES (?, ?, ?)', [
                $this->id('home'), $this->id($name), $this->id($target.'.point'),
            ]);
        }
    }

    private function context(string $name, string $org, string $actor, ?string $source, array $operations): void
    {
        $this->sql(<<<'SQL'
            INSERT INTO access_context (id, organization_id, actor_id, client_id, session_id, source_id, channel, expires_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, clock_timestamp() + interval '1 hour')
            SQL, [$this->id($name), $org, $this->id($actor), $this->id($name.'.client'), $this->id($name.'.session'),
                $source ? $this->id($source) : null, $name === 'phone' ? 'phone' : 'mcp']);
        foreach ($operations as $operation) {
            if ($operation->managed() || $operation->hostOnly() !== in_array($name, ['host', 'mobile-link'], true)) {
                continue;
            }
            $this->sql('INSERT INTO allowed_operation VALUES (?, ?, ?)', [$this->id($name), $operation->operation(), $operation->major()]);
        }
    }

    public function check(bool $ok, string $what): void
    {
        if (!$ok) {
            throw new RuntimeException($what);
        }
        ++$this->checks;
    }

    public function api(string $actor, string $path, int $status, string|array|null $body = null, ?string $code = null): array
    {
        $request = Request::create('/api/v1/'.$path, $body === null ? 'GET' : 'POST', server: [
            'HTTP_AUTHORIZATION' => 'Bearer test-api-'.$actor, 'CONTENT_TYPE' => 'application/json',
        ], content: is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body);
        $response = $this->api->handle($request);
        $value = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->check($response->getStatusCode() === $status && ($value['error']['code'] ?? null) === $code,
            "$actor $path expected $status $code, got ".$response->getContent());
        $this->check($response->headers->hasCacheControlDirective('no-store'), 'Response must be private');
        return $value;
    }

    public function write(string $key, string $text = "Test sample\t42\nGO"): array
    {
        return [
            'request_id' => $this->id($key), 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 600),
            'input' => [
                'target' => ['kind' => 'contact_point', 'id' => $this->id('agent.point')],
                'content' => ['type' => 'text', 'version' => 1, 'text' => $text],
            ],
        ];
    }
}

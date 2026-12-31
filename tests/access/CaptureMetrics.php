<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

/** Counts only prepared statement executions in this fixture connection. No SQL or values recorded. */
final class CaptureMetrics extends PDOStatement
{
    private static int $elapsed = 0;
    private static int $count = 0;
    private static array $original;

    protected function __construct() {}

    public static function begin(PDO $db): void
    {
        self::$original = $db->getAttribute(PDO::ATTR_STATEMENT_CLASS);
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS,[self::class]);
        self::$elapsed = self::$count = 0;
    }

    public function execute(?array $params = null): bool
    {
        $start = hrtime(true);
        try {
            return parent::execute($params);
        } finally {
            self::$elapsed += hrtime(true)-$start;
            ++self::$count;
        }
    }

    public static function end(PDO $db): string
    {
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS,self::$original);
        return sprintf('prepared=%d execute_ms=%.1f',self::$count,self::$elapsed/1e6);
    }

    public static function grid(): string
    {
        return "180\n".str_repeat(str_repeat('Sample screen 123 ',10)."\n",55);
    }
}

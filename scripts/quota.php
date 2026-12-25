<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{Database, Quota, WebPush};

// Local host collector only. One JSON line per provider on standard input. No credential is accepted.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__).'/vendor/autoload.php';

if ($argc !== 3 || !in_array($argv[1], ['record', 'show'], true) || !getenv('SOHUB_DSN')) {
    fwrite(STDERR, "Usage: php scripts/quota.php record|show ACTOR\n");
    exit(2);
}
try {
    $db = new Database(new PDO(getenv('SOHUB_DSN'), getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null));
    $quota = new Quota($db);
    if ($argv[1] === 'show') {
        foreach ($quota->view($argv[2]) as $row) {
            $when = static fn (?int $time) => $time ? (new DateTimeImmutable('@'.$time))->setTimezone(new DateTimeZone('Europe/Paris'))->format('d/m H:i') : 'unknown';
            printf("%s · %s · %d min · %s · renews %s · read %s · resets %s\n", $row['provider'], $row['account'], $row['minutes'],
                $row['known'] ? round($row['remaining'], 1).'% left' : 'unknown now, last '.round($row['remaining'], 1).'% left',
                $when($row['renews']), $when($row['observed']), $row['resets'] ?? 'unknown');
        }
        exit(0);
    }
    $created = [];
    while (($line = fgets(STDIN, 4097)) !== false) {
        $created = [...$created, ...$quota->record($argv[2], json_decode($line, false, 6, JSON_THROW_ON_ERROR))];
    }
    if ($created) {
        WebPush::configured($db)?->quota($argv[2]);
    }
    echo count($created), " new alert(s).\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'No reading recorded ('.$error::class.").\n");
    exit(1);
}

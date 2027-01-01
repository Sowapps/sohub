<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Identity\Accounts;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\Migrations;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__).'/vendor/autoload.php';

try {
    $account = getenv('SOHUB_ACCOUNT_ORIGIN');
    $hub = getenv('SOHUB_ORIGIN');
    $mcp = getenv('SOHUB_MCP_ORIGIN');
    $origins = [$account, $hub, $mcp];
    foreach ($origins as $origin) {
        if (!$origin || !preg_match('~^https://[a-z0-9.-]+$~D', $origin) || count(array_unique($origins)) !== 3) {
            throw new InvalidArgumentException('Set three distinct HTTPS origins.');
        }
    }
    $pdo = new PDO(getenv('SOHUB_DSN'), getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
    if (!(new Migrations($pdo))->current()) {
        throw new RuntimeException('Apply migrations before setup.');
    }
    (new Sowapps\SoHub\Infrastructure\Recovery($pdo))->requireReady();
    $db = new Database($pdo);
    if ($argc === 2 && $argv[1] === '--recover') {
        fwrite(STDERR, "Installation administrator email\n");
        $secret = (new Accounts($db))->recoveryLink((string) fgets(STDIN));
        fwrite(STDOUT, $account.'/recover#'.$secret."\n");
        exit;
    }
    if (($argv[1] ?? null)==='--assistant-project') {
        $publisher = new Sowapps\SoHub\Infrastructure\AssistantProjectAdmin($db);
        echo json_encode($publisher->run(array_slice($argv,2)),JSON_THROW_ON_ERROR)."\n";
        exit;
    }
    if ($argc === 3 && $argv[1] === '--assistant-status') {
        $diagnostic = new Sowapps\SoHub\Infrastructure\AssistantDiagnostic($db);
        echo json_encode($diagnostic->inspect($argv[2]),JSON_THROW_ON_ERROR)."\n";
        exit;
    }
    if ($argc === 3 && $argv[1] === '--assistant-peer-status') {
        $registration = new Sowapps\SoHub\Identity\AssistantRegistration($db);
        echo json_encode($registration->peerStatus($argv[2]),JSON_THROW_ON_ERROR)."\n";
        exit;
    }
    if ($argc === 5 && $argv[1] === '--assistant-peer') {
        (new Sowapps\SoHub\Identity\AssistantRegistration($db))->replacePeer(...array_slice($argv, 2));
        echo "Peer offer updated. New consent required.\n";
        exit;
    }
    if ($argc === 6 && $argv[1] === '--assistant-chat') {
        echo (new Sowapps\SoHub\Identity\AssistantRegistration($db))->register(...array_slice($argv, 2))."\n";
        exit;
    }
    if ($argc === 4 && in_array($argv[1], ['--app','--assistant'], true)) {
        $kind = $argv[1] === '--app' ? 'app' : 'assistant';
        if ($kind === 'assistant' && !in_array($argv[2], ['Claude','ChatGPT','Codex'], true)) {
            throw new InvalidArgumentException();
        }
        if (!preg_match('~^https://[a-z0-9.-]+/[a-zA-Z0-9/._-]+$~D', $argv[3]) || !trim($argv[2])) {
            throw new InvalidArgumentException();
        }
        echo $db->insert("INSERT INTO relying_party (id, name, redirect_uri, kind) VALUES (:id,:name,:uri,:kind)",
            ['name' => $argv[2], 'uri' => $argv[3], 'kind' => $kind])."\n";
        exit;
    }
    $temporary = $argc === 2 && $argv[1] === '--temporary';
    if ((!$temporary && $argc !== 1) || $db->run('SELECT 1 FROM installation')->fetchColumn()) {
        throw new RuntimeException('Installation unavailable.');
    }
    $db->run("INSERT INTO relying_party (id, name, redirect_uri, kind) VALUES (?, 'SoHub', ?, 'hub')
        ON CONFLICT (redirect_uri) DO NOTHING", [(string) \Symfony\Component\Uid\Uuid::v7(), $hub.'/callback']);
    $fields = [];
    foreach (['Organization', 'Administrator name', 'Email'] as $label) {
        fwrite(STDERR, $label."\n");
        $fields[] = trim((string) fgets(STDIN));
    }
    $secret = (new Accounts($db))->invite(null, ...$fields);
    if ($temporary) {
        $password = bin2hex(random_bytes(16));
        (new Accounts($db))->accept($secret, $password, true);
        fwrite(STDOUT, $password."\n");
        exit;
    }
    fwrite(STDOUT, $account.'/invite#'.$secret."\n");
} catch (Throwable $error) {
    fwrite(STDERR, "Setup failed. Check configuration, existing installation and input. (".$error::class.")\n");
    exit(1);
}

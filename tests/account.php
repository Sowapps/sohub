<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Identity\Accounts;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\Migrations;
use Sowapps\SoHub\Protocol\Fault;

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/Fixture.php';
$dsn = getenv('SOHUB_TEST_DSN');
if (!$dsn || !str_starts_with($dsn, 'pgsql:')) {
    throw new RuntimeException('Dedicated test database required.');
}
$db = new PDO($dsn, getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
$schema = 'test_'.bin2hex(random_bytes(12));
$db->exec("CREATE SCHEMA $schema");
try {
    $db->exec("SET search_path TO $schema");
    (new Migrations($db))->apply();
    $f = new Fixture($db);
    $store = new Database($db);
    $accounts = new Accounts($store);
    $deny = static function (callable $call) use ($f) {
        try {
            $call();
            $f->check(false, 'Expected denial');
        } catch (Fault $error) {
            $f->check(in_array($error->status, [400, 403, 404], true), 'Refused');
        }
    };
    $email = 'alex@example.org';
    $password = bin2hex(random_bytes(16));
    $bootstrap = $accounts->invite(null, 'Studio', 'Alex', $email);
    $deny(fn () => $accounts->accept('wrong', $password));
    $admin = $accounts->accept($bootstrap, $password);
    $deny(fn () => $accounts->accept($bootstrap, $password));
    $deny(fn () => $accounts->invite(null, 'Studio', 'Alex', $email));
    $org = $f->sql('SELECT id FROM organization')->fetchColumn();
    $f->check(!$accounts->signIn($email, 'incorrect', 'local'), 'Wrong password');
    $login = $accounts->signIn($email, $password, 'local');
    $f->check($accounts->admin($login) === $admin, 'First administrator');
    $invitation = $accounts->invite($login, $org, 'Sam', 'sam@example.org');
    $f->sql('UPDATE installation SET registration_closed = true');
    $deny(fn () => $accounts->accept($invitation, $password));
    $f->sql('UPDATE installation SET registration_closed = false');
    $sam = $accounts->accept($invitation, $password);
    $deny(fn () => $accounts->accept($invitation, $password));
    $member = $accounts->signIn('sam@example.org', $password, 'local');
    $deny(fn () => $accounts->invite($member, $org, 'Lee', 'lee@example.org'));
    $f->check(!$f->sql('SELECT 1 FROM account WHERE password_hash = ?', [$password])->fetchColumn(), 'No raw password');
    $accounts->changePassword($member, $password, strrev($password));
    $deny(fn () => $accounts->person($member));
    $f->check(!$accounts->signIn('sam@example.org', $password, 'local'), 'Old password withdrawn');
    $f->sql("UPDATE sign_in_attempt SET attempts = 8 WHERE bucket = ?", [hash('sha256', 'account:sam@example.org')]);
    $f->check(!$accounts->signIn('sam@example.org', strrev($password), 'local'), 'Throttled sign-in');
    require __DIR__.'/account/oidc.php';
    require __DIR__.'/account/browser.php';
    require __DIR__.'/account/site.php';
    require __DIR__.'/account/renew.php';
    require __DIR__.'/account/consent.php';
    require __DIR__.'/account/export.php';
    require __DIR__.'/account/journey.php';
    if (in_array('--browser', $argv, true)) {
        $accountBrowser = true;
        require __DIR__.'/http/run.php';
        $f->check($f->sql('SELECT state FROM delivery WHERE message_id = ?', [$answer['id']])->fetchColumn()
            === 'received', 'Browser acknowledged receipt without a read claim');
    }
    $f->sql('DELETE FROM sign_in_attempt');
    $badSwitch = $accounts->signIn('sam@example.org', 'incorrect', 'local', $login);
    $f->check(!$badSwitch && $browser->authenticate($request, 'web') === $ctx, 'Failed switch leaves login intact');
    $switched = $accounts->signIn('sam@example.org', strrev($password), 'local', $login);
    $f->check($accounts->person($switched)['actor_id'] === $sam && !$browser->authenticate($request, 'web'),
        'Switch disables previous browser session');
    require __DIR__.'/account/logout.php';
    require __DIR__.'/account/logout-wait.php';
    $accounts->logout($switched);
    $deny(fn () => $accounts->person($switched));
    $f->check($browser->authenticate($secondRequest, 'web') === null, 'Switch closes other app views of this login');
    $deny(fn () => $accounts->person($login));
    $deny(fn () => $accounts->recoveryLink('sam@example.org'));
    $previous = $accounts->signIn($email, $password, 'local');
    require __DIR__.'/account/temporary.php';
    $old = $accounts->recoveryLink($email);
    $active = $accounts->recoveryLink($email);
    $replacement = bin2hex(random_bytes(20));
    $deny(fn () => $accounts->recover($old, $replacement));
    $accounts->recover($active, $replacement);
    $deny(fn () => $accounts->recover($active, $password));
    $deny(fn () => $accounts->person($previous));
    $f->check(!$accounts->signIn($email, $password, 'local') && $accounts->signIn($email, $replacement, 'local'),
        'Password recovered once');
    $f->check($f->sql("SELECT count(*) FROM login_event WHERE event = 'password_recovered'")->fetchColumn() === 1,
        'Console recovery audited');
    echo "Account checks passed: $f->checks\n";
} finally {
    $db->exec("DROP SCHEMA $schema CASCADE");
}

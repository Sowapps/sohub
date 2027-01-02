<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

$e = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$t = static fn ($key) => $e($copy[$key]);
$assistantName = static function (?string $value = null) use ($e,$t) { ?>
    <label class="field"><?= $t('assistantDeclaredName') ?>
        <input name="declared_name" value="<?= $e($value) ?>" autocomplete="off" dir="auto"
            maxlength="<?= \Sowapps\SoHub\Identity\AssistantLabel::MAX_LENGTH ?>">
    </label>
<?php };
$organization = static function () use (&$organizations, $e, $t) { ?>
    <label class="field"><?= $t('organization') ?><select name="organization" required>
    <?php if (count($organizations) > 1): ?><option value=""><?= $t('chooseOrganization') ?></option><?php endif ?>
    <?php foreach ($organizations as $item): ?>
        <option value="<?= $e($item['id']) ?>"><?= $e($item['name']) ?></option>
    <?php endforeach ?>
    </select></label>
<?php };
?>
<!doctype html>
<html lang="<?= $e($language) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sowapps account</title>
    <link rel="stylesheet" href="/account.css">
    <script defer src="/login.js"></script>
    <?php if ($page === 'invite'): ?><script defer src="/invite.js"></script><?php endif ?>
</head>
<body>
<main>
<section class="sheet <?= in_array($page, ['people','home'], true) ? 'wide' : '' ?>" id="page-<?= $e($page) ?>">
    <div class="side">
        <div class="brand">Sowapps <span><?= $t($page === 'people' ? 'accountsTitle' : 'accountTitle') ?></span></div>
        <?php if ($page === 'allow'): ?>
        <div><p class="asked"><strong><?= $e($app['name']) ?></strong> <?= $t('requestsTools') ?></p>
        <p class="soft"><?= $t('viaMcp') ?></p></div>
        <p class="soft"><?= $t('signedAs') ?> <strong><?= $e($person['name']) ?></strong>.<br>
        <a href="/authorize?<?= $e(http_build_query(['switch' => 1] + $query)) ?>"><?= $t('switchUser') ?></a></p>
        <?php elseif ($page === 'people'): ?>
        <div class="people">
            <?php foreach ($people as $item): ?>
            <form method="get"><button name="person" value="<?= $e($item['actor_id']) ?>"
                aria-current="<?= $item['actor_id'] === $selected ? 'true' : 'false' ?>">
                <?= $e($item['name']) ?><small><?= $e($item['email']) ?></small></button></form>
            <?php endforeach ?>
        </div>
        <form method="get"><button class="quiet small" name="add" value="1"><?= $t('addPerson') ?></button></form>
        <?php elseif (in_array($page, ['home','password','setup'], true)): ?>
        <div><h1><?= $e($person['name']) ?></h1><p class="soft"><?= $e($person['email']) ?></p></div>
        <div class="group">
            <?php if ($page === 'home'): ?>
            <nav aria-label="<?= $t('myAccount') ?>">
                <a href="#profile"><?= $t('accountProfile') ?></a>
                <a href="#assistants"><?= $t('yourAssistants') ?></a>
                <a href="#security"><?= $t('accountSecurity') ?></a>
            </nav>
            <?php if ($person['super_administrator']): ?><a class="profile" href="/people"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0m-1-17a4 4 0 0 1 0 8m2 2q5 1 5 7"/></svg><?= $t('accountsTitle') ?></a><?php endif ?>
            <?php else: ?><a href="/home" class="profile"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg><?= $t('myAccount') ?></a><?php endif ?>
        </div>
        <?php else: ?>
        <div><p class="asked"><?= $t('oneAccount') ?> <strong>Sowapps</strong></p><p class="soft"><?= $t('signOnce') ?></p></div>
        <?php endif ?>
    </div>
    <div class="body">
        <?php if ($page === 'sign-in'): ?>
        <div><h1><?= $t('welcome') ?></h1><p class="soft"><?= $t('signInFor') ?> <strong><?= $e($app['name'] ?? 'Sowapps') ?></strong>.</p></div>
        <?php if ($failed): ?><div class="msg" role="alert"><?= $t('loginFailed') ?></div><?php endif ?>
        <form method="post"><input type="hidden" name="account_view" value="<?= $e($viewId) ?>">
            <label class="field"><?= $t('loginEmail') ?><input type="email" name="email" autocomplete="username" autocapitalize="none" spellcheck="false" required></label>
            <label class="field"><?= $t('password') ?><input type="password" name="password" autocomplete="current-password" required></label>
            <button name="action" value="login" data-progress="<?= $t('signingIn') ?>" aria-live="polite"><?= $t('signIn') ?></button>
        </form>
        <details><summary><?= $t('forgot') ?></summary><p class="soft"><?= $t('forgotHelp') ?></p></details>
        <?php elseif ($page === 'temporary'): ?>
        <form method="post">
            <h1><?= $t('newPassword') ?></h1>
            <p class="soft"><?= $t('replaceTemporary') ?> <?= $t('passwordHint') ?></p>
            <?php if ($step === \Sowapps\SoHub\Identity\PasswordStep::Invalid): ?>
            <p class="msg" role="alert"><?= $t('checkPassword') ?></p>
            <?php endif ?>
            <label class="field"><?= $t('loginEmail') ?><input type="email" name="email" autocomplete="username" value="<?= $e($data->get('email')) ?>" readonly></label>
            <label class="field"><?= $t('temporaryPassword') ?><input type="password" name="password" autocomplete="current-password" required></label>
            <label class="field"><?= $t('newPassword') ?><input type="password" name="new" autocomplete="new-password" minlength="15" required></label>
            <label class="field"><?= $t('repeatPassword') ?><input type="password" name="confirmation" autocomplete="new-password" minlength="15" required></label>
            <button name="action" value="replace"><?= $t('changePassword') ?></button>
        </form>
        <?php elseif ($page === 'allow'): ?>
        <form method="post"><input type="hidden" name="account_view" value="<?= $e($viewId) ?>">
            <div><h1><?= $e(str_replace('%s', $app['name'], $copy['grantHeading'])) ?></h1>
            <p class="soft"><?= $t($chat ? 'chatGrantHelp' : 'grantHelp') ?></p></div>
            <?php if ($chat) $assistantName(); ?>
            <?php $organization() ?>
            <div class="checks">
                <?php if ($chat): ?>
                <label><input type="checkbox" name="tools[]" value="chat" required><?= $t('chatGrant') ?></label>
                <?php if ($chat['peer_name'] !== null): ?>
                <input type="hidden" name="peer_id" value="<?= $e($chat['peer_id']) ?>">
                <label><input type="checkbox" name="tools[]" value="peer"><?= $e(sprintf($copy['peerGrant'], $chat['peer_name'])) ?></label>
                <?php endif ?>
                <?php if ($events): ?>
                <label><input type="checkbox" name="tools[]" value="events"><?= $t('eventGrant') ?></label>
                <?php endif ?>
                <?php else: ?>
                <label><input type="checkbox" name="tools[]" value="devices"><?= $t('listDevices') ?></label>
                <label><input type="checkbox" name="tools[]" value="contacts"><?= $t('listContacts') ?></label>
                <?php endif ?>
            </div>
            <p class="soft"><?= $t('grantUndo') ?></p>
            <div class="answers"><button class="quiet small" formnovalidate name="action" value="refuse"><?= $t('refuse') ?></button>
            <button class="small" name="action" value="allow"><?= $t('allow') ?></button></div>
        </form>
        <?php elseif ($page === 'setup'): ?>
        <form method="post"><input type="hidden" name="account_view" value="<?= $e($viewId) ?>">
            <h1><?= $t('workspaceChoice') ?></h1>
            <?php $organization() ?>
            <button name="action" value="open" data-progress="<?= $t('opening') ?>" aria-live="polite"><?= $t('openApp') ?></button>
        </form>
        <?php elseif ($page === 'invite' || $page === 'password'): ?>
        <form method="post"><input type="hidden" name="account_view" value="<?= $e($viewId) ?>">
            <h1><?= $t('newPassword') ?></h1>
            <p class="soft"><?= $t('passwordHint') ?></p>
            <?php if ($failed): ?><p class="msg" role="alert"><?= $t('checkPassword') ?></p><?php endif ?>
            <?php if ($page === 'invite'): ?><input type="hidden" name="code"><?php else: ?>
            <label class="field"><?= $t('password') ?><input type="password" name="old" autocomplete="current-password" required></label>
            <?php endif ?>
            <label class="field"><?= $t('newPassword') ?><input type="password" name="password" autocomplete="new-password" minlength="15" required></label>
            <?php if ($page === 'password'): ?>
            <label class="field"><?= $t('repeatPassword') ?><input type="password" name="confirmation" autocomplete="new-password" minlength="15" required></label>
            <?php endif ?>
            <button name="action" value="<?= $page === 'invite' ? 'accept' : 'change' ?>"><?= $t('confirm') ?></button>
        </form>
        <?php elseif ($page === 'home'): ?>
        <div class="group" id="profile"><h2><?= $t('accountProfile') ?></h2>
            <form method="post"><input type="hidden" name="account_view" value="<?= $e($viewId) ?>"><button class="quiet small" name="action" value="export"><?= $t('exportPersonal') ?></button></form>
        </div>
        <div class="group"><h2><?= $t('yourApps') ?></h2><ul class="rows">
        <?php foreach ($apps as $item): if (!$item['allowed']) continue; ?>
            <li><span><?= $e($item['name']) ?><small><?= $e(parse_url($item['redirect_uri'], PHP_URL_HOST)) ?></small></span>
            <a class="quiet small" href="<?= $e('https://'.parse_url($item['redirect_uri'], PHP_URL_HOST).($item['kind'] === 'hub' ? '/app/' : '/')) ?>">
                <?= $t('openApp') ?>
            </a></li>
        <?php endforeach ?>
        </ul></div>
        <div class="group" id="assistants"><h2><?= $t('yourAssistants') ?></h2>
            <?php if (!$grants): ?><p class="soft"><?= $t('noAssistants') ?></p><?php endif ?>
            <ul class="rows">
            <?php foreach ($grants as $grant): ?>
                <li><span><?php if (isset($grant['declared_name'])): ?><bdi><?= $e($grant['declared_name']) ?></bdi> · <?php endif ?><?= $e($grant['name']) ?>
                    <?php if ($grant['peer_allowed'] !== null): ?><small><?= $t('assistantShared') ?></small><?php endif ?>
                    <small><?= $e($grant['organization']) ?> ·
                    <?= $grant['peer_allowed'] === null
                        ? $e(strtr($grant['tools'], ['devices.list' => $copy['listDevices'], 'contacts.list' => $copy['listContacts']]))
                        : $t($grant['peer_allowed'] ? 'chatWithPeer' : 'chatExisting') ?>
                    · <?= $e($grant['last_used_at'] ?? $copy['neverUsed']) ?></small></span>
                <?php if ($grant['peer_allowed'] !== null && $grant['connected']): ?>
                <form method="post" class="wake naming" action="/home">
                    <input type="hidden" name="account_view" value="<?= $e($viewId) ?>">
                    <input type="hidden" name="grant" value="<?= $e($grant['id']) ?>">
                    <?php $assistantName($grant['declared_name']); ?>
                    <small><?= $t('assistantSharedHelp') ?></small>
                    <button class="quiet small" name="action" value="rename-assistant"><?= $t('assistantSaveName') ?></button>
                </form>
                <?php endif ?>
                <?php if ($grant['content_revision'] && ($grant['connected'] || $grant['forms_allowed'] || $grant['documents_allowed'])): ?>
                <div class="wake">
                    <small><?= $t('assistantContentShared') ?></small>
                    <?php foreach (['forms','documents'] as $feature):
                        $enabled = $grant[$feature.'_allowed'];
                        if (!$enabled && !$grant['connected']) continue;
                        $key = 'assistant'.ucfirst($feature);
                    ?>
                    <div class="choice">
                        <strong><?= $t($key.($enabled?'On':'Off')) ?></strong>
                        <form method="post" action="/home">
                            <input type="hidden" name="account_view" value="<?= $e($viewId) ?>">
                            <input type="hidden" name="grant" value="<?= $e($grant['id']) ?>">
                            <input type="hidden" name="content_revision" value="<?= $e($grant['content_revision']) ?>">
                            <button class="quiet small" name="action" value="<?= ($enabled?'disable-':'enable-').$feature ?>"><?= $t($key.($enabled?'Disable':'Enable')) ?></button>
                        </form>
                    </div>
                    <?php endforeach ?>
                </div>
                <?php endif ?>
                <?php if ($grant['events_allowed'] !== null && ($grant['events_allowed'] || ($eventsAvailable && $grant['connected']))):
                    $enabled = $grant['events_allowed'];
                    $status = !$enabled ? 'wakeOff' : (!$eventsAvailable || !$grant['connected'] ? 'wakeUnavailable'
                        : match ($grant['subscribed']) {
                            true => 'wakeActive', false => 'wakeLapsed', default => 'wakePending',
                        }); ?>
                <form method="post" class="wake" action="/home">
                    <input type="hidden" name="account_view" value="<?= $e($viewId) ?>">
                    <input type="hidden" name="grant" value="<?= $e($grant['id']) ?>">
                    <strong><?= $t($status) ?></strong>
                    <small><?= $t('wakeDisclosure') ?></small>
                    <button class="quiet small" name="action" value="<?= $enabled ? 'disable-events' : 'enable-events' ?>"><?= $t($enabled ? 'wakeDisable' : 'wakeEnable') ?></button>
                </form>
                <?php endif ?>
                <footer class="choice">
                    <small><?= $t('withdrawImpact') ?></small>
                    <form method="post"><input type="hidden" name="account_view" value="<?= $e($viewId) ?>"><input type="hidden" name="grant" value="<?= $e($grant['id']) ?>">
                        <button class="quiet small" name="action" value="withdraw"><?= $t('removeGrant') ?></button>
                    </form>
                </footer>
                </li>
            <?php endforeach ?>
            </ul>
        </div>
        <div class="group" id="security"><h2><?= $t('accountSecurity') ?></h2>
            <form action="/password"><button class="quiet small"><?= $t('changePassword') ?></button></form>
            <form method="post"><input type="hidden" name="account_view" value="<?= $e($viewId) ?>"><button class="quiet small" name="action" value="logout"><?= $t('logoutAll') ?></button></form>
        </div>
        <div class="group"><h2><?= $t('logins') ?></h2><ul class="rows">
        <?php foreach ($sessions as $item): ?>
            <li><span><?= $e($item['created_at']) ?></span><form method="post"><input type="hidden" name="account_view" value="<?= $e($viewId) ?>">
                <input type="hidden" name="session" value="<?= $e($item['id']) ?>">
                <button class="quiet small" name="action" value="logout"><?= $t('signOut') ?></button>
            </form></li>
        <?php endforeach ?>
        </ul></div>
        <?php elseif (isset($temporary)): ?>
        <h1><?= $e($person['name']) ?></h1><p class="soft"><?= $e($person['email']) ?></p>
        <label class="field"><?= $t('temporaryPassword') ?><input autocomplete="off" readonly value="<?= $e($temporary) ?>"></label>
        <p><?= $t('shownOnce') ?></p>
        <a class="profile" href="/people?person=<?= $e($selected) ?>"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0m-1-17a4 4 0 0 1 0 8m2 2q5 1 5 7"/></svg><?= $t('accountsTitle') ?></a>
        <?php elseif (isset($link)): ?>
        <label class="field"><?= $t('invitationLink') ?><input readonly value="<?= $e($link) ?>"></label>
        <?php elseif (isset($query['add'])): ?>
        <form method="post"><input type="hidden" name="account_view" value="<?= $e($viewId) ?>">
            <div><h1><?= $t('addPerson') ?></h1><p class="soft"><?= $t('inviteHelp') ?></p></div>
            <?php $organization() ?>
            <label class="field"><?= $t('accessName') ?><input name="name" required></label>
            <label class="field"><?= $t('loginEmail') ?><input name="email" type="email" required></label>
            <div class="answers"><a class="profile" href="/people"><?= $t('cancel') ?></a><button name="action" value="invite"><?= $t('makeLink') ?></button></div>
        </form>
        <?php else: ?>
        <div><h1><?= $e($person['name']) ?></h1><p class="soft"><?= $e($person['email']) ?></p></div>
        <form method="post"><input type="hidden" name="account_view" value="<?= $e($viewId) ?>">
            <div class="group"><h2><?= $t('personApps') ?></h2><div class="checks">
                <?php foreach ($apps as $item): ?>
                <label><input type="checkbox" name="apps[]" value="<?= $e($item['id']) ?>" <?= $item['allowed'] ? 'checked' : '' ?>><?= $e($item['name']) ?></label>
                <?php endforeach ?>
            </div></div>
            <?php if ($actor !== $selected): ?>
            <?php if (!$person['super_administrator']): ?>
            <details>
                <summary><?= $t('resetPassword') ?></summary>
                <p class="soft"><?= $t('resetNotice') ?></p>
                <input type="hidden" name="target" value="<?= $e($selected) ?>">
                <button class="quiet" name="action" value="reset"><?= $t('issuePassword') ?></button>
            </details>
            <?php endif ?>
            <div class="answers"><button class="quiet" name="action" value="close"><?= $t('closeAccount') ?></button>
            <button name="action" value="save"><?= $t('saveRights') ?></button></div>
            <?php endif ?>
        </form>
        <?php endif ?>
    </div>
</section>
</main>
</body>
</html>

<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

$symbols = (require __DIR__.'/icons.php')['symbols'];
$readPolicy = json_decode(file_get_contents(__DIR__.'/read-policy.json'), true, flags: JSON_THROW_ON_ERROR);
if (!is_int($readPolicy['timeoutMs'] ?? null) || $readPolicy['timeoutMs'] <= 0 || $readPolicy['timeoutMs'] > 2147483647) {
    throw new UnexpectedValueException('Invalid read timeout');
}

$escape = static fn (string $text) => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$label = static fn (string $key) => $escape($copy[$key]);
$connection = static function () use ($offers, $escape, $label) {
    $card = static function (array $offer) use ($escape,$label) {
        ?>
        <section class="card">
            <strong><?= $escape($offer['name']) ?></strong><span class="reference meta"></span>
            <p><?= $label(isset($offer['prior']) ? 'renewHelp' : 'linkHelp') ?></p>
            <label class="offerSharing"><?= $label('shareMode') ?>
                <select>
                    <option value="default"><?= $label(isset($offer['prior']) ? 'shareKeep' : 'shareDefault') ?></option>
                    <?php if (isset($offer['prior'])): ?><option value="continuous"><?= $label('shareDefault') ?></option><?php endif ?>
                    <option value="demand"><?= $label('shareDemand') ?></option>
                    <option value="explicit"><?= $label('shareExplicit') ?></option>
                </select>
            </label>
            <p class="meta"><?= $label('shareNotice') ?></p>
            <p class="meta"><?= $label('linkUntil') ?> <time datetime="<?= gmdate('c', $offer['until']) ?>"></time></p>
            <button type="button" data-renewal="<?= isset($offer['prior']) ? 'true' : 'false' ?>" value="<?= $escape($offer['id']) ?>"><?= $label(isset($offer['prior']) ? 'renewSession' : 'linkSession') ?></button>
            <p role="status"></p>
        </section>
        <?php
    };
    ?>
    <p id="connectionOutcome" class="meta" role="status" hidden></p>
    <template id="offerSlot">
        <h2><?= $label('serverLink') ?></h2>
        <?php $card(['id'=>'','name'=>'','until'=>0]) ?>
    </template>
    <?php if (!$offers) return; ?>
    <div id="connection">
        <h2><?= $label('serverLink') ?></h2>
        <?php foreach ($offers as $item) $card($item) ?>
    </div>
<?php };
?>
<!doctype html>
<html lang="<?= $escape($language) ?>" data-theme-owner="<?= hash('sha256', 'sohub.theme.v1/'.$viewer->actor) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <link rel="manifest" crossorigin="use-credentials" href="/app/manifest.webmanifest">
    <link rel="apple-touch-icon" href="/app/icon-192.png">
    <meta name="theme-color" content="#edf5f8">
    <title>SoHub</title>
    <link rel="stylesheet" href="/app/app.css">
    <script src="/app/theme.js"></script>
    <?php if ($management): ?>
    <link rel="stylesheet" href="/app/manage.css">
    <?php endif ?>
    <script defer src="/app/ui-<?= $escape($language) ?>.js"></script>
    <script defer src="/app/phone.js"></script>
    <script defer src="/app/voice-field.js"></script>
    <script defer src="/app/network.js"></script>
    <script defer src="/app/spoken.js"></script>
    <script defer src="/app/preferences.js"></script>
    <?php if (!$managing): ?><script defer src="/app/messages.js"></script>
    <?php if ($this->sharedText && $can(Operation::Launches) && $can(Operation::History) && $can(Operation::Contacts)): ?>
    <script defer src="/app/shared-text.js"></script>
    <?php endif ?>
    <script defer src="/app/trees.js"></script>
    <link rel="stylesheet" href="/app/trees.css">
    <script defer src="/app/emoji-data.js"></script>
    <script defer src="/app/emoji-picker.js"></script>
    <script defer src="/app/reactions.js"></script>
    <link rel="stylesheet" href="/app/reactions.css">
    <script defer src="/app/live.js"></script>
    <script defer src="/app/lots.js"></script>
    <script defer src="/app/form-schema.js"></script>
    <script defer src="/app/form-files.js"></script>
    <script defer src="/app/form-drafts.js"></script>
    <script defer src="/app/forms.js"></script>
    <script defer src="/app/continuations.js"></script>
    <script defer src="/app/questions.js"></script>
    <script defer src="/app/transfer.js"></script>
    <script defer src="/app/recovery.js"></script>
    <script defer src="/app/outbox.js"></script>
    <script defer src="/app/actions.js"></script>
    <script defer src="/app/keyboard.js"></script>
    <script defer src="/app/attachments.js"></script>
    <script defer src="/app/editor.js"></script>
    <script defer src="/app/folder-runs.js"></script>
    <script defer src="/app/sessions.js"></script>
    <script defer src="/app/touch.js"></script>
    <script defer src="/app/pictures.js"></script>
    <script defer src="/app/share.js"></script><?php endif ?>
    <?php if ($managing && $viewer->canManagePersonalDevice()): ?><script defer src="/app/device-guides.js"></script><?php endif ?>
    <script defer src="/app/<?= $managing ? 'manage' : 'app' ?>.js"></script>
    <?php if (!$managing): ?>
    <link rel="stylesheet" href="/app/conversation.css">
    <link rel="stylesheet" href="/app/questions.css">
    <link rel="stylesheet" href="/app/forms.css">
    <link rel="stylesheet" href="/app/form-files.css">
    <script defer src="/app/conversation.js"></script>
    <script defer src="/app/peers.js"></script>
    <link rel="stylesheet" href="/app/thread-drawer.css">
    <link rel="stylesheet" href="/app/actions.css">
    <script defer src="/app/thread-drawer.js"></script>
    <?php endif ?>
    <link rel="stylesheet" href="/app/layout.css">
    <link rel="stylesheet" href="/app/preferences.css">
    <?php if (!empty($preferenceScope)): ?><script defer src="/app/reception.js"></script><?php endif ?>
    <script defer src="/app/personal.js"></script>
    <link rel="stylesheet" href="/app/inbox.css">
    <link rel="stylesheet" href="/app/quota.css">
    <link rel="stylesheet" href="/app/sessions.css">
    <link rel="stylesheet" href="/app/folder-runs.css">
    <link rel="stylesheet" href="/app/touch.css">
    <script defer src="/app/foreground.js"></script>
    <script defer src="/app/quota.js"></script>
    <script defer src="/app/inbox.js"></script>
    <link rel="stylesheet" href="/app/capture.css">
    <script defer src="/app/capture-live.js"></script>
    <script defer src="/app/capture.js"></script>
    <?php if (!$managing): ?><script defer src="/app/saved-screens.js"></script><?php endif ?>
    <?php if (!$managing): ?><script defer src="/app/cancel.js"></script>
    <script defer src="/app/terminal-draft.js"></script><?php endif ?>
    <script defer src="/app/dictation.js"></script>
    <script defer src="/app/scope.js"></script>
    <?php if ($can(Operation::Devices) && $viewer->source): ?><script defer src="/app/device-profile.js"></script><?php endif ?>
    <script defer src="/app/install.js"></script>
    <?php if ($can(Operation::Enroll) && $viewer->source): ?><script defer src="/app/offer.js"></script><?php endif ?>
</head>
<body data-preference-scope="<?= $escape($preferenceScope ?? '') ?>" data-version="<?= self::VERSION ?>" data-scope="<?= $escape($context) ?>" data-owner="<?= $viewer->source ? hash('sha256', 'sohub.pictures.v1/'.$viewer->actor) : '' ?>"
      data-read-timeout="<?= $readPolicy['timeoutMs'] ?>"
      data-operations="<?= $escape(json_encode($operations, JSON_THROW_ON_ERROR)) ?>">
<div id="launch" aria-hidden="true">
    <svg viewBox="0 0 100 100"><path d="M41 32C20 20 9 44 31 50S42 81 18 68"/><path d="M59 29V71M82 29V71M59 50H82"/></svg>
    <i></i>
</div>
<script src="/app/launch.js"></script>
<template id="fieldMicrophone">
    <svg viewBox="0 0 24 24" aria-hidden="true"><?= $symbols['microphone']['svg'] ?></svg>
</template>
<template id="noticeArtwork">
    <?php foreach (['messageNotice','actions','download','dismiss'] as $art): ?>
        <svg data-use="<?= $art ?>" aria-hidden="true" viewBox="0 0 24 24"><?= $symbols[$art]['svg'] ?></svg>
    <?php endforeach ?>
</template>
<div class="shell<?= $setup ? ' setup' : '' ?>">
    <header>
        <a class="brand" href="/app/" aria-label="SoHub"><b>So</b><span>Hub</span></a>
        <?php if ($workspace['organization'] ?? null): ?>
        <span class="workspace"><?= $escape($workspace['organization']) ?></span>
        <?php endif ?>
        <?php if ($account): ?>
        <a class="profile" href="<?= $escape($account) ?>/home" aria-label="<?= $label('myAccount') ?>">
            <span class="who"><svg aria-hidden="true" viewBox="0 0 24 24"><?= $symbols['profile']['svg'] ?></svg></span>
            <span><?= $label('myAccount') ?></span>
        </a>
        <?php endif ?>
    </header>
    <?php if ($managing): ?>
    <main id="access" data-admin="<?= (int) $viewer->administrator ?>">
        <div class="settingsTitle">
            <h1><?= $label($first ? 'firstTitle' : ($setup ? 'pairPhone' : 'settings')) ?></h1>
            <span id="inboxStatus" aria-hidden="true" hidden></span>
            <span id="refreshDelay" role="status"></span>
        </div>
        <p id="feedback" role="status"></p>
        <?php if (!$setup && !empty($preferenceScope)): ?>
        <section class="personalGroup" aria-labelledby="messagingTitle">
            <h2 id="messagingTitle"><?= $label('messaging') ?></h2>
            <div id="accountTiming" class="card">
                <div class="preferenceRow">
                    <label for="accountSwitch"><?= $label('interruptWork') ?></label>
                    <button id="accountSwitch" type="button" class="modeSwitch" role="switch" aria-checked="false" aria-describedby="accountHelp"><i></i></button>
                </div>
                <p class="meta" id="accountHelp"><?= $label('interruptHelp') ?></p>
                <div class="preferenceFeedback" hidden></div>
            </div>
            <div id="liveDictation" class="card" hidden>
                <div class="preferenceRow">
                    <label for="liveSwitch"><?= $label('liveDictation') ?></label>
                    <button id="liveSwitch" type="button" class="modeSwitch" role="switch" aria-checked="false" aria-describedby="liveHelp"><i></i></button>
                </div>
                <p class="meta" id="liveHelp"><?= $label('liveHelp') ?></p>
            </div>
            <div id="phoneSpeech" class="card" hidden>
                <div class="preferenceRow">
                    <label for="phoneSwitch"><?= $label('phoneSpeech') ?></label>
                    <button id="phoneSwitch" type="button" class="modeSwitch" role="switch" aria-checked="false" aria-describedby="phoneState"><i></i></button>
                </div>
                <p class="meta"><?= $label('phoneSpeechHelp') ?></p>
                <p id="phoneState" role="status"></p>
                <button id="phoneModel" type="button"></button>
            </div>
        </section>
        <?php endif ?>
        <?php if ($first): ?>
        <p class="intro"><?= $label('firstHelp') ?></p>
        <form class="card" action="/computer" method="post">
            <input type="hidden" name="view" value="<?= $escape($context) ?>">
            <label for="computerName"><?= $label('computerName') ?></label>
            <input id="computerName" name="name" required maxlength="100" autocomplete="off">
            <p class="meta"><?= $label('deviceHelp') ?></p>
            <button type="submit" class="primary"><?= $label('firstComputer') ?></button>
        </form>
        <?php elseif (!$setup): ?>
        <?php if (!empty($preferenceScope)): ?>
        <section class="personalGroup" aria-labelledby="quotaTitle">
            <h2 id="quotaTitle"><?= $label('quota') ?></h2>
            <div id="quota" class="card">
                <div class="quotaList"></div>
                <p class="meta quotaEmpty"><?= $label('quotaEmpty') ?></p>
                <p class="meta"><?= $label('quotaHelp') ?></p>
            </div>
        </section>
        <?php endif ?>
        <section class="personalGroup" aria-labelledby="thisDeviceTitle">
            <h2 id="thisDeviceTitle"><?= $label('thisDevice') ?></h2>
            <div id="install" class="card">
                <?php if ($workspace['device'] ?? null): ?>
                <div class="current row">
                    <strong><?= $escape($workspace['device']) ?></strong>
                    <a href="/app/"><?= $label('messages') ?> ›</a>
                </div>
                <?php endif ?>
                <div id="mobileHelp" hidden>
                    <h3><?= $label('installTitle') ?></h3>
                    <p><?= $label('installHelp') ?></p>
                </div>
                <h3><?= $label('notifications') ?></h3>
                <p role="status"><?= $label('pushUnavailable') ?></p>
                <button type="button" hidden></button>
                <label id="visibleAlerts"><?= $label('visibleAlerts') ?>
                    <select id="foregroundMode">
                        <option value="toast"><?= $label('toastMode') ?></option>
                        <option value="system"><?= $label('systemMode') ?></option>
                        <option value="none"><?= $label('noAlerts') ?></option>
                    </select>
                </label>
                <section id="appearance" hidden>
                    <h3 id="appearanceTitle"><?= $label('appearance') ?></h3>
                    <div role="group" aria-labelledby="appearanceTitle">
                        <?php foreach (['light','dark','system'] as $mode): ?>
                        <button type="button" data-choice="<?= $mode ?>"><?= $label('theme_'.$mode) ?></button>
                        <?php endforeach ?>
                    </div>
                    <p aria-live="polite"><?= $label('themeCurrent') ?> <span></span></p>
                    <p role="alert" hidden><?= $label('themeTemporary') ?></p>
                </section>
            </div>
            <div id="browserLinks" class="card" hidden>
                <div class="preferenceRow">
                    <label for="browserSwitch"><?= $label('browserLinks') ?></label>
                    <button id="browserSwitch" type="button" class="modeSwitch" role="switch" aria-checked="false" aria-describedby="browserHelp"><i></i></button>
                </div>
                <p class="meta" id="browserHelp"><?= $label('browserHelp') ?></p>
                <p role="alert" hidden><?= $label('browserUnsaved') ?></p>
            </div>
        </section>
        <?php endif ?>
        <div id="sections"></div>
        <?php if (!$setup && ($can(Operation::Members) || $can(Operation::Locks) || $can(Operation::Enroll)
            || ($viewer->administrator && $can(Operation::Devices) && $can(Operation::RemoveDevice)))): ?>
        <section id="administration" aria-labelledby="adminTitle">
            <h2 id="adminTitle">
                <svg aria-hidden="true" viewBox="0 0 24 24"><?= $symbols['shield']['svg'] ?></svg>
                <?= $label('administration') ?>
            </h2>
            <?php $connection() ?>
            <?php if ($can(Operation::Locks) && !empty($preferenceScope)): ?>
            <details id="reception" class="card"><summary><?= $label('reception') ?></summary></details>
            <?php endif ?>
            <div id="adminSections"></div>
        </section>
        <?php endif ?>
        <dialog aria-labelledby="actionTitle"><form method="dialog"></form></dialog>
    </main>
    <?php else: ?>
    <main>
        <div id="network" role="status" hidden></div>
        <span id="inboxStatus" aria-hidden="true" hidden></span>
        <span id="refreshDelay" role="status"></span>
        <section id="noticeDestination">
            <button type="button" id="noticeReturn" aria-label="<?= $label('backMessages') ?>" title="<?= $label('backMessages') ?>">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><?= $symbols['back']['svg'] ?></svg>
            </button>
            <span id="noticeStatus" role="status"><?= $label('loading') ?></span>
            <button type="button" id="noticeRetry"><?= $label('messageReadRetry') ?></button>
        </section>
        <section id="directory">
            <div class="heading">
                <h1 id="title" tabindex="-1"></h1>
                <button id="refresh" title="<?= $label('refresh') ?>" aria-label="<?= $label('refresh') ?>">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><?= $symbols['again']['svg'] ?></svg>
                </button>
            </div>
            <?php $connection() ?>
            <?php if ($can(Operation::Contacts)): ?>
            <div id="continuations" hidden></div>
            <dialog id="continuationEditor" aria-label="<?= $label('resumeDraft') ?>"></dialog>
            <?php endif ?>
            <div id="searchBox">
                <svg width="20" height="20" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" fill="none" aria-hidden="true"><?= $symbols['search']['svg'] ?></svg>
                <input id="search" type="search" autocomplete="off" maxlength="256" aria-label="<?= $label('search') ?>"
                       placeholder="<?= $label('search') ?>">
            </div>
            <details id="placeFilter" hidden>
                <summary><span><?= $label('placeFilter') ?></span> <span id="placeChosen"></span></summary>
                <label><?= $label('placeServer') ?><select id="placeServer"><option value=""><?= $label('placeAll') ?></option></select></label>
                <label><?= $label('placeProject') ?><select id="placeProject"><option value=""><?= $label('placeAll') ?></option></select></label>
                <button type="button" id="placeReset" disabled><?= $label('placeReset') ?></button>
                <?php if ($can(Operation::Enroll) && $viewer->administrator && $viewer->canChooseTiming()): ?>
                <section id="folderAgents" hidden>
                    <h2><?= $label('folderAgents') ?></h2>
                    <p role="status"></p>
                    <div></div>
                </section>
                <?php endif ?>
            </details>
            <p id="placeStatus" role="status"></p>
            <?php if ($can(Operation::History)): ?>
            <div id="sessionFilter" role="group" aria-label="<?= $label('sessionLists') ?>" hidden>
                <button type="button" value="false" aria-pressed="true"><?= $label('activeSessions') ?></button>
                <button type="button" value="true" aria-pressed="false"><?= $label('filedSessions') ?> <span class="filedCount" hidden></span></button>
            </div>
            <?php endif ?>
            <p id="feedback" role="status"></p>
            <div id="rows"></div>
            <button id="more" hidden><?= $label('more') ?></button>
        </section>
        <?php if (($can(Operation::History) || $can(Operation::Send)) && $can(Operation::Contacts)): ?>
        <section id="conversation" hidden>
            <div class="heading">
                <button id="back" aria-label="<?= $label('backMessages') ?>" title="<?= $label('backMessages') ?>">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><?= $symbols['back']['svg'] ?></svg>
                </button>
                <h1 tabindex="-1"><button id="details" aria-haspopup="dialog" title="<?= $label('contactDetails') ?>">
                    <span class="peer"><span id="recipient"></span><small id="activity" hidden></small></span>
                    <span id="sourceStatus" role="status" hidden></span>
                    <span id="contextGauge" hidden></span>
                    <span class="quotaGauge" id="quotaGauge" data-level="unknown" role="img" hidden><svg viewBox="0 0 28 28" aria-hidden="true"><circle cx="14" cy="14" r="12.5"/><circle cx="14" cy="14" r="12.5" pathLength="100"/></svg><b>–</b></span>
                    <svg id="sessionChevron" width="16" height="16" viewBox="0 0 20 20" fill="none"
                        stroke="currentColor" stroke-width="2" aria-hidden="true"><?= $symbols['details']['svg'] ?></svg>
                </button></h1>
                <?php if ($can(Operation::History)): ?>
                <button id="openDrawer" type="button" aria-haspopup="dialog" aria-label="<?= $label('threadDrawer') ?>" title="<?= $label('threadDrawer') ?>">
                    <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><?= $symbols['drawer']['svg'] ?></svg>
                </button>
                <button id="sync" title="<?= $label('refresh') ?>" aria-label="<?= $label('refresh') ?>">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><?= $symbols['again']['svg'] ?></svg>
                </button>
                <?php endif ?>
            </div>
            <template id="sessionTemplates"></template>
            <p id="archive" role="status" hidden></p>
            <p id="localAttention" role="status" hidden></p>
            <p id="syncStatus" role="status"></p>
            <dialog id="messageOptions" aria-label="<?= $label('message') ?>"></dialog>
            <dialog id="mediaDialog" class="mediaActions" aria-label="<?= $label('moreActions') ?>"></dialog>
            <dialog id="agentActions" aria-label="<?= $label('agentActions') ?>"></dialog>
            <div id="history" tabindex="0" role="log" aria-label="<?= $label('messages') ?>" data-progress-default="<?= $progressDetail ?>">
                <button id="older" type="button" hidden><?= $label('older') ?></button>
            </div>
            <div class="jumpBar"><button type="button" id="jumpLatest" hidden></button></div>
            <?php if ($can(Operation::Send)): ?>
            <form>
                <div class="draftContext">
                <button id="timing" type="button" aria-haspopup="dialog" hidden></button>
                <div id="quoteDraft" hidden>
                    <span dir="auto" role="status"></span>
                    <button id="cancelReply" type="button" aria-label="<?= $label('cancelReply') ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $symbols['dismiss']['svg'] ?></svg></button>
                </div>
                <div id="imageRail" class="imageRail" hidden></div>
                </div>
                <input hidden type="file" id="gallery" accept="image/png,image/jpeg,image/webp" multiple>
                <input hidden type="file" id="documents" multiple>
                <input hidden type="file" id="camera" accept="image/png,image/jpeg,image/webp" capture="environment">
                <div class="compose">
                    <div class="composeTools">
                    <button id="attach" type="button" aria-haspopup="dialog" aria-label="<?= $label('moreActions') ?>" hidden>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><?= $symbols['add']['svg'] ?></svg>
                    </button>
                    <div id="shortcuts" hidden></div>
                    <button id="dictate" type="button" aria-pressed="false" hidden>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><?= $symbols['microphone']['svg'] ?></svg>
                    </button>
                    <button id="eraseDictation" type="button" aria-label="<?= $label('eraseDictation') ?>" hidden>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><?= $symbols['eraser']['svg'] ?></svg>
                    </button>
                    <button id="interrupt" class="modeSwitch" role="switch" type="button" aria-checked="false"
                            aria-label="<?= $label('interruptChat') ?>" hidden>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><?= $symbols['timing']['svg'] ?></svg>
                    </button>
                    </div>
                    <textarea id="draft" rows="1" maxlength="16384" aria-label="<?= $label('message') ?>"
                              placeholder="<?= $label('placeholder') ?>" required></textarea>
                    <button id="sendMessage" class="primary" type="submit" disabled aria-label="<?= $label('send') ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><?= $symbols['send']['svg'] ?></svg>
                        <span><?= $label('send') ?></span>
                    </button>
                </div>
                <div id="voiceHistory" hidden>
                    <span role="status"></span>
                    <button id="voiceUndo" type="button"><span></span></button>
                </div>
                <p id="notice" role="status"></p>

            </form>
            <?php endif ?>
        </section>
        <?php endif ?>
    </main>
    <?php endif ?>
    <?php if (!$setup): ?>
    <nav class="tabs" aria-label="<?= $label('navigation') ?>">
        <?php foreach (['contacts' => [Operation::Contacts, 'messages', '/app/'],
                       'devices' => [Operation::Devices, 'devices', '/app/#devices']] as $view => [$operation, $key, $url]):
            if (!$can($operation)) continue; ?>
            <?php if ($managing): ?><a href="<?= $url ?>"><?php else: ?><button data-view="<?= $view ?>"><?php endif ?>
                <svg aria-hidden="true" viewBox="0 0 24 24"><?= $symbols[$view === 'contacts' ? 'messages' : 'devices']['svg'] ?></svg><?= $label($key) ?>
            <?php if ($managing): ?></a><?php else: ?></button><?php endif ?>
        <?php endforeach ?>
        <?php if ($management): ?>
            <a href="/app/access"<?= $managing ? ' aria-current="page"' : '' ?>>
                <svg aria-hidden="true" viewBox="0 0 24 24"><?= $symbols['settings']['svg'] ?></svg>
                <?= $label('settings') ?></a>
        <?php endif ?>
    </nav>
    <?php endif ?>
</div>
</body>
</html>

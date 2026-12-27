<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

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
<html lang="<?= $escape($language) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <link rel="manifest" crossorigin="use-credentials" href="/app/manifest.webmanifest">
    <link rel="apple-touch-icon" href="/app/icon-192.png">
    <meta name="theme-color" content="#ff5f00">
    <title>SoHub</title>
    <link rel="stylesheet" href="/app/app.css">
    <?php if ($management): ?>
    <link rel="stylesheet" href="/app/manage.css">
    <?php endif ?>
    <script defer src="/app/phone.js"></script>
    <script defer src="/app/network.js"></script>
    <script defer src="/app/spoken.js"></script>
    <script defer src="/app/preferences.js"></script>
    <?php if (!$managing): ?><script defer src="/app/messages.js"></script>
    <script defer src="/app/live.js"></script>
    <script defer src="/app/questions.js"></script>
    <script defer src="/app/recovery.js"></script>
    <script defer src="/app/outbox.js"></script>
    <script defer src="/app/attachments.js"></script>
    <script defer src="/app/sessions.js"></script>
    <script defer src="/app/touch.js"></script>
    <script defer src="/app/pictures.js"></script>
    <script defer src="/app/share.js"></script><?php endif ?>
    <script defer src="/app/<?= $managing ? 'manage' : 'app' ?>.js"></script>
    <?php if (!$managing): ?>
    <link rel="stylesheet" href="/app/conversation.css">
    <link rel="stylesheet" href="/app/questions.css">
    <script defer src="/app/conversation.js"></script>
    <script defer src="/app/peers.js"></script>
    <link rel="stylesheet" href="/app/thread-drawer.css">
    <script defer src="/app/thread-drawer.js"></script>
    <?php endif ?>
    <link rel="stylesheet" href="/app/layout.css">
    <link rel="stylesheet" href="/app/preferences.css">
    <script defer src="/app/personal.js"></script>
    <link rel="stylesheet" href="/app/inbox.css">
    <link rel="stylesheet" href="/app/quota.css">
    <link rel="stylesheet" href="/app/sessions.css">
    <link rel="stylesheet" href="/app/touch.css">
    <script defer src="/app/quota.js"></script>
    <script defer src="/app/inbox.js"></script>
    <link rel="stylesheet" href="/app/capture.css">
    <script defer src="/app/capture-live.js"></script>
    <script defer src="/app/capture.js"></script>
    <?php if (!$managing): ?><script defer src="/app/cancel.js"></script>
    <script defer src="/app/terminal-draft.js"></script><?php endif ?>
    <script defer src="/app/dictation.js"></script>
    <script defer src="/app/scope.js"></script>
    <script defer src="/app/install.js"></script>
    <?php if ($can(Operation::Enroll) && $viewer->source): ?><script defer src="/app/offer.js"></script><?php endif ?>
</head>
<body data-preference-scope="<?= $escape($preferenceScope ?? '') ?>" data-version="<?= self::VERSION ?>" data-scope="<?= $escape($context) ?>" data-owner="<?= $viewer->source ? hash('sha256', 'sohub.pictures.v1/'.$viewer->actor) : '' ?>" data-copy="<?= $escape(json_encode($copy, JSON_THROW_ON_ERROR)) ?>"
      data-operations="<?= $escape(json_encode($operations, JSON_THROW_ON_ERROR)) ?>">
<div id="launch" aria-hidden="true">
    <svg viewBox="0 0 100 100"><path d="M41 32C20 20 9 44 31 50S42 81 18 68"/><path d="M59 29V71M82 29V71M59 50H82"/></svg>
    <i></i>
</div>
<script src="/app/launch.js"></script>
<div class="shell<?= $setup ? ' setup' : '' ?>">
    <header>
        <a class="brand" href="/app/" aria-label="SoHub"><b>So</b><span>Hub</span></a>
        <?php if ($workspace['organization'] ?? null): ?>
        <span class="workspace"><?= $escape($workspace['organization']) ?></span>
        <?php endif ?>
        <?php if ($account): ?>
        <a class="profile" href="<?= $escape($account) ?>/home" aria-label="<?= $label('myAccount') ?>">
            <span class="who"><svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg></span>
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
            <label><?= $label('computerName') ?><input name="name" required maxlength="100" autocomplete="off"></label>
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
            </div>
        </section>
        <?php endif ?>
        <div id="sections"></div>
        <?php if (!$setup && ($can(Operation::Members) || $can(Operation::Locks) || $can(Operation::Enroll)
            || ($viewer->administrator && $can(Operation::Devices) && $can(Operation::RemoveDevice)))): ?>
        <section id="administration" aria-labelledby="adminTitle">
            <h2 id="adminTitle">
                <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 2 4 5v6c0 5 4 9 8 11 4-2 8-6 8-11V5zM9 12l2 2 4-5"/></svg>
                <?= $label('administration') ?>
            </h2>
            <?php $connection() ?>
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
        <section id="directory">
            <div class="heading">
                <h1 id="title" tabindex="-1"></h1>
                <button id="refresh" title="<?= $label('refresh') ?>" aria-label="<?= $label('refresh') ?>">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M20 5v6h-6M20 11a8 8 0 1 0-2 7"/>
                    </svg>
                </button>
            </div>
            <?php $connection() ?>
            <label id="searchBox">
                <svg width="20" height="20" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" fill="none" aria-hidden="true">
                    <circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/>
                </svg>
                <input id="search" type="search" autocomplete="off" maxlength="256" aria-label="<?= $label('search') ?>"
                       placeholder="<?= $label('search') ?>">
            </label>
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
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M20 12H4M11 5l-7 7 7 7"/>
                    </svg>
                </button>
                <h1 tabindex="-1"><button id="details" aria-haspopup="dialog" title="<?= $label('contactDetails') ?>">
                    <span class="peer"><span id="recipient"></span><small id="activity" hidden></small></span>
                    <span id="sourceStatus" role="status" hidden></span>
                    <span class="quotaGauge" id="quotaGauge" data-level="unknown" role="img" hidden><svg viewBox="0 0 28 28" aria-hidden="true"><circle cx="14" cy="14" r="12.5"/><circle cx="14" cy="14" r="12.5" pathLength="100"/></svg><b>–</b></span>
                    <svg id="sessionChevron" width="16" height="16" viewBox="0 0 20 20" fill="none"
                        stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m5 8 5 5 5-5"/></svg>
                </button></h1>
                <?php if ($can(Operation::History)): ?>
                <button id="openDrawer" type="button" aria-haspopup="dialog" aria-label="<?= $label('threadDrawer') ?>" title="<?= $label('threadDrawer') ?>">
                    <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <rect x="3" y="4" width="18" height="16" rx="2"/><path d="M14 4v16"/>
                    </svg>
                </button>
                <button id="sync" title="<?= $label('refresh') ?>" aria-label="<?= $label('refresh') ?>">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M20 5v6h-6M20 11a8 8 0 1 0-2 7"/>
                    </svg>
                </button>
                <?php endif ?>
            </div>
            <dialog id="threadDrawer" aria-labelledby="threadDrawerTitle"></dialog>
            <dialog id="draftView" aria-labelledby="draftTitle">
                <h2 id="draftTitle"><?= $label('terminalDraft') ?></h2>
                <p role="status"></p>
                <pre dir="auto" hidden></pre>
                <button type="button" id="recoverDraft" hidden><?= $label('recoverDraft') ?></button>
                <button type="button" id="eraseDraft" hidden><?= $label('eraseDraft') ?></button>
                <button type="button" id="closeDraft"><?= $label('close') ?></button>
            </dialog>
            <dialog id="sessionDetails" aria-labelledby="detailTitle">
                <div class="handle"></div>
                <h2 id="detailTitle"></h2>
                <small class="sessionState" id="detailState"></small>
                <p id="detailExpiry" hidden></p>
                <section id="sessionQuota" hidden>
                    <h3><?= $label('quotaShared') ?></h3>
                    <div class="quotaList"></div>
                </section>
                <button type="button" id="showDraft" hidden><?= $label('terminalDraft') ?></button>
                <section id="cancelPanel">
                    <button id="terminalCancel" type="button">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><rect x="8" y="8" width="8" height="8" rx="1"/></svg>
                        <span><strong><?= $label('cancel') ?></strong><small><?= $label('cancelExplain') ?></small></span>
                    </button>
                    <p role="status" id="cancelResult"></p>
                    <label id="autoCancelLabel" hidden><input type="checkbox" id="autoCancel">
                        <span><strong></strong><small><?= $label('autoCancelHelp') ?></small></span>
                    </label>
                </section>
                <div id="timingPreferences" hidden>
                    <label><?= $label('sendTiming') ?>
                        <select id="conversationTiming">
                            <option value="inherit"><?= $label('accountDefault') ?></option>
                            <option value="steer"><?= $label('interruptOn') ?></option>
                            <option value="native" hidden disabled><?= $label('nativeMode') ?></option>
                            <option value="queue"><?= $label('interruptOff') ?></option>
                        </select>
                    </label>
                    <p id="timingHelp"><?= $label('interruptChatHelp') ?></p>
                    <div class="preferenceFeedback" hidden></div>
                </div>
                <div id="timingUnavailable" class="unavailable" hidden><strong><?= $label('interruptWork') ?></strong><span></span></div>
                <div id="sessionActions" hidden>
                    <button id="fileSession" type="button"></button>
                    <button id="closeSession" type="button" class="danger"><?= $label('closeSession') ?></button>
                    <div id="closeConfirm" hidden>
                        <strong><?= $label('closeQuestion') ?></strong>
                        <p><?= $label('closeHelp') ?></p>
                        <div><button id="cancelClose" type="button"><?= $label('cancel') ?></button>
                        <button id="confirmClose" type="button" class="danger"><?= $label('closeSession') ?></button></div>
                    </div>
                    <p id="sessionStatus" role="status"></p>
                </div>
                <details id="technical"><summary><?= $label('technical') ?></summary>
                <p>SoHub · <?= $escape(self::VERSION) ?></p>
                <p id="observation" hidden></p>
                <small><?= $label('contactIdentifier') ?></small>
                <p class="identifier" id="binding"></p>
                </details>
                <div id="sharing" hidden>
                    <label><?= $label('shareMode') ?>
                        <select id="shareMode">
                            <option value="explicit"><?= $label('shareExplicit') ?></option>
                            <option value="demand"><?= $label('shareDemand') ?></option>
                            <option value="continuous"><?= $label('shareContinuous') ?></option>
                        </select>
                    </label>
                    <label><?= $label('shareDetail') ?>
                        <select id="shareDetail">
                            <option value="final"><?= $label('shareFinal') ?></option>
                            <option value="dialogue"><?= $label('shareDialogue') ?></option>
                            <option value="progress"><?= $label('shareProgress') ?></option>
                        </select>
                    </label>
                    <label hidden><?= $label('shareRecent') ?>
                        <select id="shareRecent">
                            <?php foreach (range(1,10) as $count): ?>
                                <option value="<?= $count ?>"><?= $count ?></option>
                            <?php endforeach ?>
                        </select>
                    </label>
                    <p id="shareHelp" class="meta"></p>
                    <button id="saveSharing" type="button"><?= $label('saveRights') ?></button>
                    <button id="discardSharing" type="button" hidden><?= $label('discardSharing') ?></button>
                </div>
                <p id="sharingStatus" role="status"></p>
                <section id="peers" aria-labelledby="peersTitle" hidden>
                    <h3 id="peersTitle"><?= $label('peerTitle') ?></h3>
                    <p><?= $label('peerHelp') ?></p>
                    <p id="peerStatus" role="status"></p>
                    <div id="peerList"></div>
                    <div id="peerForm" hidden>
                        <label><?= $label('peerChoice') ?><select id="peerChoice"></select></label>
                        <button id="allowPeer" type="button" disabled><?= $label('peerAllow') ?></button>
                        <p id="peerNone" hidden><?= $label('peerNone') ?></p>
                    </div>
                </section>
                <button id="closeDetails" type="button"><?= $label('close') ?></button>
            </dialog>
            <p id="archive" role="status" hidden></p>
            <p id="localAttention" role="status" hidden></p>
            <p id="syncStatus" role="status"></p>
            <dialog id="messageOptions" aria-label="<?= $label('message') ?>"></dialog>
            <dialog id="mediaDialog" class="mediaActions" aria-label="<?= $label('moreActions') ?>"></dialog>
            <div id="history" tabindex="0" role="log" aria-label="<?= $label('messages') ?>">
                <button id="older" type="button" hidden><?= $label('older') ?></button>
            </div>
            <div class="jumpBar"><button type="button" id="jumpLatest" hidden></button></div>
            <?php if ($can(Operation::Send)): ?>
            <form>
                <div class="draftContext">
                <button id="timing" type="button" aria-haspopup="dialog" hidden></button>
                <div id="quoteDraft" hidden>
                    <span dir="auto" role="status"></span>
                    <button id="cancelReply" type="button" aria-label="<?= $label('cancelReply') ?>">×</button>
                </div>
                <div id="imageRail" class="imageRail" hidden></div>
                </div>
                <input hidden type="file" id="gallery" accept="image/png,image/jpeg,image/webp" multiple>
                <input hidden type="file" id="camera" accept="image/png,image/jpeg,image/webp" capture="environment">
                <div class="compose">
                    <div class="composeTools">
                    <button id="attach" type="button" aria-haspopup="dialog" aria-label="<?= $label('moreActions') ?>" hidden>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                    </button>
                    <div id="shortcuts" hidden></div>
                    <button id="dictate" type="button" aria-pressed="false" hidden>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3a3 3 0 0 1 3 3v5a3 3 0 0 1-6 0V6a3 3 0 0 1 3-3M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21m-3.5 0h7"/></svg>
                    </button>
                    <button id="interrupt" class="modeSwitch" role="switch" type="button" aria-checked="false"
                            aria-label="<?= $label('interruptChat') ?>" hidden>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2 4.5 13.5h6.9L10 22l9.5-11.5h-6.9Z"/></svg>
                    </button>
                    </div>
                    <textarea id="draft" rows="1" maxlength="16384" aria-label="<?= $label('message') ?>"
                              placeholder="<?= $label('placeholder') ?>" required></textarea>
                    <button class="primary" type="submit" disabled aria-label="<?= $label('send') ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20V4m-7 7 7-7 7 7"/><path class="secondArrow" d="M5 17l7-7 7 7"/></svg>
                        <span><?= $label('send') ?></span>
                    </button>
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
                <svg aria-hidden="true" viewBox="0 0 24 24">
                <?php if ($view === 'contacts'): ?>
                    <rect x="2" y="5" width="20" height="14" rx="1"/><path d="m3 6 9 7 9-7"/>
                <?php else: ?>
                    <rect x="6" y="2" width="12" height="20" rx="2"/><path d="M10 18h4"/>
                <?php endif ?>
                </svg><?= $label($key) ?>
            <?php if ($managing): ?></a><?php else: ?></button><?php endif ?>
        <?php endforeach ?>
        <?php if ($management): ?>
            <a href="/app/access"<?= $managing ? ' aria-current="page"' : '' ?>>
                <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 7h3m6 0h9M3 17h9m6 0h3"/><circle cx="9" cy="7" r="3"/><circle cx="15" cy="17" r="3"/></svg>
                <?= $label('settings') ?></a>
        <?php endif ?>
    </nav>
    <?php endif ?>
</div>
</body>
</html>

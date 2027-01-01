<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

['drawings'=>$drawings,'symbols'=>$symbols] = require __DIR__.'/icons.php';
// Only build labels and constants in this language-specific, reusable template.
?>
            <template id="chatIcons">
                <?php // A message tree can also use drawings otherwise found only on fixed controls.
                foreach ($drawings as $key => $symbol): ?>
                    <svg id="icon-<?= $escape($key) ?>" data-uses="<?= $escape(implode(' ',array_keys($symbol['uses']))) ?>"
                        aria-hidden="true" viewBox="0 0 <?= $symbol['size'] ?? 24 ?> <?= $symbol['size'] ?? 24 ?>"><?= $symbol['svg'] ?></svg>
                <?php endforeach ?>
            </template>
            <dialog id="reactionPanel" aria-labelledby="reactionTitle">
                <div class="reactionHead">
                    <h2 id="reactionTitle"><?= $label('reactions') ?></h2>
                    <button type="button" aria-label="<?= $label('close') ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><?= $symbols['dismiss']['svg'] ?></svg>
                    </button>
                </div>
                <div class="reactionPeer"></div>
                <div id="reactionForm">
                    <strong><?= $label('reactMine') ?></strong>
                    <template class="reactionAdd">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><?= $symbols['add']['svg'] ?></svg>
                    </template>
                    <div class="reactionChoices" role="group" aria-label="<?= $label('reactSymbols') ?>"></div>
                    <details class="reactionDetails">
                        <summary><span id="reactionCommentLabel"><?= $label('reactComment') ?></span><bdi></bdi></summary>
                        <div class="commentInput">
                            <input id="reactionComment" aria-labelledby="reactionCommentLabel" autocomplete="off" dir="auto">
                            <button type="button" class="reactionMic" aria-label="<?= $label('dictate') ?>" hidden>
                                <svg viewBox="0 0 24 24" aria-hidden="true"><?= $symbols['microphone']['svg'] ?></svg>
                            </button>
                        </div>
                        <output for="reactionComment"></output>
                    </details>
                    <p role="status"></p>
                    <button type="button" class="reactionSave"><?= $label('reactSave') ?></button>
                    <button type="button" class="reactionClear"><?= $label('reactClear') ?></button>
                </div>
            </dialog>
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
                <div class="sessionTitle">
                    <h2 id="detailTitle" tabindex="-1" autofocus></h2>
                    <button id="closeDetails" type="button" aria-label="<?= $label('close') ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><?= $symbols['dismiss']['svg'] ?></svg>
                    </button>
                </div>
                <small class="sessionState" id="detailState"></small>
                <button id="reviewRequest" type="button" aria-haspopup="dialog" hidden><?= $label('reviewRequest') ?></button>
                <button id="operationStatus" type="button" aria-haspopup="dialog" hidden>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><?= $symbols['pause']['svg'] ?></svg>
                    <span></span>
                    <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><?= $symbols['details']['svg'] ?></svg>
                </button>
                <p id="detailExpiry" hidden></p>
                <label class="progressPreference"><?= $label('progressLevel') ?>
                    <select id="progressLevel">
                        <option value="lot"><?= $label('progressLot') ?></option>
                        <option value="plan"><?= $label('progressPlan') ?></option>
                        <option value="server"><?= $label('progressServer') ?></option>
                    </select>
                </label>
                <div id="sessionQuota" hidden>
                    <strong><?= $label('quotaShared') ?></strong>
                    <div class="quotaList"></div>
                    <section id="sessionContext" hidden>
                        <strong><?= $label('contextUsed') ?> · <span id="contextReading"></span></strong>
                        <small id="compactHelp" hidden><?= $label('compactHelp') ?></small>
                        <button type="button" id="compactContext" aria-describedby="compactHelp" hidden><?= $label('compactContext') ?></button>
                    </section>
                </div>
                <section id="cancelPanel">
                    <button id="terminalResume" type="button" hidden>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><?= $symbols['resume']['svg'] ?></svg>
                        <span><strong><?= $label('resumeTerminal') ?></strong><small><?= $label('resumeHelp') ?></small></span>
                    </button>
                    <div class="terminalControls">
                        <button id="terminalCancel" aria-description="<?= $label('cancelExplain') ?>" type="button">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><?= $symbols['cancel']['svg'] ?></svg>
                            <strong><?= $label('cancel') ?></strong>
                        </button>
                    </div>
                    <p role="status" id="cancelResult"></p>
                </section>
                <button type="button" id="showDraft" hidden><?= $label('terminalDraft') ?></button>
                <section id="connectionFeatures" aria-labelledby="featuresTitle" hidden>
                    <h3 id="featuresTitle"><?= $label('connectionFeatures') ?></h3>
                    <dl>
                        <div><dt><?= $label('computerScreen') ?></dt><dd id="featureTerminal"></dd></div>
                        <div><dt><?= $label('featureImages') ?></dt><dd id="featureImages"></dd></div>
                        <div><dt><?= $label('peerTitle') ?></dt><dd id="featurePeers"></dd></div>
                    </dl>
                </section>
                <section id="conversationSettings">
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
                    <details id="reception" hidden><summary><?= $label('reception') ?></summary></details>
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
                </section>
                <section class="terminalSettings">
                    <label id="screenAccess" hidden>
                        <input type="checkbox" id="allowScreens">
                        <span><?= $label('allowScreens') ?><small><?= $label('allowScreensHelp') ?></small></span>
                    </label>
                    <label id="autoCancelLabel" hidden><input type="checkbox" id="autoCancel">
                        <span><strong></strong><small><?= $label('autoCancelHelp') ?></small></span>
                    </label>
                </section>
                <button id="openPeers" type="button" aria-haspopup="dialog" hidden>
                    <svg aria-hidden="true" viewBox="0 0 24 24"><?= $symbols['messages']['svg'] ?></svg>
                    <?= $label('peerTitle') ?>
                    <svg aria-hidden="true" viewBox="0 0 20 20"><?= $symbols['details']['svg'] ?></svg>
                </button>
                <details id="technical"><summary><?= $label('technical') ?></summary>
                <p>SoHub · <?= $escape(self::VERSION) ?></p>
                <p id="observation" hidden></p>
                <small><?= $label('contactIdentifier') ?></small>
                <p class="identifier" id="binding"></p>
                </details>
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
            </dialog>
            <dialog id="peers" class="peerPage" aria-labelledby="peersTitle">
                <div class="peerBar">
                    <button id="leavePeers" type="button" aria-label="<?= $label('formBack') ?>"><svg aria-hidden="true" viewBox="0 0 24 24"><?= $symbols['back']['svg'] ?></svg></button>
                    <h2 id="peersTitle" tabindex="-1" autofocus><?= $label('peerTitle') ?></h2>
                </div>
                <div class="peerScroll">
                    <strong id="peerOwner"></strong>
                    <p id="peerStatus" role="status"></p>
                    <div id="peerList"></div>
                    <div id="peerForm" hidden>
                        <label><?= $label('peerChoice') ?><select id="peerChoice"></select></label>
                        <p id="peerShared" hidden><?= $label('peerShared') ?></p>
                        <button id="allowPeer" type="button" disabled><?= $label('peerAllow') ?></button>
                        <p id="peerNone" hidden><?= $label('peerNone') ?></p>
                    </div>
                    <p class="meta"><?= $label('peerHelp') ?></p>
                </div>
            </dialog>
            <dialog id="peerThread" class="peerPage" aria-labelledby="peerHeading">
                <div class="peerBar">
                    <button id="leaveThread" type="button" aria-label="<?= $label('formBack') ?>"><svg aria-hidden="true" viewBox="0 0 24 24"><?= $symbols['back']['svg'] ?></svg></button>
                    <h2 id="peerHeading" tabindex="-1" autofocus></h2>
                </div>
                <p id="peerWarning" role="status"></p>
                <div class="peerScroll peerExchange" tabindex="0" role="log"></div>
            </dialog>

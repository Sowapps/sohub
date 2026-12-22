<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

$escape = static fn (string $text) => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$label = static fn (string $key) => $escape($copy[$key]);
?>
<!doctype html>
<html lang="<?= $escape($language) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>SoHub</title>
    <link rel="stylesheet" href="/app/app.css">
    <script defer src="/app/app.js"></script>
</head>
<body data-scope="<?= $escape($context) ?>" data-copy="<?= $escape(json_encode($copy, JSON_THROW_ON_ERROR)) ?>"
      data-operations="<?= $escape(json_encode($operations, JSON_THROW_ON_ERROR)) ?>">
<div class="shell">
    <header>
        <a class="brand" href="/app/" aria-label="SoHub">
            <svg width="32" height="32" viewBox="0 0 32 32" aria-hidden="true">
                <path d="M22 6H10a5 5 0 0 0 0 10h12a5 5 0 0 1 0 10H10" fill="none" stroke="currentColor" stroke-width="4"/>
                <circle cx="23" cy="6" r="4"/><circle cx="9" cy="26" r="4"/>
            </svg>
            <b>So<span>Hub</span></b>
        </a>
        <nav aria-label="<?= $label('navigation') ?>">
            <?php if ($can(Operation::Contacts)): ?>
                <button data-view="contacts"><?= $label('messages') ?></button>
            <?php endif ?>
            <?php if ($can(Operation::Devices)): ?>
                <button data-view="devices"><?= $label('devices') ?></button>
            <?php endif ?>
        </nav>
    </header>
    <main>
        <div id="network" role="status" hidden></div>
        <section id="directory">
            <div class="heading">
                <h1 id="title" tabindex="-1"></h1>
                <button id="refresh" title="<?= $label('refresh') ?>" aria-label="<?= $label('refresh') ?>">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M20 5v6h-6M20 11a8 8 0 1 0-2 7"/>
                    </svg>
                </button>
            </div>
            <label id="searchBox">
                <svg width="20" height="20" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" fill="none" aria-hidden="true">
                    <circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/>
                </svg>
                <input id="search" type="search" autocomplete="off" maxlength="256" aria-label="<?= $label('search') ?>"
                       placeholder="<?= $label('search') ?>">
            </label>
            <p id="feedback" role="status"></p>
            <div id="rows"></div>
            <button id="more" hidden><?= $label('more') ?></button>
        </section>
        <?php if (($can(Operation::History) || $can(Operation::Send)) && $can(Operation::Contacts)): ?>
        <section id="conversation" hidden>
            <button id="back">‹ &nbsp;<?= $label('contacts') ?></button>
            <div class="heading">
                <h1 id="recipient" tabindex="-1"></h1>
                <?php if ($can(Operation::History)): ?>
                <button id="sync" type="button"><?= $label('refresh') ?></button>
                <?php endif ?>
            </div>
            <p class="identifier" id="binding"></p>
            <button id="older" type="button" hidden><?= $label('older') ?></button>
            <p id="syncStatus" role="status"></p>
            <div id="history" role="log" aria-label="<?= $label('messages') ?>"></div>
            <?php if ($can(Operation::Send)): ?>
            <form>
                <label for="draft"><?= $label('message') ?></label>
                <textarea id="draft" rows="3" maxlength="16384" placeholder="<?= $label('placeholder') ?>" required></textarea>
                <p id="notice" role="status"></p>
                <div class="controls">
                    <button id="check" type="button" hidden><?= $label('check') ?></button>
                    <button class="primary" type="submit" disabled><?= $label('send') ?>
                        <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path d="M3 10h14m-7-7 7 7-7 7"/>
                        </svg>
                    </button>
                </div>
            </form>
            <?php endif ?>
        </section>
        <?php endif ?>
    </main>
</div>
</body>
</html>

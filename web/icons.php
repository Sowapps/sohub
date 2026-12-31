<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Each drawing has one geometry. The application looks it up by use.
$drawings = [
    'folder' => [
        'uses' => ['folder' => 'Illustrate a tree item with the folder drawing'], 'dynamic' => true,
        'svg' => '<path d="M3 6a2 2 0 0 1 2-2h5l2 3h7a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2ZM3 10h18"/>',
    ],
    'sheet' => [
        'uses' => ['sheet' => 'Illustrate a tree item with the sheet drawing'], 'dynamic' => true,
        'svg' => '<path d="M6 3h8l5 5v13H5V3h1m8 0v6h5M9 13h6m-6 4h5"/>',
    ],
    'server' => [
        'uses' => ['server' => 'Illustrate a tree item with the server drawing'], 'dynamic' => true,
        'svg' => '<path d="M3 4h18v6H3zM3 14h18v6H3zM6 7h1m-1 10h1M11 7h6m-6 10h6"/>',
    ],
    'monitor' => [
        'uses' => ['monitor' => 'Illustrate a tree item with the monitor drawing'], 'dynamic' => true,
        'svg' => '<path d="M3 4h18v13H3zM12 17v4m-5 0h10"/>',
    ],
    'branch' => [
        'uses' => ['branch' => 'Illustrate a tree item with the branch drawing'], 'dynamic' => true,
        'svg' => '<path d="M4 3h6v5H4zM7 8v10h6m-6-6h6m0-3h7v5h-7zm0 7h7v5h-7z"/>',
    ],
    'cube' => [
        'uses' => ['cube' => 'Illustrate a tree item with the cube drawing'], 'dynamic' => true,
        'svg' => '<path d="M12 2 3 7v10l9 5 9-5V7zM3 7l9 5 9-5m-9 5v10"/>',
    ],
    'cylinder' => [
        'uses' => ['cylinder' => 'Illustrate a tree item with the cylinder drawing'], 'dynamic' => true,
        'svg' => '<path d="M4 6c0-5 16-5 16 0S4 11 4 6v12c0 5 16 5 16 0V6M4 12c0 5 16 5 16 0"/>',
    ],
    'expand' => [
        'uses' => ['expand' => 'Enlarge a message tree'], 'dynamic' => true,
        'svg' => '<path d="M9 4H4v5m11-5h5v5M4 15v5h5m6 0h5v-5"/>',
    ],
    'moon' => [
        'uses' => ['moon' => 'Illustrate a tree item with the moon drawing'], 'dynamic' => true,
        'svg' => '<path d="M20 15a9 9 0 0 1-11-11 9 9 0 1 0 11 11Z"/>',
    ],
    'sun' => [
        'uses' => ['sun' => 'Illustrate a tree item with the sun drawing'], 'dynamic' => true,
        'svg' => '<path d="M17 12a5 5 0 1 1-10 0 5 5 0 0 1 10 0M12 2v2m0 16v2M2 12h2m16 0h2M5 5l1 1m12 12 1 1M5 19l1-1M18 6l1-1"/>',
    ],
    'tag' => [
        'uses' => ['tag' => 'Illustrate a tree item with the tag drawing'], 'dynamic' => true,
        'svg' => '<path d="M3 4h9l9 9-8 8-10-10zM7 8h.1"/>',
    ],
    'tick' => [
        'uses' => ['tick' => 'Illustrate a tree item with the tick drawing',
            'lotCompleted' => 'Show completed work in a progress report'], 'dynamic' => true,
        'svg' => '<path d="m4 12 5 5L20 6"/>',
    ],
    'eraser' => [
        'uses' => ['eraser'=>'Clear the active dictation without closing the microphone'],
        'svg' => '<path d="m3 14 11-11 7 7-11 11H9l-6-6zM8 9l7 7M10 21h11"/>',
    ],
    'archiveBox' => [
        'uses' => ['file' => 'Archive a conversation'], 'dynamic' => true,
        'svg' => '<path d="M4 5h16v4H4zM6 9v10h12V9M10 13h4"/>',
    ],
    'bentArrow' => [
        'uses' => ['reply' => 'Reply with a quotation'], 'dynamic' => true,
        'svg' => '<path d="M9 5l-6 6 6 6M3 11h11a6 6 0 0 1 6 6v2"/>',
    ],
    'bulletList' => [
        'uses' => ['native' => 'Use the agent’s own message queue'], 'dynamic' => true,
        'svg' => '<path d="M4 6h1m4 0h11M4 12h1m4 0h11M4 18h1m4 0h11"/>',
    ],
    'camera' => [
        'uses' => ['camera' => 'Take a new photo'], 'dynamic' => true,
        'svg' => '<path d="M3 6h5l2-3h4l2 3h5v14H3zM16 13a4 4 0 1 1-8 0 4 4 0 1 1 8 0"/>',
    ],
    'checkedShield' => [
        'uses' => ['shield' => 'Open organization administration'],
        'svg' => '<path d="M12 2 4 5v6c0 5 4 9 8 11 4-2 8-6 8-11V5zM9 12l2 2 4-5"/>',
    ],
    'checklist' => [
        'uses' => ['actions' => 'Open available actions and task history or identify a request'], 'dynamic' => true,
        'svg' => '<path d="M8 5h13M8 12h13M8 19h13M2 4l1 2 3-4M2 11l1 2 3-4M2 18l1 2 3-4"/>',
    ],
    'circledI' => [
        'uses' => ['info' => 'Inspect a message'], 'dynamic' => true,
        'svg' => '<path d="M12 3a9 9 0 1 1 0 18 9 9 0 1 1 0-18M12 11v6M12 7v1"/>',
    ],
    'circledSquare' => [
        'uses' => ['cancel' => 'Request cancellation on this terminal'],
        'svg' => '<circle cx="12" cy="12" r="10"/><rect x="8" y="8" width="8" height="8" rx="1"/>',
    ],
    'circularArrow' => [
        'uses' => ['again' => 'Refresh or retry a failed operation'], 'dynamic' => true,
        'svg' => '<path d="M20 5v6h-6M20 11a8 8 0 1 0-2 7"/>',
    ],
    'foldedPage' => [
        'uses' => ['document' => 'Attach a document or identify an opaque file'], 'dynamic' => true,
        'svg' => '<path d="M5 3h9l5 5v13H5Z M14 3v6h5 M8 13h8 M8 17h6"/>',
    ],
    'clipboard' => [
        'uses' => [
            'copy' => 'Copy to the clipboard',
            'paste' => 'Paste an image from the clipboard',
        ], 'dynamic' => true,
        'svg' => '<path d="M8 5H5v16h14V5h-3M8 3h8v4H8zM9 12h6m-6 4h4"/>',
    ],
    'clock' => [
        'uses' => ['queue' => 'Wait for the current turn to finish'], 'dynamic' => true,
        'svg' => '<path d="M12 7v5l3 2M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0"/>',
    ],
    'codeBracket' => [
        'uses' => ['source' => 'Switch between source and rendered text'], 'dynamic' => true,
        'svg' => '<path d="m8 6-6 6 6 6m8-12 6 6-6 6M14 4l-4 16"/>',
    ],
    'cross' => [
        'uses' => ['dismiss' => 'Dismiss a panel or cancel a menu'], 'dynamic' => true,
        'svg' => '<path d="M6 6l12 12M18 6 6 18"/>',
    ],
    'device' => [
        'uses' => ['devices' => 'List devices'],
        'svg' => '<rect x="6" y="2" width="12" height="20" rx="2"/><path d="M10 18h4"/>',
    ],
    'dialPanel' => [
        'uses' => ['settings' => 'Edit personal preferences'],
        'svg' => '<path d="M3 7h3m6 0h9M3 17h9m6 0h3"/><circle cx="9" cy="7" r="3"/><circle cx="15" cy="17" r="3"/>',
    ],
    'doubleChevron' => [
        'uses' => ['force' => 'Request immediate delivery'], 'dynamic' => true,
        'svg' => '<path d="M5 5l7 7-7 7M12 5l7 7-7 7"/>',
    ],
    'downArrow' => [
        'uses' => ['save' => 'Save an image to this device'], 'dynamic' => true,
        'svg' => '<path d="M12 4v11m-5-5 5 5 5-5M5 20h14"/>',
    ],
    'downChevron' => [
        'uses' => ['details' => 'Open session details, work details or the delivery selector'], 'size' => 20, 'dynamic' => true,
        'svg' => '<path d="m5 8 5 5 5-5"/>',
    ],
    'envelope' => [
        'uses' => ['messages' => 'List conversations'],
        'svg' => '<rect x="2" y="5" width="20" height="14" rx="1"/><path d="m3 6 9 7 9-7"/>',
    ],
    'inboxArrow' => [
        'uses' => ['download' => 'Download a linked resource or identify a shared file'], 'dynamic' => true,
        'svg' => '<path d="M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4"/>',
    ],
    'landscape' => [
        'uses' => ['gallery' => 'Pick an image from the gallery'], 'dynamic' => true,
        'svg' => '<path d="M3 4h18v16H3zM3 17l5-5 4 4 4-6 5 7M8 8h1"/>',
    ],
    'leftArrow' => [
        'uses' => ['back' => 'Return to the message list or drawer list'], 'dynamic' => true,
        'svg' => '<path d="M20 12H4M11 5l-7 7 7 7"/>',
    ],
    'lightningBolt' => [
        'uses' => ['timing' => 'Request immediate delivery during the current turn'], 'dynamic' => true,
        'svg' => '<path d="M14 2 4.5 13.5h6.9L10 22l9.5-11.5h-6.9Z"/>',
    ],
    'magnifier' => [
        'uses' => ['search' => 'Find a conversation'],
        'svg' => '<circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/>',
    ],
    'microphone' => [
        'uses' => ['microphone' => 'Start or stop dictation'],
        'svg' => '<path d="M12 3a3 3 0 0 1 3 3v5a3 3 0 0 1-6 0V6a3 3 0 0 1 3-3M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21m-3.5 0h7"/>',
    ],
    'outboxArrow' => [
        'uses' => ['share' => 'Open the system share sheet'], 'dynamic' => true,
        'svg' => '<path d="M12 15V4m-5 5 5-5 5 5M5 14v6h14v-6"/>',
    ],
    'outwardArrow' => [
        'uses' => ['link' => 'Open an external address'], 'dynamic' => true,
        'svg' => '<path d="M14 4h6v6M20 4 9 15M9 5H4v15h15v-5"/>',
    ],
    'workingArc' => [
        'uses' => ['lotRunning' => 'Show active work in a progress report'], 'dynamic' => true,
        'svg' => '<path d="M20 8a9 9 0 1 1-8-5"/>',
    ],
    'pause' => [
        'uses' => ['pause' => 'Pause live terminal updates or indicate waiting work'], 'dynamic' => true,
        'svg' => '<path d="M8 5v14M16 5v14"/>',
    ],
    'person' => [
        'uses' => ['profile' => 'Open the current account'],
        'svg' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    ],
    'play' => [
        'uses' => [
            'open' => 'Resume playback',
            'firstUnread' => 'Jump to the first unread message',
            'unfile' => 'Restore an archived conversation',
            'reopen' => 'Reopen a session',
        ], 'dynamic' => true,
        'svg' => '<path d="M7 4l12 8-12 8z"/>',
    ],
    'playScreen' => [
        'uses' => ['resume' => 'Return the terminal to live view'],
        'svg' => '<rect x="2" y="4" width="20" height="15" rx="3"/><path d="M10 8l5 3.5-5 3.5Z"/>',
    ],
    'plus' => [
        'uses' => ['add' => 'Open composer tools'],
        'svg' => '<path d="M12 5v14M5 12h14"/>',
    ],
    'plusMagnifier' => [
        'uses' => ['zoom' => 'Enlarge an image, reserved for an explicit zoom control'], 'reserved' => true,
        'svg' => '<path d="M10 4a6 6 0 1 1 0 12 6 6 0 1 1 0-12M15 15l6 6M10 7v6M7 10h6"/>',
    ],
    'powerButton' => [
        'uses' => ['close' => 'End a session'], 'dynamic' => true,
        'svg' => '<path d="M12 3v9M6.5 7a8 8 0 1 0 11 0"/>',
    ],
    'sidePanel' => [
        'uses' => ['drawer' => 'Browse conversation resources'],
        'svg' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M14 4v16"/>',
    ],
    'sliderPanel' => [
        'uses' => ['manage' => 'Manage contact access'], 'dynamic' => true,
        'svg' => '<path d="M4 7h9m4 0h3M4 17h3m4 0h9M13 7a2 2 0 1 0 4 0 2 2 0 1 0-4 0M7 17a2 2 0 1 0 4 0 2 2 0 1 0-4 0"/>',
    ],
    'smile' => [
        'uses' => ['react' => 'Edit your reactions'], 'dynamic' => true,
        'svg' => '<path d="M12 3a9 9 0 1 1 0 18 9 9 0 1 1 0-18M8 10v1m8-1v1m-8 3q4 5 8 0"/>',
    ],
    'speechBubble' => [
        'uses' => ['comment' => 'An optional reaction comment exists', 'messageNotice'=>'Identify an incoming message in a toast'], 'dynamic' => true,
        'svg' => '<path d="M5 4h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2h-8l-6 4v-4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2ZM7 9h10M7 13h7"/>',
    ],
    'terminal' => [
        'uses' => ['terminal' => 'View the live terminal'], 'dynamic' => true,
        'svg' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="m7 9 3 3-3 3M13 15h4"/>',
    ],
    'textCursor' => [
        'uses' => ['select' => 'Select a passage of text'], 'dynamic' => true,
        'svg' => '<path d="M9 4H7m10 0h-2m-3 0v16M9 20H7m10 0h-2"/>',
    ],
    'trashCan' => [
        'uses' => ['remove' => 'Delete an image or saved item'], 'dynamic' => true,
        'svg' => '<path d="M5 7h14M9 7V4h6v3M7 7l1 13h8l1-13"/>',
    ],
    'uTurnArrow' => [
        'uses' => ['withdraw' => 'Withdraw an outgoing message', 'voiceUndo'=>'Undo or redo the current dictation'], 'dynamic' => true,
        'svg' => '<path d="M9 14 4 9l5-5M4 9h10a6 6 0 0 1 0 12h-3"/>',
    ],
    'upArrow' => [
        'uses' => ['send' => 'Send this message, second arrow during provisional dictation'],
        'svg' => '<path d="M12 20V4m-7 7 7-7 7 7"/><path class="secondArrow" d="M5 17l7-7 7 7"/>',
    ],
];

$symbols = [];
foreach ($drawings as $drawing => $item) {
    foreach ($item['uses'] as $action => $purpose) {
        if (isset($symbols[$action])) throw new LogicException('Duplicate icon use: '.$action);
        $symbols[$action] = ['drawing'=>$drawing,'use'=>$purpose,'svg'=>$item['svg'],'size'=>$item['size'] ?? 24];
    }
}
return ['drawings'=>$drawings,'symbols'=>$symbols];

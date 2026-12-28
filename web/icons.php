<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Trusted static geometry only. Do not include caller or message data.
return [
    'eraser' => [
        'use' => 'Clear the current dictation while keeping the microphone open',
        'svg' => '<path d="m3 14 11-11 7 7-11 11H9l-6-6zM8 9l7 7M10 21h11"/>',
    ],
    'actions' => [
        'use' => 'Open available actions and task history', 'dynamic' => true,
        'svg' => '<path d="M8 5h13M8 12h13M8 19h13M2 4l1 2 3-4M2 11l1 2 3-4M2 18l1 2 3-4"/>',
    ],
    'add' => [
        'use' => 'Open composer tools',
        'svg' => '<path d="M12 5v14M5 12h14"/>',
    ],
    'again' => [
        'use' => 'Refresh or retry a failed operation', 'dynamic' => true,
        'svg' => '<path d="M20 5v6h-6M20 11a8 8 0 1 0-2 7"/>',
    ],
    'back' => [
        'use' => 'Return to the list',
        'svg' => '<path d="M20 12H4M11 5l-7 7 7 7"/>',
    ],
    'camera' => [
        'use' => 'Take a new photo', 'dynamic' => true,
        'svg' => '<path d="M3 6h5l2-3h4l2 3h5v14H3zM16 13a4 4 0 1 1-8 0 4 4 0 1 1 8 0"/>',
    ],
    'cancel' => [
        'use' => 'Request cancellation on this terminal',
        'svg' => '<circle cx="12" cy="12" r="10"/><rect x="8" y="8" width="8" height="8" rx="1"/>',
    ],
    'close' => [
        'use' => 'End a session', 'dynamic' => true,
        'svg' => '<path d="M12 3v9M6.5 7a8 8 0 1 0 11 0"/>',
    ],
    'comment' => [
        'use' => 'An optional reaction comment exists', 'dynamic' => true,
        'svg' => '<path d="M5 4h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2h-8l-6 4v-4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2ZM7 9h10M7 13h7"/>',
    ],
    'copy' => [
        'use' => 'Copy to or paste from the clipboard', 'dynamic' => true,
        'svg' => '<path d="M8 5H5v16h14V5h-3M8 3h8v4H8zM9 12h6m-6 4h4"/>',
    ],
    'details' => [
        'use' => 'Toggle session details', 'size' => 20,
        'svg' => '<path d="m5 8 5 5 5-5"/>',
    ],
    'devices' => [
        'use' => 'List devices',
        'svg' => '<rect x="6" y="2" width="12" height="20" rx="2"/><path d="M10 18h4"/>',
    ],
    'dismiss' => [
        'use' => 'Dismiss a panel or cancel a menu', 'dynamic' => true,
        'svg' => '<path d="M6 6l12 12M18 6 6 18"/>',
    ],
    'download' => [
        'use' => 'Download a linked resource', 'dynamic' => true,
        'svg' => '<path d="M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4"/>',
    ],
    'drawer' => [
        'use' => 'Browse conversation resources',
        'svg' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M14 4v16"/>',
    ],
    'file' => [
        'use' => 'Archive a conversation', 'dynamic' => true,
        'svg' => '<path d="M4 5h16v4H4zM6 9v10h12V9M10 13h4"/>',
    ],
    'force' => [
        'use' => 'Request immediate delivery', 'dynamic' => true,
        'svg' => '<path d="M5 5l7 7-7 7M12 5l7 7-7 7"/>',
    ],
    'gallery' => [
        'use' => 'Pick an image from the gallery', 'dynamic' => true,
        'svg' => '<path d="M3 4h18v16H3zM3 17l5-5 4 4 4-6 5 7M8 8h1"/>',
    ],
    'info' => [
        'use' => 'Inspect a message', 'dynamic' => true,
        'svg' => '<path d="M12 3a9 9 0 1 1 0 18 9 9 0 1 1 0-18M12 11v6M12 7v1"/>',
    ],
    'link' => [
        'use' => 'Open an external address', 'dynamic' => true,
        'svg' => '<path d="M14 4h6v6M20 4 9 15M9 5H4v15h15v-5"/>',
    ],
    'manage' => [
        'use' => 'Manage contact access', 'dynamic' => true,
        'svg' => '<path d="M4 7h9m4 0h3M4 17h3m4 0h9M13 7a2 2 0 1 0 4 0 2 2 0 1 0-4 0M7 17a2 2 0 1 0 4 0 2 2 0 1 0-4 0"/>',
    ],
    'messages' => [
        'use' => 'List conversations',
        'svg' => '<rect x="2" y="5" width="20" height="14" rx="1"/><path d="m3 6 9 7 9-7"/>',
    ],
    'microphone' => [
        'use' => 'Start or stop dictation',
        'svg' => '<path d="M12 3a3 3 0 0 1 3 3v5a3 3 0 0 1-6 0V6a3 3 0 0 1 3-3M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21m-3.5 0h7"/>',
    ],
    'native' => [
        'use' => 'Use the agent’s own message queue', 'dynamic' => true,
        'svg' => '<path d="M4 6h1m4 0h11M4 12h1m4 0h11M4 18h1m4 0h11"/>',
    ],
    'open' => [
        'use' => 'Resume playback, reopen a session or jump to its first unread message', 'dynamic' => true,
        'svg' => '<path d="M7 4l12 8-12 8z"/>',
    ],
    'pause' => [
        'use' => 'Pause live terminal updates', 'dynamic' => true,
        'svg' => '<path d="M8 5v14M16 5v14"/>',
    ],
    'profile' => [
        'use' => 'Open the current account',
        'svg' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    ],
    'queue' => [
        'use' => 'Wait for the current turn to finish', 'dynamic' => true,
        'svg' => '<path d="M12 7v5l3 2M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0"/>',
    ],
    'react' => [
        'use' => 'Edit your reactions', 'dynamic' => true,
        'svg' => '<path d="M12 3a9 9 0 1 1 0 18 9 9 0 1 1 0-18M8 10v1m8-1v1m-8 3q4 5 8 0"/>',
    ],
    'remove' => [
        'use' => 'Delete an image or saved item', 'dynamic' => true,
        'svg' => '<path d="M5 7h14M9 7V4h6v3M7 7l1 13h8l1-13"/>',
    ],
    'reply' => [
        'use' => 'Reply with a quotation', 'dynamic' => true,
        'svg' => '<path d="M9 5l-6 6 6 6M3 11h11a6 6 0 0 1 6 6v2"/>',
    ],
    'resume' => [
        'use' => 'Return the terminal to live view',
        'svg' => '<rect x="2" y="4" width="20" height="15" rx="3"/><path d="M10 8l5 3.5-5 3.5Z"/>',
    ],
    'save' => [
        'use' => 'Save an image to this device', 'dynamic' => true,
        'svg' => '<path d="M12 4v11m-5-5 5 5 5-5M5 20h14"/>',
    ],
    'search' => [
        'use' => 'Find a conversation',
        'svg' => '<circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/>',
    ],
    'select' => [
        'use' => 'Select a passage of text', 'dynamic' => true,
        'svg' => '<path d="M9 4H7m10 0h-2m-3 0v16M9 20H7m10 0h-2"/>',
    ],
    'send' => [
        'use' => 'Send this message, second arrow during provisional dictation',
        'svg' => '<path d="M12 20V4m-7 7 7-7 7 7"/><path class="secondArrow" d="M5 17l7-7 7 7"/>',
    ],
    'settings' => [
        'use' => 'Edit personal preferences',
        'svg' => '<path d="M3 7h3m6 0h9M3 17h9m6 0h3"/><circle cx="9" cy="7" r="3"/><circle cx="15" cy="17" r="3"/>',
    ],
    'share' => [
        'use' => 'Open the system share sheet', 'dynamic' => true,
        'svg' => '<path d="M12 15V4m-5 5 5-5 5 5M5 14v6h14v-6"/>',
    ],
    'shield' => [
        'use' => 'Open organization administration',
        'svg' => '<path d="M12 2 4 5v6c0 5 4 9 8 11 4-2 8-6 8-11V5zM9 12l2 2 4-5"/>',
    ],
    'source' => [
        'use' => 'Switch between source and rendered text', 'dynamic' => true,
        'svg' => '<path d="m8 6-6 6 6 6m8-12 6 6-6 6M14 4l-4 16"/>',
    ],
    'terminal' => [
        'use' => 'View the live terminal', 'dynamic' => true,
        'svg' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="m7 9 3 3-3 3M13 15h4"/>',
    ],
    'timing' => [
        'use' => 'Request immediate delivery during the current turn', 'dynamic' => true,
        'svg' => '<path d="M14 2 4.5 13.5h6.9L10 22l9.5-11.5h-6.9Z"/>',
    ],
    'withdraw' => [
        'use' => 'Withdraw an outgoing message', 'dynamic' => true,
        'svg' => '<path d="M9 14 4 9l5-5M4 9h10a6 6 0 0 1 0 12h-3"/>',
    ],
    'zoom' => [
        'use' => 'Enlarge an image, reserved for an explicit zoom control', 'reserved' => true,
        'svg' => '<path d="M10 4a6 6 0 1 1 0 12 6 6 0 1 1 0-12M15 15l6 6M10 7v6M7 10h6"/>',
    ],
];

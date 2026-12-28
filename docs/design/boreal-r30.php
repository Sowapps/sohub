<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Preview only. Use the actual installed mark, including its white square.
$mark = str_replace('#ff5f00', 'var(--mark)', file_get_contents(__DIR__.'/../../web/icon.svg'));
$palette = [
    'floor'=>'#edf5f8,#0b1821','surface'=>'#ffffff,#142732','ink'=>'#122f40,#eaf6ff',
    'primary'=>'#075e93,#7dceff',
];
require __DIR__.'/boreal-r29.php';

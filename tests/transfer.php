<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{TmuxPrompt,TransferDirectory,TurnBuffer};
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__).'/vendor/autoload.php';

$check = static function (bool $ok, string $test): void {
    if (!$ok) throw new LogicException($test);
};
$profile = sys_get_temp_dir().'/sohub-transfer-'.bin2hex(random_bytes(8));
$contact = (string) Uuid::v7();
$other = (string) Uuid::v7();
$ledger = $profile.'/ledger';
$setting = $ledger.'.'.$contact.'.transfer';
$first = $profile.'/premier dossier';
$second = $profile.'/après';
$mask = umask(0077);
foreach ([$profile,$ledger,$first,$second] as $folder) mkdir($folder, 0700);
$configure = static function (string $path) use ($setting): void {
    file_put_contents($setting.'.next', $path."\n");
    rename($setting.'.next', $setting);
};
$select = static fn () => TransferDirectory::resolve($ledger, $contact);
try {
    $configure('./premier dossier');
    $directory = $select();
    $check($directory !== null, 'Relative folder refused');
    [$default, $proof] = TransferDirectory::resolve($ledger, $other)->store('png', 'default');
    $check(dirname($default) === '/tmp', 'Inherited another contact setting');
    TransferDirectory::remove($default, $proof);
    $check(!file_exists($default), 'Default cleanup failed');
    $check($directory->store('../payload','bytes') === null, 'Path from attachment escaped');

    // The operator changes the setting after the first download was requested.
    $configure($second);
    [$image,$imageProof] = $directory->store('jpg', 'image one');
    [$text,$textProof] = $directory->store('txt', 'caption');
    $later = $select();
    [$next,$nextProof] = $later->store('webp', 'image two');
    $check(dirname($image) === $first && dirname($text) === $first && dirname($next) === $second
        && ($imageProof['digest'] ?? null) === hash('sha256','image one')
        && (fileperms($image) & 0777) === 0600 && file_get_contents($text) === 'caption',
        'The entire group must use one absolute directory with private files');

    // A replacement may have a different setting and only its original private checkpoint.
    $memory = fopen('php://temp','w+b');
    $buffer = new TurnBuffer($memory, [$contact]);
    $buffer->save(['ack'=>null,'late'=>null,'pending'=>[], 'intent'=>null, 'files'=>[$image],
        'kept'=>[$text=>time()+60], 'transfers'=>[$image=>$imageProof, $text=>$textProof]]);
    $prompt = (new ReflectionClass(TmuxPrompt::class))->newInstanceWithoutConstructor();
    $prompt->attach(new TurnBuffer($memory, [$contact]));
    unset($prompt);
    $check(!file_exists($image) && !file_exists($text) && is_file($next), 'Cleanup lost the original directory');

    rename($second, $profile.'/original');
    mkdir($second, 0700);
    $check($later->store('txt','secret') === null, 'Accepted replacement during download');
    file_put_contents($next,'replacement');
    TransferDirectory::remove($next, $nextProof);
    $check(file_get_contents($next) === 'replacement', 'Deleted a different directory entry');
    unlink($next);
    rmdir($second);
    rename($profile.'/original', $second);
    file_put_contents($next, 'new bytes');
    TransferDirectory::remove($next, $nextProof);
    $check(file_get_contents($next) === 'new bytes', 'Deleted changed content');
    unlink($next);
    symlink($setting, $next);
    TransferDirectory::remove($next, $nextProof);
    $check(is_link($next) && is_file($setting), 'Followed a replacement symlink');
    unlink($next);
    chmod($first, 0755);
    $check($directory->store('txt','secret') === null, 'Permissions changed during transfer');
    foreach ([$first, '/missing-directory-'.bin2hex(random_bytes(8)), '', "après\nsecond", "après\0"] as $path) {
        $configure($path);
        $check($select() === null, 'Invalid setting silently selected another folder');
    }
    $configure($second);
    chmod($setting, 0644);
    $check($select() === null, 'Shared setting accepted');
    unlink($setting);
    symlink($second, $setting);
    $check($select() === null, 'Linked setting accepted');
    unlink($setting);
    $check($select() !== null, 'Default inaccessible after setting removal');
    echo "Per-contact transfer selection, pinned batch, restart cleanup and refusals passed.\n";
} finally {
    foreach ([$setting, $setting.'.next'] as $file) if (is_link($file) || is_file($file)) unlink($file);
    foreach ([$first,$second,$profile.'/original',$ledger] as $folder) {
        if (!is_dir($folder)) continue;
        foreach (glob($folder.'/sohub-*') as $file) unlink($file);
        rmdir($folder);
    }
    rmdir($profile);
    umask($mask);
}

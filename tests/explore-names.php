<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\FolderInspection;

// No account, database or external host. Exercise the local and outbound readers independently.
$src=dirname(__DIR__).'/src';
foreach (['FolderReader','BoundFolderReader','HiddenFolderReader','InspectionInterrupted'] as $name) {
    require "$src/Application/$name.php";
}
foreach (['FolderInspection','InspectionStream','OutboundInspection'] as $name) {
    require "$src/Infrastructure/$name.php";
}
require __DIR__.'/access/inspection-channel.php';
$root=sys_get_temp_dir().'/names-'.bin2hex(random_bytes(12));
if (!mkdir($root,0700)) throw new RuntimeException();
$scope=array_fill(0,3,'00000000-0000-4000-8000-000000000001');
try {
    file_put_contents($root.'/Guide.md','Do not read this text.');
    touch($root.'/.notes.txt');
    touch($root.'/.other.csv');
    symlink($root.'/Guide.md',$root.'/.link.md');
    mkdir($root.'/folder.md');
    foreach ([false,true] as $allow) {
        $reader=new FolderInspection($root,$allow);
        if ($reader->inspect('documents',false)!==['Guide.md'] || $reader->inspect('images',false)!==[]) {
            throw new LogicException('Visible files only');
        }
        [$remote,$finish]=inspectionChannel($root,$scope,allowHidden:$allow);
        try {
            try {
                $names=$remote->inspectHidden('documents',true);
                if (!$allow || $names!==['Files: 2','.notes.txt','Guide.md']) throw new LogicException('Unexpected names');
            } catch (RuntimeException $error) {
                if ($allow || $error->getMessage()!=='Folder unavailable') throw $error;
            }
        } finally { $finish(); }
    }
    echo "Visible, empty, hidden, refused and outbound listing checks passed.\n";
} finally {
    foreach (new FilesystemIterator($root) as $entry) {
        if ($entry->isDir()) rmdir($entry->getPathname());
        else unlink($entry->getPathname());
    }
    rmdir($root);
}

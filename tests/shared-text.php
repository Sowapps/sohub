<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\SharedText;
use Sowapps\SoHub\Infrastructure\LocalTextReader;

require dirname(__DIR__).'/src/Application/TextReader.php';
require dirname(__DIR__).'/src/Application/SharedText.php';
require dirname(__DIR__).'/src/Infrastructure/LocalTextReader.php';

$check = static function (bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
};
$root = sys_get_temp_dir().'/sohub-view-'.bin2hex(random_bytes(10));
$folder = $root.'/published';
if (!mkdir($root,0700)) throw new RuntimeException('Fixture unavailable');
try {
    mkdir($folder,0700);
    mkdir($folder.'/docs',0700);
    $reader = new LocalTextReader('profile','host','definition',$root,$folder);
    $read = fn ($link) => $reader->read('profile','host','definition',$link);
    $content = "# Basic guide\n\n<script>never()</script>\n";
    file_put_contents($folder.'/docs/guide.md',$content);
    file_put_contents($root.'/outside.txt','outside the share');
    file_put_contents($folder.'/.hidden.txt','hidden');
    file_put_contents($folder.'/private.txt','private');
    file_put_contents($folder.'/big.txt',str_repeat('a',SharedText::LIMIT+1));
    file_put_contents($folder.'/size.txt',str_repeat('a',SharedText::LIMIT));
    file_put_contents($folder.'/empty.txt','');
    symlink($root.'/outside.txt',$folder.'/docs/alias.md');
    symlink($root,$folder.'/jump');
    link($root.'/outside.txt',$folder.'/copy.md');
    $check($read('docs/guide.md')===$content && SharedText::displayable($content),'Plain text including literal tags');
    $check($read('empty.txt')==='' && strlen($read('size.txt'))===SharedText::LIMIT,'Empty and exact limit');
    file_put_contents($folder.'/docs/guide.md','Revision two');
    $check($read('docs/guide.md')==='Revision two','A new read sees the current approved folder');
    foreach (['../outside.txt','docs/../../outside.txt','docs/../size.txt','docs//guide.md','./size.txt',
        $root.'/outside.txt','php://filter','docs\\guide.md','C:/guide.md','docs/%2e%2e/guide.md','%252e%252e/outside.txt',
        'missing.md','private.txt','.hidden.txt','docs/.git/file.md','docs/alias.md','jump/outside.txt','copy.md',
        'big.txt','guide.html','docs/guide.md?x=1','docs/guide.md#part',"docs/guide.md\0.txt"] as $link) {
        $check($read($link)===null,'Unsafe or unavailable path');
    }
    foreach (['secret.txt','env.md','my-api-key.txt','private/files.md','passwords.md','ssh/id_rsa.txt'] as $name) {
        $check(!SharedText::permitted($name),'Sensitive name');
    }
    foreach (["a\0b","a\xff","\u{202e}",'password = sample','Authorization: Bearer example',
        '-----BEGIN OPENSSH PRIVATE KEY-----','EXAMPLE_API_KEY=sample','https://user:example@workshop.test',
        str_repeat('x',SharedText::LIMIT+1)] as $text) {
        $check(!SharedText::displayable($text),'Sensitive, invalid or oversized bytes');
    }
    $check($reader->read('profile','other','definition','size.txt')===null
        && $reader->read('profile','host','other','size.txt')===null,'One installation only');
    foreach (['',$root.'-other',$root.'/../published',$folder.'/jump'] as $bad) {
        $wrong = new LocalTextReader('profile','host','definition',$root,$bad);
        $check($wrong->read('profile','host','definition','outside.txt')===null,'Invalid configured folder');
    }
    chmod($folder.'/docs',0777);
    $check($read('docs/guide.md')===null,'A shared writer must not replace a path during a read');
    chmod($folder.'/docs',0700);
    unlink($folder.'/docs/guide.md');
    symlink($root.'/outside.txt',$folder.'/docs/guide.md');
    $check($read('docs/guide.md')===null,'Replacing a previously readable file does not inherit approval');
    echo "Shared text reader, exact binding, replacement, limits and refusal checks passed\n";
} finally {
    foreach ([$folder.'/docs',$folder,$root] as $dir) {
        foreach (new FilesystemIterator($dir) as $entry) unlink($entry->getPathname());
        rmdir($dir);
    }
}

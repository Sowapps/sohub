<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\{Fault, Operation};

/** Reading a message, inspecting a folder and reading its documents are distinct grants. */
final readonly class SharedText
{
    public const int LIMIT = 65536;

    public function __construct(private Registry $registry, private SharedFolders $folders, private TextReader $reader) {}

    public static function permitted(string $relative): bool
    {
        if (strlen($relative)>512 || !preg_match('/\.(?:md|txt)$/iD',$relative)) return false;
        $parts = explode('/',$relative);
        if (count($parts)>12) return false;
        foreach ($parts as $part) {
            if (strlen($part)>255 || !preg_match('/^[\pL\pN_-][\pL\pN._-]*$/uD',$part)
                || preg_match('/(?:^|[_.-])(?:env|secrets?|private|passwords?|passwd|credentials?|tokens?|keys?|ssh|id_rsa|auth|config|backups?|pem|pfx|keystore)(?:$|[_.-])/iD',$part)) {
                return false;
            }
        }
        return true;
    }

    public static function displayable(string $text): bool
    {
        // A dedicated public-to-the-readers tree is the trust boundary. Refuse common accidental spills too.
        if (strlen($text)>self::LIMIT || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f-\x9f\p{Cf}]/u',$text)!==0) {
            return false;
        }
        return preg_match('/-----BEGIN [^-\r\n]*PRIVATE KEY-----|\b(?:Bearer|Authorization:\s*Basic)\s+\S+|:\/\/[^\s\/]+:[^\s\/@]+@/i',$text)===0
            && preg_match('/(?:password|passwd|secret|token|api[_-]?key|access[_-]?key(?:[_-]?id)?|dsn)\b["\x27]?\s*[:=]/i',$text)===0
            && preg_match('/\b(?:gh[pousr]_|github_pat_|sk-|AKIA)[a-z0-9_-]{12,}/i',$text)===0;
    }

    public function open(string $context, string $contact, string $message, string $link): string
    {
        $path = str_starts_with($link,'./') ? substr($link,2) : $link;
        if (!self::permitted($path)) throw Fault::hidden();
        $binding = $this->folders->binding($context,$contact);
        // Use the ordinary history projection. In particular, pending bodies and renewed contacts do not match.
        $history = $this->registry->call($context,Operation::History,(object) [
            'message_id'=>$message,'contact_point_id'=>$contact,'limit'=>1,
        ],true);
        $row = $history->result['items'][0] ?? null;
        if (($row['id'] ?? null)!==$message || ($row['contact_point_id'] ?? null)!==$contact
            || !preg_match('/\[[^\]\r\n]{1,512}\]\('.preg_quote($link,'/').'\)/u',$row['content']->text ?? '')) {
            throw Fault::hidden();
        }
        $text = $this->reader->read($binding['profile_id'],$binding['host_id'],$binding['definition'],$path);
        if ($text===null || !self::displayable($text) || $binding!==$this->folders->binding($context,$contact)) {
            throw Fault::hidden();
        }
        return $text;
    }
}

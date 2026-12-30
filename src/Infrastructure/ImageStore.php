<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\ImageStorage;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Uid\Uuid;

final readonly class ImageStore
{
    public function __construct(private Database $db, private ImageStorage $files) {}

    public function append(Context $caller, string $id, string $target, string $hash, int $size,
        int $offset, string $chunk): int
    {
        if (!$caller->source || !in_array(Operation::Send, $caller->operations, true)) {
            throw Fault::denied();
        }
        $point = (new CurrentAccess($this->db))->target($caller, $target);
        if (!in_array('image.receive.v1', $point['capabilities'], true)
            || !preg_match('/^[a-f0-9]{64}$/D', $hash) || $size < 1 || $size > 8388608 || $offset < 0
            || $chunk === '' || strlen($chunk) > 1048576 || $offset + strlen($chunk) > $size) {
            throw Fault::invalid();
        }
        $org = $caller->organization;
        $this->db->run('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['images:'.$org]);
        $row = $this->db->run("SELECT *, created_at > now() - interval '24 hours' AS fresh
            FROM message_image WHERE id = ? FOR UPDATE", [$id])->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            if ($offset !== 0 || $size + $this->db->run(
                'SELECT COALESCE(sum(size_bytes), 0) FROM message_image WHERE organization_id = ?', [$org]
            )->fetchColumn() > 268435456) {
                throw new Fault('image_capacity', 409, 'Cannot reserve upload.');
            }
            $storage = (string) Uuid::v4();
            $this->db->run('INSERT INTO message_image
                (id, organization_id, source_id, target_id, instance_id, storage_id, size_bytes, digest)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $org, $caller->source, $target, $point['instance_id'], $storage, $size, $hash]);
        } else {
            if ($row['organization_id'] !== $org || $row['source_id'] !== $caller->source
                || $row['target_id'] !== $target || $row['instance_id'] !== $point['instance_id']
                || !$row['fresh'] || $row['message_id'] || $row['digest'] !== $hash
                || $row['size_bytes'] !== $size || $offset > $row['received']) {
                throw Fault::hidden();
            }
            if ($offset < $row['received']) {
                // A lost response can be replayed. Never rewrite a completed upload.
                return $row['received'];
            }
            $storage = $row['storage_id'];
        }
        $end = $offset + strlen($chunk);
        $this->files->write($storage, $offset, $chunk, !$row);
        try {
            $media = null;
            if ($end === $size) {
                $bytes = $this->files->read($storage);
                $info = @getimagesizefromstring($bytes);
                if (!$info || $info[0] * $info[1] > 20000000
                    || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
                    || hash('sha256', $bytes) !== $hash
                    || (function_exists('imagecreatefromstring') && !@imagecreatefromstring($bytes))) {
                    throw Fault::invalid();
                }
                $media = $info['mime'];
            }
            $this->db->run('UPDATE message_image SET received = ?, media = ? WHERE id = ?', [$end, $media, $id]);
        } catch (\Throwable $error) {
            if (!$row) {
                $this->files->delete($storage);
            }
            throw $error;
        }
        return $end;
    }

    public function bind(Context $caller, array $point, string $target, string $image, string $message): void
    {
        if (!in_array('image.receive.v1', $point['capabilities'], true) || !$this->db->run(
            "UPDATE message_image SET message_id = ? WHERE id = ? AND organization_id = ? AND source_id = ?
            AND target_id = ? AND instance_id = ? AND message_id IS NULL AND media IS NOT NULL
            AND created_at > now() - interval '24 hours' RETURNING id",
            [$message, $image, $caller->organization, $caller->source, $target, $point['instance_id']]
        )->fetchColumn()) {
            throw Fault::hidden();
        }
    }

    // Display an original attachment to its uploader. Never rebind or extend a ticket.
    public function reference(Context $session, string $uploader, string $image, string $parent): void
    {
        $members = SessionActivity::BATCH_MEMBERS;
        if (!$this->db->run(<<<SQL
            SELECT 1 FROM message_image i JOIN message m ON m.id=i.message_id
            JOIN contact_point p ON p.id=m.target_id AND p.instance_id=i.instance_id
            WHERE i.id=? AND (i.message_id=? OR EXISTS (SELECT FROM ($members) b WHERE b.head_message=?
                AND b.member_message=i.message_id AND b.organization_id=i.organization_id))
                AND i.organization_id=? AND i.source_id=? AND i.target_id=?
                AND m.organization_id=i.organization_id AND m.target_instance_id=i.instance_id
                AND m.source_id=i.source_id AND m.target_id=i.target_id AND m.channel IN ('web','phone')
                AND jsonb_exists(m.content->'images', i.id::text) AND i.media IS NOT NULL FOR SHARE OF i,m,p
            SQL, [$image,$parent,$parent,$session->organization,$uploader,$session->source])->fetchColumn()) {
            throw Fault::hidden();
        }
    }

    public function authorized(Context $caller, string $id, ?string $attempt, ?string $original = null): array
    {
        $row = $this->db->run("SELECT i.* FROM message_image i JOIN message m ON m.id = i.message_id
            WHERE i.id = ? AND i.organization_id = ? AND jsonb_exists(m.content->'images', i.id::text) FOR SHARE",
            [$id, $caller->organization])->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw Fault::hidden();
        }
        if ($original !== null) {
            if ($attempt === null || $original !== $row['message_id']) throw Fault::hidden();
            HostLink::authorizeOriginalImage($this->db, $caller, $attempt, $original);
        } elseif ($attempt !== null) {
            HostLink::authorizeImage($this->db, $caller, $attempt, $row['message_id']);
        } else {
            if ($caller->source !== $row['source_id'] || !in_array(Operation::History, $caller->operations, true)) {
                throw Fault::hidden();
            }
            (new CurrentAccess($this->db))->target($caller, $row['target_id']);
        }
        return $row;
    }

    public function purge(): void
    {
        if (!$this->files->enabled()) {
            return;
        }
        $this->db->transaction(function () {
            $rows = $this->db->run("SELECT id, storage_id FROM message_image i WHERE
                (message_id IS NULL AND created_at <= now() - interval '24 hours')
                OR (message_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM message m
                    WHERE m.id = i.message_id AND jsonb_exists(m.content->'images', i.id::text)))
                LIMIT 100 FOR UPDATE SKIP LOCKED");
            foreach ($rows as $row) {
                if ($this->files->delete($row['storage_id'])) {
                    $this->db->run('DELETE FROM message_image WHERE id = ?', [$row['id']]);
                }
            }
        });
    }
}

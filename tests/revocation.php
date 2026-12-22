<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Remove one contact independently, then remove a whole device.
$device = $f->id('new-device');
$addPoint = 'INSERT INTO contact_point (id, organization_id, device_id, actor_id, name) VALUES (?, ?, ?, ?, ?)';
foreach (['first', 'sibling', 'independent'] as $name) {
    $point = $f->id('binding-'.$name);
    $f->sql($addPoint, [$point, $home, $name === 'independent' ? null : $device, $owner, 'Browser']);
    $f->sql(<<<'SQL'
        INSERT INTO access_context (id, organization_id, actor_id, client_id, session_id, source_id, channel, expires_at)
        VALUES (?, ?, ?, ?, ?, ?, 'web', now() + interval '15 minutes')
        SQL, [$f->id('context-'.$name), $home, $owner, $f->id('client-'.$name), $f->id('session-'.$name), $point]);
    $f->sql("INSERT INTO allowed_operation VALUES (?, 'devices.list', 1)", [$f->id('context-'.$name)]);
}
$active = static function (string $name) use ($f): bool {
    try {
        return $f->registry->visible($f->id('context-'.$name)) !== [];
    } catch (\Sowapps\SoHub\Protocol\Fault $fault) {
        if ($fault->status !== 403) {
            throw $fault;
        }
        return false;
    }
};
$f->check($active('first') && $active('sibling') && $active('independent'), 'Initial contacts available');
$f->sql('UPDATE contact_point SET ended_at = clock_timestamp() WHERE id = ?', [$f->id('binding-first')]);
$f->check(!$active('first') && $active('sibling'), 'Individual revocation');
$f->sql('UPDATE device SET revoked_at = clock_timestamp() WHERE id = ?', [$device]);
$f->check(!$active('first') && !$active('sibling') && $active('independent'), 'Device revocation is scoped');
$f->check($f->sql('SELECT count(*) FROM contact_point WHERE device_id = ? AND ended_at IS NOT NULL AND revision = 2',
    [$device])->fetchColumn() === 2, 'Single revision advance per contact');
$mustReject('UPDATE device SET revoked_at = NULL WHERE id = ?', [$device]);
$mustReject('UPDATE contact_point SET ended_at = NULL WHERE id = ?', [$f->id('binding-sibling')]);
$mustReject($addPoint, [$f->id('late'), $home, $device, $owner, 'Late contact']);

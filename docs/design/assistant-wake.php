<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);
?>
<!doctype html>
<html lang="fr"><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Réveil des assistants · Maquette</title>
<style><?= file_get_contents(__DIR__.'/../../web/account.css') ?>
.rows .wake { flex: 1 1 100%; display: grid; gap: 8px; justify-items: start; }
</style>
<main><section class="sheet" id="page-home">
<div class="side"><div class="brand">Sowapps <span>Compte</span></div>
<p class="soft">Démonstration · Trois états du même réglage</p></div>
<div class="body"><div class="group"><h2>Assistants autorisés</h2><ul class="rows">
<?php foreach (['Réveil désactivé','Réveil autorisé · En attente d’abonnement','Réveil autorisé · Abonnement actif'] as $i=>$state): ?>
<li><span>Assistant · Studio</span><button class="quiet small" disabled>Retirer l’accès</button>
<div class="wake"><strong><?= $state ?></strong>
<small>Le service reçoit une référence à chaque nouveau message des fils autorisés, sans le texte. Les assistants qui partagent cette connexion peuvent en être prévenus.</small>
<button class="<?= $i ? 'quiet ' : '' ?>small" disabled><?= $i ? 'Désactiver le réveil' : 'Autoriser le réveil' ?></button></div></li>
<?php endforeach ?>
</ul></div></div></section></main></html>

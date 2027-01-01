<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);
?>
<!doctype html>
<html lang="fr"><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Connexion partagée · SoHub</title>
<style><?= file_get_contents(__DIR__.'/../../web/account.css') ?>
img { width:64px; border-radius:12px }
form,label.field { min-width:0; width:100% }
</style>
<main><section class="sheet" id="page-home">
<div class="side"><div class="brand">Sowapps <span>Compte</span></div>
<img src="../../web/icon.svg" alt="Logo SH de SoHub">
<h2>SoHub Forge</h2><p class="soft">Aperçu de la fiche du plugin · Conversation personnelle et notifications facultatives.</p>
<p class="soft">Exemple sans connexion réelle</p></div>
<div class="body">
<div class="group" id="consent"><h2>Accès partagé avec ChatGPT</h2>
<p class="soft">Plusieurs assistants peuvent utiliser cette connexion. Le nom déclaré sert de repère. SoHub ne peut pas vérifier lequel répond.</p>
<label class="field">Nom déclaré de l’assistant (facultatif)<input value="Foxie" autocomplete="off"></label>
<div class="checks"><label><input type="checkbox">Lire et envoyer du texte dans ta nouvelle conversation avec ChatGPT</label></div>
<div class="answers"><button class="quiet small" disabled>Refuser</button><button class="small" disabled>Autoriser</button></div></div>
<div class="group" id="rename"><h2>Assistants autorisés</h2><ul class="rows"><li>
<span>ChatGPT · Foxie <small>Nom déclaré · Accès partagé</small></span>
<button class="quiet small" disabled>Retirer l’accès</button>
<form class="wake"><label class="field">Nom déclaré de l’assistant (facultatif)<input value="Foxie" autocomplete="off"></label>
<small>Ce nom identifie la connexion partagée. SoHub ne peut pas vérifier quel assistant répond.</small>
<button class="quiet small" disabled>Enregistrer le nom</button></form>
<div class="wake"><strong>Réveil interrompu</strong><small>La conversation reste disponible. Demande à ton assistant de renouveler son abonnement.</small></div>
</li></ul></div></div></section></main></html>

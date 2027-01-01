<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);
?>
<!doctype html>
<html lang="fr">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Accord pour ChatGPT · Maquette</title>
<style><?= file_get_contents(__DIR__.'/../../web/account.css') ?></style>
<main><section class="sheet" id="page-allow">
<div class="side"><div class="brand">Sowapps <span>Compte</span></div>
<p class="asked"><strong>ChatGPT</strong> demande un accès à SoHub</p>
<p class="soft">Compte de démonstration · Alex</p></div>
<div class="body">
<form onsubmit="return false">
<div><h1>Que peut faire ChatGPT ?</h1>
<p class="soft">Plusieurs assistants peuvent utiliser cette connexion. SoHub ne peut pas les distinguer. L’accès peut être renouvelé après l’expiration de la session du navigateur. Vous pouvez le retirer depuis votre compte.</p></div>
<label class="field">Organisation<select><option>Studio</option></select></label>
<div class="checks">
<label><input required type="checkbox">Lire et envoyer du texte dans votre nouvelle conversation avec ChatGPT</label>
<?php if (!isset($_GET['personal'])): ?>
<label><input type="checkbox">Échanger aussi dans un fil séparé avec Agent de test</label>
<?php endif ?>
<label><input type="checkbox">Prévenir ChatGPT des nouveaux messages dans les fils autorisés, sans transmettre leur texte</label>
</div>
<p class="soft">Vous pouvez retirer cet accès à tout moment depuis votre compte.</p>
<div class="answers"><button type="button" class="quiet" onclick="this.form.reset()">Refuser</button><button>Autoriser</button></div>
</form>
</div></section></main>
</html>

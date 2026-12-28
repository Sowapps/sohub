<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

['drawings'=>$catalog,'symbols'=>$symbols] = require __DIR__.'/../../web/icons.php';
$glyph = static function(string $action) use ($symbols): string {
    $item = $symbols[$action];
    $side = $item['size'] ?? 24;
    return '<svg aria-hidden="true" viewBox="0 0 '.$side.' '.$side.'">'.$item['svg'].'</svg>';
};
?>
<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>SoHub · Boréal</title>
<style>
:root {
    color-scheme:light dark;
    --floor:light-dark(<?= $palette['floor'] ?? '#eff1fa,#0e1221' ?>);
    --surface:light-dark(<?= $palette['surface'] ?? '#ffffff,#191e31' ?>);
    --ink:light-dark(<?= $palette['ink'] ?? '#171c38,#f3f5ff' ?>);
    --primary:light-dark(<?= $palette['primary'] ?? '#4838c2,#b6adff' ?>);
    --onPrimary:var(--surface);
    --success:light-dark(#066659,#57debf);
    --attention:light-dark(#934800,#ffbe72);
    --critical:light-dark(#b72152,#ff93ad);
    --muted:color-mix(in srgb,var(--ink) 75%,var(--surface));
    --line:color-mix(in srgb,var(--ink) 15%,var(--surface));
    --border:color-mix(in srgb,var(--ink) 61%,var(--surface));
    --soft:color-mix(in srgb,var(--primary) 12%,var(--surface));
    --quiet:color-mix(in srgb,var(--success) 10%,var(--surface));
    --shade:color-mix(in srgb,var(--ink) 8%,transparent);
    --band:linear-gradient(110deg,var(--primary),var(--success));
}
:root[data-mode=light]{color-scheme:light}
:root[data-mode=dark]{color-scheme:dark}
*{box-sizing:border-box}
body{margin:0;color:var(--ink);background:var(--floor);font:16px/1.45 system-ui,sans-serif}
main{width:min(100%,1040px);margin:auto;padding:28px 22px 40px}
h1,h2,h3,p{margin:0}h1{font-size:clamp(22px,3vw,32px);letter-spacing:-.04em}
h2{font-size:18px;letter-spacing:-.025em}h3{font-size:16px}a{color:var(--primary);text-underline-offset:3px}
svg{display:block;width:21px;height:21px;fill:none;stroke:currentColor;stroke-width:1.9;stroke-linecap:round;stroke-linejoin:round;flex:none}
.secondArrow{display:none}
small,.meta{font-size:13px;color:var(--muted)}
.row,header,.tools,.choice,.identity,.composer,.lot,footer{display:flex;align-items:center}
.row,header,.lot,footer{justify-content:space-between;gap:12px}
header{margin-bottom:20px;flex-wrap:wrap}
.identity{gap:12px}.logo{width:44px;height:44px;display:grid;place-items:center;isolation:isolate;position:relative;font-size:17px;font-weight:840;letter-spacing:-.08em;color:var(--onPrimary)}
.logo:before{content:'';position:absolute;inset:0;border-radius:16px 16px 16px 4px;background:var(--band);z-index:-1}
<?php if (isset($mark)): ?>
.logo { --mark:#075c90; color:var(--ink) }
.logo:before{display:none}
.logo>svg{width:100%;height:100%;stroke:none;fill:none;border-radius:10px}
<?php endif ?>
.brand small{display:block}
.choice{padding:4px;background:var(--surface);border:1px solid var(--line);border-radius:16px}
button{color:inherit;background:none;border:0;border-radius:12px;padding:0 16px;min-height:44px;font:inherit;font-weight:600;cursor:pointer}
button:focus-visible,summary:focus-visible,a:focus-visible{outline:3px solid var(--primary);outline-offset:3px}
button[aria-pressed=true],.primary{color:var(--onPrimary);background:var(--primary)}
.grid{display:grid;grid-template-columns: minmax(0,1.35fr) minmax(320px,1fr);align-items:start;gap:24px}
.chat,.card,details{background:var(--surface);border:1px solid var(--line);border-radius:22px;overflow:hidden}
.chat{box-shadow:0 12px 40px var(--shade)}
.chat:before{display:block;content:'';height:4px;background:var(--band)}
.bar{padding:12px 16px 12px 12px;gap:8px}
.bar strong{line-height:1.25}
.online{display:flex;align-items:center;gap:6px;color:var(--success);font-size:13px;font-weight:600}
.online:before{content:'';width:8px;height:8px;border-radius:50%;background:currentColor}
.tools{gap:15px}.meta{font-weight:550;font-variant-numeric:tabular-nums}
.gauge{width:30px;height:30px;border-radius:50%;padding:3px;background:conic-gradient(var(--success) 0 72%,var(--line) 72% 100%);color:var(--ink);font-weight:720}
.gauge b{display:grid;place-items:center;background:var(--surface);border-radius:50%;font-size:12px;width:100%;height:100%}
.thread{padding:16px 13px 20px;display:grid;gap:14px;background:color-mix(in srgb,var(--floor) 75%,var(--surface))}
.bubble{width:fit-content;max-width:94%;padding:12px 14px;border-radius:16px 16px 16px 4px;background:var(--surface)}
.me{justify-self:end;border-radius:16px 16px 4px 16px;background:var(--soft)}
.bubble small{display:block;margin-top:5px;text-align:right;font-size:12px}
.reactions{display:flex;gap:6px;width:fit-content;align-items:center;padding:3px 8px;background:var(--floor);border-radius:12px;margin-top:8px}
.reactions svg{width:16px;color:var(--muted)}
.plan{width:94%;padding:16px}
.plan p{font-size:14px;margin:6px 0 12px}
.lot{padding:9px 0;border-top:1px solid var(--line);font-size:14px;font-weight:560}
.lot span{white-space:nowrap;font-size:13px;color:var(--muted)}
.secondary{background:var(--quiet);padding:9px;border:0;border-radius:9px}
.plan .primary{display:grid;place-items:center;border-radius:12px;margin-top:14px;font-weight:700;min-height:44px}
.composer{gap:12px;padding:14px}
.input{flex:1;padding:10px 12px;border:1px solid var(--border);border-radius:16px;color:var(--muted)}
.send{display:grid;place-items:center;border-radius:50%;width:44px;height:44px}
aside{display:grid;gap:16px}.card{padding:20px}.card p{margin:9px 0 16px;color:var(--muted);font-size:15px}
.palette{display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:14px;font-weight:550}
.palette span{display:flex;align-items:center;gap:9px}
.palette i{height:20px;width:20px;background:currentColor;border-radius:7px;flex:none}
.notification{display:flex;align-items:center;gap:14px;background:var(--floor);padding:16px;border-radius:16px}
.notification .logo{margin-right:4px;flex:none}
.badge{position:absolute;bottom:-6px;right:-6px;background:var(--primary);color:var(--onPrimary);border:2px solid var(--floor);border-radius:50%;display:grid;place-items:center;width:25px;height:25px}
.badge svg{width:14px;height:14px;stroke-width:2.4}
.notification small{display:block}
details{margin-top:22px}
summary{cursor:pointer;padding:18px 22px;font-weight:690}
summary:focus-visible{outline-offset:-4px}
ul{list-style:none;padding:0 20px 20px;margin:0;display:grid;grid-template-columns:repeat(auto-fit,minmax(min(224px,100%),1fr));gap:10px 20px}
li{display:flex;gap:14px;padding:10px 0;align-items:center;border-top:1px solid var(--line);overflow-wrap:anywhere}
li svg{color:var(--primary)}li small{display:block}
footer{padding:18px 3px;color:var(--muted);font-size:13px;flex-wrap:wrap}
@media(max-width:760px){
    main{max-width:540px;padding:16px 10px 24px}header{margin:0 4px 12px}
    .grid{grid-template-columns:100%;gap:16px}.tools{gap:10px}
    .choice{width:100%}.choice button{flex:1;padding:0 6px;font-size:14px}
    .bar strong{font-size:15px}.bar{padding:11px 10px}
    .thread{padding:12px 8px}.plan{padding:13px}.composer{gap:9px;padding:12px 9px}
    .input{font-size:14px}.card{padding:16px}.palette{font-size:13px}
}
</style></head>
<body><main>
<header>
<div class="identity"><div class="logo"><?= $mark ?? 'SH' ?></div><div class="brand"><h1>Boréal</h1><small>Atelier SoHub · Aperçu</small></div></div>
<div class="choice" role="group" aria-label="Thème de la maquette">
<button type="button" data-choice="light" aria-pressed="false">Clair</button>
<button type="button" data-choice="dark" aria-pressed="false">Sombre</button>
<button type="button" data-choice="system" aria-pressed="true">Système</button></div>
</header>
<div class="grid">
<section class="chat" aria-label="Exemple de discussion, sans envoi">
<div class="row bar">
<div class="identity"><?= $glyph('back') ?><div><strong>ADP SoHub Codex</strong><span class="online">Disponible</span></div></div>
<div class="tools"><span class="gauge" aria-label="72 % restants"><b>72</b></span><?= $glyph('drawer').$glyph('again') ?></div>
</div>
<div class="thread">
<div class="bubble me">Tu peux préparer la suite pour Android ?<small>14:06 · Lu</small></div>
<div class="bubble">Oui, le fil se prépare dès la notification.
<div class="reactions">👍 ✨ <?= $glyph('comment') ?></div></div>
<div class="bubble plan">
<h2>Reprise mobile</h2><p>Retrouver le fil en quittant le mode avion.</p>
<div class="lot">Historique récent<span>20 min</span></div>
<div class="lot">Recette et livraison<span>15 min</span></div>
<div class="lot secondary">Ouverture<span>10 min</span></div>
<div class="primary">GO</div>
</div></div>
<div class="composer"><?= $glyph('add') ?><span class="input">Message</span><?= $glyph('microphone') ?><span class="primary send"><?= $glyph('send') ?></span></div>
</section>
<aside>
<section class="card">
<div class="row"><h2>Apparence</h2><span class="meta" aria-live="polite" id="current"></span></div>
<p>Dans les paramètres personnels, le mode Système suivrait le téléphone. Essaie les trois modes en haut de page.</p>
<div class="palette"><span><i style="color:var(--primary)"></i>Action</span><span><i style="color:var(--success)"></i>Disponible</span><span><i style="color:var(--attention)"></i>À vérifier</span><span><i style="color:var(--critical)"></i>Échec</span></div>
</section>
<section class="card">
<h2>Notification</h2><p>Le nom de la session en titre. Le pictogramme indique la nature de la demande.</p>
<div class="notification"><div class="logo"><?= $mark ?? 'SH' ?><span class="badge"><?= $glyph('actions') ?></span></div><div><strong>ADP OS Claude</strong><small>Formulaire à compléter</small></div></div>
</section>
<section class="card">
<h2>Deux styles de lot</h2><p>SoHub utilise une légère teinte menthe pour l’ouverture. Chaque projet peut attribuer ce style à un autre usage.</p>
<a href="#icons">Parcourir les <?= count($catalog) ?> icônes</a></section>
</aside>
</div>
<details id="icons"><summary>Icônes et usages · <?= count($catalog) ?></summary>
<ul lang="en"><?php foreach ($catalog as $id=>$item): ?>
<li><?= $glyph(array_key_first($item['uses'])) ?><div><strong><?= htmlspecialchars($id) ?></strong>
<?php foreach ($item['uses'] as $action=>$purpose): ?>
<small><?= htmlspecialchars($action.' · '.$purpose) ?></small>
<?php endforeach ?></div></li>
<?php endforeach ?></ul></details>
<footer><span>Maquette uniquement · Aucun réglage enregistré</span><a href="#top">Haut de page</a></footer>
</main>
<script>
const modes=['light','dark','system'];
const system=matchMedia('(prefers-color-scheme: dark)');
function choose(mode){
    document.documentElement.dataset.mode=mode;
    for(const button of document.querySelectorAll('button'))button.setAttribute('aria-pressed',String(mode===button.dataset.choice));
    document.querySelector('#current').textContent=(mode==='system'?system.matches:mode==='dark')?'Sombre':'Clair';
}
function navigate(){
    const hash=location.hash.slice(1);
    if(hash==='icons')document.querySelector('#icons').open=true;
    if(modes.includes(hash))choose(hash);
}
system.addEventListener('change',()=>choose(document.documentElement.dataset.mode));
for(const button of document.querySelectorAll('button'))button.onclick=()=>choose(button.dataset.choice);
choose('system');
addEventListener('hashchange',navigate);
navigate();
</script></body></html>

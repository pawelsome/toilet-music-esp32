<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/wcmusic.php';
wc_settings();
session_start();
$GLOBALS['wc_flash'] = $_SESSION['flash'] ?? [];
unset($_SESSION['flash']);
session_write_close();   // zwolnij blokadę pliku sesji od razu: długi upload/konwersja nie blokuje innych zakładek panelu

function flash(string $type, string $msg): void
{
    @session_start();     // sesja jest zamknięta (write_close) - otwórz, dopisz komunikat, zamknij
    $_SESSION['flash'][] = [$type, $msg];
    session_write_close();
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

function wc_layout_top(string $title, string $active = ''): void
{
    $flash = $GLOBALS['wc_flash'] ?? [];
    $GLOBALS['wc_flash'] = [];
    $now = wc_now();
    ?><!DOCTYPE html>
<html lang="pl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#0c0f12">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="WC Music">
<link rel="manifest" href="manifest.webmanifest">
<link rel="icon" href="icon.svg" type="image/svg+xml">
<title><?= h($title) ?> · WC Music</title>
<style>
:root{
  color-scheme:dark;
  --bg:#0c0f12;--surface:#12171c;--card:#171d22;--card2:#20272e;--soft:#0f1418;
  --line:#2b343d;--line2:#3a4651;--txt:#eef3f1;--muted:#98a39f;
  --acc:#4bb8d0;--acc2:#72c58b;--ok:#72c58b;--warn:#e5b84f;--err:#e66c64;--r:8px;
}
*{box-sizing:border-box}
body{margin:0;background:radial-gradient(circle at top left,#152027 0,#0c0f12 360px);color:var(--txt);font:15px/1.48 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
a{color:var(--acc);text-decoration:none}a:hover{text-decoration:underline;text-underline-offset:3px}
header{background:rgba(12,15,18,.92);backdrop-filter:blur(12px);border-bottom:1px solid var(--line);padding:12px 22px;display:flex;gap:18px;align-items:center;flex-wrap:wrap;position:sticky;top:0;z-index:5}
header .brand{display:flex;align-items:center;gap:10px;font-weight:800;font-size:18px;letter-spacing:.01em}
header .brand::before{content:"";width:12px;height:12px;border-radius:50%;background:linear-gradient(135deg,var(--acc),var(--acc2));box-shadow:0 0 18px rgba(75,184,208,.5)}
header nav{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
header nav a{color:var(--muted);padding:7px 10px;border-radius:var(--r);border:1px solid transparent}
header nav a.on,header nav a:hover{color:var(--txt);background:var(--card2);border-color:var(--line);text-decoration:none}
header .tools{margin-left:auto;display:flex;gap:10px;align-items:center;flex-wrap:wrap}
header .clock{color:var(--muted);font-variant-numeric:tabular-nums;font-size:13px}
main{max-width:1240px;margin:0 auto;padding:22px}
.grid{display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(320px,1fr))}
.card{background:linear-gradient(180deg,rgba(255,255,255,.025),rgba(255,255,255,0)) var(--card);border:1px solid var(--line);border-radius:var(--r);padding:16px;box-shadow:0 18px 40px rgba(0,0,0,.18)}
.card:hover{border-color:var(--line2)}
.card h2{margin:0 0 12px;font-size:12px;color:var(--muted);text-transform:uppercase;letter-spacing:.08em}
h1{font-size:28px;line-height:1.15}
.big{font-size:30px;line-height:1.15;font-weight:800;letter-spacing:0}.muted{color:var(--muted)}.small{font-size:13px}
.badge{display:inline-flex;align-items:center;gap:5px;min-height:24px;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:700;background:var(--card2);border:1px solid var(--line);white-space:nowrap}
.badge.ok{background:#163321;border-color:#2c7a46;color:#a8e6ba}.badge.warn{background:#352a12;border-color:#9f7920;color:#ffe08a}.badge.err{background:#3a1b1a;border-color:#9d3630;color:#ffb0aa}.badge.acc{background:#102b33;border-color:#287c8f;color:#9ce5f1}
table{width:100%;border-collapse:separate;border-spacing:0}
th,td{padding:10px 9px;border-bottom:1px solid var(--line);text-align:left;vertical-align:middle}
th{color:var(--muted);font-weight:800;font-size:11px;text-transform:uppercase;letter-spacing:.06em}
tr:last-child td{border-bottom:0}tr.off td{opacity:.52}
button,.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:34px;background:var(--card2);color:var(--txt);border:1px solid var(--line2);border-radius:var(--r);padding:7px 12px;cursor:pointer;font:inherit;font-weight:650}
button:hover,.btn:hover{border-color:var(--acc);background:#26313a;text-decoration:none}
button.primary,.btn.primary{background:linear-gradient(135deg,#1683a0,#2b9560);border-color:#49b8cf;color:#fff}
button.danger{background:#4a201f;border-color:#7a3430;color:#ffd0cc}button.ok{background:#183d25;border-color:#34794a}
button.sm,.btn.sm{min-height:28px;padding:4px 9px;font-size:13px}
input,select,textarea{background:var(--soft);color:var(--txt);border:1px solid var(--line2);border-radius:var(--r);padding:8px 10px;font:inherit;max-width:100%}
input:focus,select:focus,textarea:focus{outline:2px solid rgba(75,184,208,.22);border-color:var(--acc)}
input[type=checkbox]{width:18px;height:18px;accent-color:var(--acc2)}input[type=range]{accent-color:var(--acc2)}
label{display:block;font-size:12px;font-weight:700;color:var(--muted);margin:8px 0 4px;text-transform:none}
code{background:#0a0d10;border:1px solid var(--line);border-radius:6px;padding:1px 5px;color:#c6f0db}
.row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.flash{padding:11px 14px;border-radius:var(--r);margin-bottom:12px;border:1px solid;font-weight:650}
.flash.ok{background:#15341f;border-color:#2e7d46}.flash.err{background:#3a1b1a;border-color:#9d3630}.flash.info{background:#102b33;border-color:#287c8f}
details{border-top:1px solid var(--line);padding-top:10px}summary{cursor:pointer}
ol.tracks{margin:8px 0 0;padding-left:22px;columns:2;font-size:13px}
.rule{display:flex;gap:8px;align-items:center;flex-wrap:wrap;background:var(--card2);padding:10px;border-radius:var(--r);margin-bottom:8px;border:1px solid var(--line)}
.rule .f{display:none;gap:6px;align-items:center;flex-wrap:wrap}.rule[data-type=yearly] .f.yearly,.rule[data-type=range] .f.range,.rule[data-type=easter] .f.easter,.rule[data-type=weekday] .f.weekday{display:flex}
.kv{display:grid;grid-template-columns:auto 1fr;gap:4px 14px;font-size:14px}.kv div:nth-child(odd){color:var(--muted)}
.upc li{margin:7px 0}.tracks li{break-inside:avoid;margin-bottom:3px}
.metric{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:10px}
.metric>div{background:var(--soft);border:1px solid var(--line);border-radius:var(--r);padding:11px}
.schedule-row{display:grid;grid-template-columns:120px 1fr auto;gap:10px;align-items:end;margin-bottom:8px}
.preset-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(135px,1fr));gap:9px}
.preset-button{width:100%;height:100%;min-height:72px;display:flex;flex-direction:column;align-items:flex-start;text-align:left}
.preset-button span{display:block;color:var(--muted);font-size:12px;font-weight:650;margin-top:4px}
.now-hero{display:grid;grid-template-columns:1.4fr .8fr;gap:16px;align-items:stretch}
.now-title{font-size:44px;line-height:1.05;font-weight:850;letter-spacing:0;margin:6px 0 10px}
.qr{display:flex;align-items:center;justify-content:center;background:#fff;border-radius:var(--r);padding:14px;min-height:260px}
.qr img{max-width:100%;height:auto;display:block}
footer{color:var(--muted);font-size:12px;text-align:center;padding:20px}
@media(max-width:760px){
  header{align-items:flex-start;padding:12px 14px}header .tools{margin-left:0;width:100%;justify-content:space-between}main{padding:14px}.grid{grid-template-columns:1fr}.card{padding:14px}
  .big{font-size:25px}ol.tracks{columns:1}input:not([type=checkbox]):not([type=range]),select{width:100%!important}.row{align-items:stretch}.row>*{max-width:100%}
  .schedule-row{grid-template-columns:1fr}.schedule-row button{width:100%}
  .now-hero{grid-template-columns:1fr}.now-title{font-size:34px}.preset-grid{grid-template-columns:1fr 1fr}
}
</style>
</head>
<body>
<header>
  <span class="brand">WC Music</span>
  <nav>
    <a href="index.php" class="<?= $active === 'home' ? 'on' : '' ?>">Panel</a>
    <a href="now.php" class="<?= $active === 'now' ? 'on' : '' ?>">Teraz</a>
    <a href="event.php" class="<?= $active === 'new' ? 'on' : '' ?>">Nowe wydarzenie</a>
    <a href="install.php" class="<?= $active === 'install' ? 'on' : '' ?>">Instalacja</a>
    <a href="../playlist.php?nolog=1" target="_blank">Playlista (txt)</a>
    <a href="api.php?action=status" target="_blank">API (JSON)</a>
    <a href="../songs/" target="_blank">Utwory</a>
  </nav>
  <span class="tools">
    <button type="button" class="sm" id="installApp" hidden>Instaluj</button>
    <span class="clock"><?= h($now->format('D, d.m.Y H:i')) ?> · <?= h($now->getTimezone()->getName()) ?></span>
  </span>
</header>
<main>
<?php foreach ($flash as [$t, $m]): ?>
  <div class="flash <?= h($t) ?>"><?= h($m) ?></div>
<?php endforeach; ?>
<?php
}

function wc_layout_bottom(): void
{
    echo <<<'HTML'
</main><footer>wc-music 
HTML
    . WC_VERSION .
    <<<'HTML'
 · playlista dla ESP: <code>/wc-music/config/wc-playlist.txt</code> (dynamiczna) · panel: LAN, bez logowania</footer>
<script>
if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => navigator.serviceWorker.register('sw.js', {scope: './'}).catch(() => {}));
}
let wcInstallPrompt = null;
const wcInstallButton = document.getElementById('installApp');
window.addEventListener('beforeinstallprompt', (event) => {
  event.preventDefault();
  wcInstallPrompt = event;
  if (wcInstallButton) wcInstallButton.hidden = false;
});
wcInstallButton?.addEventListener('click', async () => {
  if (!wcInstallPrompt) return;
  wcInstallPrompt.prompt();
  await wcInstallPrompt.userChoice.catch(() => null);
  wcInstallPrompt = null;
  wcInstallButton.hidden = true;
});
</script>
</body></html>
HTML;
}

function wc_mode_human(array $ev): string
{
    return $ev['mode'] === 'only' ? 'tylko wydarzenie' : 'mix ' . (int)round($ev['mix_ratio'] * 100) . '% / ' . (100 - (int)round($ev['mix_ratio'] * 100)) . '% pula';
}

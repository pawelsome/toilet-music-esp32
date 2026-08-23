<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/wcmusic.php';
wc_settings();
session_start();

function flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = [$type, $msg];
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

function wc_layout_top(string $title, string $active = ''): void
{
    $flash = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    $now = wc_now();
    ?><!DOCTYPE html>
<html lang="pl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?> · WC Music</title>
<style>
:root{--bg:#0f1419;--card:#171d24;--card2:#1e2630;--line:#2a3441;--txt:#e6edf3;--muted:#8b98a5;--acc:#4fc3f7;--ok:#4caf50;--warn:#ffb300;--err:#ef5350;--r:12px}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--txt);font:15px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
a{color:var(--acc);text-decoration:none}a:hover{text-decoration:underline}
header{background:#0b0f14;border-bottom:1px solid var(--line);padding:10px 18px;display:flex;gap:18px;align-items:center;flex-wrap:wrap;position:sticky;top:0;z-index:5}
header .brand{font-weight:700;font-size:18px}header nav a{margin-right:14px;color:var(--muted)}header nav a.on,header nav a:hover{color:var(--txt)}
header .clock{margin-left:auto;color:var(--muted);font-variant-numeric:tabular-nums}
main{max-width:1200px;margin:0 auto;padding:18px}
.grid{display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(320px,1fr))}
.card{background:var(--card);border:1px solid var(--line);border-radius:var(--r);padding:16px}
.card h2{margin:0 0 10px;font-size:16px;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
.big{font-size:26px;font-weight:700}.muted{color:var(--muted)}.small{font-size:13px}
.badge{display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:600;background:var(--card2);border:1px solid var(--line)}
.badge.ok{background:#1b3b1f;border-color:#2e7d32;color:#a5d6a7}.badge.warn{background:#3b2f10;border-color:#b28704;color:#ffe082}.badge.err{background:#3b1a1a;border-color:#b71c1c;color:#ef9a9a}.badge.acc{background:#0f2a38;border-color:#0277bd;color:#81d4fa}
table{width:100%;border-collapse:collapse}th,td{padding:8px 8px;border-bottom:1px solid var(--line);text-align:left;vertical-align:middle}th{color:var(--muted);font-weight:600;font-size:12px;text-transform:uppercase}
tr.off td{opacity:.55}
button,.btn{background:var(--card2);color:var(--txt);border:1px solid var(--line);border-radius:8px;padding:7px 12px;cursor:pointer;font:inherit}
button:hover,.btn:hover{border-color:var(--acc);text-decoration:none}
button.primary,.btn.primary{background:#0277bd;border-color:#0277bd}button.danger{background:#5a1d1d;border-color:#7f2a2a}button.ok{background:#1b5e20;border-color:#2e7d32}
button.sm,.btn.sm{padding:4px 9px;font-size:13px}
input,select,textarea{background:#0b0f14;color:var(--txt);border:1px solid var(--line);border-radius:8px;padding:7px 9px;font:inherit}
input[type=checkbox]{width:18px;height:18px}
label{display:block;font-size:13px;color:var(--muted);margin:8px 0 3px}
.row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.flash{padding:10px 14px;border-radius:8px;margin-bottom:12px;border:1px solid}
.flash.ok{background:#1b3b1f;border-color:#2e7d32}.flash.err{background:#3b1a1a;border-color:#b71c1c}.flash.info{background:#0f2a38;border-color:#0277bd}
ol.tracks{margin:6px 0 0;padding-left:22px;columns:2;font-size:13px}@media(max-width:800px){ol.tracks{columns:1}}
.rule{display:flex;gap:8px;align-items:center;flex-wrap:wrap;background:var(--card2);padding:8px;border-radius:8px;margin-bottom:6px}
.rule .f{display:none;gap:6px;align-items:center}.rule[data-type=yearly] .f.yearly,.rule[data-type=range] .f.range,.rule[data-type=easter] .f.easter,.rule[data-type=weekday] .f.weekday{display:flex}
.kv{display:grid;grid-template-columns:auto 1fr;gap:4px 14px;font-size:14px}.kv div:nth-child(odd){color:var(--muted)}
.upc li{margin:4px 0}
footer{color:var(--muted);font-size:12px;text-align:center;padding:20px}
</style>
</head>
<body>
<header>
  <span class="brand">🚽🎵 WC Music</span>
  <nav>
    <a href="index.php" class="<?= $active === 'home' ? 'on' : '' ?>">Panel</a>
    <a href="event.php" class="<?= $active === 'new' ? 'on' : '' ?>">+ Nowe wydarzenie</a>
    <a href="../playlist.php?nolog=1" target="_blank">Playlista (txt)</a>
    <a href="api.php?action=status" target="_blank">API (JSON)</a>
    <a href="../songs/" target="_blank">Pula domyślna</a>
  </nav>
  <span class="clock"><?= h($now->format('D, d.m.Y H:i')) ?> · <?= h($now->getTimezone()->getName()) ?></span>
</header>
<main>
<?php foreach ($flash as [$t, $m]): ?>
  <div class="flash <?= h($t) ?>"><?= h($m) ?></div>
<?php endforeach; ?>
<?php
}

function wc_layout_bottom(): void
{
    echo '</main><footer>wc-music ' . WC_VERSION . ' · playlista dla ESP: <code>/wc-music/config/wc-playlist.txt</code> (dynamiczna) · panel: LAN, bez logowania</footer></body></html>';
}

function wc_mode_human(array $ev): string
{
    return $ev['mode'] === 'only' ? 'tylko wydarzenie' : 'mix ' . (int)round($ev['mix_ratio'] * 100) . '% / ' . (100 - (int)round($ev['mix_ratio'] * 100)) . '% pula';
}

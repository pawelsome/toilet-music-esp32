<?php
declare(strict_types=1);
require __DIR__ . '/_common.php';

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'NAS';
$path = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/wc-music/admin/index.php'), '/\\') . '/';
$installUrl = $scheme . '://' . $host . $path;
$qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=320x320&margin=16&data=' . rawurlencode($installUrl);

wc_layout_top('Instalacja', 'install');
?>

<div class="grid">
  <section class="card">
    <h2>PWA na telefon</h2>
    <div class="big">Zeskanuj i dodaj do ekranu</div>
    <p class="muted">Otwórz panel na telefonie, a potem użyj przycisku instalacji w przeglądarce albo przycisku <b>Instaluj</b> w nagłówku, jeśli się pojawi.</p>
    <p><a class="btn primary" href="<?= h($installUrl) ?>"><?= h($installUrl) ?></a></p>
    <div class="flash info">Pełna instalacja PWA wymaga HTTPS albo localhost. Po zwykłym HTTP część przeglądarek pokaże tylko opcję dodania skrótu.</div>
  </section>

  <section class="card">
    <h2>QR code</h2>
    <div class="qr"><img src="<?= h($qrUrl) ?>" alt="QR code do panelu WC Music"></div>
    <div class="small muted" style="margin-top:10px">Kod QR jest generowany z adresu bieżącego panelu. Jeśli telefon nie widzi NAS-a po tej samej nazwie hosta, otwórz panel po IP i odśwież tę stronę.</div>
  </section>
</div>

<section class="card" style="margin-top:16px">
  <h2>HTTPS / reverse proxy</h2>
  <p class="muted">Najczyściej: wystaw panel przez lokalny reverse proxy z certyfikatem, np. Caddy, Nginx Proxy Manager albo QNAP reverse proxy. Dla sieci domowej dobry schemat to:</p>
  <pre><code>https://wc-music.home.arpa/  ->  http://NAS/wc-music/admin/</code></pre>
  <p class="muted">Nie wystawiaj panelu publicznie bez autoryzacji. Obecny panel jest projektowany pod zaufany LAN.</p>
</section>

<?php wc_layout_bottom();

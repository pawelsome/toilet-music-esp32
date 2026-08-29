<?php
/**
 * Streaming MP3 z logowaniem odtworzeń.
 * .htaccess przepisuje /wc-music/(songs|events/<id>)/plik.mp3 -> play.php?f=... (adresy w playliście bez zmian),
 * więc każde pobranie utworu przez ESP32 = wpis w logs/wc-play-log.csv. Obsługuje Range (podgląd w przeglądarce).
 */
declare(strict_types=1);

require __DIR__ . '/lib/wcmusic.php';
wc_settings();

$rel = str_replace('\\', '/', (string)($_GET['f'] ?? ''));
if (!preg_match('~^(songs|events/[A-Za-z0-9][A-Za-z0-9_-]*)/([^/]+\.mp3)$~i', $rel)) {
    http_response_code(404);
    exit('not found');
}
$root = realpath(wc_root());
$abs = realpath($root . '/' . $rel);
if ($root === false || $abs === false || !is_file($abs) || strpos($abs, $root . DIRECTORY_SEPARATOR) !== 0) {
    http_response_code(404);
    exit('not found');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$range  = (string)($_SERVER['HTTP_RANGE'] ?? '');
$ua     = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
$ip     = (string)($_SERVER['REMOTE_ADDR'] ?? '');

// odtworzenie = GET całego pliku (ESP) albo zakres od 0 (przeglądarka zaczyna od początku)
$isPlay = $method === 'GET' && ($range === '' || preg_match('~^bytes=0-~', $range));
$queued = false;
// Kolejka "następne": ESP prosi o losowy utwór, ale dostaje pierwszy z kolejki (podgląd z przeglądarki nie zjada kolejki).
if ($isPlay && stripos($ua, 'esp') !== false) {
    $q = wc_queue_pop();
    if ($q !== null) {
        $rel = $q['rel'];
        $abs = $q['abs'];
        $queued = true;
    }
}
$size = filesize($abs);
if ($isPlay) {
    wc_log_play($rel, $ip, $ua, $queued);
}

$start = 0;
$end = $size - 1;
if ($range !== '' && preg_match('~^bytes=(\d*)-(\d*)$~', $range, $m)) {
    if ($m[1] !== '') {
        $start = (int)$m[1];
        if ($m[2] !== '') {
            $end = min((int)$m[2], $size - 1);
        }
    } elseif ($m[2] !== '') {
        $start = max(0, $size - (int)$m[2]);
    }
    if ($start > $end || $start >= $size) {
        http_response_code(416);
        header("Content-Range: bytes */$size");
        exit;
    }
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
}

header('Content-Type: audio/mpeg');
header('Accept-Ranges: bytes');
header('Content-Length: ' . ($end - $start + 1));
header('Content-Disposition: inline; filename="' . basename($abs) . '"');
header('Cache-Control: public, max-age=3600');
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int)filemtime($abs)) . ' GMT');
header('X-WC-Track: ' . rawurlencode(basename($abs)));
header('X-WC-Queued: ' . ($queued ? '1' : '0'));

if ($method === 'HEAD') {
    exit;
}

set_time_limit(0);
ignore_user_abort(false);
while (ob_get_level() > 0) {
    ob_end_clean();
}
$fh = fopen($abs, 'rb');
if (!$fh) {
    http_response_code(500);
    exit;
}
fseek($fh, $start);
$left = $end - $start + 1;
while ($left > 0 && !connection_aborted()) {
    $chunk = fread($fh, (int)min(65536, $left));
    if ($chunk === false || $chunk === '') {
        break;
    }
    echo $chunk;
    flush();
    $left -= strlen($chunk);
}
fclose($fh);

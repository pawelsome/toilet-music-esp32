<?php
/**
 * Dynamiczna playlista dla ESP32 (wc-music).
 * Serwowana pod /wc-music/config/wc-playlist.txt (RewriteRule w .htaccess) — firmware bez zmian.
 * Każde pobranie przez ESP = start urządzenia = wizyta w WC -> log + (opcjonalnie) webhook HA.
 *
 * Parametry: ?nolog=1 (bez logowania, do testów), ?date=YYYY-MM-DD[ HH:MM] (symulacja), ?event=<id|default> (wymuś)
 */
declare(strict_types=1);

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

$root = __DIR__;
require $root . '/lib/wcmusic.php';

$nolog = isset($_GET['nolog']);

try {
    $data = wc_events_load();
    $now = wc_now();
    if (!empty($_GET['date'])) {
        $now = new DateTimeImmutable((string)$_GET['date']);
        $nolog = true;
    }
    $force = isset($_GET['event']) ? (string)$_GET['event'] : null;
    if ($force !== null) {
        $nolog = true;
    }

    $res = wc_build_playlist($data, $now, $force);
    if (empty($res['tracks'])) {
        throw new RuntimeException('Pusta playlista (brak mp3 w puli domyślnej?)');
    }

    echo implode("\n", $res['tracks']), "\n";

    if (!$nolog) {
        // dokończ odpowiedź dla ESP zanim zaczniemy logować/dzwonić do HA
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        wc_log_fetch($res, $ip, $ua);
        wc_ha_notify([
            'event'      => 'wc_music_fetch',
            'ts'         => $now->format(DATE_ATOM),
            'ip'         => $ip,
            'ua'         => $ua,
            'is_esp'     => stripos($ua, 'esp') !== false,
            'source'     => $res['source'],
            'mode'       => $res['mode'],
            'event_id'   => $res['event']['id'] ?? 'default',
            'event_name' => $res['event']['name'] ?? 'Domyślna playlista',
            'tracks'     => count($res['tracks']),
        ]);
    }
} catch (Throwable $e) {
    // AWARYJNIE: pula domyślna wprost z katalogu, a gdyby i to padło — stary plik statyczny
    error_log('[wc-music] playlist.php fallback: ' . $e->getMessage());
    $out = [];
    try {
        $s = wc_settings();
        foreach (wc_list_tracks($s['default_dir']) as $f) {
            $out[] = wc_track_url($s['default_dir'], $f);
        }
    } catch (Throwable) {
    }
    if ($out) {
        shuffle($out);
        echo implode("\n", array_slice($out, 0, 160)), "\n";
    } elseif (is_file($root . '/config/wc-playlist.txt')) {
        readfile($root . '/config/wc-playlist.txt');
    }
}

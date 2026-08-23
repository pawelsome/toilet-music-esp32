<?php
/**
 * JSON API (dla Home Assistant i panelu).
 *   GET  api.php?action=status                      -> stan: co gra, wizyty, override, nadchodzące
 *   GET  api.php?action=preview&date=2026-12-24     -> co grałoby danego dnia
 *   GET  api.php?action=events                      -> lista wydarzeń
 *   GET  api.php?action=log&n=20                    -> ostatnie pobrania
 *   GET/POST api.php?action=override&event=<id|default>&hours=3   -> wymuś playlistę
 *   GET/POST api.php?action=override&clear=1        -> wyłącz wymuszenie
 *   GET/POST api.php?action=gain&value=0.3          -> głośność ESP
 *   GET/POST api.php?action=toggle&event=<id>&enabled=0|1
 */
declare(strict_types=1);
require dirname(__DIR__) . '/lib/wcmusic.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$in = array_merge($_GET, $_POST);
if (empty($in) && ($raw = file_get_contents('php://input'))) {
    $j = json_decode($raw, true);
    if (is_array($j)) {
        $in = $j;
    }
}
$action = (string)($in['action'] ?? 'status');

function out(array $a, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit;
}

try {
    $now = wc_now();
    switch ($action) {
        case 'status':
            out(wc_status());

        case 'preview':
            $d = !empty($in['date']) ? new DateTimeImmutable((string)$in['date']) : $now;
            $data = wc_events_load();
            $res = wc_build_playlist($data, $d, isset($in['event']) ? (string)$in['event'] : null);
            out([
                'date' => $d->format(DATE_ATOM), 'source' => $res['source'], 'mode' => $res['mode'],
                'event' => $res['event'] ? ['id' => $res['event']['id'], 'name' => $res['event']['name'], 'icon' => $res['event']['icon']] : null,
                'active' => array_map(fn($e) => ['id' => $e['id'], 'name' => $e['name'], 'priority' => $e['priority']], $res['active']),
                'tracks' => count($res['tracks']), 'event_tracks' => $res['event_tracks'], 'default_tracks' => $res['default_tracks'],
                'list' => $res['tracks'],
            ]);

        case 'events':
            $data = wc_events_load();
            out(['events' => array_map(fn($e) => $e + ['tracks' => count(wc_event_tracks($e)), 'rules_human' => array_map('wc_rule_human', $e['rules'])], $data['events']), 'override' => wc_override_active($data, $now)]);

        case 'log':
            out(['log' => wc_log_tail(max(1, min(200, (int)($in['n'] ?? 20)))), 'visits' => wc_visits($now)]);

        case 'override':
            $data = wc_events_load();
            if (!empty($in['clear'])) {
                $data['override'] = null;
                wc_events_save($data);
                out(['ok' => true, 'override' => null]);
            }
            $ev = (string)($in['event'] ?? '');
            $hours = max(0.25, min(168, (float)($in['hours'] ?? 3)));
            $name = 'Domyślna playlista';
            if ($ev !== 'default') {
                $found = array_values(array_filter($data['events'], fn($e) => $e['id'] === $ev));
                if (!$found) {
                    out(['ok' => false, 'error' => "unknown event '$ev'"], 404);
                }
                $name = $found[0]['icon'] . ' ' . $found[0]['name'];
            }
            $data['override'] = ['event_id' => $ev, 'name' => $name, 'until' => $now->modify('+' . (int)round($hours * 60) . ' minutes')->format(DATE_ATOM), 'set_at' => $now->format(DATE_ATOM), 'by' => 'api'];
            wc_events_save($data);
            out(['ok' => true, 'override' => $data['override']]);

        case 'gain':
            if (isset($in['value'])) {
                wc_gain_set((float)$in['value']);
            }
            out(['ok' => true, 'gain' => wc_gain_get()]);

        case 'toggle':
            $data = wc_events_load();
            $id = (string)($in['event'] ?? '');
            $found = false;
            foreach ($data['events'] as &$e) {
                if ($e['id'] === $id) {
                    $e['enabled'] = isset($in['enabled']) ? (bool)(int)$in['enabled'] : !$e['enabled'];
                    $found = $e['enabled'];
                    $hit = true;
                }
            }
            unset($e);
            if (empty($hit)) {
                out(['ok' => false, 'error' => 'unknown event'], 404);
            }
            wc_events_save($data);
            out(['ok' => true, 'event' => $id, 'enabled' => $found]);

        default:
            out(['ok' => false, 'error' => 'unknown action', 'actions' => ['status', 'preview', 'events', 'log', 'override', 'gain', 'toggle']], 400);
    }
} catch (Throwable $e) {
    out(['ok' => false, 'error' => $e->getMessage()], 500);
}

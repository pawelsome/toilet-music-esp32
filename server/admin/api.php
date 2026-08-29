<?php
/**
 * JSON API (dla Home Assistant i panelu).
 *   GET  api.php?action=status                      -> stan: co gra, wizyty, override, nadchodzące
 *   GET  api.php?action=preview&date=2026-12-24     -> co grałoby danego dnia
 *   GET  api.php?action=events                      -> lista wydarzeń
 *   GET  api.php?action=log&n=20                    -> ostatnie pobrania
 *   GET  api.php?action=played&n=20[&all=1][&days=30][&top=10] -> ostatnio grane utwory + statystyki
 *   GET/POST api.php?action=override&event=<id|default>&hours=3   -> wymuś playlistę
 *   GET/POST api.php?action=quick_preset&preset=party             -> szybki preset
 *   GET/POST api.php?action=override&clear=1        -> wyłącz wymuszenie
 *   GET/POST api.php?action=gain&value=0.3          -> głośność ESP
 *   GET/POST api.php?action=gain_schedule&enabled=1 -> harmonogram gain (JSON body: schedule)
 *   GET/POST api.php?action=toggle&event=<id>&enabled=0|1
 *   GET      api.php?action=queue                        -> kolejka "następne utwory"
 *   GET/POST api.php?action=queue&add=events/spa/x.mp3[&first=1] | &remove=<idx> | &clear=1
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

        case 'played':
            $n = max(1, min(500, (int)($in['n'] ?? 20)));
            $espOnly = !isset($in['all']);
            out(['played' => wc_play_tail($n, $espOnly), 'stats' => wc_play_stats($now, max(1, min(365, (int)($in['days'] ?? 30))), max(1, min(50, (int)($in['top'] ?? 10))))]);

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
            $override = wc_override_set($data, $ev, $hours, $now, 'api');
            out(['ok' => true, 'override' => $override]);

        case 'quick_preset':
            $data = wc_events_load();
            $applied = wc_quick_preset_apply($data, (string)($in['preset'] ?? ''), $now);
            out(['ok' => true] + $applied);

        case 'gain':
            if (isset($in['value'])) {
                wc_gain_set((float)$in['value']);
            }
            out([
                'ok' => true,
                'gain' => wc_gain_effective($now),
                'base_gain' => wc_gain_get(),
                'schedule_enabled' => (bool)wc_settings()['gain_schedule_enabled'],
                'schedule' => wc_gain_schedule_get(),
            ]);

        case 'gain_schedule':
            if (isset($in['enabled']) || isset($in['schedule'])) {
                $enabled = isset($in['enabled']) ? (bool)(int)$in['enabled'] : (bool)wc_settings()['gain_schedule_enabled'];
                $schedule = isset($in['schedule']) && is_array($in['schedule']) ? $in['schedule'] : wc_gain_schedule_get();
                wc_gain_schedule_set($enabled, $schedule);
            }
            out([
                'ok' => true,
                'gain' => wc_gain_effective($now),
                'base_gain' => wc_gain_get(),
                'schedule_enabled' => (bool)wc_settings()['gain_schedule_enabled'],
                'schedule' => wc_gain_schedule_get(),
            ]);

        case 'queue':
            if (!empty($in['clear'])) {
                wc_queue_clear();
            } elseif (isset($in['remove'])) {
                wc_queue_remove((int)$in['remove']);
            } elseif (!empty($in['add'])) {
                wc_queue_add((string)$in['add'], !empty($in['first']));
            }
            $q = wc_queue_load();
            out(['ok' => true, 'count' => count($q), 'next' => $q[0]['title'] ?? null, 'queue' => $q]);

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
            out(['ok' => false, 'error' => 'unknown action', 'actions' => ['status', 'preview', 'events', 'log', 'played', 'override', 'quick_preset', 'gain', 'gain_schedule', 'toggle', 'queue']], 400);
    }
} catch (Throwable $e) {
    out(['ok' => false, 'error' => $e->getMessage()], 500);
}

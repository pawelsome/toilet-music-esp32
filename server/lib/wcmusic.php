<?php
/**
 * WC Music — biblioteka: kalendarz wydarzeń, generator playlisty, logi, status dla HA.
 * PHP 8.2 (QNAP php-fpm). Brak zależności zewnętrznych.
 */
declare(strict_types=1);

const WC_VERSION = '1.0.0';

function wc_root(): string
{
    static $root = null;
    if ($root === null) {
        $root = realpath(__DIR__ . '/..') ?: dirname(__DIR__);
    }
    return $root;
}

/* ------------------------------------------------------------------ settings */

function wc_default_settings(): array
{
    return [
        'base_url'       => 'http://192.168.1.100/wc-music/',
        'max_tracks'     => 160,          // limit MAX_TRACKS w firmware ESP32
        'default_dir'    => 'songs',
        'events_dir'     => 'events',
        'timezone'       => 'Europe/Warsaw',
        'ha_webhook_url' => '',           // np. http://192.168.1.102:8123/api/webhook/wc-music-visit
        'log_fetches'    => true,
        'visit_gap_min'  => 3,            // dwa pobrania w ciągu X min = jedna wizyta
        'gain_schedule_enabled' => false,
        'gain_schedule' => [
            ['from' => '07:00', 'gain' => 1.0],
            ['from' => '22:00', 'gain' => 0.3],
        ],
    ];
}

function wc_settings(): array
{
    if (isset($GLOBALS['wc_settings_cache']) && is_array($GLOBALS['wc_settings_cache'])) {
        return $GLOBALS['wc_settings_cache'];
    }
    $file = wc_root() . '/config/settings.json';
    $data = wc_default_settings();
    if (is_file($file)) {
        $json = json_decode((string)file_get_contents($file), true);
        if (is_array($json)) {
            $data = array_merge($data, $json);
        }
    }
    if (!str_ends_with($data['base_url'], '/')) {
        $data['base_url'] .= '/';
    }
    date_default_timezone_set($data['timezone'] ?: 'Europe/Warsaw');
    return $GLOBALS['wc_settings_cache'] = $data;
}

function wc_settings_save(array $settings): void
{
    wc_write_json(wc_root() . '/config/settings.json', $settings);
    $GLOBALS['wc_settings_cache'] = $settings;
}

function wc_now(): DateTimeImmutable
{
    wc_settings();
    return new DateTimeImmutable('now');
}

/* --------------------------------------------------------------------- json */

function wc_write_json(string $file, array $data): void
{
    $dir = dirname($file);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $tmp = $file . '.tmp.' . getmypid();
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('json_encode failed: ' . json_last_error_msg());
    }
    if (file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
        throw new RuntimeException("Nie mogę zapisać $tmp");
    }
    @chmod($tmp, 0666);
    if (!rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException("Nie mogę podmienić $file");
    }
}

/* ------------------------------------------------------------------- events */

function wc_events_file(): string
{
    return wc_root() . '/config/events.json';
}

function wc_events_load(): array
{
    $file = wc_events_file();
    $data = ['version' => 1, 'events' => [], 'override' => null];
    if (is_file($file)) {
        $json = json_decode((string)file_get_contents($file), true);
        if (is_array($json)) {
            $data = array_merge($data, $json);
        }
    }
    if (!is_array($data['events'])) {
        $data['events'] = [];
    }
    foreach ($data['events'] as &$ev) {
        $ev = wc_event_normalize($ev);
    }
    unset($ev);
    return $data;
}

function wc_events_save(array $data): void
{
    // sort by priority desc, name
    usort($data['events'], fn($a, $b) => [$b['priority'], $a['name']] <=> [$a['priority'], $b['name']]);
    wc_write_json(wc_events_file(), $data);
}

function wc_event_normalize(array $ev): array
{
    $ev['id']        = wc_slug((string)($ev['id'] ?? ''));
    $ev['name']      = trim((string)($ev['name'] ?? $ev['id']));
    $ev['icon']      = (string)($ev['icon'] ?? '🎵');
    $ev['enabled']   = (bool)($ev['enabled'] ?? true);
    $ev['priority']  = (int)($ev['priority'] ?? 10);
    $ev['mode']      = in_array($ev['mode'] ?? '', ['only', 'mix'], true) ? $ev['mode'] : 'only';
    $ev['mix_ratio'] = max(0.05, min(0.95, (float)($ev['mix_ratio'] ?? 0.6)));
    $ev['time_from'] = wc_valid_hm($ev['time_from'] ?? '') ? $ev['time_from'] : '';
    $ev['time_to']   = wc_valid_hm($ev['time_to'] ?? '') ? $ev['time_to'] : '';
    $ev['dir']       = (string)($ev['dir'] ?? (wc_settings()['events_dir'] . '/' . $ev['id']));
    $ev['notes']     = (string)($ev['notes'] ?? '');
    $ev['rules']     = array_values(array_filter(array_map('wc_rule_normalize', is_array($ev['rules'] ?? null) ? $ev['rules'] : [])));
    return $ev;
}

function wc_valid_hm(string $v): bool
{
    return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v);
}

function wc_rule_normalize(mixed $r): ?array
{
    if (!is_array($r)) {
        return null;
    }
    $type = $r['type'] ?? '';
    switch ($type) {
        case 'yearly':  // co roku, MM-DD .. MM-DD (może przechodzić przez Nowy Rok)
            if (!preg_match('/^\d{2}-\d{2}$/', (string)($r['from'] ?? '')) || !preg_match('/^\d{2}-\d{2}$/', (string)($r['to'] ?? ''))) {
                return null;
            }
            return ['type' => 'yearly', 'from' => $r['from'], 'to' => $r['to']];
        case 'range':   // jednorazowo, YYYY-MM-DD .. YYYY-MM-DD
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($r['from'] ?? '')) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($r['to'] ?? ''))) {
                return null;
            }
            return ['type' => 'range', 'from' => $r['from'], 'to' => $r['to']];
        case 'easter':  // względem Niedzieli Wielkanocnej: offset_from..offset_to dni
            return ['type' => 'easter', 'offset_from' => (int)($r['offset_from'] ?? 0), 'offset_to' => (int)($r['offset_to'] ?? 0)];
        case 'weekday': // dni tygodnia ISO 1=pon .. 7=nd
            $days = array_values(array_unique(array_filter(array_map('intval', (array)($r['days'] ?? [])), fn($d) => $d >= 1 && $d <= 7)));
            sort($days);
            return $days ? ['type' => 'weekday', 'days' => $days] : null;
        default:
            return null;
    }
}

/** Mapa transliteracji (polskie + częste europejskie znaki) — niezależna od locale i iconv. */
const WC_TRANSLIT = [
    'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
    'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae', 'ç' => 'c', 'č' => 'c',
    'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ě' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
    'ñ' => 'n', 'ň' => 'n', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'œ' => 'oe', 'ř' => 'r',
    'š' => 's', 'ß' => 'ss', 'ť' => 't', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ů' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'ž' => 'z',
    'đ' => 'd', 'ď' => 'd', 'ğ' => 'g', 'ı' => 'i', 'ş' => 's', 'ő' => 'o', 'ű' => 'u', 'ė' => 'e', 'ū' => 'u', 'ā' => 'a',
    '–' => '-', '—' => '-', '’' => '', '‘' => '', '“' => '', '”' => '', '&' => ' and ',
];

function wc_slug(string $s): string
{
    $s = trim($s);
    if (class_exists('Normalizer')) {            // "o" + akcent łączący -> "ó" (nazwy z macOS/NFD)
        $s = Normalizer::normalize($s, Normalizer::FORM_C) ?: $s;
    }
    $s = mb_strtolower($s, 'UTF-8');
    $s = strtr($s, WC_TRANSLIT);
    if (preg_match('/[^\x00-\x7f]/', $s)) {      // co zostało, spróbuj iconv-em (w locale UTF-8; wynik z "?" odrzucamy)
        $loc = setlocale(LC_CTYPE, 0);
        setlocale(LC_CTYPE, 'C.UTF-8', 'en_US.UTF-8', 'pl_PL.UTF-8');
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT', $s);
        setlocale(LC_CTYPE, $loc ?: 'C');
        if ($t !== false && strpos($t, '?') === false) {
            $s = $t;
        }
    }
    $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
    $s = trim($s, '-');
    return substr($s, 0, 48);
}

/** Bezpieczna nazwa pliku mp3 (jak w update-wc-playlist.ps1 -RenameFiles). */
function wc_sanitize_filename(string $name): string
{
    $base = pathinfo($name, PATHINFO_FILENAME);
    $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION) ?: 'mp3');
    $safe = wc_slug($base);
    $safe = str_replace('-', '_', $safe);
    if ($safe === '') {
        $safe = 'track';
    }
    return $safe . '.' . ($ext === 'mp3' ? 'mp3' : $ext);
}

/* ------------------------------------------------------------ audio -> mp3 */

/** Rozszerzenia przyjmowane przy uploadzie (wszystko poza mp3 jest konwertowane ffmpeg-iem). */
const WC_AUDIO_EXTS = ['mp3', 'm4a', 'aac', 'opus', 'ogg', 'oga', 'flac', 'wav', 'wma', 'mp4', 'm4b', 'webm', 'mka', 'aif', 'aiff', 'ape', 'mpc'];

function wc_audio_exts(): array
{
    $s = wc_settings();
    return (isset($s['audio_exts']) && is_array($s['audio_exts']) && $s['audio_exts']) ? array_map('strval', $s['audio_exts']) : WC_AUDIO_EXTS;
}

/** Ścieżka do nowoczesnego ffmpeg (z libmp3lame). Kolejność: settings.json "ffmpeg", NAS wc-music-bin, <root>/bin, PATH. */
function wc_ffmpeg_bin(): ?string
{
    static $cached = false;
    if ($cached !== false) {
        return $cached;
    }
    $s = wc_settings();
    $cands = [];
    if (!empty($s['ffmpeg'])) {
        $cands[] = (string)$s['ffmpeg'];
    }
    $cands[] = '/share/CACHEDEV1_DATA/wc-music-bin/ffmpeg';
    $cands[] = wc_root() . '/bin/ffmpeg';
    foreach ($cands as $c) {
        if (is_file($c) && is_executable($c)) {
            return $cached = $c;
        }
    }
    // ffmpeg z PATH tylko jeśli umie kodować MP3 (stary ffmpeg 0.8 na QNAP nie umie)
    $w = trim((string)@shell_exec('command -v ffmpeg 2>/dev/null'));
    if ($w !== '' && strpos((string)@shell_exec(escapeshellarg($w) . ' -hide_banner -encoders 2>/dev/null'), 'libmp3lame') !== false) {
        return $cached = $w;
    }
    return $cached = null;
}

/**
 * Konwersja dowolnego pliku audio do MP3 128 kb/s CBR, 44,1 kHz, stereo (te same parametry co tools/prepare_playlists.py),
 * z przeniesieniem tagów. Zwraca null gdy OK, w przeciwnym razie komunikat błędu.
 */
function wc_convert_to_mp3(string $src, string $dst, string $srcExt = ''): ?string
{
    $ff = wc_ffmpeg_bin();
    if ($ff === null) {
        return 'brak ffmpeg na serwerze (dozwolone tylko .mp3)';
    }
    $tmp = $dst . '.part.mp3';
    // Ogg (opus/ogg/oga) trzyma tagi na strumieniu, reszta kontenerów globalnie
    $meta = in_array(strtolower($srcExt), ['opus', 'ogg', 'oga'], true) ? '-map_metadata 0:s:0' : '-map_metadata 0';
    $cmd = escapeshellarg($ff) . ' -y -hide_banner -nostdin -loglevel error -i ' . escapeshellarg($src)
         . ' -vn ' . $meta . ' -id3v2_version 3 -codec:a libmp3lame -b:a 128k -ar 44100 -ac 2 '
         . escapeshellarg($tmp) . ' 2>&1';
    $out = [];
    $rc = 1;
    @exec($cmd, $out, $rc);
    if ($rc !== 0 || !is_file($tmp) || filesize($tmp) < 1024) {
        @unlink($tmp);
        return 'ffmpeg (kod ' . $rc . '): ' . trim(implode(' ', array_slice($out, -3)));
    }
    if (!@rename($tmp, $dst)) {
        @unlink($tmp);
        return 'nie mogę zapisać wyniku konwersji';
    }
    @chmod($dst, 0666);
    return null;
}

/* ---------------------------------------------------------------- calendar */

/** Niedziela Wielkanocna (Meeus/Jones/Butcher), bez ext/calendar. */
function wc_easter(int $year): DateTimeImmutable
{
    $a = $year % 19;
    $b = intdiv($year, 100);
    $c = $year % 100;
    $d = intdiv($b, 4);
    $e = $b % 4;
    $f = intdiv($b + 8, 25);
    $g = intdiv($b - $f + 1, 3);
    $h = (19 * $a + $b - $d - $g + 15) % 30;
    $i = intdiv($c, 4);
    $k = $c % 4;
    $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
    $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $month = intdiv($h + $l - 7 * $m + 114, 31);
    $day = (($h + $l - 7 * $m + 114) % 31) + 1;
    return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
}

function wc_rule_matches(array $rule, DateTimeImmutable $d): bool
{
    $md = $d->format('m-d');
    $ymd = $d->format('Y-m-d');
    switch ($rule['type']) {
        case 'yearly':
            [$from, $to] = [$rule['from'], $rule['to']];
            if ($from <= $to) {
                return $md >= $from && $md <= $to;
            }
            return $md >= $from || $md <= $to; // przez Nowy Rok, np. 12-31 .. 01-01
        case 'range':
            return $ymd >= $rule['from'] && $ymd <= $rule['to'];
        case 'easter':
            $e = wc_easter((int)$d->format('Y'));
            $diff = (int)$e->diff($d->setTime(0, 0))->format('%r%a');
            return $diff >= $rule['offset_from'] && $diff <= $rule['offset_to'];
        case 'weekday':
            return in_array((int)$d->format('N'), $rule['days'], true);
    }
    return false;
}

function wc_event_matches_date(array $ev, DateTimeImmutable $d): bool
{
    foreach ($ev['rules'] as $rule) {
        if (wc_rule_matches($rule, $d)) {
            return true;
        }
    }
    return false;
}

function wc_event_matches_time(array $ev, DateTimeImmutable $d): bool
{
    if ($ev['time_from'] === '' || $ev['time_to'] === '') {
        return true;
    }
    $hm = $d->format('H:i');
    if ($ev['time_from'] <= $ev['time_to']) {
        return $hm >= $ev['time_from'] && $hm <= $ev['time_to'];
    }
    return $hm >= $ev['time_from'] || $hm <= $ev['time_to']; // przez północ
}

/** Aktywne (włączone + pasująca data + godzina), posortowane wg priorytetu malejąco. */
function wc_active_events(array $events, DateTimeImmutable $now): array
{
    $active = array_values(array_filter($events, fn($ev) => $ev['enabled'] && wc_event_matches_date($ev, $now) && wc_event_matches_time($ev, $now)));
    usort($active, fn($a, $b) => [$b['priority'], $a['name']] <=> [$a['priority'], $b['name']]);
    return $active;
}

/** Zwraca aktywny override (['event_id'=>..., 'until'=>...]) albo null. */
function wc_override_active(array $data, DateTimeImmutable $now): ?array
{
    $ov = $data['override'] ?? null;
    if (!is_array($ov) || empty($ov['until'])) {
        return null;
    }
    try {
        $until = new DateTimeImmutable($ov['until']);
    } catch (Throwable) {
        return null;
    }
    return $until > $now ? $ov : null;
}

function wc_rule_human(array $r): string
{
    $dni = [1 => 'pon', 2 => 'wt', 3 => 'śr', 4 => 'czw', 5 => 'pt', 6 => 'sob', 7 => 'nd'];
    return match ($r['type']) {
        'yearly'  => 'co roku ' . wc_md_human($r['from']) . ($r['from'] === $r['to'] ? '' : ' – ' . wc_md_human($r['to'])),
        'range'   => ($r['from'] === $r['to'] ? $r['from'] : $r['from'] . ' – ' . $r['to']),
        'easter'  => 'Wielkanoc ' . sprintf('%+d', $r['offset_from']) . ($r['offset_from'] === $r['offset_to'] ? '' : ' .. ' . sprintf('%+d', $r['offset_to'])) . ' dni',
        'weekday' => implode(', ', array_map(fn($d) => $dni[$d], $r['days'])),
        default   => '?',
    };
}

function wc_md_human(string $md): string
{
    [$m, $d] = explode('-', $md);
    $mies = ['', 'sty', 'lut', 'mar', 'kwi', 'maj', 'cze', 'lip', 'sie', 'wrz', 'paź', 'lis', 'gru'];
    return (int)$d . ' ' . ($mies[(int)$m] ?? $m);
}

/** Nadchodzące dni z aktywnymi wydarzeniami (first day of each streak) w horyzoncie $days. */
function wc_upcoming(array $events, DateTimeImmutable $from, int $days = 60): array
{
    $out = [];
    $prev = [];
    $day = $from->setTime(12, 0);
    for ($i = 0; $i <= $days; $i++) {
        $d = $day->modify("+$i day");
        $ids = [];
        foreach ($events as $ev) {
            if ($ev['enabled'] && wc_event_matches_date($ev, $d)) {
                $ids[] = $ev['id'];
                if (!in_array($ev['id'], $prev, true)) {
                    // znajdź koniec streaka
                    $end = $d;
                    for ($j = 1; $j <= 120; $j++) {
                        $n = $d->modify("+$j day");
                        if (!wc_event_matches_date($ev, $n)) {
                            break;
                        }
                        $end = $n;
                    }
                    $out[] = ['date' => $d->format('Y-m-d'), 'to' => $end->format('Y-m-d'), 'event' => $ev, 'in_days' => $i];
                }
            }
        }
        $prev = $ids;
    }
    return $out;
}

/* ------------------------------------------------------------------- tracks */

function wc_dir_abs(string $relDir): string
{
    $relDir = trim(str_replace('\\', '/', $relDir), '/');
    if ($relDir === '' || str_contains($relDir, '..')) {
        throw new InvalidArgumentException("Zły katalog: $relDir");
    }
    return wc_root() . '/' . $relDir;
}

/** Lista plików mp3 (nazwy) w katalogu względnym, posortowana. */
function wc_list_tracks(string $relDir): array
{
    $abs = wc_dir_abs($relDir);
    if (!is_dir($abs)) {
        return [];
    }
    $files = [];
    foreach (scandir($abs) ?: [] as $f) {
        if ($f[0] === '.') {
            continue;
        }
        $p = "$abs/$f";
        if ((is_file($p) || is_link($p)) && preg_match('/\.mp3$/i', $f) && is_readable($p)) {
            $files[] = $f;
        }
    }
    sort($files, SORT_NATURAL | SORT_FLAG_CASE);
    return $files;
}

function wc_track_url(string $relDir, string $file): string
{
    $relDir = trim(str_replace('\\', '/', $relDir), '/');
    $segs = array_map('rawurlencode', explode('/', $relDir));
    return wc_settings()['base_url'] . implode('/', $segs) . '/' . rawurlencode($file);
}

function wc_event_tracks(array $ev): array
{
    try {
        return wc_list_tracks($ev['dir']);
    } catch (Throwable) {
        return [];
    }
}

/* ------------------------------------------------------------------ queue */

/** Kolejka "następne utwory": config/queue.json. Gdy ESP prosi o (losowy) utwór, play.php podstawia pierwszy z kolejki. */
function wc_queue_file(): string
{
    return wc_root() . '/config/queue.json';
}

/** @return array<int, array{rel:string,title:string,added:string}> */
function wc_queue_load(): array
{
    $f = wc_queue_file();
    if (!is_file($f)) {
        return [];
    }
    $d = json_decode((string)file_get_contents($f), true);
    $items = is_array($d['items'] ?? null) ? $d['items'] : [];
    $out = [];
    foreach ($items as $it) {
        if (is_array($it) && !empty($it['rel'])) {
            $out[] = ['rel' => (string)$it['rel'], 'title' => (string)($it['title'] ?? wc_track_title(basename((string)$it['rel']))), 'added' => (string)($it['added'] ?? '')];
        }
    }
    return $out;
}

function wc_queue_save(array $items): void
{
    wc_write_json(wc_queue_file(), ['items' => array_values($items), 'updated' => wc_now()->format('Y-m-d H:i:s')]);
}

/** Ścieżka absolutna utworu z kolejki albo null, gdy rel jest zły / pliku nie ma. */
function wc_queue_abs(string $rel): ?string
{
    $rel = trim(str_replace('\\', '/', $rel), '/');
    if (!preg_match('~^(songs|events/[A-Za-z0-9][A-Za-z0-9_-]*)/([^/]+\.mp3)$~i', $rel)) {
        return null;
    }
    try {
        $abs = wc_dir_abs(dirname($rel)) . '/' . basename($rel);
    } catch (Throwable) {
        return null;
    }
    return (is_file($abs) || is_link($abs)) && is_readable($abs) ? $abs : null;
}

/** Dodaje utwór na koniec kolejki (albo na początek, $first=true). Zwraca aktualną kolejkę. */
function wc_queue_add(string $rel, bool $first = false): array
{
    $rel = trim(str_replace('\\', '/', $rel), '/');
    if (wc_queue_abs($rel) === null) {
        throw new RuntimeException('Nie ma takiego utworu: ' . $rel);
    }
    $q = wc_queue_load();
    if (count($q) >= 50) {
        throw new RuntimeException('Kolejka jest pełna (50).');
    }
    $item = ['rel' => $rel, 'title' => wc_track_title(basename($rel)), 'added' => wc_now()->format('Y-m-d H:i:s')];
    $first ? array_unshift($q, $item) : $q[] = $item;
    wc_queue_save($q);
    return $q;
}

function wc_queue_remove(int $idx): array
{
    $q = wc_queue_load();
    if (isset($q[$idx])) {
        array_splice($q, $idx, 1);
        wc_queue_save($q);
    }
    return $q;
}

function wc_queue_clear(): void
{
    wc_queue_save([]);
}

/** Zdejmuje pierwszy istniejący utwór z kolejki (dla play.php). null = kolejka pusta. */
function wc_queue_pop(): ?array
{
    $q = wc_queue_load();
    if (!$q) {
        return null;
    }
    $hit = null;
    while ($q) {
        $it = array_shift($q);
        $abs = wc_queue_abs($it['rel']);
        if ($abs !== null) {
            $hit = $it + ['abs' => $abs];
            break;
        }
    }
    wc_queue_save($q);
    return $hit;
}

/* ------------------------------------------------------------ playlist build */

/**
 * Buduje playlistę na dany moment.
 * @param array  $data   wynik wc_events_load()
 * @param ?string $forceEventId  wymuś wydarzenie (podgląd/override); 'default' = pula domyślna
 * @return array{source:string,event:?array,active:array,tracks:string[],event_tracks:int,default_tracks:int,mode:string}
 */
function wc_build_playlist(array $data, DateTimeImmutable $now, ?string $forceEventId = null): array
{
    $s = wc_settings();
    $max = max(10, (int)$s['max_tracks']);
    $defaultDir = $s['default_dir'];
    $default = wc_list_tracks($defaultDir);
    $defaultUrls = array_map(fn($f) => wc_track_url($defaultDir, $f), $default);

    $byId = [];
    foreach ($data['events'] as $ev) {
        $byId[$ev['id']] = $ev;
    }
    $defaultEvent = $byId['default'] ?? null;
    if ($defaultEvent && !empty($defaultEvent['dir'])) {
        // pula domyślna = katalog wydarzenia 'default' (widoczna playlista zamiast zaszytej w tle)
        $defaultDir = $defaultEvent['dir'];
        $default = wc_list_tracks($defaultDir);
        $defaultUrls = array_map(fn($f) => wc_track_url($defaultDir, $f), $default);
    }

    $source = 'default';
    $chosen = null;       // główne wydarzenie
    $mixEvents = [];      // wydarzenia do miksu
    $active = wc_active_events($data['events'], $now);

    $force = $forceEventId;
    if ($force === null) {
        $ov = wc_override_active($data, $now);
        if ($ov) {
            $force = (string)$ov['event_id'];
            $source = 'override';
        }
    } else {
        $source = 'forced';
    }

    if ($force !== null) {
        if ($force === 'default' || $force === '') {
            $chosen = $defaultEvent;
            $mixEvents = $chosen ? [$chosen] : [];
        } elseif (isset($byId[$force])) {
            $chosen = $byId[$force];
            $mixEvents = [$chosen];
        }
    } elseif ($active) {
        $source = 'event';
        $chosen = $active[0];
        $mixEvents = $active;
    } elseif ($defaultEvent !== null && $defaultEvent['enabled']) {
        $chosen = $defaultEvent;
        $mixEvents = [$chosen];
    }

    $tracks = [];
    $eventCount = 0;
    $mode = 'default';

    if ($chosen) {
        $evTracks = wc_event_tracks($chosen);
        $evUrls = array_map(fn($f) => wc_track_url($chosen['dir'], $f), $evTracks);
        if ($chosen['mode'] === 'only' && $evUrls) {
            $mode = 'only';
            shuffle($evUrls);
            $tracks = $evUrls;
            $eventCount = count($evUrls);
        } else {
            // mix: wszystkie aktywne wydarzenia w trybie mix (albo wybrane, jeśli 'only' ale puste -> mix/default)
            $pool = [];
            $ratio = 0.0;
            foreach ($mixEvents as $ev) {
                if ($ev['id'] !== $chosen['id'] && $ev['mode'] !== 'mix') {
                    continue; // niżej-priorytetowe 'only' nie wchodzą do miksu
                }
                foreach (wc_event_tracks($ev) as $f) {
                    $pool[] = wc_track_url($ev['dir'], $f);
                }
                $ratio = max($ratio, (float)$ev['mix_ratio']);
            }
            $pool = array_values(array_unique($pool));
            if ($pool) {
                $mode = 'mix';
                $eventSlots = (int)round($max * $ratio);
                $defSlots = $max - $eventSlots;
                shuffle($pool);
                $evPart = [];
                for ($i = 0; $i < $eventSlots; $i++) {
                    $evPart[] = $pool[$i % count($pool)];
                }
                $def = $defaultUrls;
                shuffle($def);
                $defPart = array_slice($def, 0, $defSlots);
                $tracks = array_merge($evPart, $defPart);
                shuffle($tracks);
                $eventCount = count($pool);
            }
        }
    }

    if (!$tracks) {
        $mode = 'default';
        if (!$chosen) {
            $source = $source === 'forced' || $source === 'override' ? $source : 'default';
        }
        $tracks = $defaultUrls;
        shuffle($tracks);
    }

    $tracks = array_slice($tracks, 0, $max);

    return [
        'source'         => $source,
        'event'          => $chosen,
        'active'         => $active,
        'tracks'         => $tracks,
        'event_tracks'   => $eventCount,
        'default_tracks' => count($defaultUrls),
        'mode'           => $mode,
    ];
}

/* --------------------------------------------------------------------- gain */

function wc_gain_get(): float
{
    $f = wc_root() . '/config/wc-config.txt';
    if (is_file($f) && preg_match('/gain\s*=\s*([0-9.]+)/i', (string)file_get_contents($f), $m)) {
        return (float)$m[1];
    }
    return 0.25;
}

function wc_gain_set(float $g): void
{
    $g = max(0.0, min(1.0, $g));
    $f = wc_root() . '/config/wc-config.txt';
    file_put_contents($f, 'gain=' . rtrim(rtrim(number_format($g, 2, '.', ''), '0'), '.') . "\n", LOCK_EX);
}

function wc_gain_schedule_normalize(mixed $rows): array
{
    $out = [];
    foreach ((array)$rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $from = (string)($row['from'] ?? '');
        if (!wc_valid_hm($from)) {
            continue;
        }
        $out[] = ['from' => $from, 'gain' => max(0.0, min(1.0, (float)($row['gain'] ?? 0.25)))];
    }
    usort($out, fn($a, $b) => strcmp($a['from'], $b['from']));
    return $out;
}

function wc_gain_schedule_get(): array
{
    $s = wc_settings();
    return wc_gain_schedule_normalize($s['gain_schedule'] ?? []);
}

function wc_gain_schedule_set(bool $enabled, array $rows): void
{
    $s = wc_settings();
    $s['gain_schedule_enabled'] = $enabled;
    $s['gain_schedule'] = wc_gain_schedule_normalize($rows);
    wc_settings_save($s);
}

function wc_gain_effective(?DateTimeImmutable $at = null): float
{
    $s = wc_settings();
    $base = wc_gain_get();
    if (empty($s['gain_schedule_enabled'])) {
        return $base;
    }
    $rows = wc_gain_schedule_get();
    if (!$rows) {
        return $base;
    }
    $hm = ($at ?? wc_now())->format('H:i');
    $chosen = $rows[count($rows) - 1];
    foreach ($rows as $row) {
        if ($row['from'] <= $hm) {
            $chosen = $row;
        }
    }
    return (float)$chosen['gain'];
}

function wc_gain_format(float $g): string
{
    return rtrim(rtrim(number_format(max(0.0, min(1.0, $g)), 2, '.', ''), '0'), '.');
}

function wc_override_set(array &$data, string $eventId, float $hours, DateTimeImmutable $now, string $by = 'panel'): array
{
    $eventId = $eventId === '' ? 'default' : $eventId;
    $hours = max(0.25, min(168, $hours));
    $name = 'Domyślna playlista';
    if ($eventId !== 'default') {
        $found = array_values(array_filter($data['events'], fn($e) => $e['id'] === $eventId));
        if (!$found) {
            throw new RuntimeException('Nie ma takiego wydarzenia');
        }
        $name = $found[0]['icon'] . ' ' . $found[0]['name'];
    }
    $data['override'] = [
        'event_id' => $eventId,
        'name' => $name,
        'until' => $now->modify('+' . (int)round($hours * 60) . ' minutes')->format(DATE_ATOM),
        'set_at' => $now->format(DATE_ATOM),
        'by' => $by,
    ];
    wc_events_save($data);
    return $data['override'];
}

function wc_quick_presets(array $events): array
{
    $byId = [];
    foreach ($events as $event) {
        $byId[$event['id']] = true;
    }
    $defs = [
        ['id' => 'dinner', 'label' => 'Dinner', 'event_ids' => ['kolacja', 'dinner', 'spa', 'relax'], 'hours' => 2.0, 'gain' => 0.35],
        ['id' => 'party', 'label' => 'Party', 'event_ids' => ['weekend', 'tomorrowland', 'sylwester'], 'hours' => 6.0, 'gain' => 0.85],
        ['id' => 'quiet', 'label' => 'Quiet night', 'event_ids' => ['spa', 'relax', 'default'], 'hours' => 8.0, 'gain' => 0.25],
        ['id' => 'festival', 'label' => 'Festival', 'event_ids' => ['tomorrowland', 'burning-man', 'weekend'], 'hours' => 4.0, 'gain' => 0.75],
    ];
    foreach ($defs as &$def) {
        $def['event_id'] = 'default';
        foreach ($def['event_ids'] as $candidate) {
            if ($candidate === 'default' || isset($byId[$candidate])) {
                $def['event_id'] = $candidate;
                break;
            }
        }
    }
    unset($def);
    return $defs;
}

function wc_quick_preset_apply(array &$data, string $presetId, DateTimeImmutable $now): array
{
    foreach (wc_quick_presets($data['events']) as $preset) {
        if ($preset['id'] !== $presetId) {
            continue;
        }
        wc_gain_set((float)$preset['gain']);
        $override = wc_override_set($data, (string)$preset['event_id'], (float)$preset['hours'], $now, 'preset:' . $presetId);
        return ['preset' => $preset, 'override' => $override];
    }
    throw new RuntimeException('Nie ma takiego presetu');
}

/* ---------------------------------------------------------------------- log */

function wc_log_file(): string
{
    return wc_root() . '/logs/wc-fetch-log.csv';
}

function wc_log_fetch(array $res, string $ip, string $ua): void
{
    if (!wc_settings()['log_fetches']) {
        return;
    }
    $f = wc_log_file();
    $new = !is_file($f);
    $fh = @fopen($f, 'a');
    if (!$fh) {
        return;
    }
    if ($new) {
        fputcsv($fh, ['ts', 'ip', 'ua', 'source', 'mode', 'event_id', 'event_name', 'tracks']);
    }
    fputcsv($fh, [
        wc_now()->format('Y-m-d H:i:s'), $ip, substr($ua, 0, 80), $res['source'], $res['mode'],
        $res['event']['id'] ?? '', $res['event']['name'] ?? '', count($res['tracks']),
    ]);
    fclose($fh);
}

/** Ostatnie N wpisów logu (najnowsze pierwsze). */
function wc_log_tail(int $n = 20): array
{
    $f = wc_log_file();
    if (!is_file($f)) {
        return [];
    }
    $lines = file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    array_shift($lines); // header
    $lines = array_slice($lines, -$n);
    $out = [];
    foreach (array_reverse($lines) as $l) {
        $r = str_getcsv($l);
        if (count($r) >= 8) {
            $out[] = ['ts' => $r[0], 'ip' => $r[1], 'ua' => $r[2], 'source' => $r[3], 'mode' => $r[4], 'event_id' => $r[5], 'event_name' => $r[6], 'tracks' => (int)$r[7]];
        }
    }
    return $out;
}

/** Statystyki wizyt (pobrania z ESP liczone z odstępem visit_gap_min). */
function wc_visits(DateTimeImmutable $now): array
{
    $f = wc_log_file();
    $res = ['today' => 0, 'week' => 0, 'last' => null, 'last_esp' => null];
    if (!is_file($f)) {
        return $res;
    }
    $lines = file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    array_shift($lines);
    $gap = max(0, (int)wc_settings()['visit_gap_min']) * 60;
    $today = $now->format('Y-m-d');
    $weekStart = $now->modify('-6 days')->format('Y-m-d');
    $prevTs = 0;
    foreach ($lines as $l) {
        $r = str_getcsv($l);
        if (count($r) < 8) {
            continue;
        }
        $ts = strtotime($r[0]) ?: 0;
        $isEsp = stripos($r[2], 'esp') !== false;
        $res['last'] = $r[0];
        if (!$isEsp) {
            continue;
        }
        $res['last_esp'] = $r[0];
        if ($ts - $prevTs < $gap) {
            $prevTs = $ts;
            continue; // ten sam pobyt (restart/ponowne pobranie)
        }
        $prevTs = $ts;
        $d = substr($r[0], 0, 10);
        if ($d === $today) {
            $res['today']++;
        }
        if ($d >= $weekStart) {
            $res['week']++;
        }
    }
    return $res;
}

/* ------------------------------------------------------------ play log */

function wc_play_log_file(): string
{
    return wc_root() . '/logs/wc-play-log.csv';
}

/** Ładna nazwa z pliku: "a_ha_take_on_me.mp3" -> "A Ha Take On Me". */
function wc_track_title(string $file): string
{
    $t = preg_replace('/\.mp3$/i', '', $file) ?? $file;
    $t = str_replace(['_', '-'], ' ', $t);
    $t = preg_replace('/\s+/', ' ', trim($t)) ?? $t;
    return mb_convert_case($t, MB_CASE_TITLE, 'UTF-8');
}

/** Identyfikator playlisty z relatywnej ścieżki pliku (events/<id>/x.mp3 -> id, songs/x.mp3 -> default). */
function wc_track_playlist(string $rel): string
{
    if (preg_match('~^events/([^/]+)/~', $rel, $m)) {
        return $m[1];
    }
    return 'default';
}

function wc_log_play(string $rel, string $ip, string $ua, bool $queued = false): void
{
    $f = wc_play_log_file();
    $new = !is_file($f);
    $fh = @fopen($f, 'a');
    if (!$fh) {
        return;
    }
    if ($new) {
        fputcsv($fh, ['ts', 'ip', 'esp', 'playlist', 'file', 'title', 'ua']);
    }
    $file = basename($rel);
    fputcsv($fh, [
        wc_now()->format('Y-m-d H:i:s'), $ip, stripos($ua, 'esp') !== false ? 1 : 0,
        wc_track_playlist($rel), $rel, wc_track_title($file), substr($ua, 0, 60), $queued ? 1 : 0,
    ]);
    fclose($fh);
}

/** Ostatnie odtworzenia (najnowsze pierwsze). $espOnly = tylko z ESP (bez podglądów z przeglądarki). */
function wc_play_tail(int $n = 20, bool $espOnly = true): array
{
    $f = wc_play_log_file();
    if (!is_file($f)) {
        return [];
    }
    $lines = file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    array_shift($lines);
    $out = [];
    for ($i = count($lines) - 1; $i >= 0 && count($out) < $n; $i--) {
        $r = str_getcsv($lines[$i]);
        if (count($r) < 7) {
            continue;
        }
        if ($espOnly && (int)$r[2] !== 1) {
            continue;
        }
        $out[] = ['ts' => $r[0], 'ip' => $r[1], 'esp' => (int)$r[2], 'playlist' => $r[3], 'file' => $r[4], 'title' => $r[5], 'ua' => $r[6], 'queued' => (int)($r[7] ?? 0)];
    }
    return $out;
}

/** Statystyki odtworzeń: dziś, 7 dni, top utworów z ostatnich $days dni (tylko ESP). */
function wc_play_stats(DateTimeImmutable $now, int $days = 30, int $top = 10): array
{
    $f = wc_play_log_file();
    $res = ['today' => 0, 'week' => 0, 'period_days' => $days, 'top' => [], 'last' => null];
    if (!is_file($f)) {
        return $res;
    }
    $lines = file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    array_shift($lines);
    $today = $now->format('Y-m-d');
    $weekStart = $now->modify('-6 days')->format('Y-m-d');
    $periodStart = $now->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
    $count = [];
    foreach ($lines as $l) {
        $r = str_getcsv($l);
        if (count($r) < 7 || (int)$r[2] !== 1) {
            continue;
        }
        $d = substr($r[0], 0, 10);
        if ($d === $today) {
            $res['today']++;
        }
        if ($d >= $weekStart) {
            $res['week']++;
        }
        if ($d >= $periodStart) {
            $k = $r[4];
            $count[$k] = ($count[$k] ?? ['n' => 0, 'title' => $r[5], 'playlist' => $r[3], 'file' => $r[4]]);
            $count[$k]['n']++;
        }
        $res['last'] = ['ts' => $r[0], 'title' => $r[5], 'playlist' => $r[3], 'file' => $r[4]];
    }
    uasort($count, fn($a, $b) => $b['n'] <=> $a['n']);
    $res['top'] = array_values(array_slice($count, 0, $top));
    return $res;
}

/* ----------------------------------------------------------------------- HA */

/** Fire-and-forget POST JSON do webhooka HA (max ~1 s). */
function wc_ha_notify(array $payload): void
{
    $url = trim((string)wc_settings()['ha_webhook_url']);
    if ($url === '' || !function_exists('curl_init')) {
        return;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => 700,
        CURLOPT_TIMEOUT_MS => 1200,
    ]);
    $res = @curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    @file_put_contents(wc_root() . '/logs/wc-ha-notify.log',
        wc_now()->format('Y-m-d H:i:s') . " code=$code" . ($err ? " err=$err" : '') . ' ' . json_encode($payload, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
}

/* ------------------------------------------------------------------- status */

function wc_status(): array
{
    $now = wc_now();
    $data = wc_events_load();
    $res = wc_build_playlist($data, $now);
    $ov = wc_override_active($data, $now);
    $visits = wc_visits($now);
    $upc = wc_upcoming($data['events'], $now, 60);
    $ev = $res['event'];
    return [
        'now'            => $now->format(DATE_ATOM),
        'version'        => WC_VERSION,
        'source'         => $res['source'],
        'mode'           => $res['mode'],
        'active_id'      => $ev['id'] ?? 'default',
        'active_name'    => $ev ? ($ev['icon'] . ' ' . $ev['name']) : 'Domyślna playlista',
        'active_events'  => array_map(fn($e) => ['id' => $e['id'], 'name' => $e['name'], 'icon' => $e['icon'], 'priority' => $e['priority'], 'mode' => $e['mode']], $res['active']),
        'tracks'         => count($res['tracks']),
        'event_tracks'   => $res['event_tracks'],
        'default_tracks' => $res['default_tracks'],
        'override'       => $ov ? ['event_id' => $ov['event_id'], 'until' => $ov['until'], 'name' => $ov['name'] ?? ''] : null,
        'gain'           => wc_gain_effective($now),
        'base_gain'      => wc_gain_get(),
        'gain_schedule_enabled' => (bool)wc_settings()['gain_schedule_enabled'],
        'gain_schedule'  => wc_gain_schedule_get(),
        'visits_today'   => $visits['today'],
        'visits_week'    => $visits['week'],
        'last_fetch'     => $visits['last'],
        'last_visit'     => $visits['last_esp'],
        'last_fetch_iso' => $visits['last'] ? (new DateTimeImmutable($visits['last']))->format(DATE_ATOM) : null,
        'last_visit_iso' => $visits['last_esp'] ? (new DateTimeImmutable($visits['last_esp']))->format(DATE_ATOM) : null,
        'queue'          => array_map(fn($q) => ['rel' => $q['rel'], 'title' => $q['title']], wc_queue_load()),
        'last_played'    => ($ps = wc_play_stats($now, 30, 5))['last'],
        'last_played_iso'=> $ps['last'] ? (new DateTimeImmutable($ps['last']['ts']))->format(DATE_ATOM) : null,
        'plays_today'    => $ps['today'],
        'plays_week'     => $ps['week'],
        'top_tracks'     => $ps['top'],
        'next_event'     => $upc ? ['id' => $upc[0]['event']['id'], 'name' => $upc[0]['event']['icon'] . ' ' . $upc[0]['event']['name'], 'date' => $upc[0]['date'], 'in_days' => $upc[0]['in_days']] : null,
        'upcoming'       => array_map(fn($u) => ['date' => $u['date'], 'to' => $u['to'], 'in_days' => $u['in_days'], 'id' => $u['event']['id'], 'name' => $u['event']['name'], 'icon' => $u['event']['icon']], array_slice($upc, 0, 8)),
    ];
}

/* ------------------------------------------------------------------ helpers */

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function wc_human_size(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1, ',', '') . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 0, ',', '') . ' kB';
    }
    return $bytes . ' B';
}

/** Tworzy katalog wydarzenia, jeśli nie istnieje. */
function wc_ensure_event_dir(array $ev): string
{
    $abs = wc_dir_abs($ev['dir']);
    if (!is_dir($abs)) {
        mkdir($abs, 0777, true);
        @chmod($abs, 0777);
    }
    return $abs;
}

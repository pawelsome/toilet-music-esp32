<?php
declare(strict_types=1);
require __DIR__ . '/_common.php';

$data = wc_events_load();
$settings = wc_settings();
$id = wc_slug((string)($_GET['id'] ?? $_POST['orig_id'] ?? ''));
$ev = null;
foreach ($data['events'] as $e) {
    if ($e['id'] === $id) {
        $ev = $e;
    }
}
$isNew = $ev === null;

/* ------------------------------------------------------------- POST actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = (string)($_POST['act'] ?? 'save');
    try {
        if ($act === 'save') {
            $name = trim((string)($_POST['name'] ?? ''));
            if ($name === '') {
                throw new RuntimeException('Podaj nazwę.');
            }
            $newId = wc_slug((string)($_POST['id'] ?? '')) ?: wc_slug($name);
            if ($newId === '') {
                throw new RuntimeException('Nie da się zbudować identyfikatora z tej nazwy.');
            }
            if ($newId !== $id) {
                foreach ($data['events'] as $e) {
                    if ($e['id'] === $newId) {
                        throw new RuntimeException("Identyfikator '$newId' jest już zajęty.");
                    }
                }
            }
            // reguły
            $rules = [];
            $rt = (array)($_POST['rtype'] ?? []);
            foreach ($rt as $i => $type) {
                $r = ['type' => $type];
                switch ($type) {
                    case 'yearly':
                        $r['from'] = wc_md_from_input((string)($_POST['r_yfrom'][$i] ?? ''));
                        $r['to']   = wc_md_from_input((string)($_POST['r_yto'][$i] ?? '')) ?: $r['from'];
                        break;
                    case 'range':
                        $r['from'] = (string)($_POST['r_rfrom'][$i] ?? '');
                        $r['to']   = (string)($_POST['r_rto'][$i] ?? '') ?: $r['from'];
                        if ($r['from'] && $r['to'] < $r['from']) {
                            [$r['from'], $r['to']] = [$r['to'], $r['from']];
                        }
                        break;
                    case 'easter':
                        $r['offset_from'] = (int)($_POST['r_efrom'][$i] ?? 0);
                        $r['offset_to']   = (int)($_POST['r_eto'][$i] ?? $r['offset_from']);
                        if ($r['offset_to'] < $r['offset_from']) {
                            [$r['offset_from'], $r['offset_to']] = [$r['offset_to'], $r['offset_from']];
                        }
                        break;
                    case 'weekday':
                        $r['days'] = array_map('intval', (array)($_POST['r_days'][$i] ?? []));
                        break;
                }
                $n = wc_rule_normalize($r);
                if ($n) {
                    $rules[] = $n;
                }
            }
            $new = wc_event_normalize([
                'id'        => $newId,
                'name'      => $name,
                'icon'      => trim((string)($_POST['icon'] ?? '🎵')) ?: '🎵',
                'enabled'   => !empty($_POST['enabled']),
                'priority'  => (int)($_POST['priority'] ?? 10),
                'mode'      => (string)($_POST['mode'] ?? 'only'),
                'mix_ratio' => ((float)($_POST['mix_ratio'] ?? 60)) / 100,
                'time_from' => (string)($_POST['time_from'] ?? ''),
                'time_to'   => (string)($_POST['time_to'] ?? ''),
                'notes'     => trim((string)($_POST['notes'] ?? '')),
                'dir'       => $ev['dir'] ?? ($settings['events_dir'] . '/' . $newId),
                'rules'     => $rules,
            ]);
            if (!$isNew && $newId !== $id) {
                // zmiana id: przenieś katalog jeśli był domyślny
                $oldAbs = wc_dir_abs($ev['dir']);
                $newRel = $settings['events_dir'] . '/' . $newId;
                if ($ev['dir'] === $settings['events_dir'] . '/' . $id && is_dir($oldAbs) && !is_dir(wc_root() . '/' . $newRel)) {
                    rename($oldAbs, wc_root() . '/' . $newRel);
                    $new['dir'] = $newRel;
                }
            }
            $replaced = false;
            foreach ($data['events'] as &$e) {
                if ($e['id'] === $id && !$isNew) {
                    $e = $new;
                    $replaced = true;
                }
            }
            unset($e);
            if (!$replaced) {
                $data['events'][] = $new;
            }
            wc_events_save($data);
            wc_ensure_event_dir($new);
            flash('ok', ($isNew ? 'Dodano: ' : 'Zapisano: ') . $new['name']);
            redirect('event.php?id=' . urlencode($new['id']));
        }

        if ($ev === null) {
            throw new RuntimeException('Najpierw zapisz wydarzenie.');
        }
        $abs = wc_ensure_event_dir($ev);

        if ($act === 'upload') {
            $files = $_FILES['mp3'] ?? null;
            if (!$files || !is_array($files['name'])) {
                throw new RuntimeException('Brak plików.');
            }
            $ok = 0;
            $conv = 0;
            $errs = [];
            $saved = [];
            $exts = wc_audio_exts();
            foreach ($files['name'] as $i => $orig) {
                $orig = (string)$orig;
                if ($files['error'][$i] !== UPLOAD_ERR_OK) {
                    $errs[] = "$orig: błąd uploadu (" . $files['error'][$i] . ')';
                    continue;
                }
                $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
                if (!in_array($ext, $exts, true)) {
                    $errs[] = "$orig: nieobsługiwany format (" . implode(', ', $exts) . ')';
                    continue;
                }
                if ($ext !== 'mp3' && wc_ffmpeg_bin() === null) {
                    $errs[] = "$orig: brak ffmpeg na serwerze, wgraj .mp3";
                    continue;
                }
                $asMp3 = pathinfo($orig, PATHINFO_FILENAME) . '.mp3';   // ESP32 gra tylko MP3
                $safe = !empty($_POST['sanitize']) ? wc_sanitize_filename($asMp3) : basename($asMp3);
                $target = wc_unique_path($abs, $safe);
                if ($ext === 'mp3') {
                    if (!move_uploaded_file($files['tmp_name'][$i], $target)) {
                        $errs[] = "$orig: nie mogę zapisać";
                        continue;
                    }
                    @chmod($target, 0666);
                } else {
                    $err = wc_convert_to_mp3($files['tmp_name'][$i], $target, $ext);
                    if ($err !== null) {
                        $errs[] = "$orig: konwersja nieudana – $err";
                        continue;
                    }
                    $conv++;
                }
                $saved[] = basename($target);
                $ok++;
            }
            if (!empty($_POST['ajax'])) {   // upload z paska postępu (JS): odpowiedź JSON zamiast flash+redirect
                wc_json_out(['ok' => $ok, 'converted' => $conv, 'errors' => $errs, 'files' => $saved]);
            }
            $msg = "Wgrano $ok plików" . ($conv ? " (w tym $conv po konwersji do MP3)" : '') . '.';
            flash($errs ? 'info' : 'ok', $msg . ($errs ? ' Problemy: ' . implode('; ', $errs) : ''));
        } elseif ($act === 'queue_add') {
            $f = basename((string)($_POST['file'] ?? ''));
            $q = wc_queue_add($ev['dir'] . '/' . $f, !empty($_POST['first']));
            flash('ok', '⏭ ' . wc_track_title($f) . ' — w kolejce jako ' . (!empty($_POST['first']) ? 'pierwszy' : 'nr ' . count($q)) . '.');
        } elseif ($act === 'queue_remove') {
            wc_queue_remove((int)($_POST['idx'] ?? -1));
            flash('ok', 'Usunięto z kolejki.');
        } elseif ($act === 'queue_clear') {
            wc_queue_clear();
            flash('ok', 'Kolejka wyczyszczona.');
        } elseif ($act === 'delete_track') {
            $f = basename((string)($_POST['file'] ?? ''));
            $p = "$abs/$f";
            if ($f === '' || !(is_file($p) || is_link($p))) {
                throw new RuntimeException('Nie ma takiego pliku.');
            }
            unlink($p);
            flash('ok', "Usunięto $f" . (is_link($p) ? ' (link)' : ''));
        } elseif ($act === 'link_default') {
            $sel = (array)($_POST['files'] ?? []);
            $src = wc_dir_abs($settings['default_dir']);
            $n = 0;
            foreach ($sel as $f) {
                $f = basename((string)$f);
                if (!is_file("$src/$f")) {
                    continue;
                }
                $t = "$abs/$f";
                if (file_exists($t) || is_link($t)) {
                    continue;
                }
                // link symboliczny względny: ../../songs/plik.mp3 (Apache ma FollowSymLinks)
                $rel = str_repeat('../', substr_count(trim($ev['dir'], '/'), '/') + 1) . trim($settings['default_dir'], '/') . '/' . $f;
                if (@symlink($rel, $t) || @copy("$src/$f", $t)) {
                    $n++;
                }
            }
            flash('ok', "Dodano $n utworów z puli domyślnej (linki symboliczne — oryginały zostają w songs/).");
        } elseif ($act === 'sanitize') {
            $n = 0;
            foreach (wc_list_tracks($ev['dir']) as $f) {
                $safe = wc_sanitize_filename($f);
                if ($safe !== $f) {
                    $t = wc_unique_path($abs, $safe);
                    if (rename("$abs/$f", $t)) {
                        $n++;
                    }
                }
            }
            flash('ok', "Zmieniono nazwy $n plików na bezpieczne (a-z0-9_).");
        } elseif ($act === 'optimize') {
            $ff = '/usr/bin/ffmpeg';
            if (!is_executable($ff)) {
                throw new RuntimeException('Brak ffmpeg na NAS.');
            }
            set_time_limit(0);
            $n = 0;
            $bad = [];
            $bk = wc_root() . '/backup/original-mp3';
            if (!is_dir($bk)) {
                mkdir($bk, 0777, true);
            }
            foreach (wc_list_tracks($ev['dir']) as $f) {
                $p = "$abs/$f";
                if (is_link($p)) {
                    continue; // linki z puli już zoptymalizowane
                }
                $b = "$bk/" . $ev['id'] . '__' . $f;
                if (!is_file($b)) {
                    copy($p, $b);
                }
                $tmp = "$abs/.$f.tmp.mp3";
                $cmd = escapeshellarg($ff) . ' -y -i ' . escapeshellarg($b) . ' -vn -ar 44100 -ac 2 -ab 128k ' . escapeshellarg($tmp) . ' 2>&1';
                exec($cmd, $out, $rc);
                if ($rc === 0 && is_file($tmp) && filesize($tmp) > 10000) {
                    rename($tmp, $p);
                    @chmod($p, 0666);
                    $n++;
                } else {
                    @unlink($tmp);
                    $bad[] = $f;
                }
            }
            flash($bad ? 'info' : 'ok', "Zoptymalizowano $n plików do CBR 128k/44.1kHz/stereo (backup w backup/original-mp3)." . ($bad ? ' Nieudane: ' . implode(', ', $bad) : ''));
        }
    } catch (Throwable $e) {
        if (!empty($_POST['ajax'])) {
            http_response_code(400);
            wc_json_out(['ok' => 0, 'converted' => 0, 'errors' => ['Błąd: ' . $e->getMessage()], 'files' => []]);
        }
        flash('err', 'Błąd: ' . $e->getMessage());
    }
    redirect('event.php?id=' . urlencode($ev['id'] ?? $id));
}

function wc_json_out(array $d): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function wc_md_from_input(string $v): string
{
    // akceptuj "MM-DD", "DD.MM", "YYYY-MM-DD"
    $v = trim($v);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) {
        return $m[2] . '-' . $m[3];
    }
    if (preg_match('/^(\d{1,2})\.(\d{1,2})\.?$/', $v, $m)) {
        return sprintf('%02d-%02d', (int)$m[2], (int)$m[1]);
    }
    if (preg_match('/^(\d{1,2})-(\d{1,2})$/', $v, $m)) {
        return sprintf('%02d-%02d', (int)$m[1], (int)$m[2]);
    }
    return '';
}

function wc_unique_path(string $dir, string $name): string
{
    $t = "$dir/$name";
    $stem = pathinfo($name, PATHINFO_FILENAME);
    $ext = pathinfo($name, PATHINFO_EXTENSION);
    $i = 2;
    while (file_exists($t) || is_link($t)) {
        $t = "$dir/{$stem}_$i.$ext";
        $i++;
    }
    return $t;
}

/* --------------------------------------------------------------------- view */
$ev = $ev ?? wc_event_normalize(['id' => '', 'name' => '', 'enabled' => true, 'priority' => 20, 'mode' => 'mix', 'mix_ratio' => 0.6, 'rules' => [['type' => 'yearly', 'from' => '', 'to' => '']]]);
$tracks = $isNew ? [] : wc_event_tracks($ev);
$defaultTracks = wc_list_tracks($settings['default_dir']);
$absDir = $isNew ? '' : wc_dir_abs($ev['dir']);
$queue = wc_queue_load();
$queuedCount = [];                       // rel -> ile razy w kolejce
foreach ($queue as $qi) {
    $queuedCount[$qi['rel']] = ($queuedCount[$qi['rel']] ?? 0) + 1;
}
$lastPlayed = [];                        // rel -> ostatni czas odtworzenia (ESP)
$lastPlayedRel = null;
foreach (wc_play_tail(300) as $pl) {
    if ($lastPlayedRel === null) {
        $lastPlayedRel = $pl['file'];
    }
    $lastPlayed[$pl['file']] = $lastPlayed[$pl['file']] ?? $pl['ts'];
}
wc_layout_top($isNew ? 'Nowe wydarzenie' : $ev['name'], $isNew ? 'new' : '');
?>
<h1 style="margin:0 0 12px"><?= $isNew ? '➕ Nowe wydarzenie' : h($ev['icon'] . ' ' . $ev['name']) ?></h1>

<div class="grid">
<form method="post" class="card" id="evform">
  <h2>Dane i kalendarz</h2>
  <input type="hidden" name="act" value="save"><input type="hidden" name="orig_id" value="<?= h($id) ?>">
  <div class="row">
    <div style="flex:2"><label>Nazwa</label><input name="name" value="<?= h($ev['name']) ?>" required style="width:100%"></div>
    <div><label>Ikona (emoji)</label><input name="icon" value="<?= h($ev['icon']) ?>" style="width:70px"></div>
    <div><label>Identyfikator (katalog)</label><input name="id" value="<?= h($ev['id']) ?>" placeholder="auto z nazwy" style="width:170px"></div>
  </div>
  <div class="row">
    <div><label>Włączone</label><input type="checkbox" name="enabled" value="1" <?= $ev['enabled'] ? 'checked' : '' ?>></div>
    <div><label>Priorytet (wyższy wygrywa)</label><input type="number" name="priority" value="<?= (int)$ev['priority'] ?>" style="width:90px"></div>
    <div><label>Tryb</label><select name="mode" id="mode"><option value="only" <?= $ev['mode'] === 'only' ? 'selected' : '' ?>>tylko wydarzenie</option><option value="mix" <?= $ev['mode'] === 'mix' ? 'selected' : '' ?>>mix z pulą domyślną</option></select></div>
    <div id="ratiobox"><label>Udział wydarzenia w miksie (%)</label><input type="number" name="mix_ratio" value="<?= (int)round($ev['mix_ratio'] * 100) ?>" min="5" max="95" style="width:80px"></div>
  </div>
  <div class="row">
    <div><label>Tylko w godzinach (opcjonalnie) od</label><input type="time" name="time_from" value="<?= h($ev['time_from']) ?>"></div>
    <div><label>do</label><input type="time" name="time_to" value="<?= h($ev['time_to']) ?>"></div>
    <div class="small muted" style="align-self:flex-end;padding-bottom:8px">puste = cały dzień; zakres może przechodzić przez północ</div>
  </div>
  <label>Notatki</label><input name="notes" value="<?= h($ev['notes']) ?>" style="width:100%">

  <h2 style="margin-top:16px">Kiedy gra (reguły — wystarczy, że pasuje jedna)</h2>
  <div id="rules">
    <?php foreach ($ev['rules'] as $i => $r): ?>
      <?= wc_rule_row($i, $r) ?>
    <?php endforeach; ?>
  </div>
  <div class="row" style="margin-top:6px">
    <button type="button" class="sm" onclick="addRule('yearly')">+ co roku (data)</button>
    <button type="button" class="sm" onclick="addRule('range')">+ zakres dat</button>
    <button type="button" class="sm" onclick="addRule('easter')">+ Wielkanoc ± dni</button>
    <button type="button" class="sm" onclick="addRule('weekday')">+ dni tygodnia</button>
  </div>
  <div style="margin-top:14px" class="row"><button class="primary">💾 Zapisz</button> <a class="btn" href="index.php">wróć</a></div>
</form>

<div class="card">
  <h2>Utwory wydarzenia <?= $isNew ? '' : '(' . count($tracks) . ')' ?></h2>
  <?php if ($isNew): ?>
    <div class="muted">Najpierw zapisz wydarzenie — powstanie katalog na MP3.</div>
  <?php else: ?>
    <div class="small muted">Katalog: <code><?= h($ev['dir']) ?>/</code> · SMB: <code>\\192.168.1.100\Web\wc-music\<?= h(str_replace('/', '\\', $ev['dir'])) ?>\</code></div>
    <?php if (!$tracks): ?><div class="flash info" style="margin-top:8px">Katalog pusty — gdy wydarzenie będzie aktywne, ESP zagra pulę domyślną. Wgraj MP3 albo podlinkuj z puli.</div><?php endif; ?>
    <div class="card" style="margin-top:10px;padding:10px 12px">
      <h2 style="margin-bottom:6px">⏭ Kolejka — następne utwory <span class="muted" style="text-transform:none;font-weight:400">(dla ESP, niezależnie od playlisty)</span></h2>
      <?php if (!$queue): ?>
        <div class="small muted">Pusta — kliknij <b>⏭ następny</b> przy utworze; ESP zagra go przy najbliższej wizycie, potem kolejne w tej kolejności.</div>
      <?php else: ?>
        <ol class="small" style="margin:0;padding-left:20px">
          <?php foreach ($queue as $qi => $qitem): ?>
            <li><b><?= h($qitem['title']) ?></b> <span class="muted"><?= h(dirname($qitem['rel'])) ?></span>
              <form method="post" style="display:inline" onsubmit="return confirm('Usunąć z kolejki?')"><input type="hidden" name="act" value="queue_remove"><input type="hidden" name="idx" value="<?= (int)$qi ?>"><button class="sm danger" style="min-height:22px;padding:1px 7px">×</button></form></li>
          <?php endforeach; ?>
        </ol>
        <form method="post" style="margin-top:6px" onsubmit="return confirm('Wyczyścić całą kolejkę?')"><input type="hidden" name="act" value="queue_clear"><button class="sm danger">wyczyść kolejkę</button></form>
      <?php endif; ?>
    </div>
    <table class="small" style="margin-top:8px">
      <?php foreach ($tracks as $f): $p = "$absDir/$f"; $isLink = is_link($p); $rel = $ev['dir'] . '/' . $f; $lp = $lastPlayed[$rel] ?? null; $qn = $queuedCount[$rel] ?? 0; ?>
      <tr<?= $rel === $lastPlayedRel ? ' style="background:rgba(156,229,241,.07)"' : '' ?>><td><?= h($f) ?> <?= $isLink ? '<span class="badge">link z puli</span>' : '' ?>
          <?php if ($rel === $lastPlayedRel): ?><span class="badge acc" title="ostatni utwór zagrany przez ESP">▶ ostatnio grane <?= h(substr((string)$lp, 5, 11)) ?></span>
          <?php elseif ($lp): ?><span class="badge" title="ostatnio zagrany przez ESP">grane <?= h(substr($lp, 5, 11)) ?></span><?php endif; ?>
          <?php if ($qn): ?><span class="badge ok">⏭ w kolejce<?= $qn > 1 ? " ×$qn" : '' ?></span><?php endif; ?></td><td class="muted"><?= is_file($p) ? wc_human_size((int)filesize($p)) : '?' ?></td>
        <td style="text-align:right;white-space:nowrap"><form method="post" style="display:inline"><input type="hidden" name="act" value="queue_add"><input type="hidden" name="file" value="<?= h($f) ?>"><button class="sm" title="zagraj jako następny (na końcu kolejki)">⏭ następny</button></form>
        <a class="btn sm" target="_blank" href="<?= h(wc_track_url($ev['dir'], $f)) ?>">▶</a>
        <form method="post" style="display:inline" onsubmit="return confirm('Usunąć <?= h($f) ?>?')"><input type="hidden" name="act" value="delete_track"><input type="hidden" name="file" value="<?= h($f) ?>"><button class="sm danger">usuń</button></form></td></tr>
      <?php endforeach; ?>
    </table>

    <h2 style="margin-top:16px">Wgraj utwory</h2>
    <?php $ffOk = wc_ffmpeg_bin() !== null; ?>
    <div class="small muted" style="margin-bottom:6px"><?= $ffOk
        ? 'MP3 albo inne formaty (<code>' . h(implode(', ', array_diff(wc_audio_exts(), ['mp3']))) . '</code>) — serwer sam przekonwertuje je do MP3 128 kb/s, bo ESP32 gra tylko MP3.'
        : 'Tylko .mp3 — na serwerze nie ma ffmpeg (inne formaty zamień narzędziem <code>tools/prepare_playlists.py</code>).' ?></div>
    <form method="post" enctype="multipart/form-data" class="row" id="upform">
      <input type="hidden" name="act" value="upload">
      <input type="file" name="mp3[]" accept="<?= $ffOk ? h('.' . implode(',.', wc_audio_exts())) . ',audio/*' : '.mp3,audio/mpeg' ?>" multiple required>
      <label class="row" style="margin:0"><input type="checkbox" name="sanitize" value="1" checked> bezpieczne nazwy (a-z0-9_)</label>
      <button class="primary" id="upbtn">Wgraj</button>
    </form>
    <div id="upprog" hidden style="margin-top:10px">
      <div class="small" id="upsum"></div>
      <div style="height:8px;background:var(--line2,#333);border-radius:4px;overflow:hidden;margin:6px 0"><div id="upbar" style="height:100%;width:0;background:var(--acc,#4fc3f7);transition:width .25s"></div></div>
      <div id="uplist" class="small" style="max-height:280px;overflow:auto"></div>
      <div style="margin-top:8px"><button type="button" class="btn sm" id="upreload" hidden onclick="location.reload()">Odśwież listę utworów</button></div>
    </div>

    <h2 style="margin-top:16px">Dodaj z puli domyślnej (songs/)</h2>
    <form method="post">
      <input type="hidden" name="act" value="link_default">
      <input type="text" placeholder="filtruj…" oninput="filterList(this.value)" style="width:100%;margin-bottom:6px">
      <select name="files[]" multiple size="10" id="deflist" style="width:100%">
        <?php foreach ($defaultTracks as $f): ?><option value="<?= h($f) ?>" <?= in_array($f, $tracks, true) ? 'disabled' : '' ?>><?= h($f) ?></option><?php endforeach; ?>
      </select>
      <div class="row" style="margin-top:6px"><button>Dodaj zaznaczone (linki)</button><span class="small muted">Ctrl/Shift = wiele; linki symboliczne, bez kopiowania.</span></div>
    </form>

    <h2 style="margin-top:16px">Narzędzia</h2>
    <div class="row">
      <form method="post"><input type="hidden" name="act" value="sanitize"><button class="sm">Bezpieczne nazwy plików</button></form>
      <form method="post" onsubmit="return confirm('Przekodować wszystkie MP3 tego wydarzenia do CBR 128k (ffmpeg, może potrwać)?')"><input type="hidden" name="act" value="optimize"><button class="sm">Optymalizuj MP3 (ffmpeg 128k)</button></form>
      <a class="btn sm" target="_blank" href="../playlist.php?nolog=1&event=<?= h($ev['id']) ?>">Podgląd playlisty tego wydarzenia</a>
    </div>
    <p class="small muted">ESP32 najlepiej radzi sobie z CBR 128 kbps / 44.1 kHz — jak w Twoim skrypcie <code>update-wc-playlist.ps1 -OptimizeAudio</code>.</p>
  <?php endif; ?>
</div>
</div>

<template id="tpl-yearly"><?= wc_rule_row('__I__', ['type' => 'yearly', 'from' => '', 'to' => '']) ?></template>
<template id="tpl-range"><?= wc_rule_row('__I__', ['type' => 'range', 'from' => '', 'to' => '']) ?></template>
<template id="tpl-easter"><?= wc_rule_row('__I__', ['type' => 'easter', 'offset_from' => 0, 'offset_to' => 0]) ?></template>
<template id="tpl-weekday"><?= wc_rule_row('__I__', ['type' => 'weekday', 'days' => []]) ?></template>
<script>
let ruleIdx = <?= count($ev['rules']) ?>;
function addRule(type){const t=document.getElementById('tpl-'+type).innerHTML.replaceAll('__I__',String(ruleIdx++));document.getElementById('rules').insertAdjacentHTML('beforeend',t);}
function rmRule(btn){btn.closest('.rule').remove();}
(function(){
  const form = document.getElementById('upform');
  if (!form || !window.FormData || !window.XMLHttpRequest) return;   // bez JS działa zwykły formularz
  const input = form.querySelector('input[type=file]'), chk = form.querySelector('input[name=sanitize]');
  const box = document.getElementById('upprog'), sum = document.getElementById('upsum'), bar = document.getElementById('upbar');
  const list = document.getElementById('uplist'), btn = document.getElementById('upbtn'), rl = document.getElementById('upreload');
  const esc = s => String(s).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
  form.addEventListener('submit', async ev => {
    const files = Array.from(input.files || []);
    if (!files.length) return;
    ev.preventDefault();
    btn.disabled = true; box.hidden = false; list.innerHTML = ''; rl.hidden = true;
    let ok = 0, conv = 0, errs = 0;
    const total = files.length;
    const rows = files.map(f => {
      const r = document.createElement('div');
      r.style.cssText = 'display:flex;gap:10px;justify-content:space-between;padding:3px 0;border-bottom:1px solid rgba(255,255,255,.06)';
      r.innerHTML = '<span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + esc(f.name) + '</span><span class="muted" style="flex:none">w kolejce</span>';
      list.appendChild(r);
      return r.lastChild;
    });
    const setSum = i => { sum.textContent = 'Plik ' + Math.min(i + 1, total) + ' z ' + total + ' · gotowe ' + ok + (conv ? ' (konwersja ' + conv + ')' : '') + (errs ? ' · błędy ' + errs : ''); bar.style.width = Math.round(i / total * 100) + '%'; };
    setSum(0);
    for (let i = 0; i < total; i++) {
      const f = files[i], st = rows[i], isMp3 = /\.mp3$/i.test(f.name);
      st.className = ''; st.textContent = 'wysyłanie 0%';
      st.scrollIntoView({block: 'nearest'});
      await new Promise(res => {
        const fd = new FormData();
        fd.append('act', 'upload'); fd.append('ajax', '1');
        if (chk && chk.checked) fd.append('sanitize', '1');
        fd.append('mp3[]', f, f.name);
        const x = new XMLHttpRequest();
        x.open('POST', location.href, true);
        x.upload.onprogress = e => { if (e.lengthComputable) st.textContent = 'wysyłanie ' + Math.round(e.loaded / e.total * 100) + '%'; };
        x.upload.onload = () => { st.textContent = isMp3 ? 'zapisywanie…' : 'konwersja do MP3…'; };
        x.onload = () => {
          let j = null; try { j = JSON.parse(x.responseText); } catch (e) {}
          if (j && j.ok > 0 && !(j.errors || []).length) {
            ok++; if (j.converted) conv++;
            st.textContent = '✓ ' + ((j.files && j.files[0]) || '') + (j.converted ? ' (→ MP3)' : ''); st.style.color = '#a8e6ba';
          } else {
            errs++; st.textContent = '✗ ' + ((j && j.errors && j.errors[0]) || ('HTTP ' + x.status)); st.style.color = '#ffb0aa';
          }
          res();
        };
        x.onerror = x.ontimeout = () => { errs++; st.textContent = '✗ błąd połączenia'; st.style.color = '#ffb0aa'; res(); };
        x.send(fd);
      });
      setSum(i + 1);
    }
    bar.style.width = '100%';
    sum.textContent = 'Gotowe: ' + ok + ' z ' + total + ' wgrane' + (conv ? ' (' + conv + ' po konwersji do MP3)' : '') + (errs ? ', błędy: ' + errs : '') + '.';
    btn.disabled = false; input.value = ''; rl.hidden = false;
    if (!errs) setTimeout(() => location.reload(), 1500);
  });
})();
function filterList(q){q=q.toLowerCase();for(const o of document.getElementById('deflist').options){o.hidden=q&&!o.text.toLowerCase().includes(q);}}
function syncMode(){document.getElementById('ratiobox').style.display=document.getElementById('mode').value==='mix'?'':'none';}
document.getElementById('mode').addEventListener('change',syncMode);syncMode();
</script>
<?php
wc_layout_bottom();

function wc_rule_row(string|int $i, array $r): string
{
    $dni = [1 => 'pon', 2 => 'wt', 3 => 'śr', 4 => 'czw', 5 => 'pt', 6 => 'sob', 7 => 'nd'];
    $t = $r['type'];
    $h = '<div class="rule" data-type="' . h($t) . '"><input type="hidden" name="rtype[' . $i . ']" value="' . h($t) . '">';
    $h .= '<b class="small" style="min-width:110px">' . ['yearly' => 'co roku', 'range' => 'zakres dat', 'easter' => 'Wielkanoc', 'weekday' => 'dni tygodnia'][$t] . '</b>';
    $h .= '<span class="f yearly">od <input name="r_yfrom[' . $i . ']" value="' . h($r['from'] ?? '') . '" placeholder="MM-DD" style="width:90px"> do <input name="r_yto[' . $i . ']" value="' . h($r['to'] ?? '') . '" placeholder="MM-DD" style="width:90px"> <span class="muted small">np. 12-24 do 12-26 (może przejść przez Nowy Rok)</span></span>';
    $h .= '<span class="f range">od <input type="date" name="r_rfrom[' . $i . ']" value="' . h($r['from'] ?? '') . '"> do <input type="date" name="r_rto[' . $i . ']" value="' . h($r['to'] ?? '') . '"></span>';
    $h .= '<span class="f easter">od <input type="number" name="r_efrom[' . $i . ']" value="' . (int)($r['offset_from'] ?? 0) . '" style="width:70px"> do <input type="number" name="r_eto[' . $i . ']" value="' . (int)($r['offset_to'] ?? 0) . '" style="width:70px"> <span class="muted small">dni względem Niedzieli Wielkanocnej (−1 = Wielka Sobota, +1 = Poniedziałek, −52 = Tłusty Czwartek)</span></span>';
    $h .= '<span class="f weekday">';
    foreach ($dni as $n => $lab) {
        $chk = in_array($n, $r['days'] ?? [], true) ? 'checked' : '';
        $h .= '<label class="row" style="margin:0 6px 0 0"><input type="checkbox" name="r_days[' . $i . '][]" value="' . $n . '" ' . $chk . '> ' . $lab . '</label>';
    }
    $h .= '</span><button type="button" class="sm danger" style="margin-left:auto" onclick="rmRule(this)">✕</button></div>';
    return $h;
}

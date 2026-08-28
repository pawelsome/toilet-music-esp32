<?php
declare(strict_types=1);
require __DIR__ . '/_common.php';

$data = wc_events_load();
$now  = wc_now();

/* ------------------------------------------------------------- POST actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = (string)($_POST['act'] ?? '');
    try {
        switch ($act) {
            case 'override':
                $ev = (string)($_POST['event'] ?? '');
                $hours = max(0.25, min(168, (float)($_POST['hours'] ?? 3)));
                $override = wc_override_set($data, $ev, $hours, $now);
                flash('ok', "Wymuszono: " . ($override['name'] ?? $ev) . ' na ' . rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.') . ' h');
                break;
            case 'quick_preset':
                $applied = wc_quick_preset_apply($data, (string)($_POST['preset'] ?? ''), $now);
                flash('ok', 'Preset: ' . $applied['preset']['label'] . ' · ' . ($applied['override']['name'] ?? 'playlista') . ' · gain ' . (int)round($applied['preset']['gain'] * 100) . '%.');
                break;
            case 'override_clear':
                $data['override'] = null;
                wc_events_save($data);
                flash('ok', 'Wymuszenie wyłączone — wraca kalendarz.');
                break;
            case 'gain':
                wc_gain_set((float)($_POST['gain'] ?? 0.25));
                flash('ok', 'Bazowa głośność (gain) zapisana: ' . wc_gain_format(wc_gain_get()) . ' — ESP użyje jej, gdy harmonogram jest wyłączony.');
                break;
            case 'gain_schedule':
                $rows = [];
                $from = (array)($_POST['gain_from'] ?? []);
                $values = (array)($_POST['gain_value'] ?? []);
                foreach ($from as $i => $hm) {
                    $rows[] = ['from' => (string)$hm, 'gain' => ((float)($values[$i] ?? 25)) / 100];
                }
                wc_gain_schedule_set(!empty($_POST['enabled']), $rows);
                flash('ok', !empty($_POST['enabled']) ? 'Harmonogram głośności włączony.' : 'Harmonogram głośności wyłączony — działa bazowy gain.');
                break;
            case 'toggle':
                $id = (string)($_POST['id'] ?? '');
                foreach ($data['events'] as &$e) {
                    if ($e['id'] === $id) {
                        $e['enabled'] = !$e['enabled'];
                        flash('ok', ($e['enabled'] ? 'Włączono: ' : 'Wyłączono: ') . $e['name']);
                    }
                }
                unset($e);
                wc_events_save($data);
                break;
            case 'delete':
                $id = (string)($_POST['id'] ?? '');
                $ev = array_values(array_filter($data['events'], fn($e) => $e['id'] === $id))[0] ?? null;
                if (!$ev) {
                    throw new RuntimeException('Nie ma takiego wydarzenia');
                }
                $data['events'] = array_values(array_filter($data['events'], fn($e) => $e['id'] !== $id));
                if (($data['override']['event_id'] ?? null) === $id) {
                    $data['override'] = null;
                }
                wc_events_save($data);
                $msg = 'Usunięto wydarzenie: ' . $ev['name'];
                if (!empty($_POST['with_files'])) {
                    $abs = wc_dir_abs($ev['dir']);
                    if (is_dir($abs)) {
                        foreach (scandir($abs) ?: [] as $f) {
                            if ($f !== '.' && $f !== '..') {
                                @unlink("$abs/$f");
                            }
                        }
                        @rmdir($abs);
                        $msg .= ' (razem z katalogiem utworów)';
                    }
                } else {
                    $msg .= ' — katalog ' . $ev['dir'] . ' zostawiony na dysku.';
                }
                flash('ok', $msg);
                break;
            case 'settings':
                $s = wc_settings();
                $s['ha_webhook_url'] = trim((string)($_POST['ha_webhook_url'] ?? ''));
                $s['visit_gap_min'] = max(0, (int)($_POST['visit_gap_min'] ?? 3));
                $s['max_tracks'] = max(10, min(160, (int)($_POST['max_tracks'] ?? 160)));
                wc_settings_save($s);
                flash('ok', 'Ustawienia zapisane.');
                break;
        }
    } catch (Throwable $e) {
        flash('err', 'Błąd: ' . $e->getMessage());
    }
    redirect('index.php');
}

/* --------------------------------------------------------------- view data */
$simDate = null;
if (!empty($_GET['sim'])) {
    try {
        $simDate = new DateTimeImmutable((string)$_GET['sim']);
    } catch (Throwable) {
        $simDate = null;
    }
}
$at  = $simDate ?? $now;
$res = wc_build_playlist($data, $at);
$ov  = wc_override_active($data, $now);
$visits = wc_visits($now);
$upcoming = wc_upcoming($data['events'], $now, 90);
$log = wc_log_tail(12);
$played = wc_play_tail(15);
$playStats = wc_play_stats($now, 30, 10);
$plIcon = ['default' => '🎵'];
foreach ($data['events'] as $e) { $plIcon[$e['id']] = $e['icon']; }
$gain = wc_gain_get();
$effectiveGain = wc_gain_effective($now);
$settings = wc_settings();
$gainSchedule = wc_gain_schedule_get();
if (!$gainSchedule) {
    $gainSchedule = [['from' => '07:00', 'gain' => 1.0], ['from' => '22:00', 'gain' => 0.3]];
}
$gainScheduleEnabled = !empty($settings['gain_schedule_enabled']);
$defaultCount = count(wc_list_tracks($settings['default_dir']));
$quickPresets = wc_quick_presets($data['events']);

wc_layout_top('Panel', 'home');
?>

<div class="grid">
  <div class="card">
    <h2><?= $simDate ? 'Symulacja: ' . h($simDate->format('Y-m-d H:i')) : 'Teraz gra' ?></h2>
    <div class="big"><?= $res['event'] ? h($res['event']['icon'] . ' ' . $res['event']['name']) : '🎵 Domyślna playlista' ?></div>
    <div class="muted">
      źródło: <span class="badge acc"><?= h($res['source']) ?></span>
      tryb: <span class="badge"><?= h($res['mode']) ?></span>
      utworów w playliście: <b><?= count($res['tracks']) ?></b>
      <?php if ($res['event']): ?> · utworów wydarzenia: <b><?= (int)$res['event_tracks'] ?></b><?php endif; ?>
      · pula domyślna: <b><?= (int)$res['default_tracks'] ?></b>
    </div>
    <?php if ($res['event'] && $res['event_tracks'] === 0): ?>
      <div class="flash err" style="margin-top:10px">Wydarzenie aktywne, ale jego katalog <code><?= h($res['event']['dir']) ?></code> jest pusty — gra pula domyślna. Dodaj MP3 w edycji wydarzenia.</div>
    <?php endif; ?>
    <?php if (count($res['active']) > 1): ?>
      <div class="small muted" style="margin-top:6px">Aktywne też: <?= h(implode(', ', array_map(fn($e) => $e['icon'] . ' ' . $e['name'] . ' (p' . $e['priority'] . ')', array_slice($res['active'], 1)))) ?></div>
    <?php endif; ?>
    <details style="margin-top:10px"><summary class="muted small">Pokaż playlistę (<?= count($res['tracks']) ?>)</summary>
      <ol class="tracks"><?php foreach ($res['tracks'] as $t): ?><li><?= h(rawurldecode(basename($t))) ?> <span class="muted">(<?= h(basename(dirname($t))) ?>)</span></li><?php endforeach; ?></ol>
    </details>
    <form method="get" class="row" style="margin-top:12px">
      <label style="margin:0">Symuluj datę/godzinę:</label>
      <input type="datetime-local" name="sim" value="<?= h($at->format('Y-m-d\TH:i')) ?>">
      <button>Sprawdź</button>
      <?php if ($simDate): ?><a class="btn sm" href="index.php">wróć do teraz</a><?php endif; ?>
    </form>
  </div>

  <div class="card">
    <h2>Wymuszenie (override)</h2>
    <?php if ($ov): ?>
      <div>Aktywne: <b><?= h($ov['name'] ?? $ov['event_id']) ?></b> do <b><?= h((new DateTimeImmutable($ov['until']))->format('d.m H:i')) ?></b></div>
      <form method="post" style="margin-top:8px"><input type="hidden" name="act" value="override_clear"><button class="danger">Wyłącz wymuszenie</button></form>
    <?php else: ?>
      <div class="muted small">Brak — gra wg kalendarza.</div>
    <?php endif; ?>
    <form method="post" class="row" style="margin-top:10px">
      <input type="hidden" name="act" value="override">
      <select name="event">
        <?php if (!in_array('default', array_column($data['events'], 'id'), true)): ?><option value="default">🎵 Domyślna playlista</option><?php endif; ?>
        <?php foreach ($data['events'] as $e): ?><option value="<?= h($e['id']) ?>"><?= h($e['icon'] . ' ' . $e['name']) ?></option><?php endforeach; ?>
      </select>
      <span>na</span><input type="number" name="hours" value="3" min="0.25" max="168" step="0.25" style="width:80px"><span>h</span>
      <button class="primary">Wymuś</button>
    </form>
    <p class="small muted">Przydatne na imprezę: wymuś dowolną playlistę na kilka godzin niezależnie od daty. To samo może zrobić Home Assistant przez <code>api.php?action=override</code>.</p>
    <h2 style="margin-top:16px">Szybkie tryby</h2>
    <div class="preset-grid">
      <?php foreach ($quickPresets as $preset): ?>
        <form method="post">
          <input type="hidden" name="act" value="quick_preset">
          <input type="hidden" name="preset" value="<?= h($preset['id']) ?>">
          <button class="preset-button" type="submit">
            <b><?= h($preset['label']) ?></b>
            <span><?= h($preset['event_id']) ?> · <?= (int)round($preset['hours']) ?>h · <?= (int)round($preset['gain'] * 100) ?>%</span>
          </button>
        </form>
      <?php endforeach; ?>
    </div>

    <h2 style="margin-top:16px">Głośność ESP</h2>
    <div class="metric" style="margin-bottom:10px">
      <div><div class="big"><?= (int)round($effectiveGain * 100) ?>%</div><div class="muted small">teraz dla ESP</div></div>
      <div><div class="big"><?= (int)round($gain * 100) ?>%</div><div class="muted small">bazowo</div></div>
    </div>
    <form method="post" class="row">
      <input type="hidden" name="act" value="gain">
      <input type="range" name="gain" min="0" max="1" step="0.05" value="<?= h((string)$gain) ?>" oninput="this.nextElementSibling.textContent=Math.round(Number(this.value)*100)+'%'" style="width:220px"><b><?= (int)round($gain * 100) ?>%</b>
      <button>Zapisz bazę</button>
    </form>
    <form method="post" style="margin-top:12px">
      <input type="hidden" name="act" value="gain_schedule">
      <label class="row" style="margin:0 0 10px"><input type="checkbox" name="enabled" value="1" <?= $gainScheduleEnabled ? 'checked' : '' ?>> harmonogram wg godziny</label>
      <div id="gainSchedule">
        <?php foreach ($gainSchedule as $row): ?>
          <div class="schedule-row">
            <div><label>Od godziny</label><input type="time" name="gain_from[]" value="<?= h($row['from']) ?>"></div>
            <div><label>Gain</label><input type="range" name="gain_value[]" min="0" max="100" step="5" value="<?= (int)round($row['gain'] * 100) ?>" oninput="this.nextElementSibling.textContent=this.value+'%'"><b><?= (int)round($row['gain'] * 100) ?>%</b></div>
            <button type="button" class="sm danger" onclick="this.closest('.schedule-row').remove()">Usuń</button>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="row">
        <button type="button" class="sm" onclick="addGainScheduleRow()">Dodaj próg</button>
        <button class="primary">Zapisz harmonogram</button>
      </div>
    </form>
    <div class="small muted" style="margin-top:8px">ESP czyta <code>config/wc-config.txt</code> przy starcie. Gdy harmonogram jest włączony, np. <b>22:00 = 30%</b>, <b>07:00 = 100%</b>; gdy go odznaczysz, działa bazowy gain.</div>
  </div>

  <div class="card">
    <h2>Wizyty w WC (starty ESP)</h2>
    <div class="row"><div><div class="big"><?= (int)$visits['today'] ?></div><div class="muted small">dziś</div></div>
      <div style="margin-left:22px"><div class="big"><?= (int)$visits['week'] ?></div><div class="muted small">7 dni</div></div></div>
    <div class="small muted" style="margin-top:6px">Ostatni start ESP: <b><?= h($visits['last_esp'] ?? '—') ?></b> · ostatnie pobranie (dowolne): <?= h($visits['last'] ?? '—') ?></div>
    <?php if ($log): ?>
    <details style="margin-top:8px"><summary class="muted small">Ostatnie pobrania playlisty</summary>
      <table class="small"><tr><th>kiedy</th><th>kto</th><th>co</th><th>#</th></tr>
      <?php foreach ($log as $l): ?><tr><td><?= h($l['ts']) ?></td><td><?= h($l['ip']) ?><br><span class="muted"><?= h(substr($l['ua'], 0, 28)) ?></span></td><td><?= h($l['event_name'] ?: 'domyślna') ?> <span class="muted">(<?= h($l['source']) ?>/<?= h($l['mode']) ?>)</span></td><td><?= (int)$l['tracks'] ?></td></tr><?php endforeach; ?>
      </table></details>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2>Ostatnio grane w WC</h2>
    <div class="row"><div><div class="big"><?= (int)$playStats['today'] ?></div><div class="muted small">utworów dziś</div></div>
      <div style="margin-left:22px"><div class="big"><?= (int)$playStats['week'] ?></div><div class="muted small">7 dni</div></div></div>
    <?php if (!$played): ?>
      <div class="muted small" style="margin-top:8px">Jeszcze nic — log rusza od pierwszego odtworzenia po tej aktualizacji (ESP pobiera MP3 przez <code>play.php</code>).</div>
    <?php else: ?>
    <table class="small" style="margin-top:8px"><tr><th>kiedy</th><th>utwór</th><th>playlista</th></tr>
      <?php foreach ($played as $pl): ?><tr><td class="muted" style="white-space:nowrap"><?= h(substr($pl['ts'], 5, 11)) ?></td><td><?= h($pl['title']) ?></td><td><span class="badge"><?= h(($plIcon[$pl['playlist']] ?? '') . ' ' . $pl['playlist']) ?></span></td></tr><?php endforeach; ?>
    </table>
    <?php endif; ?>
    <?php if ($playStats['top']): ?>
    <details style="margin-top:8px"><summary class="muted small">Top 10 — ostatnie 30 dni</summary>
      <ol style="margin:6px 0 0;padding-left:22px;font-size:13px"><?php foreach ($playStats['top'] as $t): ?><li><?= h($t['title']) ?> <span class="muted">×<?= (int)$t['n'] ?> · <?= h($t['playlist']) ?></span></li><?php endforeach; ?></ol>
    </details>
    <?php endif; ?>
    <div class="small muted" style="margin-top:6px">Pełna lista (także podglądy z przeglądarki): <a href="api.php?action=played&n=100&all=1" target="_blank">api.php?action=played</a></div>
  </div>

  <div class="card">
    <h2>Nadchodzące (90 dni)</h2>
    <?php if (!$upcoming): ?><div class="muted">nic w kalendarzu</div><?php else: ?>
    <ul class="upc" style="margin:0;padding-left:18px">
      <?php foreach (array_slice($upcoming, 0, 12) as $u): ?>
        <li><b><?= h($u['event']['icon'] . ' ' . $u['event']['name']) ?></b> — <?= h($u['date']) ?><?= $u['to'] !== $u['date'] ? ' – ' . h($u['to']) : '' ?>
          <span class="muted small">(<?= $u['in_days'] === 0 ? 'dziś' : 'za ' . $u['in_days'] . ' dni' ?>)</span>
          <?php if (count(wc_event_tracks($u['event'])) === 0): ?><span class="badge warn">brak mp3</span><?php endif; ?></li>
      <?php endforeach; ?>
    </ul><?php endif; ?>
  </div>
</div>

<div class="card" style="margin-top:16px">
  <h2>Wydarzenia (<?= count($data['events']) ?>) <a class="btn sm primary" href="event.php" style="float:right">+ Nowe wydarzenie</a></h2>
  <div style="overflow-x:auto">
  <table>
    <tr><th></th><th>Nazwa</th><th>Kiedy</th><th>Tryb</th><th>Prio</th><th>Utwory</th><th>Godziny</th><th>Stan</th><th></th></tr>
    <?php foreach ($data['events'] as $e): $n = count(wc_event_tracks($e)); $isActive = in_array($e['id'], array_column($res['active'], 'id'), true); ?>
    <tr class="<?= $e['enabled'] ? '' : 'off' ?>">
      <td style="font-size:22px"><?= h($e['icon']) ?></td>
      <td><a href="event.php?id=<?= h($e['id']) ?>"><b><?= h($e['name']) ?></b></a><br><span class="muted small"><?= h($e['id']) ?></span>
        <?php if ($e['notes']): ?><br><span class="small" style="color:var(--warn)"><?= h($e['notes']) ?></span><?php endif; ?></td>
      <td class="small"><?= $e['rules'] ? h(implode(' · ', array_map('wc_rule_human', $e['rules']))) : '<span class="badge warn">brak reguł</span>' ?></td>
      <td class="small"><?= h(wc_mode_human($e)) ?></td>
      <td><?= (int)$e['priority'] ?></td>
      <td><?= $n ?: '<span class="badge warn">0</span>' ?></td>
      <td class="small muted"><?= $e['time_from'] !== '' ? h($e['time_from'] . '–' . $e['time_to']) : 'cały dzień' ?></td>
      <td><?= $isActive ? '<span class="badge ok">AKTYWNE</span>' : ($e['enabled'] ? '<span class="badge">włączone</span>' : '<span class="badge err">wyłączone</span>') ?></td>
      <td class="row" style="flex-wrap:nowrap">
        <form method="post"><input type="hidden" name="act" value="toggle"><input type="hidden" name="id" value="<?= h($e['id']) ?>"><button class="sm"><?= $e['enabled'] ? 'wyłącz' : 'włącz' ?></button></form>
        <a class="btn sm" href="event.php?id=<?= h($e['id']) ?>">edytuj</a>
        <form method="post" onsubmit="return confirm('Usunąć wydarzenie <?= h($e['name']) ?>? (pliki MP3 zostaną, chyba że zaznaczysz poniżej)')"><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= h($e['id']) ?>"><button class="sm danger">usuń</button></form>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
  <p class="small muted">Priorytet: gdy tego samego dnia pasuje kilka wydarzeń, gra to z najwyższym. Tryb „tylko wydarzenie” = wyłącznie jego MP3 (jeśli katalog pusty → pula). Tryb „mix” = utwory wydarzenia dolosowane do puli domyślnej w podanej proporcji (firmware losuje z listy, więc proporcja = prawdopodobieństwo). Lista dla ESP ma max <?= (int)$settings['max_tracks'] ?> pozycji (limit firmware).</p>
</div>

<div class="card" style="margin-top:16px">
  <h2>Ustawienia / Home Assistant</h2>
  <form method="post" class="row">
    <input type="hidden" name="act" value="settings">
    <div><label>Webhook HA (każdy start ESP = wizyta)</label><input name="ha_webhook_url" value="<?= h($settings['ha_webhook_url']) ?>" style="width:420px" placeholder="http://192.168.1.102:8123/api/webhook/..."></div>
    <div><label>Odstęp liczenia wizyt (min)</label><input type="number" name="visit_gap_min" value="<?= (int)$settings['visit_gap_min'] ?>" min="0" max="60" style="width:90px"></div>
    <div><label>Max utworów na liście</label><input type="number" name="max_tracks" value="<?= (int)$settings['max_tracks'] ?>" min="10" max="160" style="width:90px"></div>
    <div><label>&nbsp;</label><button>Zapisz</button></div>
  </form>
  <div class="small muted" style="margin-top:8px">
    Katalogi: pula domyślna <code><?= h($settings['default_dir']) ?>/</code> (<?= $defaultCount ?> mp3), wydarzenia <code><?= h($settings['events_dir']) ?>/&lt;id&gt;/</code> — możesz też wrzucać pliki przez SMB: <code>\\192.168.1.100\Web\wc-music\events\…</code>.
    Status JSON dla HA: <code>/wc-music/admin/api.php?action=status</code>.
  </div>
</div>

<template id="gainScheduleTpl">
  <div class="schedule-row">
    <div><label>Od godziny</label><input type="time" name="gain_from[]" value="22:00"></div>
    <div><label>Gain</label><input type="range" name="gain_value[]" min="0" max="100" step="5" value="30" oninput="this.nextElementSibling.textContent=this.value+'%'"><b>30%</b></div>
    <button type="button" class="sm danger" onclick="this.closest('.schedule-row').remove()">Usuń</button>
  </div>
</template>
<script>
function addGainScheduleRow(){document.getElementById('gainSchedule').insertAdjacentHTML('beforeend',document.getElementById('gainScheduleTpl').innerHTML);}
</script>

<?php wc_layout_bottom();

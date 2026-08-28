<?php
declare(strict_types=1);
require __DIR__ . '/_common.php';

$data = wc_events_load();
$now = wc_now();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $act = (string)($_POST['act'] ?? '');
        if ($act === 'quick_preset') {
            $applied = wc_quick_preset_apply($data, (string)($_POST['preset'] ?? ''), $now);
            flash('ok', 'Preset: ' . $applied['preset']['label'] . ' · ' . ($applied['override']['name'] ?? 'playlista') . '.');
        } elseif ($act === 'override_clear') {
            $data['override'] = null;
            wc_events_save($data);
            flash('ok', 'Wymuszenie wyłączone.');
        }
    } catch (Throwable $e) {
        flash('err', 'Błąd: ' . $e->getMessage());
    }
    redirect('now.php');
}

$res = wc_build_playlist($data, $now);
$ov = wc_override_active($data, $now);
$visits = wc_visits($now);
$played = wc_play_tail(6);
$upcoming = wc_upcoming($data['events'], $now, 30);
$quickPresets = wc_quick_presets($data['events']);
$gain = wc_gain_effective($now);

wc_layout_top('Teraz', 'now');
?>

<div class="now-hero">
  <section class="card">
    <h2>Teraz gra</h2>
    <div class="now-title"><?= $res['event'] ? h($res['event']['icon'] . ' ' . $res['event']['name']) : '🎵 Domyślna playlista' ?></div>
    <div class="row">
      <span class="badge acc"><?= h($res['source']) ?></span>
      <span class="badge"><?= h($res['mode']) ?></span>
      <span class="badge"><?= count($res['tracks']) ?> utworów</span>
      <span class="badge"><?= (int)round($gain * 100) ?>% gain</span>
    </div>
    <?php if ($ov): ?>
      <form method="post" class="row" style="margin-top:18px">
        <input type="hidden" name="act" value="override_clear">
        <span class="badge ok">Override do <?= h((new DateTimeImmutable($ov['until']))->format('H:i')) ?></span>
        <button class="danger">Wyłącz</button>
      </form>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Dzisiaj</h2>
    <div class="metric">
      <div><div class="big"><?= (int)$visits['today'] ?></div><div class="muted small">wizyty</div></div>
      <div><div class="big"><?= (int)$visits['week'] ?></div><div class="muted small">7 dni</div></div>
    </div>
    <div class="small muted" style="margin-top:10px">Ostatni start ESP: <b><?= h($visits['last_esp'] ?? '—') ?></b></div>
  </section>
</div>

<section class="card" style="margin-top:16px">
  <h2>Ostatnio grane</h2>
  <?php if (!$played): ?>
    <div class="muted">Jeszcze nic nie zalogowano.</div>
  <?php else: ?>
    <ul class="upc" style="margin:0;padding-left:18px">
      <?php foreach ($played as $pl): ?><li><b><?= h($pl['title']) ?></b> <span class="muted small"><?= h(substr($pl['ts'], 11, 5)) ?> · <?= h($pl['playlist']) ?></span></li><?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>

<section class="card" style="margin-top:16px">
  <h2>Szybkie tryby</h2>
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
</section>

<section class="card" style="margin-top:16px">
  <h2>Następne wydarzenia</h2>
  <?php if (!$upcoming): ?>
    <div class="muted">Brak wydarzeń w najbliższych 30 dniach.</div>
  <?php else: ?>
    <ul class="upc" style="margin:0;padding-left:18px">
      <?php foreach (array_slice($upcoming, 0, 6) as $u): ?>
        <li><b><?= h($u['event']['icon'] . ' ' . $u['event']['name']) ?></b> — <?= h($u['date']) ?> <span class="muted small">(<?= $u['in_days'] === 0 ? 'dziś' : 'za ' . $u['in_days'] . ' dni' ?>)</span></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>

<?php wc_layout_bottom();

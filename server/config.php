<?php
/**
 * Dynamic runtime config for ESP devices.
 * Served as /wc-music/config/wc-config.txt through .htaccess.
 */
declare(strict_types=1);

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

require __DIR__ . '/lib/wcmusic.php';

echo 'gain=' . wc_gain_format(wc_gain_effective()) . "\n";

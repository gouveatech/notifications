<?php

declare(strict_types=1);

/**
 * A real notification worker process built only from published packages: gouveatech/workers 0.1.0 consuming a
 * gouveatech/queues 0.1.0 queue (PDO or Redis), with Core scopes, the multitenant middleware (tenants 1 and 2), and
 * the mail (local SMTP sink), webhook (local receiver, anti-SSRF policy allowing only that origin) and in-app
 * channels, plus a "slow" test channel that marks the attempt and then hangs (used to kill a worker mid-send).
 *
 * Configured through the GTN_* environment variables documented in tests/Support/ProcessRig.php; prints one JSON
 * line with the stop reason and the worker statistics. Synthetic test data only.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use GouveaTech\Notifications\Tests\Support\ProcessRig;

$markers = (string) getenv('GTN_MARKERS');
if ((string) getenv('GTN_STORE') === '' || $markers === '' || !is_dir($markers)) {
    fwrite(STDERR, "GTN_STORE and GTN_MARKERS are required.\n");
    exit(64);
}

fwrite(STDOUT, json_encode(ProcessRig::runWorker()) . "\n");
exit(0);

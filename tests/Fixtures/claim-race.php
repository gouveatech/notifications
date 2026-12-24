<?php

declare(strict_types=1);

/**
 * One contender in a cross-process race on the delivery ledger: waits for the shared start instant, claims the
 * delivery once and prints the claim result. Usage: php claim-race.php <store spec> <prefix> <delivery id> <start
 * unix time in ms>. Synthetic test data only.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use GouveaTech\Notifications\Ledger\PdoDeliveryLedger;
use GouveaTech\Notifications\Tests\Support\ProcessRig;

[$spec, $prefix, $deliveryId, $start] = [$argv[1] ?? '', $argv[2] ?? 'gtn_', $argv[3] ?? '', (int) ($argv[4] ?? 0)];
$ledger = new PdoDeliveryLedger(ProcessRig::store($spec), $prefix);
while ((int) floor(microtime(true) * 1000) < $start) {
    usleep(500);
}
$claim = $ledger->claim($deliveryId, new DateTimeImmutable('now', new DateTimeZone('UTC')), 300);
fwrite(STDOUT, json_encode(['pid' => getmypid(), 'result' => $claim->result->value, 'attempt' => $claim->attempt]) . "\n");

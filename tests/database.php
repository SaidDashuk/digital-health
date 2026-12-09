<?php
declare(strict_types=1);

if (!getenv('DH_CONFIG')) {
    fwrite(STDERR, "Set DH_CONFIG to a disposable MySQL instance.\n");
    exit(1);
}
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/admin.php';
$settings = dh_config();
$db = dh_db($settings);
function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
$now = time();
$testName = 'Test ' . bin2hex(random_bytes(4));
$group = $bot = $person = $service = $bill = null;
try {
    $bot = dh_edit_row($db, 'dh_bots', 0, ['name' => $testName, 'provider' => 'telegram', 'secret' => dh_seal('fixture', $settings['binary_key'])]);
    $person = dh_edit_row($db, 'dh_recipients', 0, ['name' => $testName, 'bot_id' => $bot, 'address_type' => 'chat', 'address' => '12345']);
    $group = dh_edit_row($db, 'dh_groups', 0, ['name' => $testName, 'monitor_ids' => dh_json([$person]), 'payment_ids' => dh_json([$person])]);
    $service = dh_save_service($db, 0, ['name' => $testName, 'heartbeat_minutes' => '5', 'enabled' => '1', 'group_id' => $group], 'Europe/Moscow');
    $snapshot = static fn(): array => dh_one($db, 'SELECT * FROM dh_services WHERE id=?', [$service]);
    $bad = ['verdict' => 'fail', 'errors' => ['Test failure'], 'warnings' => []];
    $good = ['verdict' => 'ok', 'errors' => [], 'warnings' => []];
    expect(dh_store_probe($db, $snapshot(), $bad, $now), 'First probe not saved');
    expect($snapshot()['state'] === 'verifying', 'Missing verifying state');
    expect(dh_store_probe($db, $snapshot(), $bad, $now + 60), 'Second probe not saved');
    expect($snapshot()['state'] === 'down', 'Missing down state');
    expect(dh_store_probe($db, $snapshot(), $bad, $now + 360), 'Third probe not saved');
    expect(dh_store_probe($db, $snapshot(), $bad, $now + 60 + 180 * 60), 'Repeat probe not saved');
    expect(dh_store_probe($db, $snapshot(), $good, $now + 180 * 60 + 61), 'Recovery probe not saved');
    expect($snapshot()['state'] === 'ok', 'Missing recovery state');
    $events = dh_query($db, 'SELECT e.kind,d.receiver_id FROM dh_events e JOIN dh_deliveries d ON e.id=d.event_id WHERE e.category=? AND e.ref_id=? ORDER BY e.id',
        ['monitor', $service])->fetchAll();
    expect(array_column($events, 'kind') === ['incident', 'repeat', 'recovery'], 'Incorrect notification sequence');
    expect(count(array_unique(array_column($events, 'receiver_id'))) === 1 && (int) $events[0]['receiver_id'] === $person, 'Incorrect route');
    $bill = dh_save_bill($db, 0, ['name' => $testName, 'due_on' => '2027-01-31', 'period_months' => '1'],);
    expect(dh_confirm_payment($db, $bill, '2027-01-31', null, $now)['next_due'] === '2027-02-28', 'Wrong renewal date');
    try {
        dh_confirm_payment($db, $bill, '2027-01-31', null, $now);
        throw new RuntimeException('Duplicate payment accepted');
    } catch (DomainException) {
        expect(true, '');
    }
    echo "MySQL: incidents, routing, duplicates, and renewals passed.\n";
} finally {
    if ($service !== null) {
        dh_query($db, "DELETE FROM dh_events WHERE category='monitor' AND ref_id=?", [$service]);
        dh_query($db, 'DELETE FROM dh_services WHERE id=?', [$service]);
    }
    if ($bill !== null) {
        dh_query($db, 'DELETE FROM dh_payments WHERE bill_id=?', [$bill]);
        dh_query($db, 'DELETE FROM dh_bills WHERE id=?', [$bill]);
    }
    if ($bot !== null) {
        dh_query($db, 'DELETE FROM dh_bots WHERE id=?', [$bot]);
    }
    if ($group !== null) {
        dh_query($db, 'DELETE FROM dh_groups WHERE id=?', [$group]);
    }
}

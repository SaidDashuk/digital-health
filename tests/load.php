<?php
declare(strict_types=1);

if (!getenv('DH_CONFIG')) {
    fwrite(STDERR, "Set DH_CONFIG to a disposable MySQL instance.\n");
    exit(1);
}
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/admin.php';
$cfg = dh_config();
$db = dh_db($cfg);
if ((int) dh_query($db, 'SELECT COUNT(*) FROM dh_services')->fetchColumn() !== 0) {
    throw new RuntimeException('Run only on an empty test database.');
}
$testIds = [];
try {
    for ($i = 1; $i <= 50; $i++) {
        $id = dh_save_service($db, 0, ['name' => 'Worker fixture ' . $i, 'enabled' => 1, 'heartbeat_minutes' => 5], 'Europe/Moscow');
        $testIds[] = $id;
        dh_query($db, 'UPDATE dh_services SET last_signal_at=? WHERE id=?', [time(), $id]);
    }
    $started = microtime(true);
    $tick = dh_tick($db, $cfg);
    $ready = dh_query($db, "SELECT COUNT(*) FROM dh_services WHERE state='ok'")->fetchColumn();
    if (($tick['probes'] ?? 0) !== 50 || (int) $ready !== 50 || microtime(true) - $started >= 60) {
        throw new RuntimeException('Fifty due heartbeat probes did not complete within one minute.');
    }
    printf("Worker handled 50 heartbeat probes in %.3f seconds.\n", microtime(true) - $started);
} finally {
    foreach ($testIds as $id) {
        dh_query($db, 'DELETE FROM dh_services WHERE id=?', [$id]);
    }
}

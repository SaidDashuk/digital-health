<?php
declare(strict_types=1);

function dh_run_probes(PDO $db, float $deadline): int
{
    $selectedAt = time();
    $services = dh_query($db, 'SELECT * FROM dh_services WHERE enabled=1 AND next_at<=? AND (maintenance_until IS NULL OR maintenance_until<=?) ORDER BY next_at,id LIMIT 50', [$selectedAt, $selectedAt])->fetchAll();
    $configs = $specs = [];
    foreach ($services as $service) {
        $id = (int) $service['id'];
        $cfg = $configs[$id] = dh_array($service['factors']);
        if (!empty($cfg['url'])) {
            $specs[] = ['id' => $id, 'url' => $cfg['url'], 'follow' => (bool) ($cfg['follow'] ?? false)];
        }
    }
    $http = dh_http_many($specs, min($deadline, microtime(true) + 34));
    $count = 0;
    foreach ($services as $service) {
        if (microtime(true) >= $deadline) {
            break;
        }
        $id = (int) $service['id'];
        $cfg = $configs[$id];
        if (!empty($cfg['url']) && !isset($http[$id])) {
            continue;
        }
        $report = dh_probe($db, $service, $cfg, $http[$id] ?? null);
        $count += (int) dh_store_probe($db, $service, $report, $selectedAt);
    }
    return $count;
}

function dh_store_probe(PDO $db, array $snapshot, array $report, int $now): bool
{
    return dh_tx($db, static function () use ($db, $snapshot, $report, $now): bool {
        $id = (int) $snapshot['id'];
        $service = dh_one($db, 'SELECT * FROM dh_services WHERE id=? FOR UPDATE', [$id]);
        if ($service === null || (int) $service['revision'] !== (int) $snapshot['revision'] || !(bool) $service['enabled']) {
            return false;
        }
        $step = dh_transition($service, $report['verdict'], $now);
        $override = $service['route_ids'] === null ? null : dh_array($service['route_ids']);
        $group = isset($service['group_id']) ? (int) $service['group_id'] : null;
        $summary = implode(' ', $report['errors']);
        if ($step['event'] === 'incident') {
            dh_query($db, 'INSERT INTO dh_incidents(service_id,started_at,confirmed_at,reason) VALUES (?,?,?,?)', [$id, $step['first_bad_at'], $now, $summary]);
            $incident = (int) $db->lastInsertId();
            dh_emit($db, 'incident:' . $incident, 'monitor', 'incident', $id, 'Сбой · ' . $service['name'], $summary, $now, $group, $override);
        } elseif (in_array($step['event'], ['recovery', 'repeat'], true)) {
            $incident = dh_one($db, 'SELECT id,started_at FROM dh_incidents WHERE service_id=? AND recovered_at IS NULL ORDER BY id DESC LIMIT 1', [$id]);
            if ($incident !== null) {
                $minutes = max(1, intdiv($now - (int) $incident['started_at'], 60));
                if ($step['event'] === 'recovery') {
                    dh_query($db, 'UPDATE dh_incidents SET recovered_at=? WHERE id=?', [$now, $incident['id']]);
                    dh_emit($db, 'recovery:' . $incident['id'], 'monitor', 'recovery', $id, 'Восстановлен · ' . $service['name'], 'Длительность сбоя ' . $minutes . ' мин.', $now, $group, $override);
                } else {
                    dh_emit($db, 'repeat:' . $incident['id'] . ':' . $now, 'monitor', 'repeat', $id, 'Сбой продолжается · ' . $service['name'], 'Прошло ' . $minutes . ' мин. ' . $summary, $now, $group, $override);
                }
            }
        }
        $warnings = implode(' ', $report['warnings']);
        $hash = $warnings === '' ? null : hash('sha256', $warnings);
        if ($hash !== null && $hash !== $service['warnings_hash']) {
            dh_emit($db, 'warning:' . $id . ':' . $now, 'monitor', 'warning', $id, 'Требует внимания · ' . $service['name'], $warnings, $now, $group, $override);
        }
        dh_query($db, 'UPDATE dh_services SET state=?,next_at=?,first_bad_at=?,last_notice_at=?,last_checked_at=?,last_report=?,warnings_hash=? WHERE id=?',
            [$step['state'], $step['next_at'], $step['first_bad_at'], $step['last_notice_at'], $now, dh_json($report), $hash, $id]);
        dh_query($db, 'INSERT INTO dh_probes(service_id,checked_at,result,latency_ms,summary) VALUES (?,?,?,?,?)', [$id, $now, $report['verdict'], $report['latency_ms'] ?? null, dh_json($report)]);
        return true;
    });
}

function dh_run_bills(PDO $db, string $zone, int $now): int
{
    $instant = new DateTimeImmutable('@' . $now);
    $local = $instant->setTimezone(new DateTimeZone($zone))->format('Y-m-d');
    $bills = dh_query($db, 'SELECT id FROM dh_bills WHERE closed=0 ORDER BY due_on,id')->fetchAll(PDO::FETCH_COLUMN);
    $count = 0;
    foreach ($bills as $id) {
        $count += (int) dh_tx($db, static function () use ($db, $id, $now, $instant, $local, $zone): bool {
            $bill = dh_one($db, 'SELECT * FROM dh_bills WHERE id=? FOR UPDATE', [$id]);
            if ($bill === null) {
                return false;
            }
            $bill['offsets'] = dh_array($bill['offsets']);
            $kind = dh_payment_notice($bill, $instant, $zone);
            if ($kind === null) {
                return false;
            }
            $service = isset($bill['service_id']) ? dh_one($db, 'SELECT group_id FROM dh_services WHERE id=?', [$bill['service_id']]) : null;
            $group = $bill['group_id'] ?? $service['group_id'] ?? null;
            $title = match ($kind) {
                'overdue' => 'Оплата просрочена',
                'due' => 'Оплата сегодня',
                default => 'Предстоит оплата',
            };
            $message = $bill['name'] . "\nСрок " . $bill['due_on'];
            if (isset($bill['amount'])) {
                $message .= "\n" . $bill['amount'] . ' ' . $bill['currency'];
            }
            if ($bill['href'] !== '') {
                $message .= "\n" . $bill['href'];
            }
            return dh_emit($db, 'bill:' . $id . ':' . $bill['due_on'] . ':' . $local, 'payment', $kind, (int) $id,
                $title . ' · ' . $bill['name'], $message, $now, $group === null ? null : (int) $group,
                $bill['route_ids'] === null ? null : dh_array($bill['route_ids']));
        });
    }
    return $count;
}

function dh_run_deliveries(PDO $db, array $settings, float $deadline): int
{
    $rows = dh_query($db, "SELECT d.*,e.title,e.message,e.category FROM dh_deliveries d JOIN dh_events e ON e.id=d.event_id WHERE d.state IN ('pending','retry') AND d.next_at<=? ORDER BY d.next_at,d.id LIMIT 40", [time()])->fetchAll();
    $count = 0;
    foreach ($rows as $row) {
        if (microtime(true) >= $deadline) {
            break;
        }
        try {
            if ($row['channel'] === 'bot') {
                $recipient = dh_one($db, 'SELECT r.address_type,r.address,b.provider,b.secret FROM dh_recipients r JOIN dh_bots b ON r.bot_id=b.id WHERE r.id=?', [$row['receiver_id']]);
                $result = $recipient === null ? null : dh_bot_request($recipient['provider'], dh_unseal($recipient['secret'], $settings['binary_key']),
                    dh_destination($recipient['provider'], $recipient['address_type'], $recipient['address']), $row['title'] . "\n" . $row['message'], $settings['max_ca'] ?? null);
            } else {
                $device = dh_one($db, 'SELECT push_platform,push_secret FROM dh_devices WHERE id=?', [$row['receiver_id']]);
                $result = empty($device['push_secret']) ? null : dh_push($device['push_platform'], dh_array(dh_unseal($device['push_secret'], $settings['binary_key'])), $settings, $row);
            }
        } catch (Throwable $error) {
            $result = ['state' => 'retry', 'detail' => 'Ошибка связи или настроек канала', 'delay' => 120];
        }
        $result ??= ['state' => 'failed', 'detail' => 'Получатель отключён', 'delay' => 0];
        $attempt = (int) $row['attempts'] + 1;
        $state = $result['state'];
        if ($state === 'retry' && $attempt >= 6) {
            $state = 'failed';
        }
        $delay = $state === 'retry' ? max((int) $result['delay'], 60 * (2 ** ($attempt - 1))) : 0;
        dh_query($db, 'UPDATE dh_deliveries SET state=?,attempts=?,next_at=?,detail=? WHERE id=?', [$state, $attempt, time() + $delay, $result['detail'], $row['id']]);
        $count++;
    }
    return $count;
}

function dh_tick(PDO $db, array $settings): array
{
    $lock = 'digitalhealth_' . substr(hash('sha256', $settings['dsn']), 0, 32);
    if ((int) dh_query($db, 'SELECT GET_LOCK(?,0)', [$lock])->fetchColumn() !== 1) {
        return ['busy' => true];
    }
    try {
        $start = microtime(true);
        dh_set($db, 'worker_started', (string) time());
        $bills = dh_run_bills($db, $settings['timezone'], time());
        $probes = dh_run_probes($db, $start + 44);
        $deliveries = dh_run_deliveries($db, $settings, $start + 54);
        $now = time();
        if ($now - (int) dh_setting($db, 'last_cleanup') > 86400) {
            dh_query($db, 'DELETE FROM dh_probes WHERE checked_at<?', [$now - 31 * 86400]);
            dh_query($db, 'DELETE FROM dh_events WHERE created_at<?', [$now - 90 * 86400]);
            dh_query($db, 'DELETE FROM dh_pairings WHERE expires_at<?', [$now]);
            dh_query($db, 'DELETE FROM dh_rate WHERE expires_at<?', [$now]);
            dh_set($db, 'last_cleanup', (string) $now);
        }
        dh_set($db, 'worker_finished', (string) $now);
        return compact('probes', 'bills', 'deliveries');
    } finally {
        dh_query($db, 'SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

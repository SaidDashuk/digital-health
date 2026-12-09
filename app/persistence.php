<?php
declare(strict_types=1);

function dh_query(PDO $db, string $sql, array $args = []): PDOStatement
{
    $stmt = $db->prepare($sql);
    $stmt->execute(array_values($args));
    return $stmt;
}

function dh_one(PDO $db, string $sql, array $args = []): ?array
{
    return dh_query($db, $sql, $args)->fetch() ?: null;
}

function dh_json(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

function dh_array(?string $value): array
{
    $decoded = $value === null ? null : json_decode($value, true);
    return is_array($decoded) ? $decoded : [];
}

function dh_tx(PDO $db, Closure $operation): mixed
{
    $db->beginTransaction();
    try {
        $result = $operation();
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function dh_setting(PDO $db, string $key): ?string
{
    $value = dh_query($db, 'SELECT value FROM dh_settings WHERE name=?', [$key])->fetchColumn();
    return $value === false ? null : (string) $value;
}

function dh_set(PDO $db, string $key, string $value): void
{
    dh_query($db, 'INSERT INTO dh_settings(name,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)', [$key, $value]);
}

function dh_rate(PDO $db, string $key, int $limit, int $seconds): bool
{
    $now = time();
    $bucket = hash('sha256', $key);
    return dh_tx($db, static function () use ($db, $bucket, $limit, $seconds, $now): bool {
        dh_query($db, 'INSERT INTO dh_rate(bucket,count_used,expires_at) VALUES (?,1,?) ON DUPLICATE KEY UPDATE count_used=IF(expires_at<=?,1,count_used+1), expires_at=IF(expires_at<=?,VALUES(expires_at),expires_at)', [$bucket, $now + $seconds, $now, $now]);
        return (int) dh_query($db, 'SELECT count_used FROM dh_rate WHERE bucket=?', [$bucket])->fetchColumn() <= $limit;
    });
}

function dh_cache_get(PDO $db, string $key, int $ttl, Closure $fetch): array
{
    $cached = dh_one($db, 'SELECT payload FROM dh_cache WHERE cache_key=? AND expires_at>?', [$key, time()]);
    if ($cached !== null) {
        return dh_array($cached['payload']);
    }
    $value = $fetch();
    dh_query($db, 'INSERT INTO dh_cache(cache_key,payload,expires_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload),expires_at=VALUES(expires_at)', [$key, dh_json($value), time() + ($value === [] ? min(1800, $ttl) : $ttl)]);
    return $value;
}

function dh_emit(PDO $db, string $key, string $category, string $kind, ?int $id, string $title, string $message, int $now, ?int $group = null, ?array $override = null, bool $push = true): bool
{
    $added = dh_query($db, 'INSERT IGNORE INTO dh_events(event_key,category,kind,ref_id,title,message,created_at) VALUES (?,?,?,?,?,?,?)', [$key, $category, $kind, $id, $title, $message, $now])->rowCount();
    if ($added !== 1) {
        return false;
    }
    $eventId = (int) $db->lastInsertId();
    $groupRow = $group !== null ? dh_one($db, 'SELECT monitor_ids,payment_ids FROM dh_groups WHERE id=?', [$group]) : null;
    $groupIds = dh_array($groupRow[$category === 'payment' ? 'payment_ids' : 'monitor_ids'] ?? null);
    foreach (dh_route_ids($override, $groupIds) as $recipient) {
        if (dh_one($db, 'SELECT id FROM dh_recipients WHERE id=?', [$recipient]) !== null) {
            dh_query($db, 'INSERT INTO dh_deliveries(event_id,channel,receiver_id,next_at) VALUES (?,?,?,?)', [$eventId, 'bot', $recipient, $now]);
        }
    }
    if ($push) {
        foreach (dh_query($db, 'SELECT id FROM dh_devices WHERE push_secret IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) as $deviceId) {
            dh_query($db, 'INSERT INTO dh_deliveries(event_id,channel,receiver_id,next_at) VALUES (?,?,?,?)', [$eventId, 'push', $deviceId, $now]);
        }
    }
    return true;
}

function dh_confirm_payment(PDO $db, int $id, string $expected, ?string $next, int $now): array
{
    return dh_tx($db, static function () use ($db, $id, $expected, $next, $now): array {
        $row = dh_one($db, 'SELECT * FROM dh_bills WHERE id=? FOR UPDATE', [$id]);
        if ($row === null || (bool) $row['closed'] || $row['due_on'] !== $expected) {
            throw new DomainException('Платёж изменился. Обновите данные перед подтверждением.');
        }
        $months = (int) $row['period_months'];
        $anchor = (int) $row['anchor_day'];
        $suggested = $months > 0 ? dh_next_due($expected, $months, $anchor) : null;
        $target = $next ?: $suggested;
        if ($months > 0 && ($target === null || !dh_valid_date($target) || $target <= $expected)) {
            throw new InvalidArgumentException('Следующая дата должна быть позже подтверждаемого срока.');
        }
        if ($target !== $suggested && $target !== null) {
            $anchor = (int) substr($target, 8, 2);
        }
        dh_query($db, 'INSERT INTO dh_payments(bill_id,name,due_on,paid_at,amount,currency) VALUES (?,?,?,?,?,?)', [$id, $row['name'], $expected, $now, $row['amount'], $row['currency']]);
        if ($months > 0) {
            dh_query($db, 'UPDATE dh_bills SET due_on=?,anchor_day=? WHERE id=?', [$target, $anchor, $id]);
        } else {
            dh_query($db, 'UPDATE dh_bills SET closed=1 WHERE id=?', [$id]);
        }
        return ['id' => $id, 'next_due' => $months > 0 ? $target : null];
    });
}

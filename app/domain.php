<?php
declare(strict_types=1);

function dh_transition(array $service, string $verdict, int $now): array
{
    $state = $service['state'];
    $first = isset($service['first_bad_at']) ? (int) $service['first_bad_at'] : null;
    $notice = isset($service['last_notice_at']) ? (int) $service['last_notice_at'] : null;
    $next = $now + (int) $service['interval_min'] * 60;
    $event = null;
    if ($verdict === 'ok') {
        $event = $state === 'down' ? 'recovery' : null;
        [$state, $first, $notice] = ['ok', null, null];
    } elseif ($verdict === 'fail') {
        if ($state === 'down') {
            if ($notice === null || $notice + (int) $service['repeat_min'] * 60 <= $now) {
                [$event, $notice] = ['repeat', $now];
            }
        } elseif ($state === 'verifying' && $first !== null && $first + 60 <= $now) {
            [$state, $event, $notice] = ['down', 'incident', $now];
        } else {
            $first ??= $now;
            $state = 'verifying';
            $next = $first + 60;
        }
    } elseif ($state === 'verifying') {
        $next = $now + 60;
    }
    return ['state' => $state, 'first_bad_at' => $first, 'last_notice_at' => $notice, 'next_at' => $next, 'event' => $event];
}

function dh_valid_date(string $date): bool
{
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) === 1
        && (int) $parts[1] >= 1970 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
}

function dh_next_due(string $date, int $months, int $anchor): string
{
    if (!dh_valid_date($date) || $months < 1 || $months > 120 || $anchor < 1 || $anchor > 31) {
        throw new InvalidArgumentException('Проверьте дату и период продления.');
    }
    $month = new DateTimeImmutable(substr($date, 0, 7) . '-01', new DateTimeZone('UTC'));
    $target = $month->modify('+' . $months . ' months');
    return $target->format('Y-m-') . str_pad((string) min($anchor, (int) $target->format('t')), 2, '0', STR_PAD_LEFT);
}

function dh_payment_notice(array $bill, DateTimeImmutable $instant, string $zone): ?string
{
    $local = $instant->setTimezone(new DateTimeZone($zone));
    if ((bool) $bill['closed'] || (int) $local->format('G') < (int) $bill['notice_hour']) {
        return null;
    }
    $today = new DateTimeImmutable($local->format('Y-m-d'), new DateTimeZone('UTC'));
    $due = new DateTimeImmutable($bill['due_on'], new DateTimeZone('UTC'));
    $days = (int) $today->diff($due)->format('%r%a');
    if ($days < 0) {
        return $bill['overdue_repeat'] ? 'overdue' : null;
    }
    return in_array($days, $bill['offsets'], true) ? ($days === 0 ? 'due' : 'upcoming') : null;
}

function dh_route_ids(?array $override, array $group): array
{
    $ids = array_map(static fn($id): int => filter_var($id, FILTER_VALIDATE_INT) ?: 0, $override ?? $group);
    return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
}

function dh_normalize_metrics(array $metrics): array
{
    $scope = $metrics['scope'] ?? 'host';
    if (!in_array($scope, ['host', 'account', 'process'], true)) {
        throw new InvalidArgumentException('Неизвестная область измерений.');
    }
    $result = ['scope' => $scope];
    $percent = static function (mixed $value): float {
        if ((!is_float($value) && !is_int($value)) || !is_finite((float) $value) || $value < 0 || $value > 100) {
            throw new InvalidArgumentException('Доля использованного ресурса должна быть от 0 до 100 %.');
        }
        return round((float) $value, 2);
    };
    foreach (['cpu', 'memory'] as $metric) {
        if (isset($metrics[$metric])) {
            $result[$metric] = $percent($metrics[$metric]);
        }
    }
    if (isset($metrics['disks'])) {
        if (!is_array($metrics['disks']) || count($metrics['disks']) > 12) {
            throw new InvalidArgumentException('Передайте до 12 показателей дисков.');
        }
        $result['disks'] = [];
        foreach ($metrics['disks'] as $name => $value) {
            if (preg_match('/^[\p{L}\p{N}_. -]{1,45}$/uD', (string) $name) !== 1) {
                throw new InvalidArgumentException('Укажите понятное короткое имя тома.');
            }
            $result['disks'][(string) $name] = $percent($value);
        }
    }
    return $result;
}

function dh_signal_checks(array $cfg, ?int $seen, array $metrics, int $now): array
{
    $errors = $warnings = [];
    $unknown = false;
    if ((int) ($cfg['heartbeat_minutes'] ?? 0) <= 0) {
        return compact('errors', 'warnings', 'unknown');
    }
    if ($seen === null || $seen + $cfg['heartbeat_minutes'] * 60 < $now) {
        $errors[] = 'Не получен сигнал в заданный интервал.';
        return compact('errors', 'warnings', 'unknown');
    }
    $disks = $metrics['disks'] ?? [];
    $value = ['cpu' => $metrics['cpu'] ?? null, 'memory' => $metrics['memory'] ?? null, 'disk' => $disks === [] ? null : max($disks)];
    foreach (['cpu' => 'CPU', 'memory' => 'Оперативная память', 'disk' => 'Диск'] as $key => $label) {
        $limit = (float) ($cfg[$key . '_max'] ?? 0);
        if ($limit > 0 && $value[$key] === null) {
            $unknown = true;
            $warnings[] = $label . ' недоступны для этого агента.';
        } elseif ($limit > 0 && $value[$key] >= $limit) {
            $errors[] = sprintf('%s %.1f %% превышает порог %.1f %%.', $label, $value[$key], $limit);
        }
    }
    return compact('errors', 'warnings', 'unknown');
}

function dh_seal(string $value, string $key): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce . sodium_crypto_secretbox($value, $nonce, $key));
}

function dh_unseal(string $value, string $key): string
{
    $bytes = base64_decode($value, true);
    $size = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
    if (!is_string($bytes) || strlen($bytes) < $size + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
        throw new RuntimeException('Защищённое значение повреждено.');
    }
    $text = sodium_crypto_secretbox_open(substr($bytes, $size), substr($bytes, 0, $size), $key);
    if ($text === false) {
        throw new RuntimeException('Ключ не соответствует настройкам.');
    }
    return $text;
}

<?php
declare(strict_types=1);

const DH_MIN_PASSWORD_CHARS = 6;

function dh_input(array $data, string $key, int $limit, bool $required = false): string
{
    $value = $data[$key] ?? '';
    if (!is_string($value) && !is_int($value)) {
        throw new InvalidArgumentException('Проверьте значения полей.');
    }
    $text = trim((string) $value);
    if (mb_strlen($text) > $limit || ($required && $text === '')) {
        throw new InvalidArgumentException('Заполните обязательные поля и проверьте длину текста.');
    }
    return $text;
}

function dh_choice_int(array $data, string $key, int $default, int $min, int $max): int
{
    $raw = $data[$key] ?? '';
    if ($raw === '' || $raw === null) {
        return $default;
    }
    $value = filter_var($raw, FILTER_VALIDATE_INT);
    if ($value === false || $value < $min || $value > $max) {
        throw new InvalidArgumentException('Число вне допустимого диапазона.');
    }
    return $value;
}

function dh_edit_row(PDO $db, string $table, int $id, array $values): int
{
    $cols = array_keys($values);
    if ($id === 0) {
        dh_query($db, 'INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . rtrim(str_repeat('?,', count($cols)), ',') . ')', array_values($values));
        return (int) $db->lastInsertId();
    }
    $changes = array_map(static fn(string $key): string => $key . '=?', $cols);
    dh_query($db, 'UPDATE ' . $table . ' SET ' . implode(',', $changes) . ' WHERE id=?', [...array_values($values), $id]);
    return $id;
}

function dh_optional_id(array $data, string $key): ?int
{
    return dh_choice_int($data, $key, 0, 0, PHP_INT_MAX) ?: null;
}

function dh_override(array $data): ?string
{
    return !empty($data['override']) ? dh_json(dh_route_ids(is_array($data['route_ids'] ?? '') ? $data['route_ids'] : [], [])) : null;
}

function dh_factors(array $data): array
{
    $cfg = [];
    $url = dh_input($data, 'url', 1800);
    if ($url !== '') {
        $cfg = [
            'url' => dh_parse_url($url)['url'],
            'code' => dh_choice_int($data, 'code', 200, 100, 599),
            'follow' => !empty($data['follow']),
            'latency_ms' => dh_choice_int($data, 'latency_ms', 0, 0, 25000),
            'expect_text' => dh_input($data, 'expect_text', 300),
            'absent_text' => dh_input($data, 'absent_text', 300),
            'json_path' => dh_input($data, 'json_path', 160),
            'tls_days' => dh_choice_int($data, 'tls_days', 0, 0, 365),
        ];
        if ($cfg['tls_days'] > 0 && !str_starts_with($cfg['url'], 'https://')) {
            throw new InvalidArgumentException('Для контроля TLS задайте URL на HTTPS.');
        }
        $final = dh_input($data, 'final_url', 1800);
        if ($final !== '') {
            $cfg['final_url'] = dh_parse_url($final)['url'];
            $cfg['follow'] = true;
        }
        if ($cfg['json_path'] !== '') {
            if (!preg_match('/^[\p{L}\p{N}_-]+(?:\.[\p{L}\p{N}_-]+)*$/uD', $cfg['json_path'])) {
                throw new InvalidArgumentException('Для JSON укажите путь через точку.');
            }
            try {
                $cfg['json_expected'] = json_decode(dh_input($data, 'json_expected', 450, true), true, 12, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new InvalidArgumentException('В ожидаемом значении JSON неверный формат.');
            }
        }
    }
    $dns = dh_input($data, 'dns_name', 253);
    if ($dns !== '') {
        $cfg['dns_name'] = dh_hostname($dns);
        if (filter_var($cfg['dns_name'], FILTER_VALIDATE_IP) !== false) {
            throw new InvalidArgumentException('Для DNS укажите имя.');
        }
        $cfg['dns_type'] = dh_input($data, 'dns_type', 5);
        if (!in_array($cfg['dns_type'], ['A', 'AAAA', 'CNAME', 'MX', 'NS', 'TXT'], true)) {
            throw new InvalidArgumentException('Тип DNS-записи не поддерживается.');
        }
        $cfg['dns_value'] = dh_input($data, 'dns_value', 255);
    }
    $tcp = dh_input($data, 'tcp_host', 253);
    if ($tcp !== '') {
        $cfg['tcp_host'] = dh_hostname($tcp);
        $cfg['tcp_port'] = dh_choice_int($data, 'tcp_port', 443, 1, 65535);
    }
    $domain = dh_input($data, 'domain', 253);
    if ($domain !== '') {
        $cfg['domain'] = dh_hostname($domain);
        if (filter_var($cfg['domain'], FILTER_VALIDATE_IP) !== false) {
            throw new InvalidArgumentException('Укажите зарегистрированное доменное имя.');
        }
        $cfg['domain_days'] = dh_choice_int($data, 'domain_days', 30, 1, 365);
    }
    $minutes = dh_choice_int($data, 'heartbeat_minutes', 0, 0, 43200);
    if ($minutes > 0) {
        $cfg['heartbeat_minutes'] = $minutes;
        foreach (['cpu_max', 'memory_max', 'disk_max'] as $field) {
            $cfg[$field] = dh_choice_int($data, $field, 0, 0, 100);
        }
    }
    if ($cfg === []) {
        throw new InvalidArgumentException('Добавьте хотя бы одну проверку.');
    }
    foreach (['registrar', 'hosting'] as $provider) {
        $name = dh_input($data, $provider . '_name', 120);
        $link = dh_input($data, $provider . '_url', 1450);
        if ($name !== '' || $link !== '') {
            $cfg['providers'][$provider] = ['name' => $name, 'url' => $link === '' ? '' : dh_parse_url($link)['url']];
        }
    }
    return $cfg;
}

function dh_checks_changed(string $previous, string $current): bool
{
    $before = dh_array($previous);
    $after = dh_array($current);
    unset($before['providers'], $after['providers']);
    return $before !== $after;
}

function dh_save_service(PDO $db, int $id, array $input, string $zone): int
{
    $at = dh_input($input, 'maintenance_until', 16);
    $when = null;
    if ($at !== '') {
        $local = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $at, new DateTimeZone($zone));
        if (!$local || $local->format('Y-m-d\TH:i') !== $at) {
            throw new InvalidArgumentException('Уточните дату окончания работ.');
        }
        $when = $local->getTimestamp();
    }
    $values = [
        'name' => dh_input($input, 'name', 120, true),
        'group_id' => dh_optional_id($input, 'group_id'),
        'route_ids' => dh_override($input),
        'factors' => dh_json(dh_factors($input)),
        'enabled' => empty($input['enabled']) ? 0 : 1,
        'maintenance_until' => $when,
        'interval_min' => dh_choice_int($input, 'interval_min', 5, 1, 1440),
        'repeat_min' => dh_choice_int($input, 'repeat_min', 180, 1, 10080),
        'next_at' => time(),
    ];
    return dh_tx($db, static function () use ($db, $id, $values): int {
        $previous = $id > 0 ? dh_one($db, 'SELECT id,factors,revision FROM dh_services WHERE id=? FOR UPDATE', [$id]) : null;
        if ($id > 0 && $previous === null) {
            throw new DomainException('Сервис уже удалён.');
        }
        if ($id === 0 && (int) dh_query($db, 'SELECT COUNT(*) FROM dh_services')->fetchColumn() >= 50) {
            throw new DomainException('В этой версии предусмотрено до 50 сервисов.');
        }
        $values['revision'] = $previous ? (int) $previous['revision'] + 1 : 1;
        if ($previous && dh_checks_changed($previous['factors'], $values['factors'])) {
            $values += ['state' => 'new', 'first_bad_at' => null, 'last_notice_at' => null, 'warnings_hash' => null, 'last_checked_at' => null, 'last_report' => null];
            dh_query($db, 'UPDATE dh_incidents SET recovered_at=? WHERE service_id=? AND recovered_at IS NULL', [time(), $id]);
        }
        return dh_edit_row($db, 'dh_services', $id, $values);
    });
}

function dh_save_bill(PDO $db, int $id, array $input): int
{
    $due = dh_input($input, 'due_on', 10, true);
    if (!dh_valid_date($due)) {
        throw new InvalidArgumentException('Проверьте дату продления.');
    }
    $href = dh_input($input, 'href', 1450);
    $amount = str_replace(',', '.', dh_input($input, 'amount', 18));
    $currency = strtoupper(dh_input($input, 'currency', 3));
    if ($amount !== '' && (preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $amount) !== 1 || preg_match('/^[A-Z]{3}$/D', $currency) !== 1)) {
        throw new InvalidArgumentException('Укажите сумму с двумя знаками и код валюты.');
    }
    $text = dh_input($input, 'offsets', 60);
    $offsets = $text === '' ? [] : preg_split('/[\s,]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
    if (count($offsets) > 15 || array_filter($offsets, static fn(string $value): bool => !ctype_digit($value) || (int) $value > 365)) {
        throw new InvalidArgumentException('Укажите до 15 сроков напоминаний в днях от 0 до 365.');
    }
    $previous = $id > 0 ? dh_one($db, 'SELECT due_on,anchor_day FROM dh_bills WHERE id=?', [$id]) : null;
    return dh_edit_row($db, 'dh_bills', $id, [
        'name' => dh_input($input, 'name', 120, true),
        'service_id' => dh_optional_id($input, 'service_id'),
        'group_id' => dh_optional_id($input, 'group_id'),
        'route_ids' => dh_override($input),
        'href' => $href === '' ? '' : dh_parse_url($href)['url'],
        'due_on' => $due,
        'amount' => $amount === '' ? null : $amount,
        'currency' => $amount === '' ? null : $currency,
        'period_months' => dh_choice_int($input, 'period_months', 0, 0, 120),
        'anchor_day' => ($previous['due_on'] ?? '') === $due ? (int) $previous['anchor_day'] : (int) substr($due, 8, 2),
        'offsets' => dh_json(array_values(array_unique(array_map('intval', $offsets)))),
        'notice_hour' => dh_choice_int($input, 'notice_hour', 10, 0, 23),
        'overdue_repeat' => empty($input['overdue_repeat']) ? 0 : 1,
        'notes' => dh_input($input, 'notes', 1500),
    ]);
}

function dh_password_hash(string $password): string
{
    if (strlen($password) > 72 || str_contains($password, chr(0)) || mb_strlen($password, 'UTF-8') < DH_MIN_PASSWORD_CHARS) {
        throw new InvalidArgumentException('Пароль должен содержать от ' . DH_MIN_PASSWORD_CHARS . ' символов и занимать до 72 байт.');
    }
    return password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
}

function dh_recheck(PDO $db, int $id): void
{
    $service = dh_one($db, 'SELECT enabled,maintenance_until FROM dh_services WHERE id=?', [$id]);
    if (!$service || !$service['enabled'] || (int) $service['maintenance_until'] > time()) {
        throw new DomainException('Включите мониторинг и завершите окно работ перед проверкой.');
    }
    dh_query($db, 'UPDATE dh_services SET next_at=LEAST(next_at,?) WHERE id=?', [time(), $id]);
}

function dh_admin(PDO $db, array $cfg, string $action, array $input): string
{
    $id = dh_optional_id($input, 'id') ?? 0;
    $tables = ['service' => 'dh_services', 'bill' => 'dh_bills', 'group' => 'dh_groups', 'recipient' => 'dh_recipients', 'bot' => 'dh_bots', 'device' => 'dh_devices'];
    if ($action === 'delete') {
        $kind = dh_input($input, 'kind', 10, true);
        if (!isset($tables[$kind]) || $id === 0) {
            throw new InvalidArgumentException('Запись не выбрана.');
        }
        dh_query($db, 'DELETE FROM ' . $tables[$kind] . ' WHERE id=?', [$id]);
        return 'Запись удалена.';
    }
    switch ($action) {
        case 'monitor':
            dh_save_service($db, $id, $input, $cfg['timezone']);
            return 'Проверки сохранены.';
        case 'bill':
            dh_save_bill($db, $id, $input);
            return 'Платёж сохранён.';
        case 'group':
            dh_edit_row($db, 'dh_groups', $id, [
                'name' => dh_input($input, 'name', 96, true),
                'monitor_ids' => dh_json(dh_route_ids(is_array($input['monitor_ids'] ?? '') ? $input['monitor_ids'] : [], [])),
                'payment_ids' => dh_json(dh_route_ids(is_array($input['payment_ids'] ?? '') ? $input['payment_ids'] : [], [])),
            ]);
            return 'Маршруты сохранены.';
        case 'bot':
            $provider = dh_input($input, 'provider', 12, true);
            $token = dh_input($input, 'token', 350, true);
            dh_bot_token($provider, $token);
            dh_edit_row($db, 'dh_bots', $id, ['provider' => $provider, 'name' => dh_input($input, 'name', 96, true), 'secret' => dh_seal($token, $cfg['binary_key'])]);
            return 'Токен сохранён. Для отправки добавьте получателя и нажмите «Отправить тест».';
        case 'recipient':
            $botId = dh_optional_id($input, 'bot_id');
            $bot = $botId === null ? null : dh_one($db, 'SELECT provider FROM dh_bots WHERE id=?', [$botId]);
            if ($bot === null) {
                throw new InvalidArgumentException('Сначала подключите бота.');
            }
            $type = dh_input($input, 'address_type', 8, true);
            $address = dh_input($input, 'address', 20, true);
            dh_destination($bot['provider'], $type, $address);
            dh_edit_row($db, 'dh_recipients', $id, ['bot_id' => $botId, 'name' => dh_input($input, 'name', 96, true), 'address_type' => $type, 'address' => $address]);
            return 'Получатель сохранён.';
        case 'bot-check':
            $bot = dh_one($db, 'SELECT provider,secret FROM dh_bots WHERE id=?', [$id]);
            if ($bot === null || !dh_rate($db, 'bot-check:' . $id, 5, 60)) {
                throw new DomainException('Проверка бота пока недоступна.');
            }
            $r = dh_bot_request($bot['provider'], dh_unseal($bot['secret'], $cfg['binary_key']), maxCa: $cfg['max_ca'] ?? null);
            if ($r['state'] !== 'sent') {
                throw new DomainException('Проверка токена не пройдена. ' . $r['detail'] . '.');
            }
            $count = (int) dh_query($db, 'SELECT COUNT(*) FROM dh_recipients WHERE bot_id=?', [$id])->fetchColumn();
            return 'Токен работает. Сообщение не отправлялось. ' . ($count === 0
                ? 'Добавьте получателя для этого бота.'
                : 'Для проверки доставки нажмите «Отправить тест» у нужного получателя.');
        case 'send-test':
            if (!dh_rate($db, 'send-test:' . $id, 3, 60) || !dh_one($db, 'SELECT id FROM dh_recipients WHERE id=?', [$id])) {
                throw new DomainException('Проверьте получателя и повторите позднее.');
            }
            dh_tx($db, static fn() => dh_emit($db, 'test:' . bin2hex(random_bytes(12)), 'system', 'test', null, 'Проверка Digital Health',
                'Этот адресат подключён к уведомлениям сервиса.', time(), override: [$id], push: false));
            return 'Тест в очереди. После следующего запуска планировщика обновите страницу и посмотрите результат в разделе «Доставка».';
        case 'recheck':
            dh_recheck($db, $id);
            return 'Проверка поставлена в очередь.';
        case 'paid':
            dh_confirm_payment($db, $id, dh_input($input, 'expected_due', 10, true), dh_input($input, 'next_due', 10), time());
            return 'Оплата подтверждена.';
        case 'agent-key':
            $token = bin2hex(random_bytes(32));
            if (!dh_query($db, 'UPDATE dh_services SET agent_hash=?,last_signal_at=NULL,metrics=NULL WHERE id=?', [hash('sha256', $token), $id])->rowCount()) {
                throw new DomainException('Сервис не найден.');
            }
            $_SESSION['agent_once'] = $token;
            return 'Ключ агента создан. Скопируйте его до ухода со страницы.';
        case 'agent-revoke':
            dh_query($db, 'UPDATE dh_services SET agent_hash=NULL,last_signal_at=NULL,metrics=NULL WHERE id=?', [$id]);
            return 'Ключ агента отозван.';
        case 'pair':
            if (!dh_rate($db, 'owner:pair-create', 10, 300)) {
                throw new DomainException('Подождите перед созданием кода.');
            }
            $code = (string) random_int(1_000_000_000, 9_999_999_999);
            dh_query($db, 'INSERT INTO dh_pairings(code_hash,expires_at,created_at) VALUES (?,?,?)', [hash_hmac('sha256', $code, $cfg['binary_key']), time() + 300, time()]);
            $_SESSION['pair_once'] = $code;
            return 'Код действителен пять минут и используется один раз.';
        case 'password':
            $old = dh_input($input, 'old_password', 72, true);
            $hash = dh_setting($db, 'owner_hash') ?? '';
            if (!password_verify($old, $hash)) {
                throw new InvalidArgumentException('Текущий пароль не подошёл.');
            }
            $new = $input['new_password'] ?? '';
            if (!is_string($new)) {
                throw new InvalidArgumentException('Проверьте новый пароль.');
            }
            $changed = dh_password_hash($new);
            dh_set($db, 'owner_hash', $changed);
            session_regenerate_id(true);
            $_SESSION['owner'] = hash('sha256', $changed);
            return 'Пароль изменён.';
        default:
            throw new InvalidArgumentException('Команда неизвестна.');
    }
}

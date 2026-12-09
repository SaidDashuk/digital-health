<?php
declare(strict_types=1);

$root = dirname(__DIR__);
foreach (['domain.php', 'probes.php', 'channels.php', 'admin.php'] as $module) {
    if (is_file($root . '/app/' . $module)) {
        require $root . '/app/' . $module;
    }
}

$tests = [];
function test(string $name, Closure $callback): void
{
    global $tests;
    $tests[$name] = $callback;
}
function equal(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function rejects(Closure $callback): void
{
    try {
        $callback();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('Expected validation error');
}

$baseline = ['state' => 'ok', 'first_bad_at' => null, 'last_notice_at' => null, 'interval_min' => 5, 'repeat_min' => 180];
test('Первая ошибка назначает перепроверку через минуту', static function () use ($baseline) {
    $step = dh_transition($baseline, 'fail', 1_000);
    equal(['verifying', 1_060, null], [$step['state'], $step['next_at'], $step['event']]);
});
test('Подтверждённый сбой открывает инцидент один раз', static function () use ($baseline) {
    $step = dh_transition(array_replace($baseline, ['state' => 'verifying', 'first_bad_at' => 1_000]), 'fail', 1_060);
    equal(['down', 1_000, 1_060, 1_360, 'incident'], [$step['state'], $step['first_bad_at'], $step['last_notice_at'], $step['next_at'], $step['event']]);
});
test('Ручная проверка раньше минуты не подтверждает сбой', static function () use ($baseline) {
    $step = dh_transition(array_replace($baseline, ['state' => 'verifying', 'first_bad_at' => 1_000]), 'fail', 1_020);
    equal(['verifying', 1_060, null], [$step['state'], $step['next_at'], $step['event']]);
});
test('Сбой проверяется в обычном ритме и повторяется только при наступлении срока', static function () use ($baseline) {
    $down = array_replace($baseline, ['state' => 'down', 'first_bad_at' => 1_000, 'last_notice_at' => 1_060]);
    $before = dh_transition($down, 'fail', 11_859);
    $at = dh_transition($down, 'fail', 11_860);
    equal([null, 11_859 + 300], [$before['event'], $before['next_at']]);
    equal(['repeat', 11_860], [$at['event'], $at['last_notice_at']]);
});
test('Восстановление закрывает только подтверждённый инцидент', static function () use ($baseline) {
    $down = dh_transition(array_replace($baseline, ['state' => 'down', 'first_bad_at' => 1_000]), 'ok', 1_300);
    $short = dh_transition(array_replace($baseline, ['state' => 'verifying', 'first_bad_at' => 1_000]), 'ok', 1_040);
    equal(['ok', 'recovery', null], [$down['state'], $down['event'], $down['first_bad_at']]);
    equal(['ok', null], [$short['state'], $short['event']]);
});
test('Неопределённый результат не закрывает сбой', static function () use ($baseline) {
    $step = dh_transition(array_replace($baseline, ['state' => 'down', 'first_bad_at' => 1_000, 'last_notice_at' => 1_060]), 'unknown', 1_360);
    equal(['down', null, 1_000], [$step['state'], $step['event'], $step['first_bad_at']]);
});
test('Продление сохраняет исходный день месяца', static function () {
    equal('2027-02-28', dh_next_due('2027-01-31', 1, 31));
    equal('2027-03-31', dh_next_due('2027-02-28', 1, 31));
    equal('2028-02-29', dh_next_due('2027-02-28', 12, 29));
});
test('Календарные даты валидируются строго', static function () {
    equal(true, dh_valid_date('2028-02-29'));
    equal(false, dh_valid_date('2027-02-29'));
    equal(false, dh_valid_date('2027-2-1'));
});
test('Расписание учитывает московский час, сроки и просрочку', static function () {
    $bill = ['due_on' => '2026-12-09', 'closed' => 0, 'offsets' => [7, 3, 1, 0], 'notice_hour' => 10, 'overdue_repeat' => true];
    equal(null, dh_payment_notice($bill, new DateTimeImmutable('2026-12-09T06:59:00+00:00'), 'Europe/Moscow'));
    equal('due', dh_payment_notice($bill, new DateTimeImmutable('2026-12-09T07:00:00+00:00'), 'Europe/Moscow'));
    equal('overdue', dh_payment_notice($bill, new DateTimeImmutable('2026-12-10T08:00:00+00:00'), 'Europe/Moscow'));
    equal(null, dh_payment_notice(array_replace($bill, ['closed' => 1]), new DateTimeImmutable('2026-12-10T08:00:00+00:00'), 'Europe/Moscow'));
});
test('Переопределение маршрута использует пустой список и исключает дубли', static function () {
    equal([2, 4], dh_route_ids(null, [2, '2', 4, -1]));
    equal([], dh_route_ids([], [1, 2]));
    equal([4, 5], dh_route_ids([4, '4', 5], [1, 2]));
});
test('Проверка адреса принимает только глобально маршрутизируемый IP', static function () {
    foreach (['127.0.0.1','10.7.3.1','169.254.2.1','0.0.0.0','100.64.2.1','192.0.2.5','198.18.0.6','224.1.2.3','::1','fc00::1','::ffff:127.0.0.1','2001:db8::2'] as $address) {
        equal(false, dh_public_ip($address));
    }
    equal(true, dh_public_ip('8.8.8.8'));
    equal(true, dh_public_ip('2606:4700:4700::1111'));
});
test('Валидация URL отклоняет локальные адреса, управляющие символы и учётные данные', static function () {
    foreach (['file:///tmp/test','https://localhost/','http://127.0.0.1','http://[::1]/','https://name:pass@example.org/','https://example.org\@example.net/','https://example.org/a' . chr(10), 'http://017700000001/'] as $url) {
        rejects(static fn() => dh_parse_url($url));
    }
    $parsed = dh_parse_url('https://EXAMPLE.org:8443/status?v=2');
    equal(['example.org', 8443, 'https://example.org:8443/status?v=2'], [$parsed['host'], $parsed['port'], $parsed['url']]);
});
test('Редиректы разрешают относительный путь и проверяют новое назначение', static function () {
    equal('https://example.org/ready?r=2', dh_redirect_url('https://example.org/folder/status', '../ready?r=2'));
    rejects(static fn() => dh_redirect_url('https://example.org/status', '//127.0.0.1/'));
    rejects(static fn() => dh_redirect_url('https://example.org/status', 'http://example.org/plain'));
});
test('Проверка HTTP сравнивает код, время, текст, JSON и конечный адрес', static function () {
    $config = ['code' => 200, 'latency_ms' => 300, 'expect_text' => 'готов', 'absent_text' => 'ошибка', 'json_path' => 'health.ready', 'json_expected' => true, 'final_url' => 'https://example.org/ready'];
    $result = ['url' => 'https://example.org/ready', 'code' => 200, 'ms' => 110, 'body' => '{"health":{"ready":true},"text":"готов"}', 'error' => null, 'truncated' => false];
    equal([], dh_http_checks($config, $result)['errors']);
    $bad = array_replace($result, ['body' => '{"health":{"ready":false},"text":"ошибка"}', 'ms' => 301, 'code' => 503]);
    equal(5, count(dh_http_checks($config, $bad)['errors']));
});
test('Отсутствие текста в усечённом теле нельзя подтвердить', static function () {
    $result = ['url' => 'https://example.org/', 'code' => 200, 'ms' => 110, 'body' => 'частичный ответ', 'error' => null, 'truncated' => true];
    equal(true, dh_http_checks(['code' => 200, 'absent_text' => 'ошибка'], $result)['unknown']);
});
test('Устаревший сигнал и превышение порога обнаруживаются, отсутствующие данные помечаются', static function () {
    $config = ['heartbeat_minutes' => 5, 'cpu_max' => 85, 'memory_max' => 80, 'disk_max' => 90];
    $result = dh_signal_checks($config, 900, ['cpu' => 87, 'memory' => 73, 'disks' => []], 1000);
    equal([1, 1, true], [count($result['errors']), count($result['warnings']), $result['unknown']]);
    equal(1, count(dh_signal_checks($config, 600, [], 1000)['errors']));
});
test('Агент не может передать метрики вне допустимых границ', static function () {
    equal(['scope' => 'account', 'memory' => 70.0, 'disks' => ['root' => 81.5]], dh_normalize_metrics(['scope' => 'account', 'memory' => 70, 'disks' => ['root' => 81.5]]));
    rejects(static fn() => dh_normalize_metrics(['cpu' => 101]));
});
test('Токены шифруются с проверкой подлинности', static function () {
    $key = random_bytes(32);
    $box = dh_seal('token-value', $key);
    equal(false, str_contains($box, 'token-value'));
    equal('token-value', dh_unseal($box, $key));
    try {
        dh_unseal($box, random_bytes(32));
    } catch (RuntimeException) {
        return;
    }
    throw new RuntimeException('Wrong key accepted');
});
test('Сопоставление адресата соответствует контракту каждого мессенджера', static function () {
    equal(['chat_id' => '-1234'], dh_destination('telegram', 'chat', '-1234'));
    equal(['user_id' => '501'], dh_destination('max', 'user', '501'));
    equal(['chat_id' => '502'], dh_destination('max', 'chat', '502'));
    rejects(static fn() => dh_destination('telegram', 'chat', '@someone'));
    rejects(static fn() => dh_destination('max', 'user', '-101'));
});
test('Класс ошибок доставки отличает 429 от окончательного отказа', static function () {
    equal('retry', dh_delivery_decision(429, false)['state']);
    equal('retry', dh_delivery_decision(503, false)['state']);
    equal('failed', dh_delivery_decision(403, false)['state']);
    equal('sent', dh_delivery_decision(200, true)['state']);
});
test('Принимается пароль из шести латинских символов', static function () {
    $password = 'a1B2c3';
    equal(true, password_verify($password, dh_password_hash($password)));
});
test('Принимается пароль из шести символов с кириллицей', static function () {
    $password = 'Шесть6';
    equal(true, password_verify($password, dh_password_hash($password)));
});
test('Пароли короче шести символов отклоняются независимо от числа байт', static function () {
    foreach (['a1B2c', 'Шесть', '🟢🟢🟢'] as $password) {
        rejects(static fn() => dh_password_hash($password));
    }
});

$failures = 0;
foreach ($tests as $name => $callback) {
    try {
        $callback();
        echo "PASS $name\n";
    } catch (Throwable $error) {
        fwrite(STDERR, "FAIL $name — {$error->getMessage()}\n");
        $failures++;
    }
}
echo count($tests) . " tests, $failures failed\n";
exit($failures > 0 ? 1 : 0);

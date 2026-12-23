<?php
declare(strict_types=1);

define('DH_WEB', true);
foreach (['domain', 'probes', 'persistence', 'web'] as $module) {
    require dirname(__DIR__) . '/app/' . $module . '.php';
}
function expect_provider(bool $ok, string $description): void
{
    if (!$ok) throw new RuntimeException($description);
    echo "OK " . $description . PHP_EOL;
}
$db = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE dh_services (id INTEGER PRIMARY KEY, name, group_id, route_ids, factors, enabled, maintenance_until,
    interval_min, repeat_min, next_at, revision, state DEFAULT 'ok', last_checked_at, first_bad_at, last_report, metrics, last_signal_at);
    CREATE TABLE dh_groups (id, name);
    CREATE TABLE dh_recipients (id, name);
    CREATE TABLE dh_bills (id INTEGER PRIMARY KEY, name, service_id INTEGER, due_on, href, amount, currency, period_months, anchor_day, closed,
        notes, group_id, offsets, notice_hour, route_ids, overdue_repeat);
    CREATE TABLE dh_settings (name, value);
    CREATE TABLE dh_events (id);
    CREATE TABLE dh_probes (id, service_id, result, checked_at, latency_ms);
    INSERT INTO dh_bills VALUES (7,'<Платёж>',1,'2027-01-04','https://example.org/bill',null,null,0,4,0,'',null,'[]',10,null,1)");
$base = ['name' => 'Проект', 'enabled' => 1, 'url' => 'https://example.org/health', 'tls_days' => 10];
$input = $base + ['hosting_name' => '<Пример>', 'hosting_url' => 'https://example.org/dashboard', 'registrar_name' => 'Домены'];
$id = dh_save_service($db, 0, $input, 'UTC');
$cfg = dh_factors($input);
expect_provider(!dh_checks_changed(dh_json(dh_factors($base)), dh_json($cfg)) &&
    dh_checks_changed(dh_json($cfg), dh_json(dh_factors(['code' => 201] + $base))), 'Изменение провайдера не сбрасывает мониторинг');
foreach (['file:///example', 'javascript:void(0)', 'https://user:pass@example.org'] as $bad) {
    try {
        dh_factors(['hosting_url' => $bad] + $input);
        throw new RuntimeException('Принята недопустимая ссылка');
    } catch (InvalidArgumentException) {}
}
$report = dh_probe($db, ['metrics' => null], $cfg, ['code' => 200, 'body' => '', 'error' => null, 'truncated' => false,
    'ms' => 42, 'url' => $base['url'], 'expiry' => strtotime('2027-01-03 22:00 UTC')]);
$report['domain_expiry'] = '2027-01-06';
dh_query($db, 'UPDATE dh_services SET last_report=? WHERE id=?', [dh_json($report), $id]);
$result = dh_overview($db, -1, 'Europe/Moscow');
$s = $result['services'][0];
expect_provider($s['hosting']['url'] === $input['hosting_url'] && $s['registrar']['url'] === '' &&
    !isset($s['factors']) && $result['payments'][0]['service_id'] === 1, 'Ссылки, связь платежа и скрытие проверок');
expect_provider($s['domain_expiry'] === '2027-01-06' && $s['tls_expiry'] === '2027-01-04', 'Сроки по календарю установки');
ob_start();
dh_service_page($db, ['timezone' => 'UTC'], 1);
$html = ob_get_clean();
expect_provider(str_contains($html, '&lt;Пример&gt;') && str_contains($html, 'page=bill&amp;id=7') &&
    str_contains($html, '&lt;Платёж&gt;') && str_contains($html, 'name="registrar_url"'), 'Поля, экранирование и связанная карточка');
$bill = ['name' => 'Пример', 'due_on' => '2027-01-04', 'service_id' => 1, 'href' => 'https://example.org/bill'];
$note = "Продление домена\n<Пример>";
dh_save_bill($db, 7, $bill + ['notes' => $note]);
$summary = dh_overview($db, -1, 'Europe/Moscow');
expect_provider($summary['payments'][0]['notes'] === $note, 'Сохранение примечания и передача в API');
ob_start();
dh_bill_page($db, 7);
dh_bill_list($summary['payments'], $summary['today'], false);
$html = ob_get_clean();
expect_provider(str_contains($html, 'Примечание (необязательно)') && substr_count($html, '&lt;Пример&gt;') === 2 &&
    !str_contains($html, '<Пример>'), 'Экранирование примечания в форме и в списке');
dh_save_bill($db, 7, $bill);
expect_provider(dh_overview($db, -1, 'Europe/Moscow')['payments'][0]['notes'] === '' && dh_bill_note([]) === '',
    'Очистка и отсутствие примечания');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['page' => 'service', 'id' => '5'];
expect_provider(dh_login_destination() === 'service&id=5', 'Выбор карточки до входа');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST['back'] = 'bill&id=7';
expect_provider(dh_login_destination() === 'bill&id=7', 'Переход к платежу после входа');
$_POST['back'] = 'https://example.org/';
expect_provider(dh_login_destination() === 'overview', 'Нельзя перейти на внешний сайт через форму входа');

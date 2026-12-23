<?php
declare(strict_types=1);

function dh_h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function dh_local_time(?int $timestamp, string $zone): string
{
    return $timestamp ? (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone($zone))->format('d.m.Y H:i') : '—';
}

function dh_url(string $page, ?int $id = null): string
{
    return dh_base() . 'index.php?page=' . rawurlencode($page) . ($id ? '&id=' . $id : '');
}

function dh_page_top(string $title, bool $landing = false): void
{
    $base = dh_h(dh_base());
    echo '<!doctype html><html lang="ru" data-theme="system"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . dh_h($title) . ' · Digital Health</title><meta name="theme-color" content="#0d6b58">';
    echo '<meta name="description" content="Мониторинг сайтов и серверов, напоминания об оплате подписок, доменов и хостинга.">';
    echo '<link rel="icon" href="' . $base . 'assets/icon-192.png"><link rel="apple-touch-icon" href="' . $base . 'assets/icon-192.png">';
    echo '<link rel="manifest" href="' . $base . 'manifest.json"><link rel="stylesheet" href="' . $base . 'assets/app.css">';
    echo '<script src="' . $base . 'assets/app.js" defer></script>';
    if ($landing && is_file(dirname(__DIR__) . '/analytics/head.php')) {
        require dirname(__DIR__) . '/analytics/head.php';
    }
    echo '</head><body>';
}

function dh_page_end(bool $landing = false): void
{
    if ($landing && is_file(dirname(__DIR__) . '/analytics/body.php')) {
        ob_start();
        require dirname(__DIR__) . '/analytics/body.php';
        $analytics = ob_get_clean();
        echo '<div class="site-counters">' . preg_replace('/\sstyle="[^"]*"/', '', $analytics) . '</div>';
    }
    echo '</body></html>';
}

function dh_brand(): string
{
    return '<a class="brand" href="' . dh_h(dh_base()) . '"><img src="' . dh_h(dh_base()) .
        'assets/icon-192.png" alt="" width="39" height="39"><span>Digital Health<small>Цифровое здоровье</small></span></a>';
}

function dh_theme(): string
{
    return '<button class="button plain theme" type="button" data-theme-toggle aria-label="Переключить тему" title="Сменить тему">◐</button>';
}

function dh_csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . dh_h($_SESSION['csrf'] ?? '') . '">';
}

function dh_form(string $action, string $back, ?int $id = null, string $class = 'form', bool $confirm = false): void
{
    echo '<form class="' . dh_h($class) . '" action="' . dh_h(dh_base()) . 'index.php" method="post"' . ($confirm ? ' data-confirm' : '') . '>';
    echo dh_csrf_field() . '<input type="hidden" name="action" value="' . dh_h($action) . '"><input type="hidden" name="back" value="' . dh_h($back) . '">';
    if ($id !== null) {
        echo '<input type="hidden" name="id" value="' . $id . '">';
    }
}

function dh_field(string $label, string $name, mixed $value = '', string $type = 'text', bool $required = false, string $attributes = ''): void
{
    echo '<label class="field"><span>' . dh_h($label) . '</span><input name="' . dh_h($name) . '" type="' . dh_h($type) . '" value="' .
        dh_h($value) . '"' . ($required ? ' required' : '') . ($attributes ? ' ' . $attributes : '') . '></label>';
}

function dh_check(string $label, string $name, bool $checked): void
{
    echo '<label class="check"><input type="checkbox" name="' . dh_h($name) . '" value="1"' . ($checked ? ' checked' : '') . '><span>' . dh_h($label) . '</span></label>';
}

function dh_pick(string $label, string $name, array $options, mixed $current = null): void
{
    echo '<label class="field"><span>' . dh_h($label) . '</span><select name="' . dh_h($name) . '">';
    foreach ($options as $key => $title) {
        echo '<option value="' . dh_h($key) . '"' . ((string) $key === (string) $current ? ' selected' : '') . '>' . dh_h($title) . '</option>';
    }
    echo '</select></label>';
}

function dh_multi(string $label, string $name, array $options, array $values): void
{
    echo '<fieldset class="choices"><legend>' . dh_h($label) . '</legend>';
    if (!$options) {
        echo '<span class="muted">Сначала добавьте получателя в разделе «Уведомления».</span>';
    }
    foreach ($options as $id => $title) {
        echo '<label class="check"><input type="checkbox" name="' . dh_h($name) . '[]" value="' . (int) $id . '"' .
            (in_array((int) $id, $values, true) ? ' checked' : '') . '><span>' . dh_h($title) . '</span></label>';
    }
    echo '</fieldset>';
}

function dh_submit(string $label, string $class = 'primary'): void
{
    echo '<button class="button ' . dh_h($class) . '" type="submit">' . dh_h($label) . '</button>';
}

function dh_small_action(string $action, string $page, int $id, string $title, ?string $kind = null): void
{
    dh_form($action, $page, $id, 'bare', $action === 'delete');
    if ($kind !== null) {
        echo '<input type="hidden" name="kind" value="' . dh_h($kind) . '">';
    }
    dh_submit($title, $action === 'delete' ? 'warning-button' : 'plain');
    echo '</form>';
}

function dh_pill(string $state): string
{
    $text = match ($state) {
        'ok' => 'ОК', 'verifying' => 'Перепроверка', 'down' => 'Ожидает восстановления',
        'paused' => 'Остановлен', 'maintenance' => 'Технические работы', 'warning' => 'Предупреждение',
        'pending' => 'В очереди', 'retry' => 'Повтор', 'sent' => 'Отправлено', 'failed' => 'Ошибка',
        default => 'Ожидает проверки',
    };
    return '<span class="pill ' . dh_h($state) . '"><span></span>' . $text . '</span>';
}

function dh_kpis(array $data): void
{
    $ok = $down = $warning = 0;
    foreach ($data['services'] as $service) {
        $ok += (int) ($service['state'] === 'ok');
        $down += (int) ($service['state'] === 'down');
        $warning += (int) ((bool) $service['warnings'] || $service['state'] === 'verifying');
    }
    $late = count(array_filter($data['payments'], static fn(array $row): bool => $row['overdue']));
    echo '<div class="kpis">';
    foreach ([[$ok, 'В порядке', 'ok'], [$down, 'Сбои', 'down'], [$warning, 'Предупреждения', 'warning'], [$late, 'Просрочки', 'late']] as [$value, $label, $class]) {
        echo '<div class="kpi ' . $class . '"><span>' . $label . '</span><strong>' . $value . '</strong></div>';
    }
    echo '</div>';
}

function dh_landing(): void
{
    dh_page_top('Мониторинг сервисов и продлений', true);
    $base = dh_h(dh_base());
    echo '<header class="topbar landing-width">' . dh_brand() . '<div class="toolbar"><a class="button plain github" href="https://github.com/SaidDashuk/digital-health">Исходный код</a>' . dh_theme() . '</div></header>';
    echo '<main class="landing-width"><section class="hero"><div class="hero-copy"><p class="overline">Мониторинг сервисов и продлений</p><h1>Сервисы под<br> наблюдением</h1>';
    echo '<p class="lead">Узнайте о сбое сайта или сервера. Продлите домен, хостинг и подписки вовремя.</p><div class="toolbar"><a class="button primary" href="' . dh_h(dh_url('login')) . '">Войти в кабинет <span aria-hidden="true">↗</span></a><button class="button plain" type="button" data-install-open>Установить</button></div></div>';
    echo '<div class="preview panel"><div class="preview-title"><span class="pulse-dot"></span><strong>Обзор сервисов</strong><span class="demo">Демонстрация</span></div>';
    dh_kpis(['services' => [['state' => 'ok', 'warnings' => []], ['state' => 'ok', 'warnings' => []], ['state' => 'down', 'warnings' => []], ['state' => 'verifying', 'warnings' => []]], 'payments' => []]);
    foreach ([['Сайт проекта', 'HTTPS · 136 мс', 'ok'], ['Хранилище', 'TCP · перепроверка через минуту', 'verifying'], ['Сервер рассылок', 'API · ошибка ответа', 'down']] as [$label, $detail, $state]) {
        echo '<div class="preview-row"><div><strong>' . $label . '</strong><small>' . $detail . '</small></div>' . dh_pill($state) . '</div>';
    }
    echo '</div></section>';
    echo '<section class="feature-grid" aria-label="Возможности"><article class="panel feature"><span aria-hidden="true">↗</span><h2>Доступность</h2><p>HTTP, DNS, TLS и сигналы серверов. История сбоев и восстановлений.</p></article>';
    echo '<article class="panel feature"><span aria-hidden="true">◷</span><h2>Продления</h2><p>Календарь платежей, напоминания до окончания и подтверждение оплаты.</p></article>';
    echo '<article class="panel feature"><span aria-hidden="true">●</span><h2>Уведомления</h2><p>Маршруты для команд, Telegram, MAX, установленные устройства и журнал доставки.</p></article></section>';
    echo '<dialog id="install-help"><h2>Установить Digital Health</h2><p>На Android откройте меню браузера и выберите «Установить приложение».</p><p>На iPhone в Safari нажмите «Поделиться», затем «На экран Домой». После входа разрешите уведомления в «Устройствах».</p>';
    echo '<p><a href="https://github.com/SaidDashuk/digital-health/releases">Сборки приложений</a></p><form method="dialog"><button class="button primary">Готово</button></form></dialog>';
    echo '</main><footer class="landing-width footer"><span>Digital Health · MIT</span><a href="https://github.com/SaidDashuk/digital-health">GitHub</a></footer>';
    dh_page_end(true);
}

function dh_login(?string $error, bool $ready): void
{
    dh_page_top('Вход');
    echo '<header class="topbar landing-width">' . dh_brand() . dh_theme() . '</header><main class="center"><div class="panel login"><p class="overline">Кабинет владельца</p><h1>Вход</h1>';
    if ($error) {
        echo '<p class="notice error" role="alert">' . dh_h($error) . '</p>';
    }
    if (!$ready) {
        echo '<p class="notice">Кабинет ожидает настройки владельца.</p>';
    }
    dh_form('login', dh_login_destination());
    dh_field('Пароль', 'password', '', 'password', true, 'autocomplete="current-password" maxlength="72"');
    dh_submit('Войти');
    echo '</form><a class="text-link" href="' . dh_h(dh_base()) . '">← На страницу проекта</a></div></main>';
    dh_page_end();
}

function dh_dashboard(PDO $db, array $cfg, string $page): void
{
    $items = ['overview' => 'Обзор', 'monitors' => 'Мониторинг', 'payments' => 'Платежи', 'calendar' => 'Календарь', 'groups' => 'Группы',
        'notifications' => 'Уведомления', 'devices' => 'Устройства', 'history' => 'История', 'settings' => 'Настройки'];
    $section = ['service' => 'monitors', 'bill' => 'payments', 'group' => 'groups'][$page] ?? $page;
    if (!isset($items[$section])) {
        $page = $section = 'overview';
    }
    $title = ['service' => 'Настройки сервиса', 'bill' => 'Настройки платежа', 'group' => 'Маршруты группы'][$page] ?? ($items[$section] ?? 'Обзор');
    dh_page_top($title);
    echo '<div class="workspace"><aside class="sidebar">' . dh_brand() . '<nav aria-label="Кабинет">';
    foreach ($items as $key => $label) {
        echo '<a href="' . dh_h(dh_url($key)) . '"' . ($key === $section ? ' aria-current="page"' : '') . '>' . dh_h($label) . '</a>';
    }
    echo '</nav><div class="sidebar-tail">Личный кабинет</div></aside><main class="content">';
    echo '<header class="heading"><div><p class="overline">Цифровое здоровье</p><h1>' . dh_h($title) . '</h1></div><div class="toolbar">' . dh_theme();
    dh_form('logout', 'overview', null, 'bare');
    dh_submit('Выйти', 'plain');
    echo '</form></div></header>';
    if (is_array($_SESSION['flash'] ?? null)) {
        [$class, $message] = $_SESSION['flash'];
        unset($_SESSION['flash']);
        echo '<p class="notice ' . dh_h($class) . '" role="status">' . dh_h($message) . '</p>';
    }
    $id = dh_optional_id($_GET, 'id') ?? 0;
    $overview = in_array($page, ['overview', 'monitors', 'payments', 'calendar'], true) ? dh_overview($db, -1, $cfg['timezone']) : null;
    switch ($page) {
        case 'service':
            dh_service_page($db, $cfg, $id);
            break;
        case 'bill':
            dh_bill_page($db, $id);
            break;
        case 'monitors':
            dh_service_list($overview['services'], $cfg['timezone'], true);
            break;
        case 'payments':
        case 'calendar':
            dh_bill_list($overview['payments'], $overview['today'], $page === 'calendar');
            break;
        case 'group':
        case 'groups':
            dh_groups_page($db, $page === 'group', $id);
            break;
        case 'notifications':
            dh_notifications_page($db, $cfg['timezone'], $id);
            break;
        case 'devices':
            dh_devices_page($db, $cfg);
            break;
        case 'history':
            dh_history_page($db, $cfg['timezone']);
            break;
        case 'settings':
            echo '<section class="panel section"><h2>Безопасность кабинета</h2><p class="muted">Часовой пояс ' . dh_h($cfg['timezone']) . '.</p>';
            dh_form('password', 'settings');
            dh_field('Текущий пароль', 'old_password', '', 'password', true, 'autocomplete="current-password" maxlength="72"');
            dh_field('Новый пароль (от ' . DH_MIN_PASSWORD_CHARS . ' символов)', 'new_password', '', 'password', true,
                'autocomplete="new-password" minlength="' . DH_MIN_PASSWORD_CHARS . '" maxlength="72"');
            dh_submit('Сменить пароль');
            echo '</form></section>';
            break;
        default:
            if (!$overview['worker_ok']) {
                echo '<p class="notice error">Нет свежего отчёта планировщика. Последний проход ' . dh_h(dh_local_time($overview['worker_at'], $cfg['timezone'])) . '.</p>';
            }
            dh_kpis($overview);
            $services = $overview['services'];
            usort($services, static fn(array $a, array $b): int => (['down' => 0, 'verifying' => 1, 'ok' => 2][$a['state']] ?? 3) <=> (['down' => 0, 'verifying' => 1, 'ok' => 2][$b['state']] ?? 3));
            echo '<div class="overview-columns">';
            dh_service_list(array_slice($services, 0, 6), $cfg['timezone'], false);
            dh_bill_list(array_slice($overview['payments'], 0, 5), $overview['today'], false, true);
            echo '</div>';
            $events = dh_query($db, 'SELECT title,message,created_at FROM dh_events ORDER BY id DESC LIMIT 5')->fetchAll();
            echo '<section class="panel section"><h2>Последние события</h2>';
            dh_events($events, $cfg['timezone']);
            echo '</section>';
    }
    echo '</main></div>';
    dh_page_end();
}

function dh_service_list(array $services, string $zone, bool $checks): void
{
    echo '<section class="panel section"><div class="section-head"><h2>Сервисы</h2><a class="button primary" href="' . dh_h(dh_url('service')) . '">Добавить</a></div>';
    if (!$services) {
        echo '<div class="empty"><strong>Сервисов пока нет</strong><p>Добавьте адрес сайта, сервера или задачу с регулярным сигналом.</p></div>';
    }
    foreach ($services as $service) {
        $id = (int) $service['id'];
        echo '<div class="listrow"><div><a class="row-title" href="' . dh_h(dh_url('service', $id)) . '">' . dh_h($service['name']) . '</a><small>' .
            dh_h(dh_local_time(isset($service['last_checked_at']) ? (int) $service['last_checked_at'] : null, $zone)) .
            (isset($service['latency_ms']) ? ' · ' . (int) $service['latency_ms'] . ' мс' : '') . '</small>';
        foreach (array_merge($service['errors'], $service['warnings']) as $issue) {
            echo '<small class="issue">' . dh_h($issue) . '</small>';
        }
        echo '</div><div class="row-side">' . dh_pill($service['state']);
        if ($checks && !in_array($service['state'], ['maintenance', 'paused'], true)) {
            dh_small_action('recheck', 'monitors', $id, 'Проверить');
        }
        echo '</div></div>';
    }
    echo '</section>';
}

function dh_service_page(PDO $db, array $settings, int $id): void
{
    $row = $id > 0 ? dh_one($db, 'SELECT * FROM dh_services WHERE id=?', [$id]) : [];
    if ($row === null) {
        echo '<p class="notice error">Сервис не найден.</p>';
        return;
    }
    $cfg = dh_array($row['factors'] ?? null);
    $groups = dh_query($db, 'SELECT id,name FROM dh_groups ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
    $people = dh_query($db, 'SELECT id,name FROM dh_recipients ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
    echo '<section class="panel section">';
    dh_form('monitor', 'service' . ($id ? '&id=' . $id : ''), $id);
    echo '<div class="form-grid">';
    dh_field('Название', 'name', $row['name'] ?? '', required: true, attributes: 'maxlength="120"');
    dh_pick('Группа', 'group_id', ['' => 'Без группы'] + $groups, $row['group_id'] ?? null);
    dh_field('Проверять каждые, мин', 'interval_min', $row['interval_min'] ?? 5, 'number', true, 'min="1" max="1440"');
    dh_field('Повторять уведомление, мин', 'repeat_min', $row['repeat_min'] ?? 180, 'number', true, 'min="1" max="10080"');
    $maintenance = !empty($row['maintenance_until']) ? (new DateTimeImmutable('@' . $row['maintenance_until']))->setTimezone(new DateTimeZone($settings['timezone']))->format('Y-m-d\TH:i') : '';
    dh_field('Технические работы до', 'maintenance_until', $maintenance, 'datetime-local');
    dh_check('Включить проверку', 'enabled', !isset($row['enabled']) || (bool) $row['enabled']);
    echo '</div><details class="factor" open><summary>Регистратор и хостинг</summary><div class="form-grid">';
    foreach (['registrar' => 'Регистратор домена', 'hosting' => 'Хостинг'] as $key => $label) {
        $provider = $cfg['providers'][$key] ?? [];
        dh_field($label, $key . '_name', $provider['name'] ?? '', attributes: 'maxlength="120"');
        dh_field($key === 'registrar' ? 'Сайт регистратора' : 'Сайт хостинга', $key . '_url', $provider['url'] ?? '',
            'url', false, 'maxlength="1450" placeholder="https://example.org/"');
    }
    echo '</div><p class="muted">Укажите адреса без паролей и ключей. Ссылки откроются по кнопкам в приложении Windows.</p></details>';
    echo '<details class="factor" open><summary>HTTP, текст, API и TLS</summary><div class="form-grid">';
    dh_field('URL проверки', 'url', $cfg['url'] ?? '', 'url', false, 'placeholder="https://example.org/health"');
    dh_field('Ожидаемый HTTP-код', 'code', $cfg['code'] ?? 200, 'number', false, 'min="100" max="599"');
    dh_field('Максимум времени ответа, мс', 'latency_ms', $cfg['latency_ms'] ?? '', 'number', false, 'min="0" max="25000"');
    dh_field('Предупреждение TLS за сколько дней', 'tls_days', $cfg['tls_days'] ?? '', 'number', false, 'min="0" max="365"');
    dh_field('Ожидаемый текст', 'expect_text', $cfg['expect_text'] ?? '');
    dh_field('Запрещённый текст', 'absent_text', $cfg['absent_text'] ?? '');
    dh_field('Путь JSON', 'json_path', $cfg['json_path'] ?? '', attributes: 'placeholder="health.ready"');
    dh_field('Ожидаемое значение в формате JSON', 'json_expected', array_key_exists('json_expected', $cfg) ? dh_json($cfg['json_expected']) : '', attributes: 'placeholder="true"');
    dh_field('Ожидаемый конечный URL', 'final_url', $cfg['final_url'] ?? '', 'url');
    dh_check('Следовать перенаправлениям', 'follow', !isset($cfg['follow']) || (bool) $cfg['follow']);
    echo '</div></details><details class="factor"' . (!empty($cfg['dns_name']) || !empty($cfg['tcp_host']) || !empty($cfg['domain']) ? ' open' : '') . '><summary>DNS, TCP и домен</summary><div class="form-grid">';
    dh_field('Имя для проверки DNS', 'dns_name', $cfg['dns_name'] ?? '');
    dh_pick('Тип записи', 'dns_type', array_combine(['A','AAAA','CNAME','MX','NS','TXT'], ['A','AAAA','CNAME','MX','NS','TXT']), $cfg['dns_type'] ?? 'A');
    dh_field('Ожидаемое значение DNS', 'dns_value', $cfg['dns_value'] ?? '');
    dh_field('Имя или IP для TCP', 'tcp_host', $cfg['tcp_host'] ?? '');
    dh_field('TCP-порт', 'tcp_port', $cfg['tcp_port'] ?? 443, 'number', false, 'min="1" max="65535"');
    dh_field('Зарегистрированный домен', 'domain', $cfg['domain'] ?? '');
    dh_field('Предупреждение о домене за сколько дней', 'domain_days', $cfg['domain_days'] ?? 30, 'number', false, 'min="1" max="365"');
    echo '</div></details><details class="factor"' . (!empty($cfg['heartbeat_minutes']) ? ' open' : '') . '><summary>Сигнал и ресурсы</summary><div class="form-grid">';
    dh_field('Ожидание сигнала, мин', 'heartbeat_minutes', $cfg['heartbeat_minutes'] ?? '', 'number', false, 'min="0"');
    dh_field('Порог CPU, %', 'cpu_max', $cfg['cpu_max'] ?? '', 'number', false, 'min="0" max="100"');
    dh_field('Порог RAM, %', 'memory_max', $cfg['memory_max'] ?? '', 'number', false, 'min="0" max="100"');
    dh_field('Порог диска, %', 'disk_max', $cfg['disk_max'] ?? '', 'number', false, 'min="0" max="100"');
    echo '</div></details><details class="factor"><summary>Получатели для этого сервиса</summary>';
    dh_check('Использовать отдельный список', 'override', isset($row['route_ids']));
    dh_multi('Получатели', 'route_ids', $people, dh_array($row['route_ids'] ?? null));
    echo '</details>';
    dh_submit('Сохранить сервис');
    echo '</form></section>';
    if ($id > 0) {
        $linked = dh_query($db, 'SELECT id,name,notes,due_on FROM dh_bills WHERE service_id=? AND closed=0 ORDER BY due_on,id', [$id])->fetchAll();
        echo '<section class="panel section"><h2>Связанные платежи</h2>';
        if (!$linked) {
            echo '<p class="muted">Выберите этот сервис в поле «Связанный сервис» в карточке платежа.</p>';
        }
        foreach ($linked as $bill) {
            echo '<div class="listrow"><a class="row-title" href="' . dh_h(dh_url('bill', (int) $bill['id'])) . '">' .
                dh_h($bill['name']) . '</a>' . dh_bill_note($bill) . '<time>' . dh_h($bill['due_on']) . '</time></div>';
        }
        echo '</section>';
        echo '<section class="panel section"><div class="section-head"><h2>Сигнал агента</h2><div class="toolbar">';
        dh_small_action('agent-key', 'service&id=' . $id, $id, empty($row['agent_hash']) ? 'Выпустить ключ' : 'Заменить ключ');
        if (!empty($row['agent_hash'])) {
            dh_small_action('agent-revoke', 'service&id=' . $id, $id, 'Отозвать');
        }
        echo '</div></div><p class="muted">Последний сигнал ' . dh_h(dh_local_time(isset($row['last_signal_at']) ? (int) $row['last_signal_at'] : null, $settings['timezone'])) . '.</p>';
        if (!empty($_SESSION['agent_once'])) {
            echo '<p>Ключ показывается один раз</p><code class="secret-once">' . dh_h($_SESSION['agent_once']) . '</code>';
            unset($_SESSION['agent_once']);
        }
        $metrics = dh_array($row['metrics'] ?? null);
        if ($metrics) {
            echo '<p class="muted">Область измерений ' . dh_h(['host' => 'узел', 'account' => 'аккаунт', 'process' => 'процесс PHP'][$metrics['scope']] ?? '—') . '.</p>';
            echo '<dl class="stats"><div><dt>CPU</dt><dd>' . dh_h(isset($metrics['cpu']) ? $metrics['cpu'] . ' %' : 'Недоступно') . '</dd></div><div><dt>RAM</dt><dd>' .
                dh_h(isset($metrics['memory']) ? $metrics['memory'] . ' %' : 'Недоступно') . '</dd></div>';
            foreach ($metrics['disks'] ?? [] as $name => $percent) {
                echo '<div><dt>' . dh_h($name) . '</dt><dd>' . dh_h($percent) . ' %</dd></div>';
            }
            echo '</dl>';
        }
        echo '</section>';
        dh_probe_history($db, $id, $settings['timezone']);
        echo '<div class="toolbar">';
        dh_small_action('delete', 'monitors', $id, 'Удалить сервис', 'service');
        echo '</div>';
    }
}

function dh_probe_history(PDO $db, int $id, string $zone): void
{
    $rollup = dh_one($db, "SELECT COALESCE(SUM(result='ok'),0) AS healthy,COALESCE(SUM(result IN ('ok','fail')),0) AS seen,ROUND(AVG(latency_ms)) AS average FROM dh_probes WHERE service_id=? AND checked_at>=?", [$id, time() - 30 * 86400]);
    $rows = dh_query($db, 'SELECT checked_at,result,latency_ms FROM dh_probes WHERE service_id=? ORDER BY id DESC LIMIT 28', [$id])->fetchAll();
    echo '<section class="panel section"><h2>Измерения за 30 дней</h2><dl class="stats"><div><dt>Доступность по проверкам</dt><dd>' .
        ($rollup['seen'] ? dh_h(number_format(100 * $rollup['healthy'] / $rollup['seen'], 1, ',', ' ') . ' %') : '—') .
        '</dd></div><div><dt>Среднее время ответа</dt><dd>' . (isset($rollup['average']) ? (int) $rollup['average'] . ' мс' : '—') . '</dd></div></dl>';
    if ($rows) {
        echo '<div class="measures" aria-label="Последние измерения">';
        foreach (array_reverse($rows) as $sample) {
            $line = dh_local_time((int) $sample['checked_at'], $zone) . ' · ' . ($sample['latency_ms'] ?? '—') . ' мс';
            echo '<meter class="' . dh_h($sample['result']) . '" min="0" max="5000" value="' . min(5000, max(200, (int) $sample['latency_ms'])) . '" title="' . dh_h($line) . '" aria-label="' . dh_h($line) . '"></meter>';
        }
        echo '</div>';
    }
    echo '</section>';
}

function dh_bill_note(array $bill): string
{
    $note = trim($bill['notes'] ?? '');
    return $note === '' ? '' : '<small class="muted">' . dh_h($note) . '</small>';
}

function dh_bill_list(array $bills, string $today, bool $calendar, bool $compact = false): void
{
    echo '<section class="panel section"><div class="section-head"><h2>' . ($calendar ? 'По датам' : 'Ближайшие платежи') . '</h2><a class="button primary" href="' . dh_h(dh_url('bill')) . '">Добавить</a></div>';
    if (!$bills) {
        echo '<div class="empty"><strong>Сроки пока не добавлены</strong><p>Запланируйте продление подписки, домена или хостинга.</p></div>';
    }
    $month = '';
    $sum = [];
    foreach ($bills as $row) {
        $id = (int) $row['id'];
        $due = $row['due_on'];
        if ($calendar && substr($due, 0, 7) !== $month) {
            $month = substr($due, 0, 7);
            echo '<h3 class="month">' . dh_h(substr($month, 5) . '.' . substr($month, 0, 4)) . '</h3>';
        }
        if ($row['currency'] && !$row['overdue']) {
            $sum[$row['currency']] = ($sum[$row['currency']] ?? 0.0) + (float) $row['amount'];
        }
        echo '<div class="listrow"><div><a class="row-title" href="' . dh_h(dh_url('bill', $id)) . '">' . dh_h($row['name']) . '</a>' . dh_bill_note($row) . '<small>' .
            dh_h($due) . (isset($row['amount']) ? ' · ' . dh_h($row['amount'] . ' ' . $row['currency']) : '') . '</small></div><div class="row-side">';
        if ($due <= $today) {
            echo '<span class="pill ' . ($due < $today ? 'down' : 'warning') . '"><span></span>' . ($due < $today ? 'Просрочен' : 'Сегодня') . '</span>';
        }
        if ($row['href']) {
            echo '<a class="text-link" href="' . dh_h($row['href']) . '" target="_blank" rel="noopener noreferrer">Оплатить ↗</a>';
        }
        if (!$compact) {
            echo '<details class="paid"><summary>Подтвердить оплату</summary>';
            dh_form('paid', $calendar ? 'calendar' : 'payments', $id);
            echo '<input type="hidden" name="expected_due" value="' . dh_h($due) . '">';
            if ($row['next_due']) {
                dh_field('Следующая дата', 'next_due', $row['next_due'], 'date', true);
            }
            dh_submit('Оплачено');
            echo '</form></details>';
        }
        echo '</div></div>';
    }
    if ($sum && !$compact) {
        echo '<p class="muted">Предстоящие расходы · ' . dh_h(implode(' · ', array_map(static fn(string $currency, float $amount): string =>
            number_format($amount, 2, ',', ' ') . ' ' . $currency, array_keys($sum), array_values($sum)))) . '</p>';
    }
    echo '</section>';
}

function dh_bill_page(PDO $db, int $id): void
{
    $row = $id ? dh_one($db, 'SELECT * FROM dh_bills WHERE id=?', [$id]) : [];
    if ($row === null) {
        echo '<p class="notice error">Платёж не найден.</p>';
        return;
    }
    $groups = dh_query($db, 'SELECT id,name FROM dh_groups ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
    $services = dh_query($db, 'SELECT id,name FROM dh_services ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
    $people = dh_query($db, 'SELECT id,name FROM dh_recipients ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
    echo '<section class="panel section">';
    dh_form('bill', 'bill' . ($id ? '&id=' . $id : ''), $id);
    echo '<div class="form-grid">';
    dh_field('Название', 'name', $row['name'] ?? '', required: true, attributes: 'maxlength="120"');
    dh_field('Ссылка на оплату', 'href', $row['href'] ?? '', 'url');
    dh_field('Дата оплаты', 'due_on', $row['due_on'] ?? '', 'date', true);
    dh_field('Период в месяцах, 0 для разового платежа', 'period_months', $row['period_months'] ?? 0, 'number', false, 'min="0" max="120"');
    dh_field('Сумма', 'amount', $row['amount'] ?? '', attributes: 'inputmode="decimal"');
    dh_field('Валюта', 'currency', $row['currency'] ?? 'RUB', attributes: 'maxlength="3"');
    dh_pick('Связанный сервис', 'service_id', ['' => 'Без сервиса'] + $services, $row['service_id'] ?? null);
    dh_pick('Группа', 'group_id', ['' => 'По сервису или без группы'] + $groups, $row['group_id'] ?? null);
    dh_field('Напомнить за столько дней', 'offsets', isset($row['offsets']) ? implode(', ', dh_array($row['offsets'])) : '7, 3, 1, 0');
    dh_field('Час отправки', 'notice_hour', $row['notice_hour'] ?? 10, 'number', true, 'min="0" max="23"');
    echo '</div><label class="field"><span>Примечание (необязательно)</span><textarea name="notes" maxlength="1500" placeholder="Например, продление домена или хостинг">' .
        dh_h($row['notes'] ?? '') . '</textarea><small>Видно в списке платежей и на подключённых устройствах. Не указывайте пароли и ключи.</small></label>';
    dh_check('Ежедневно сообщать о просрочке', 'overdue_repeat', !isset($row['overdue_repeat']) || (bool) $row['overdue_repeat']);
    echo '<details class="factor"><summary>Получатели напоминания</summary>';
    dh_check('Использовать отдельный список', 'override', isset($row['route_ids']));
    dh_multi('Получатели', 'route_ids', $people, dh_array($row['route_ids'] ?? null));
    echo '</details>';
    dh_submit('Сохранить платёж');
    echo '</form></section>';
    if ($id) {
        dh_small_action('delete', 'payments', $id, 'Удалить платёж', 'bill');
    }
}

function dh_groups_page(PDO $db, bool $edit, int $id): void
{
    $people = dh_query($db, 'SELECT id,name FROM dh_recipients ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
    echo '<section class="panel section">';
    if ($edit) {
        $row = $id ? dh_one($db, 'SELECT * FROM dh_groups WHERE id=?', [$id]) : [];
        if ($row === null) {
            echo '<p class="notice error">Группа не найдена.</p></section>';
            return;
        }
        dh_form('group', 'groups', $id);
        dh_field('Название группы', 'name', $row['name'] ?? '', required: true);
        dh_multi('Сбои и восстановления', 'monitor_ids', $people, dh_array($row['monitor_ids'] ?? null));
        dh_multi('Оплаты и продления', 'payment_ids', $people, dh_array($row['payment_ids'] ?? null));
        dh_submit('Сохранить группу');
        echo '</form>';
    } else {
        echo '<div class="section-head"><h2>Группы сервисов</h2><a class="button primary" href="' . dh_h(dh_url('group')) . '">Добавить</a></div>';
        foreach (dh_query($db, 'SELECT * FROM dh_groups ORDER BY name')->fetchAll() as $row) {
            $mon = dh_array($row['monitor_ids']);
            $pay = dh_array($row['payment_ids']);
            echo '<div class="listrow"><div><a class="row-title" href="' . dh_h(dh_url('group', (int) $row['id'])) . '">' . dh_h($row['name']) . '</a><small>Мониторинг · ' .
                dh_h(implode(', ', array_intersect_key($people, array_flip($mon))) ?: 'Без получателей') . '</small><small>Оплаты · ' .
                dh_h(implode(', ', array_intersect_key($people, array_flip($pay))) ?: 'Без получателей') . '</small></div>';
            dh_small_action('delete', 'groups', (int) $row['id'], 'Удалить', 'group');
            echo '</div>';
        }
    }
    echo '</section>';
}

function dh_notifications_page(PDO $db, string $zone, int $selectedBot = 0): void
{
    $bots = dh_query($db, 'SELECT id,name,provider FROM dh_bots ORDER BY name')->fetchAll();
    $recipients = dh_query($db, 'SELECT r.id,r.bot_id,r.name,r.address,b.name AS bot FROM dh_recipients r JOIN dh_bots b ON b.id=r.bot_id ORDER BY r.name')->fetchAll();
    $byBot = [];
    foreach ($recipients as $row) {
        $byBot[$row['bot_id']][] = $row;
    }
    echo '<div class="overview-columns"><section class="panel section"><h2>Боты</h2>';
    dh_form('bot', 'notifications');
    dh_field('Название', 'name', '', required: true);
    dh_pick('Мессенджер', 'provider', ['telegram' => 'Telegram', 'max' => 'MAX']);
    dh_field('Токен', 'token', '', 'password', true, 'autocomplete="off" maxlength="350"');
    dh_submit('Подключить бота');
    echo '</form>';
    foreach ($bots as $bot) {
        $botId = (int) $bot['id'];
        $targets = $byBot[$botId] ?? [];
        $summary = match (count($targets)) {
            0 => 'Нет получателей',
            1 => $targets[0]['name'],
            default => 'Получателей — ' . count($targets),
        };
        echo '<div class="listrow"><div><strong>' . dh_h($bot['name']) . '</strong><small>' . dh_h($bot['provider'] . ' · ' . $summary) . '</small></div><div class="row-side">';
        if (!$targets) {
            echo '<a class="button primary" href="' . dh_h(dh_url('notifications', $botId)) . '#recipients">Добавить получателя</a>';
        } elseif (count($targets) === 1) {
            dh_small_action('send-test', 'notifications', (int) $targets[0]['id'], 'Отправить тест');
        } else {
            echo '<a class="button plain" href="#bot-' . $botId . '">Выбрать получателя</a>';
        }
        dh_small_action('bot-check', 'notifications', $botId, 'Проверить токен');
        dh_small_action('delete', 'notifications', $botId, 'Удалить', 'bot');
        echo '</div></div>';
    }
    echo '</section><section class="panel section" id="recipients"><h2>Получатели</h2><p class="muted">Напишите боту или добавьте его в групповой чат. Для Telegram укажите ID чата. Для MAX выберите ID пользователя или чата. Затем нажмите «Отправить тест».</p>';
    if ($bots) {
        dh_form('recipient', 'notifications');
        dh_field('Имя или название чата', 'name', '', required: true);
        dh_pick('Бот', 'bot_id', array_column($bots, 'name', 'id'), $selectedBot);
        dh_pick('Назначение', 'address_type', ['chat' => 'ID чата', 'user' => 'ID пользователя MAX']);
        dh_field('Числовой ID', 'address', '', required: true);
        dh_submit('Добавить получателя');
        echo '</form>';
    }
    foreach ($byBot as $botId => $targets) {
        echo '<div id="bot-' . (int) $botId . '">';
        foreach ($targets as $row) {
            echo '<div class="listrow"><div><strong>' . dh_h($row['name']) . '</strong><small>' . dh_h($row['bot'] . ' · ' . $row['address']) . '</small></div><div class="row-side">';
            dh_small_action('send-test', 'notifications', (int) $row['id'], 'Отправить тест');
            dh_small_action('delete', 'notifications', (int) $row['id'], 'Удалить', 'recipient');
            echo '</div></div>';
        }
        echo '</div>';
    }
    echo '</section></div><section class="panel section"><h2>Доставка</h2>';
    foreach (dh_query($db, "SELECT d.*,e.title,e.created_at,b.provider,CASE WHEN d.channel='bot' THEN r.name ELSE v.label END AS receiver FROM dh_deliveries d JOIN dh_events e ON e.id=d.event_id LEFT JOIN dh_recipients r ON d.channel='bot' AND r.id=d.receiver_id LEFT JOIN dh_bots b ON b.id=r.bot_id LEFT JOIN dh_devices v ON d.channel='push' AND v.id=d.receiver_id ORDER BY d.id DESC LIMIT 80")->fetchAll() as $row) {
        echo '<div class="listrow"><div><strong>' . dh_h($row['title']) . '</strong><small>' . dh_local_time((int) $row['created_at'], $zone) . ' · ' .
            dh_h(($row['provider'] ?? $row['channel']) . ' · ' . ($row['receiver'] ?? 'Удалённый получатель') . ' · ' . ($row['detail'] ?? 'Готовится')) .
            ' · Попыток — ' . (int) $row['attempts'] . '</small></div>' . dh_pill($row['state']) . '</div>';
    }
    echo '</section>';
}

function dh_devices_page(PDO $db, array $settings): void
{
    echo '<div class="overview-columns"><section class="panel section"><h2>Подключить приложение</h2><p>Введите код в Windows, Android или iPhone. Код можно использовать один раз в течение пяти минут.</p>';
    dh_form('pair', 'devices');
    dh_submit('Создать код');
    echo '</form>';
    if (!empty($_SESSION['pair_once'])) {
        $code = (string) $_SESSION['pair_once'];
        unset($_SESSION['pair_once']);
        echo '<p class="pair-code">' . dh_h($code) . '</p>';
        if (class_exists(Endroid\QrCode\Writer\SvgWriter::class) && !empty($settings['public_url'])) {
            $value = 'digital-health://pair?' . http_build_query(['server' => $settings['public_url'], 'code' => $code]);
            $qr = Endroid\QrCode\QrCode::create($value)->setSize(240)->setMargin(12);
            $result = (new Endroid\QrCode\Writer\SvgWriter())->write($qr);
            echo '<img class="qr" alt="QR для подключения" width="240" height="240" src="' . dh_h($result->getDataUri()) . '">';
        }
    }
    echo '<div class="toolbar"><a class="text-link" href="https://github.com/SaidDashuk/digital-health/releases">Сборки приложений ↗</a></div></section>';
    echo '<section class="panel section"><h2>Web Push</h2>';
    if (empty($settings['vapid']['publicKey'])) {
        echo '<p class="muted">Web Push ожидает настройки ключей VAPID.</p>';
    } else {
        echo '<p>Разрешите уведомления для текущего браузера. На iPhone откройте приложение с экрана «Домой».</p><button type="button" class="button primary" data-push="' . dh_h($settings['vapid']['publicKey']) .
            '" data-csrf="' . dh_h($_SESSION['csrf']) . '">Включить уведомления</button><p role="status" data-push-status class="muted"></p>';
    }
    echo '</section></div><section class="panel section"><h2>Устройства</h2>';
    $devices = dh_query($db, 'SELECT id,label,platform,seen_at,push_platform FROM dh_devices ORDER BY created_at DESC')->fetchAll();
    if (!$devices) {
        echo '<p class="muted">Устройства ещё не подключены.</p>';
    }
    foreach ($devices as $row) {
        echo '<div class="listrow"><div><strong>' . dh_h($row['label']) . '</strong><small>' . dh_h($row['platform'] . ' · ' . dh_local_time(isset($row['seen_at']) ? (int) $row['seen_at'] : null, $settings['timezone'])) . '</small></div>';
        dh_small_action('delete', 'devices', (int) $row['id'], 'Отозвать доступ', 'device');
        echo '</div>';
    }
    echo '</section>';
}

function dh_events(array $rows, string $zone): void
{
    if (!$rows) {
        echo '<p class="muted">Событий пока нет.</p>';
    }
    foreach ($rows as $row) {
        echo '<div class="listrow"><div><strong>' . dh_h($row['title']) . '</strong><small>' . dh_h($row['message']) . '</small></div><time>' . dh_h(dh_local_time((int) $row['created_at'], $zone)) . '</time></div>';
    }
}

function dh_history_page(PDO $db, string $zone): void
{
    echo '<section class="panel section"><h2>Инциденты</h2>';
    foreach (dh_query($db, 'SELECT i.*,s.name FROM dh_incidents i JOIN dh_services s ON s.id=i.service_id ORDER BY i.id DESC LIMIT 60')->fetchAll() as $item) {
        echo '<div class="listrow"><div><strong>' . dh_h($item['name']) . '</strong><small>' . dh_h($item['reason']) . '</small></div><time>' .
            dh_h(dh_local_time((int) $item['started_at'], $zone) . ' → ' . dh_local_time(isset($item['recovered_at']) ? (int) $item['recovered_at'] : null, $zone)) . '</time></div>';
    }
    echo '</section><section class="panel section"><h2>Подтверждённые платежи</h2>';
    foreach (dh_query($db, 'SELECT * FROM dh_payments ORDER BY paid_at DESC LIMIT 80')->fetchAll() as $row) {
        echo '<div class="listrow"><div><strong>' . dh_h($row['name']) . '</strong><small>' . dh_h($row['due_on'] . ' · ' . ($row['amount'] ?? '') . ' ' . ($row['currency'] ?? '')) . '</small></div><time>' .
            dh_h(dh_local_time((int) $row['paid_at'], $zone)) . '</time></div>';
    }
    echo '</section><section class="panel section"><h2>События</h2>';
    dh_events(dh_query($db, 'SELECT title,message,created_at FROM dh_events ORDER BY id DESC LIMIT 80')->fetchAll(), $zone);
    echo '</section>';
}

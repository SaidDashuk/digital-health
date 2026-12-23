<?php
declare(strict_types=1);

if (!defined('DH_WEB')) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/admin.php';
require_once __DIR__ . '/views.php';

function dh_base(): string
{
    $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    return rtrim($dir, '/') . '/';
}

function dh_start_session(array $settings = []): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('DHOWNER');
    $local = in_array($_SERVER['SERVER_NAME'] ?? '', ['localhost', '127.0.0.1'], true) && PHP_SAPI === 'cli-server';
    session_start([
        'cookie_path' => dh_base(), 'cookie_secure' => !$local, 'cookie_httponly' => true,
        'cookie_samesite' => 'Strict', 'use_strict_mode' => true, 'use_only_cookies' => true,
        'gc_maxlifetime' => 3600 * 8, 'cache_limiter' => 'nocache',
    ]);
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function dh_owner(?PDO $db): bool
{
    if ($db === null || empty($_SESSION['owner'])) {
        return false;
    }
    $hash = dh_setting($db, 'owner_hash');
    if ($hash === null || !hash_equals(hash('sha256', $hash), $_SESSION['owner'])) {
        return false;
    }
    if ((int) ($_SESSION['seen'] ?? 0) < time() - 3600 * 8) {
        unset($_SESSION['owner']);
        return false;
    }
    $_SESSION['seen'] = time();
    return true;
}

function dh_csrf(?string $submitted): bool
{
    return isset($_SESSION['csrf']) && is_string($submitted) && hash_equals($_SESSION['csrf'], $submitted);
}

function dh_headers(bool $landing): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cache-Control: no-store');
    $analytics = $landing && is_file(dirname(__DIR__) . '/analytics/head.php');
    $extra = $analytics ? ' https://mc.yandex.ru https://www.googletagmanager.com' : '';
    $remote = $analytics ? ' https://mc.yandex.ru https://analytics.google.com https://*.google-analytics.com https://*.analytics.google.com https://www.googletagmanager.com' : '';
    $informer = $analytics ? ' https://informer.yandex.ru' : '';
    header("Content-Security-Policy: default-src 'self'; script-src 'self'$extra; style-src 'self'; img-src 'self' data:$remote$informer; connect-src 'self'$remote; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
}

function dh_reply(int $status, array $payload): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo dh_json($payload);
    exit;
}

function dh_problem(int $status, string $message): never
{
    dh_reply($status, ['success' => false, 'message' => $message]);
}

function dh_api_input(): array
{
    $stream = fopen('php://input', 'rb');
    $json = stream_get_contents($stream, 32769);
    fclose($stream);
    if ($json === false || strlen($json) > 32768) {
        dh_problem(413, 'Слишком большой запрос.');
    }
    if ($json === '') {
        return [];
    }
    try {
        $record = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        dh_problem(422, 'Проверьте формат JSON.');
    }
    if (!is_array($record)) {
        dh_problem(422, 'Требуется объект JSON.');
    }
    return $record;
}

function dh_bearer(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    return preg_match('/^Bearer ([a-f0-9]{64})$/iD', $header, $match) ? hash('sha256', $match[1]) : null;
}

function dh_client_address(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function dh_pair_device(PDO $db, array $settings, array $input): array
{
    if (!dh_rate($db, 'pair-ip:' . dh_client_address(), 12, 300) || !dh_rate($db, 'pair-all', 80, 300)) {
        dh_problem(429, 'Слишком много попыток подключения.');
    }
    $code = dh_input($input, 'code', 12, true);
    if (!preg_match('/^\d{10}$/D', $code)) {
        throw new InvalidArgumentException('В коде должно быть 10 цифр.');
    }
    $label = dh_input($input, 'label', 96, true);
    $platform = dh_input($input, 'platform', 12, true);
    if (!in_array($platform, ['windows', 'android', 'ios', 'web'], true)) {
        throw new InvalidArgumentException('Платформа неизвестна.');
    }
    $hash = hash_hmac('sha256', $code, $settings['binary_key']);
    return dh_tx($db, static function () use ($db, $hash, $label, $platform): array {
        $deleted = dh_query($db, 'DELETE FROM dh_pairings WHERE code_hash=? AND expires_at>=?', [$hash, time()])->rowCount();
        if ($deleted !== 1) {
            throw new DomainException('Код истёк или уже использован.');
        }
        $token = bin2hex(random_bytes(32));
        dh_query($db, 'INSERT INTO dh_devices(label,platform,token_hash,created_at,seen_at) VALUES (?,?,?,?,?)', [$label, $platform, hash('sha256', $token), time(), time()]);
        return ['token' => $token, 'device_id' => (int) $db->lastInsertId()];
    });
}

function dh_login_destination(): string
{
    $target = $_POST['back'] ?? null;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $page = $_GET['page'] ?? null;
        $id = $_GET['id'] ?? null;
        $target = is_string($page) && is_string($id) ? $page . '&id=' . $id : null;
    }
    return is_string($target) && preg_match('/^(service|bill)&id=[1-9][0-9]{0,17}$/D', $target) ? $target : 'overview';
}

function dh_overview(PDO $db, int $after, string $zone): array
{
    $today = (new DateTimeImmutable('now', new DateTimeZone($zone)))->format('Y-m-d');
    $services = dh_query($db, 'SELECT id,name,state,enabled,maintenance_until,last_checked_at,first_bad_at,last_report,group_id,factors FROM dh_services ORDER BY name,id')->fetchAll();
    foreach ($services as &$service) {
        $report = dh_array($service['last_report']);
        $providers = dh_array($service['factors'])['providers'] ?? [];
        unset($service['last_report'], $service['factors']);
        $service['registrar'] = $providers['registrar'] ?? null;
        $service['hosting'] = $providers['hosting'] ?? null;
        $service['domain_expiry'] = $report['domain_expiry'] ?? null;
        $service['tls_expiry'] = isset($report['tls_until'])
            ? (new DateTimeImmutable('@' . (int) $report['tls_until']))->setTimezone(new DateTimeZone($zone))->format('Y-m-d') : null;
        $service['warnings'] = $report['warnings'] ?? [];
        $service['errors'] = $report['errors'] ?? [];
        $service['latency_ms'] = $report['latency_ms'] ?? null;
        $service['state'] = !$service['enabled'] ? 'paused' : ((int) $service['maintenance_until'] > time() ? 'maintenance' : $service['state']);
    }
    unset($service);
    $payments = dh_query($db, 'SELECT id,name,notes,service_id,due_on,href,amount,currency,period_months,anchor_day FROM dh_bills WHERE closed=0 ORDER BY due_on,id')->fetchAll();
    foreach ($payments as &$payment) {
        $payment['overdue'] = $payment['due_on'] < $today;
        $payment['next_due'] = (int) $payment['period_months'] > 0 ? dh_next_due($payment['due_on'], (int) $payment['period_months'], (int) $payment['anchor_day']) : null;
    }
    unset($payment);
    $latest = (int) dh_query($db, 'SELECT COALESCE(MAX(id),0) FROM dh_events')->fetchColumn();
    $events = $after < 0 ? [] : dh_query($db, 'SELECT id,category,kind,ref_id,title,message,created_at FROM dh_events WHERE id>? ORDER BY id LIMIT 100', [$after])->fetchAll();
    $worker = (int) dh_setting($db, 'worker_finished');
    return ['services' => $services, 'payments' => $payments, 'events' => $events, 'latest_event' => $latest, 'server_time' => time(),
        'worker_at' => $worker ?: null, 'worker_ok' => $worker > time() - 180, 'today' => $today];
}

function dh_api(PDO $db, array $settings, string $route, string $method): never
{
    $route = str_starts_with($route, 'v1/') ? substr($route, 3) : $route;
    $hash = dh_bearer();
    if ($route === 'pair' || $route === 'signal') {
        if ($method !== 'POST') {
            dh_problem(405, 'Ожидается POST.');
        }
        if ($route === 'pair') {
            dh_reply(200, ['success' => true, 'data' => dh_pair_device($db, $settings, dh_api_input())]);
        }
        $service = $hash === null ? null : dh_one($db, 'SELECT id FROM dh_services WHERE agent_hash=?', [$hash]);
        if ($service === null) {
            dh_problem(401, 'Токен агента не подходит.');
        }
        if (!dh_rate($db, 'agent:' . $service['id'], 12, 60)) {
            dh_problem(429, 'Слишком много сигналов.');
        }
        $input = dh_api_input();
        if (isset($input['metrics']) && !is_array($input['metrics'])) {
            throw new InvalidArgumentException('Метрики передаются объектом.');
        }
        $normalized = dh_normalize_metrics($input['metrics'] ?? []);
        $now = time();
        dh_query($db, 'UPDATE dh_services SET last_signal_at=?,metrics=? WHERE id=? AND agent_hash=?', [$now, dh_json($normalized), $service['id'], $hash]);
        dh_reply(200, ['success' => true, 'data' => ['received_at' => $now]]);
    }
    $device = $hash === null ? null : dh_one($db, 'SELECT id,seen_at,platform FROM dh_devices WHERE token_hash=?', [$hash]);
    $owner = false;
    if ($device === null) {
        if ($hash !== null) {
            dh_problem(401, 'Подключите устройство.');
        }
        dh_start_session($settings);
        $owner = dh_owner($db);
        if (!$owner) {
            dh_problem(401, 'Войдите в кабинет.');
        }
    } elseif ((int) $device['seen_at'] < time() - 90) {
        dh_query($db, 'UPDATE dh_devices SET seen_at=? WHERE id=? AND token_hash=?', [time(), $device['id'], $hash]);
    }
    if ($route === 'overview' && $method === 'GET') {
        $after = dh_choice_int($_GET, 'after', -1, -1, PHP_INT_MAX);
        dh_reply(200, ['success' => true, 'data' => dh_overview($db, $after, $settings['timezone'])]);
    }
    if ($route === 'client-config' && $method === 'GET') {
        $firebase = ($device['platform'] ?? '') === 'android' && !empty($settings['fcm']) ? ($settings['firebase_client'] ?? []) : [];
        $settingsPublic = array_intersect_key($firebase, array_flip(['app_id', 'api_key', 'project_id', 'sender_id']));
        dh_reply(200, ['success' => true, 'data' => ['firebase' => (object) $settingsPublic, 'apns' => !empty($settings['apns'])]]);
    }
    if ($method !== 'POST') {
        dh_problem(405, 'Ожидается POST.');
    }
    if ($owner && !dh_csrf($_SERVER['HTTP_X_DH_CSRF'] ?? null)) {
        dh_problem(403, 'Обновите страницу перед действием.');
    }
    if (!dh_rate($db, 'client-action:' . ($device['id'] ?? 'owner'), 30, 60)) {
        dh_problem(429, 'Повторите через минуту.');
    }
    $input = dh_api_input();
    $result = [];
    if ($route === 'recheck') {
        dh_recheck($db, dh_choice_int($input, 'id', 0, 1, PHP_INT_MAX));
    } elseif ($route === 'paid') {
        $result = dh_confirm_payment($db, dh_choice_int($input, 'id', 0, 1, PHP_INT_MAX), dh_input($input, 'expected_due', 10, true), dh_input($input, 'next_due', 10), time());
    } elseif ($route === 'push') {
        $platform = dh_input($input, 'push_platform', 8, true);
        $allowed = match ($device['platform'] ?? 'web') { 'android' => 'fcm', 'ios' => 'apns', 'web' => 'web', default => '' };
        if ($platform !== $allowed || empty($settings[$platform === 'web' ? 'vapid' : $platform])) {
            throw new InvalidArgumentException('На установке этот канал не настроен.');
        }
        $push = dh_push_options($platform, $input);
        $secret = dh_seal(dh_json($push), $settings['binary_key']);
        $identity = hash('sha256', $push['endpoint'] ?? $push['token']);
        dh_tx($db, static function () use ($db, $owner, $device, $platform, $identity, $secret): void {
            if ($owner) {
                dh_query($db, 'INSERT INTO dh_devices(label,platform,token_hash,push_platform,push_secret,push_identity,created_at,seen_at)
                    VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE push_secret=VALUES(push_secret),seen_at=VALUES(seen_at)',
                    ['Браузер · Web Push', 'web', hash('sha256', random_bytes(32)), $platform, $secret, $identity, time(), time()]);
            } else {
                dh_query($db, 'UPDATE dh_devices SET push_platform=NULL,push_secret=NULL,push_identity=NULL WHERE push_identity=? AND id<>?', [$identity, $device['id']]);
                dh_query($db, 'UPDATE dh_devices SET push_platform=?,push_secret=?,push_identity=? WHERE id=?', [$platform, $secret, $identity, $device['id']]);
            }
        });
    } elseif ($route === 'disconnect' && $device !== null) {
        dh_query($db, 'DELETE FROM dh_devices WHERE id=? AND token_hash=?', [$device['id'], $hash]);
    } else {
        dh_problem(404, 'Маршрут не найден.');
    }
    dh_reply(200, ['success' => true, 'data' => $result]);
}

function dh_web(): void
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $page = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'landing';
    $api = is_string($_GET['api'] ?? null) ? $_GET['api'] : null;
    dh_headers($page === 'landing' && $api === null && $method === 'GET');
    if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
        dh_problem(405, 'Метод не поддерживается.');
    }
    if ($api === null && in_array($method, ['GET', 'HEAD'], true) && $page === 'landing') {
        dh_landing();
        return;
    }
    try {
        $settings = dh_config();
        $db = $settings === null ? null : dh_db($settings);
        if ($api !== null) {
            if ($db === null) {
                dh_problem($api === 'overview' ? 401 : 503, 'Кабинет ещё не настроен.');
            }
            dh_api($db, $settings, $api, $method);
        }
        dh_start_session($settings ?? []);
        $owner = dh_owner($db);
        if ($method === 'POST') {
            $action = dh_input($_POST, 'action', 40, true);
            if (!dh_csrf(is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : null)) {
                http_response_code(403);
                dh_login('Обновите страницу перед действием.', $db !== null);
                return;
            }
            if ($action === 'login') {
                if ($db === null) {
                    dh_login('Кабинет ожидает настройки владельца.', false);
                    return;
                }
                if (!dh_rate($db, 'login-ip:' . dh_client_address(), 8, 600) || !dh_rate($db, 'login-all', 100, 600)) {
                    http_response_code(429);
                    dh_login('Слишком много попыток. Повторите позднее.', true);
                    return;
                }
                $hash = dh_setting($db, 'owner_hash');
                $password = $_POST['password'] ?? null;
                if ($hash === null || !is_string($password) || strlen($password) > 72 || !password_verify($password, $hash)) {
                    http_response_code(401);
                    dh_login('Пароль не подошёл.', $hash !== null);
                    return;
                }
                session_regenerate_id(true);
                $_SESSION = ['owner' => hash('sha256', $hash), 'seen' => time(), 'csrf' => bin2hex(random_bytes(32))];
                header('Location: ' . dh_base() . 'index.php?page=' . dh_login_destination(), true, 303);
                return;
            }
            if (!$owner || $db === null) {
                http_response_code(401);
                dh_login('Войдите в кабинет.', $db !== null);
                return;
            }
            if ($action === 'logout') {
                $_SESSION = [];
                session_destroy();
                header('Location: ' . dh_base(), true, 303);
                return;
            }
            $back = dh_input($_POST, 'back', 100);
            if (preg_match('/^[a-z]+(?:&id=\d+)?$/D', $back) !== 1) {
                $back = 'overview';
            }
            try {
                $_SESSION['flash'] = ['ok', dh_admin($db, $settings, $action, $_POST)];
            } catch (InvalidArgumentException | DomainException $error) {
                $_SESSION['flash'] = ['error', $error->getMessage()];
            } catch (PDOException $error) {
                $_SESSION['flash'] = ['error', 'Данные сохранить не удалось. Проверьте, есть ли связанная запись.'];
            }
            header('Location: ' . dh_base() . 'index.php?page=' . $back, true, 303);
            return;
        }
        if (!$owner || $db === null) {
            dh_login(null, $db !== null && dh_setting($db, 'owner_hash') !== null);
            return;
        }
        if ($page === 'login') {
            header('Location: ' . dh_base() . 'index.php?page=overview', true, 302);
            return;
        }
        dh_dashboard($db, $settings, $page);
    } catch (InvalidArgumentException | DomainException $error) {
        if ($api !== null) {
            dh_problem($error instanceof DomainException ? 409 : 422, $error->getMessage());
        }
        http_response_code(422);
        dh_login($error->getMessage(), true);
    } catch (Throwable $error) {
        error_log('Digital Health: web request failed [' . get_class($error) . ']');
        if ($api !== null) {
            dh_problem(503, 'Кабинет временно недоступен.');
        }
        http_response_code(503);
        dh_login('Кабинет временно недоступен.', false);
    }
}

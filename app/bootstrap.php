<?php
declare(strict_types=1);

foreach (['domain', 'persistence', 'probes', 'channels', 'worker'] as $module) {
    require_once __DIR__ . '/' . $module . '.php';
}
$vendor = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($vendor)) {
    $vendor = __DIR__ . '/vendor/autoload.php';
}
if (!is_file($vendor)) {
    $vendor = dirname(dh_config_path()) . '/vendor/autoload.php';
}
if (is_file($vendor)) {
    require_once $vendor;
}

function dh_config_path(): string
{
    $override = getenv('DH_CONFIG');
    if ($override !== false && $override !== '') {
        return $override;
    }
    if (basename(dirname(__DIR__)) === 'system') {
        return dirname(__DIR__, 4) . '/digitalhealth-private/settings.php';
    }
    return dirname(__DIR__) . '/local/settings.php';
}

function dh_config(): ?array
{
    $path = dh_config_path();
    if (!is_file($path)) {
        return null;
    }
    $values = require $path;
    if (!is_array($values)) {
        throw new RuntimeException('Настройки установки повреждены.');
    }
    if (!empty($values['caid_db']) && basename(dirname(__DIR__)) === 'system') {
        require dirname(__DIR__) . '/config.php';
        $values['dsn'] = 'mysql:host=' . $mysql_server . ';dbname=' . $mysql_database . ';charset=utf8mb4';
        $values['user'] = $mysql_user;
        $values['password'] = $mysql_password;
    }
    $key = base64_decode((string) ($values['key'] ?? ''), true);
    if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES || empty($values['dsn'])) {
        throw new RuntimeException('Проверьте реквизиты установки.');
    }
    $values['binary_key'] = $key;
    $values['timezone'] ??= 'Europe/Moscow';
    new DateTimeZone($values['timezone']);
    return $values;
}

function dh_db(array $settings): PDO
{
    return new PDO($settings['dsn'], $settings['user'] ?? '', $settings['password'] ?? '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

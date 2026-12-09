<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/admin.php';

function dh_cli_write_settings(array $config): void
{
    $file = dh_config_path();
    $directory = dirname($file);
    if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
        throw new RuntimeException('Создать закрытую папку не удалось.');
    }
    $temp = tempnam($directory, 'settings-');
    if ($temp === false) {
        throw new RuntimeException('Создать конфиг не удалось.');
    }
    try {
        chmod($temp, 0600);
        if (file_put_contents($temp, "<?php\nreturn " . var_export($config, true) . ";\n") === false || !rename($temp, $file)) {
            throw new RuntimeException('Записать закрытый конфиг не удалось.');
        }
    } finally {
        if (is_file($temp)) {
            unlink($temp);
        }
    }
}

try {
    $command = $argv[1] ?? 'help';
    if ($command === 'provision-caid') {
        if (basename(dirname(__DIR__)) !== 'system') {
            throw new RuntimeException('Профиль доступен в серверной установке caid.ru.');
        }
        if (is_file(dh_config_path())) {
            echo "Config already present\n";
            exit;
        }
        $new = [
            'caid_db' => true,
            'key' => base64_encode(random_bytes(32)),
            'public_url' => 'https://caid.ru/digitalhealth/',
            'timezone' => 'Europe/Moscow',
        ];
        dh_cli_write_settings($new);
        echo "Private configuration created\n";
        exit;
    }
    if ($command === 'help') {
        echo "Usage: php app/run.php migrate [--stdin] | init-owner | reset-password | vapid | tick | status\n";
        exit;
    }
    $settings = dh_config();
    if ($settings === null) {
        throw new RuntimeException('Сначала создайте закрытый конфиг установки.');
    }
    $db = dh_db($settings);
    if ($command === 'migrate') {
        $path = ($argv[2] ?? '') === '--stdin' ? 'php://stdin' : dirname(__DIR__) . '/sql/001_initial.sql';
        $schema = file_get_contents($path);
        if (!is_string($schema) || trim($schema) === '') {
            throw new RuntimeException('SQL-миграция не найдена.');
        }
        foreach (preg_split('/;\s*(?:\r?\n|$)/', $schema, -1, PREG_SPLIT_NO_EMPTY) as $sql) {
            $db->exec($sql);
        }
        echo 'Schema version ' . dh_setting($db, 'schema_version') . "\n";
    } elseif (in_array($command, ['init-owner', 'reset-password'], true)) {
        if ($command === 'init-owner' && dh_setting($db, 'owner_hash') !== null) {
            echo "Owner already configured\n";
            exit;
        }
        $line = fgets(STDIN, 100);
        if ($line === false) {
            throw new RuntimeException('Передайте новый пароль владельца через stdin.');
        }
        dh_set($db, 'owner_hash', dh_password_hash(rtrim($line, "\r\n")));
        echo "Owner configured\n";
    } elseif ($command === 'vapid') {
        if (!empty($settings['vapid'])) {
            echo "VAPID already configured\n";
            exit;
        }
        if (!class_exists(Minishlink\WebPush\VAPID::class) || empty($settings['public_url'])) {
            throw new RuntimeException('Установите зависимости и укажите public_url.');
        }
        $settings['vapid'] = Minishlink\WebPush\VAPID::createVapidKeys() + ['subject' => $settings['public_url']];
        unset($settings['binary_key']);
        if (!empty($settings['caid_db'])) {
            unset($settings['dsn'], $settings['user'], $settings['password']);
        }
        dh_cli_write_settings($settings);
        echo "VAPID configured\n";
    } elseif ($command === 'tick') {
        echo dh_json(dh_tick($db, $settings)) . "\n";
    } elseif ($command === 'status') {
        echo dh_json([
            'schema' => dh_setting($db, 'schema_version'),
            'owner' => dh_setting($db, 'owner_hash') !== null,
            'web_push' => !empty($settings['vapid']) && class_exists(Minishlink\WebPush\WebPush::class),
            'qr' => class_exists(Endroid\QrCode\QrCode::class),
            'worker_at' => dh_setting($db, 'worker_finished'),
        ]) . "\n";
    } else {
        throw new RuntimeException('Команда неизвестна. Используйте help.');
    }
} catch (PDOException $error) {
    fwrite(STDERR, 'Database error (SQLSTATE ' . $error->getCode() . ").\n");
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof RuntimeException || $error instanceof InvalidArgumentException
        ? $error->getMessage() . "\n" : 'Application error (' . get_class($error) . ").\n");
    exit(1);
}

<?php
declare(strict_types=1);

// php -d extension=pdo_sqlite tests/notifications.php
define('DH_WEB', true);
require dirname(__DIR__) . '/app/persistence.php';
require dirname(__DIR__) . '/app/web.php';

$db = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE dh_bots (id INTEGER, name TEXT, provider TEXT);
    CREATE TABLE dh_recipients (id INTEGER, bot_id INTEGER, name TEXT, address TEXT);
    CREATE TABLE dh_events (id INTEGER, title TEXT, created_at INTEGER);
    CREATE TABLE dh_deliveries (id INTEGER, event_id INTEGER, channel TEXT, receiver_id INTEGER, attempts INTEGER, state TEXT);
    CREATE TABLE dh_devices (id INTEGER, label TEXT);
    INSERT INTO dh_bots VALUES (1,'A','telegram'),(2,'B','max'),(3,'C','max');
    INSERT INTO dh_recipients VALUES (19,1,'<Test>','123'),(21,3,'One','234'),(22,3,'Two','345');
    INSERT INTO dh_events VALUES (1,'Test',1700000000);
    INSERT INTO dh_deliveries VALUES (1,1,'bot',19,1,'sent')");

ob_start();
dh_notifications_page($db, 'UTC', 2);
$html = ob_get_clean();
[$bots, $recipients] = explode('id="recipients"', $html, 2);
function check_html(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}
check_html(substr_count($bots, 'Проверить токен') === 3, 'Отдельная проверка токена');
check_html(substr_count($bots, 'value="send-test"') === 1 &&
    preg_match('/value="send-test"[^<]*<input[^>]+><input[^>]+name="id" value="19"/', $bots) === 1,
    'Тест только единственному адресату по ID получателя');
check_html(str_contains($bots, 'Нет получателей') && str_contains($bots, 'id=2#recipients') &&
    str_contains($recipients, 'value="2" selected>B'), 'Выбор бота без получателей');
check_html(str_contains($bots, 'href="#bot-3"') && str_contains($recipients, 'id="bot-3"') &&
    substr_count($recipients, 'value="send-test"') === 3, 'Выбор адресата без массовой рассылки');
check_html(str_contains($recipients, '14.11.2023 22:13 · telegram · &lt;Test&gt;') &&
    !str_contains($html, '<Test>'), 'Время, канал и экранирование имени');
echo "OK — проверены формы ботов, выбор получателя и журнал.\n";

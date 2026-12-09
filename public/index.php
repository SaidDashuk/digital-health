<?php
declare(strict_types=1);

$app = dirname(__DIR__) . '/app';
if (!is_file($app . '/bootstrap.php')) {
    $app = dirname(__DIR__) . '/system/digitalhealth';
}
if (!is_file($app . '/bootstrap.php')) {
    http_response_code(503);
    exit('Digital Health временно недоступен.');
}
define('DH_WEB', true);
require $app . '/bootstrap.php';
require $app . '/web.php';
dh_web();

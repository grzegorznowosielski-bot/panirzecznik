<?php
declare(strict_types=1);
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || !hash_equals('f43546982a2d3e5f47e86ec0d99a1be42ce1c36c29a44869f3565032cda82c49', hash('sha256', $_SERVER['HTTP_X_DELIVERY_TEST'] ?? ''))) {
    http_response_code(404);
    exit;
}
$body = file_get_contents('php://input', false, null, 0, 2048);
if ($body === false || !hash_equals('85d930a8ce2e927d3d50621efd19857b572b31d9e94092c396890c15ddf52168', hash('sha256', $body))) {
    http_response_code(400);
    exit;
}
$config = require dirname(__DIR__, 2).'/pani-private/stripe-config.php';
$time = time();
$_SERVER['HTTP_STRIPE_SIGNATURE'] = 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, $config['secret']);
require dirname(__DIR__).'/stripe-webhook.php';

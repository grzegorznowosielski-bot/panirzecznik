<?php
declare(strict_types=1);
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || !hash_equals('54b00b03f259c9360e34427893af0c1ee93da8785ca3e12be7dba7e93ceb1117', hash('sha256', $_SERVER['HTTP_X_DELIVERY_TEST'] ?? ''))) {
    http_response_code(404);
    exit;
}
$body = file_get_contents('php://input', false, null, 0, 2048);
if ($body === false || !hash_equals('19b08de4f1acf3d48dd2cb34a3078043311e51cb8e7fb63e960322cba9c1f728', hash('sha256', $body))) {
    http_response_code(400);
    exit;
}
$config = require dirname(__DIR__, 2).'/pani-private/stripe-config.php';
$time = time();
$_SERVER['HTTP_STRIPE_SIGNATURE'] = 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, $config['secret']);
require dirname(__DIR__).'/stripe-webhook.php';

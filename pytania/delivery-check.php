<?php
declare(strict_types=1);
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || !hash_equals('d46fc1c4c7b1acf233c8931bd1a890a1bd2e28200851d0de1166cf91d0dd80d1', hash('sha256', $_SERVER['HTTP_X_DELIVERY_TEST'] ?? ''))) {
    http_response_code(404);
    exit;
}
$body = file_get_contents('php://input', false, null, 0, 2048);
if ($body === false || !hash_equals('89697e04d6ee3f9a76db86ef6fc58260990b2d08dd70c27b95774432d5147e3f', hash('sha256', $body))) {
    http_response_code(400);
    exit;
}
$config = require dirname(__DIR__, 2).'/pani-private/stripe-config.php';
$time = time();
$_SERVER['HTTP_STRIPE_SIGNATURE'] = 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, $config['secret']);
require dirname(__DIR__).'/stripe-webhook.php';

<?php
declare(strict_types=1);

header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || !hash_equals('531246a630fd9e26e6e9f6ca69bb9a64ca0936eebd99913691df9c0345daaffb', hash('sha256', $_SERVER['HTTP_X_PROVISION_TOKEN'] ?? ''))) {
    http_response_code(404);
    exit;
}

$expected = 'df0b09cfbad18b387ec07a89b8c5a506d93d6b36d0aa140712e42d9c1266e5ff';
$private = dirname(__DIR__, 2).'/pani-private';
if (!is_dir($private) && !@mkdir($private, 0700) && !is_dir($private)) {
    http_response_code(503);
    exit;
}
$destination = $private.'/produkt.pdf';
if (is_file($destination)) {
    http_response_code(hash_file('sha256', $destination) === $expected ? 204 : 409);
    exit;
}
$bytes = file_get_contents('php://input', false, null, 0, 574097);
if ($bytes === false || strlen($bytes) !== 574096 || !hash_equals($expected, hash('sha256', $bytes))) {
    http_response_code(422);
    exit;
}
umask(0077);
$temporary = tempnam($private, 'product-');
if ($temporary === false) {
    http_response_code(503);
    exit;
}
$installed = file_put_contents($temporary, $bytes) === strlen($bytes)
    && (@link($temporary, $destination) || (is_file($destination) && hash_file('sha256', $destination) === $expected));
unlink($temporary);
http_response_code($installed ? 204 : 503);

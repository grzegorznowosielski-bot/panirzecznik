<?php
declare(strict_types=1);

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header("Content-Security-Policy: default-src 'none'; form-action 'self'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');

$private = dirname(__DIR__, 2).'/pani-private';
$destination = $private.'/stripe-config.php';
if (file_exists($destination)) {
    http_response_code(404);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $token = $_POST['setup_token'] ?? '';
    $secret = $_POST['stripe_secret'] ?? '';
    if (!is_string($token) || !hash_equals('06224e08e5ff519721ef6686df2a4d25f11bd66631c1d3d69fc1c41a44b36871', hash('sha256', $token))) {
        http_response_code(404);
        exit;
    }
    if (!is_string($secret) || !preg_match('/^whsec_[A-Za-z0-9_]{12,200}$/D', $secret)) {
        http_response_code(422);
        exit('Invalid Stripe signing secret format.');
    }
    if (!is_readable($private.'/produkt.pdf') || !is_readable($private.'/regulamin-zakupu.html')) {
        http_response_code(503);
        exit('Private order documents are unavailable.');
    }

    $config = [
        'enabled' => true,
        'sales_open' => false,
        'secret' => $secret,
        'payment_link_id' => 'plink_1UizaoGgdhfaUY9wRqkusiGa',
    ];
    $php = "<?php\nreturn ".var_export($config, true).";\n";
    umask(0077);
    $temporary = tempnam($private, 'stripe-');
    if ($temporary === false) {
        http_response_code(503);
        exit;
    }
    $installed = file_put_contents($temporary, $php) === strlen($php) && @link($temporary, $destination);
    unlink($temporary);
    http_response_code($installed ? 201 : 503);
    exit($installed ? 'Private configuration installed. Website sales remain closed.' : 'Configuration could not be installed.');
}
?>
<!doctype html>
<html lang="en"><meta charset="utf-8"><title>Stripe setup</title>
<form method="post" autocomplete="off">
<label>Setup token <input name="setup_token" type="password" required></label>
<label>Stripe signing secret <input name="stripe_secret" type="password" required></label>
<button>Install private configuration</button>
</form>
</html>

<?php
declare(strict_types=1);
// Private configuration and product files MUST be outside public_html.
function finish(int $status): void { http_response_code($status); header('Content-Type: text/plain'); echo $status === 200 ? 'OK' : 'Unavailable'; exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') finish(405);
$private = dirname(__DIR__).'/pani-private';
$config = $private.'/stripe-config.php';
if (!is_file($config)) finish(503);
$c = require $config;
if (!is_array($c) || empty($c['enabled']) || empty($c['secret']) || empty($c['payment_link_id'])) finish(503);
$raw = file_get_contents('php://input', false, null, 0, 1048577);
if ($raw === false || strlen($raw)>1048576) finish(400);
$parts = explode(',', $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');
$t = null; $signatures = [];
foreach ($parts as $part) { $kv=explode('=',trim($part),2); if(count($kv)!==2) continue; if($kv[0]==='t') $t=$kv[1]; if($kv[0]==='v1') $signatures[]=$kv[1]; }
if (!$t || !ctype_digit($t) || abs(time()-(int)$t)>300) finish(400);
$expected=hash_hmac('sha256',$t.'.'.$raw,$c['secret']);
$valid=false; foreach($signatures as $sig) if(hash_equals($expected,$sig)) $valid=true;
if(!$valid) finish(400);
$event=json_decode($raw,true);
if(!is_array($event)) finish(400);
if(!in_array($event['type']??'', ['checkout.session.completed','checkout.session.async_payment_succeeded'],true)) finish(200);
$s=$event['data']['object']??[];
if(($event['livemode']??null)!==true || ($s['livemode']??null)!==true || ($s['object']??'')!=='checkout.session' || ($s['mode']??'')!=='payment' || ($s['payment_link']??'')!==$c['payment_link_id']) finish(200);
if(($s['payment_status']??'')!=='paid') finish(200);
if(($s['currency']??'')!=='pln' || ($s['amount_total']??0)!==1900 || ($s['consent']['terms_of_service']??'')!=='accepted') finish(422);
$id=$s['id']??''; $email=$s['customer_details']['email']??'';
if(!is_string($id) || !preg_match('/^cs_live_[A-Za-z0-9_]+$/D',$id) || !is_string($email) || !filter_var($email,FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/',$email)) finish(422);
$pdf=$private.'/produkt.pdf'; $terms=$private.'/regulamin-zakupu.html';
if(!is_readable($pdf) || !is_readable($terms)) finish(503);
$state=$private.'/orders';
if(!is_dir($state) && !@mkdir($state,0700) && !is_dir($state)) finish(503);
$orderPath = $state.'/'.hash('sha256',$id).'.json';
// Keep the lock on the original file to coordinate with already deployed workers.
$lock = @fopen($orderPath, 'c+');
if(!$lock || !flock($lock,LOCK_EX)) finish(503);
$previous=json_decode(stream_get_contents($lock),true);
if(($previous['status']??'')==='sent') { fclose($lock); finish(200); }
// If delivery was interrupted after handing mail to the server, reconcile manually.
$deliveryMarker = $orderPath.'.sending';
if (file_exists($deliveryMarker)) {
    error_log('Stripe delivery requires reconciliation for order '.hash('sha256', $id));
    finish(503);
}
// No claim of waiver: statutory withdrawal remains available unless separate valid consent is implemented.
$body = "Dziękuję za zakup!\n\nRozmowa, która buduje markę\n14 pytań na start\n\nW załącznikach znajdziesz PDF z pytaniami i regulamin zakupu.\n\nZapłacono 19,00 zł brutto.\nSprzedawca: Outstanding Studios sp. z o.o.\n\nMasz pytanie? Napisz na info@panirzecznik.pl.\n\nAnia | Pani Rzecznik";
$html = <<<'HTML'
<!doctype html>
<html lang="pl">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Twoja lista 14 pytań</title></head>
<body style="margin:0;background:#fff8f6;color:#241a20;font:16px/1.6 Arial,sans-serif">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#fff8f6">
<tr><td align="center" style="padding:26px 12px">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:#ffffff;border:1px solid #eddae2;border-radius:12px">
<tr><td style="padding:26px 24px 12px;font-size:15px;font-weight:bold;letter-spacing:1px">PANI RZECZNIK<span style="color:#c11867">.</span></td></tr>
<tr><td style="padding:0 24px 26px">
<p style="margin:0 0 8px;color:#a01756;font-size:15px;font-weight:bold">Dziękuję za zakup!</p>
<h1 style="margin:0;font-size:29px;line-height:1.15;letter-spacing:-.5px">Rozmowa, która buduje markę</h1>
<p style="margin:8px 0 22px;font-size:19px;font-weight:bold">14 pytań na start</p>
<p style="margin:0 0 22px">W załącznikach znajdziesz PDF z pytaniami i regulamin zakupu.</p>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#faeaf1;border-radius:8px">
<tr><td style="padding:14px 16px">
<p style="margin:0;font-weight:bold">Zapłacono 19,00 zł brutto</p>
<p style="margin:2px 0 0;font-size:14px;color:#4e3945">Sprzedawca: Outstanding Studios sp. z o.o.</p>
</td></tr>
</table>
<p style="margin:22px 0 12px">Masz pytanie? Napisz na <a href="mailto:info@panirzecznik.pl" style="color:#a01756">info@panirzecznik.pl</a>.</p>
<p style="margin:0;font-weight:bold">Ania | Pani Rzecznik</p>
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
HTML;

$boundary = 'pr_'.bin2hex(random_bytes(24));
$alternative = 'pr_alt_'.bin2hex(random_bytes(24));
$headers = ['MIME-Version: 1.0', 'From: Pani Rzecznik <info@panirzecznik.pl>', 'Reply-To: info@panirzecznik.pl', 'Content-Type: multipart/mixed; boundary="'.$boundary.'"'];
$message = "--$boundary\r\nContent-Type: multipart/alternative; boundary=\"$alternative\"\r\n\r\n";
foreach (['text/plain' => $body, 'text/html' => $html] as $type => $version) {
    $message .= "--$alternative\r\nContent-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        .chunk_split(base64_encode($version));
}
$message .= "--$alternative--\r\n";
foreach([[$pdf,'application/pdf','14-pytan-na-start.pdf'],[$terms,'text/html','regulamin-zakupu.html']] as [$path,$mime,$name]){
 $bytes=file_get_contents($path); if($bytes===false || strlen($bytes)>10000000) {fclose($lock);finish(503);}
 if ($mime === 'text/html') {
     if (!preg_match('~<main\b[^>]*>.*?</main>~is', $bytes, $matches)) finish(503);
     $main = preg_replace('~<div class="legal-tag">.*?</div>~is', '', $matches[0]);
     $main = str_replace('href="/', 'href="https://panirzecznik.pl/', $main);
     $bytes = "\xEF\xBB\xBF".<<<HTML
<!doctype html>
<html lang="pl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Regulamin zakupu | Pani Rzecznik</title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#fff;color:#252025;font:16px/1.65 system-ui,Arial,sans-serif}
main{width:min(100%,760px);margin:auto;padding:32px 22px 48px;overflow-wrap:anywhere}
h1{font-size:2rem;line-height:1.15;margin:0 0 .4em}
h2{font-size:1.2rem;line-height:1.35;margin:1.5em 0 .45em}
p,li{margin:0 0 .7em}
a{color:#8f1a4c}
.legal-dot{color:#ad1f59}
</style>
</head>
<body>
$main
</body>
</html>
HTML;
     $mime .= '; charset=UTF-8';
 }
 $message.="--$boundary\r\nContent-Type: $mime; name=\"$name\"\r\nContent-Disposition: attachment; filename=\"$name\"\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($bytes));
}
$message.="--$boundary--\r\n";
$subject='=?UTF-8?B?'.base64_encode('Pani Rzecznik - Twoja lista 14 pytań').'?=';
// Reserve the send before calling the mail transport. A confirmed transport
// failure releases the reservation for Stripe's automatic retry.
umask(0077);
$reservation = @fopen($deliveryMarker, 'x');
if (!$reservation) finish(503);
fclose($reservation);

if (!@mail($email, $subject, $message, implode("\r\n", $headers))) {
    @unlink($deliveryMarker);
    error_log('Stripe delivery failed for order '.hash('sha256', $id));
    finish(503);
}

$record = json_encode(['status'=>'sent','time'=>gmdate('c'),'event'=>$event['id']??'']);
if ($record === false || !rewind($lock) || !ftruncate($lock, 0)
    || fwrite($lock, $record) !== strlen($record) || !fflush($lock)
    || (function_exists('fsync') && !fsync($lock))) {
    finish(503);
}
@unlink($deliveryMarker);
fclose($lock);
finish(200);

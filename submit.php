<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $status, array $result): void {
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    respond(405, ['ok' => false, 'message' => 'Metoda niedozwolona.']);
}

if ($method === 'POST' && !empty($_POST['website'])) {
    respond(200, ['ok' => true]);
}

session_name('pani_consultation');
if (!session_start([
    'use_strict_mode' => 1,
    'cookie_secure' => true,
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
])) {
    respond(503, ['ok' => false, 'message' => 'Formularz jest chwilowo niedostępny.']);
}

if ($method === 'GET') {
    $token = bin2hex(random_bytes(32));
    $_SESSION['tokens'] = array_slice($_SESSION['tokens'] ?? [], -7, null, true);
    $_SESSION['tokens'][$token] = time() + 1800;
    session_write_close();
    respond(200, ['token' => $token, 'min_wait_ms' => 2500]);
}

$token = $_POST['form_token'] ?? '';
$expires = is_string($token) ? ($_SESSION['tokens'][$token] ?? 0) : 0;
$now = time();
$valid = $expires >= $now;
$tooFast = $valid && $now < $expires - 1798;
if ($valid) {
    unset($_SESSION['tokens'][$token]);
}
session_write_close();
if (!$valid) {
    respond(403, ['ok' => false, 'message' => 'Sesja formularza wygasła. Kliknij ponownie „Wyślij zgłoszenie”.']);
}

if ($tooFast) {
    respond(429, ['ok' => false, 'message' => 'Odczekaj chwilę i wyślij zgłoszenie ponownie.']);
}

$limits = ['name' => 240, 'email' => 254, 'phone' => 80, 'business' => 4000, 'challenge' => 4000, 'outcome' => 4000];
foreach ($limits as $field => $limit) {
    $value = $_POST[$field] ?? '';
    if (!is_string($value) || strlen($value) > $limit) {
        respond(422, ['ok' => false, 'message' => 'Sprawdź długość wprowadzonych odpowiedzi.']);
    }
}

function allow_submission(string $ip, string $email): ?bool {
    $file = dirname(__DIR__).'/pani-private/consultation-rate.json';
    $handle = @fopen($file, 'c+');
    if ($handle === false) return null;
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        return null;
    }

    $now = time();
    $state = json_decode(stream_get_contents($handle), true);
    $active = array_filter(is_array($state) ? $state : [], static fn($entry) => ($entry['until'] ?? 0) > $now);
    $keys = [hash('sha256', $ip), hash('sha256', 'email:'.strtolower($email))];
    foreach ($keys as $key) {
        $entry = $active[$key] ?? ['until' => $now + 900, 'count' => 0];
        if ($entry['count'] >= 3) {
            fclose($handle);
            return false;
        }
        $entry['count']++;
        $active[$key] = $entry;
    }
    $data = json_encode($active);
    $saved = $data !== false && rewind($handle) && ftruncate($handle, 0)
        && fwrite($handle, $data) === strlen($data) && fflush($handle);
    fclose($handle);
    return $saved ? true : null;
}

function sanitize_text(string $value): string {
    $value = trim($value);
    $value = str_replace(["\r", "\n"], ' ', $value);
    return filter_var($value, FILTER_SANITIZE_SPECIAL_CHARS);
}

function sanitize_multiline(string $value): string {
    $value = trim($value);
    return filter_var($value, FILTER_SANITIZE_SPECIAL_CHARS);
}

$name = sanitize_text($_POST['name'] ?? '');
$email = filter_var(trim($_POST['email'] ?? ''), FILTER_VALIDATE_EMAIL);
$phone = sanitize_text($_POST['phone'] ?? '');
$business = sanitize_multiline($_POST['business'] ?? '');
$challenge = sanitize_multiline($_POST['challenge'] ?? '');
$outcome = sanitize_multiline($_POST['outcome'] ?? '');

if (
    $name === '' ||
    $email === false ||
    $business === '' ||
    $challenge === '' ||
    $outcome === ''
) {
    http_response_code(422);
    echo json_encode([
        'ok' => false,
        'message' => 'Uzupełnij wszystkie wymagane pola.'
    ]);
    exit;
}

$allowed = allow_submission($_SERVER['REMOTE_ADDR'] ?? '', $email);
if ($allowed === false) {
    respond(429, ['ok' => false, 'message' => 'Wysłano już kilka zgłoszeń. Spróbuj ponownie za 15 minut.']);
}
if ($allowed === null) {
    respond(503, ['ok' => false, 'message' => 'Formularz jest chwilowo niedostępny.']);
}

$to = 'info@panirzecznik.pl';
$subject = 'Nowe zgłoszenie konsultacji - pani rzecznik';

$messageLines = [
    'Nowe zgłoszenie z formularza konsultacji:',
    '',
    'Imię: ' . $name,
    'E-mail: ' . $email,
    'Telefon: ' . ($phone !== '' ? $phone : 'Brak'),
    '',
    'Czym się zajmuje:',
    $business,
    '',
    'Największy problem z nagraniami:',
    $challenge,
    '',
    'Co chce osiągnąć:',
    $outcome,
    '',
    'Data: ' . date('Y-m-d H:i:s'),
    'IP: ' . ($_SERVER['REMOTE_ADDR'] ?? 'nieznane'),
];

$message = implode(PHP_EOL, $messageLines);

$headers = [
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'From: Formularz konsultacji <no-reply@panirzecznik.pl>',
    'Reply-To: ' . $email,
];

$mailSent = @mail($to, $subject, $message, implode("\r\n", $headers));

$csvPath = __DIR__ . '/leads.csv';
$csvRow = [
    date('Y-m-d H:i:s'),
    $name,
    $email,
    $phone,
    $business,
    $challenge,
    $outcome,
    $_SERVER['REMOTE_ADDR'] ?? ''
];

$csvSaved = false;
$fp = @fopen($csvPath, 'ab');
if ($fp) {
    $csvSaved = fputcsv($fp, $csvRow) !== false;
    fclose($fp);
}

if (!$mailSent && !$csvSaved) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'message' => 'Nie udało się zapisać zgłoszenia.'
    ]);
    exit;
}

echo json_encode(['ok' => true]);

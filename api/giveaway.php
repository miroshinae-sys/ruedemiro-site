<?php
// Регистрация на розыгрыш Veter Winter Fest. Заявки хранятся вне публичной папки сайта.
declare(strict_types=1);
date_default_timezone_set('Europe/Moscow');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function respond(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function input_text(array $data, string $key, int $max): string {
    $value = $data[$key] ?? '';
    return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
}

$preview = basename(dirname(__DIR__, 2)) === 'test.ruedemiro.com';
$now = new DateTimeImmutable();
$starts = new DateTimeImmutable('2026-12-12 00:00:00');
$ends = new DateTimeImmutable('2026-12-14 00:00:00');
$state = $preview || ($now >= $starts && $now < $ends) ? 'open' : ($now < $starts ? 'upcoming' : 'closed');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'GET') respond(['ok' => true, 'state' => $state, 'preview' => $preview]);
if ($method !== 'POST') respond(['ok' => false, 'error' => 'Метод не поддерживается.'], 405);
if ($state !== 'open') respond(['ok' => false, 'state' => $state, 'error' => $state === 'upcoming' ? 'Регистрация откроется 12 декабря.' : 'Регистрация завершена.'], 403);
$contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
if (strpos($contentType, 'application/json') !== 0) respond(['ok' => false, 'error' => 'Неверный формат заявки.'], 415);
$raw = file_get_contents('php://input', false, null, 0, 8001);
if (!is_string($raw) || strlen($raw) > 8000) respond(['ok' => false, 'error' => 'Заявка слишком большая.'], 400);
$in = json_decode($raw, true);
if (!is_array($in)) respond(['ok' => false, 'error' => 'Проверьте данные заявки.'], 400);
if (input_text($in, 'website', 100) !== '' || !is_numeric($in['ms'] ?? null) || (int)$in['ms'] < 1000) respond(['ok' => false, 'error' => 'Проверьте данные и попробуйте ещё раз.'], 400);

foreach (['telegram_follow', 'instagram_follow', 'story', 'rules', 'personal'] as $field) {
    if (($in[$field] ?? false) !== true) respond(['ok' => false, 'error' => 'Подтвердите условия участия и обязательные согласия.'], 400);
}
$validOils = ['core', 'recharge', 'escape', 'weightless', 'balance'];
$oils = $in['oils'] ?? null;
if (!is_array($oils) || count($oils) !== 2 || !is_string($oils[0] ?? null) || !is_string($oils[1] ?? null) ||
    $oils[0] === $oils[1] || !in_array($oils[0], $validOils, true) || !in_array($oils[1], $validOils, true)) {
    respond(['ok' => false, 'error' => 'Выберите два разных масла.'], 400);
}
$name = input_text($in, 'name', 60);
$telegram = strtolower(ltrim(input_text($in, 'telegram', 33), '@'));
$instagram = strtolower(ltrim(input_text($in, 'instagram', 31), '@'));
$email = mb_strtolower(input_text($in, 'email', 120));
$phoneInput = input_text($in, 'phone', 32);
$phone = preg_replace('/\D/', '', $phoneInput);
if (strlen($phone) === 10) $phone = '7' . $phone;
if (strlen($phone) === 11 && $phone[0] === '8') $phone = '7' . substr($phone, 1);
if ($phone !== '') $phone = '+' . $phone;
if (!preg_match('/\p{L}/u', $name)) respond(['ok' => false, 'error' => 'Укажите ваше имя.'], 400);
if (!preg_match('/^[a-z0-9_]{1,32}$/D', $telegram)) respond(['ok' => false, 'error' => 'Проверьте имя пользователя в Telegram.'], 400);
if (!preg_match('/^[a-z0-9._]{1,30}$/D', $instagram)) respond(['ok' => false, 'error' => 'Проверьте имя пользователя в Instagram.'], 400);
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) respond(['ok' => false, 'error' => 'Проверьте адрес электронной почты.'], 400);
if ($phoneInput !== '' && !preg_match('/^\+\d{10,15}$/D', $phone)) respond(['ok' => false, 'error' => 'Проверьте номер телефона.'], 400);
if ($email === '' && $phone === '') respond(['ok' => false, 'error' => 'Укажите телефон или электронную почту.'], 400);

$source = [];
$rawSource = $in['source'] ?? [];
if (is_array($rawSource)) foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content'] as $key) {
    $value = input_text($rawSource, $key, 120);
    if ($value !== '') $source[$key] = $value;
}
$entry = [
    'id' => bin2hex(random_bytes(12)),
    'created_at' => $now->format(DATE_ATOM),
    'name' => $name,
    'telegram' => '@' . $telegram,
    'instagram' => '@' . $instagram,
    'email' => $email,
    'phone' => $phone,
    'oils' => array_values($oils),
    'telegram_follow' => true,
    'instagram_follow' => true,
    'story' => true,
    'rules' => true,
    'personal' => true,
    'marketing' => ($in['marketing'] ?? false) === true,
    'consent_version' => '2026-12-10',
    'source' => $source,
    'ip_hash' => hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? '')),
    'preview' => $preview,
];

function save_entry(array $entry, string $dir): string {
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('storage');
    $path = $dir . '/entries.json';
    $lockPath = $dir . '/entries.lock';
    $lock = fopen($lockPath, 'c');
    if (!$lock) throw new RuntimeException('lock');
    $tmp = null;
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('lock');
        $all = [];
        if (is_file($path)) {
            $all = json_decode((string)file_get_contents($path), true);
            if (!is_array($all)) throw new RuntimeException('data');
        }
        $recent = 0;
        foreach ($all as $existing) {
            if ($existing['telegram'] === $entry['telegram'] || $existing['instagram'] === $entry['instagram'] ||
                ($entry['email'] !== '' && $existing['email'] === $entry['email']) ||
                ($entry['phone'] !== '' && $existing['phone'] === $entry['phone'])) return 'duplicate';
            if (($existing['ip_hash'] ?? '') === $entry['ip_hash'] && strtotime($existing['created_at']) > time() - 900) $recent++;
        }
        if ($recent >= 100) return 'rate';
        $all[] = $entry;
        $body = json_encode($all, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($body === false) throw new RuntimeException('json');
        $tmp = tempnam($dir, 'entry-');
        if ($tmp === false || file_put_contents($tmp, $body) !== strlen($body)) throw new RuntimeException('write');
        if (!chmod($tmp, 0600) || !rename($tmp, $path)) throw new RuntimeException('write');
        $tmp = null;
        return 'registered';
    } finally {
        if (is_string($tmp) && is_file($tmp)) @unlink($tmp);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
try {
    $result = save_entry($entry, dirname(__DIR__, 2) . '/giveaway-data/veter-winter-2026');
} catch (Throwable $error) {
    error_log('RDM giveaway: storage error');
    respond(['ok' => false, 'error' => 'Не удалось сохранить заявку. Попробуйте ещё раз.'], 500);
}
if ($result === 'rate') respond(['ok' => false, 'error' => 'Слишком много заявок. Попробуйте чуть позже.'], 429);
respond(['ok' => true, 'state' => $result]);

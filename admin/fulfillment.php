<?php
declare(strict_types=1);

function fulfillment_order_file(string $ordersDir, string $id): ?string {
    if (!preg_match('/\ARDM-[0-9]{6}-[0-9]{4}\z/', $id)) return null;
    return $ordersDir . '/' . $id . '.json';
}

function fulfillment_has_delivery(array $order): bool {
    return ($order['type'] ?? 'goods') === 'goods'
        && in_array($order['delivery']['method'] ?? '', ['cdek_pvz', 'cdek_courier'], true);
}

// Читаем журнал один раз для списка заказов. В нём есть и предыдущий формат писем.
function fulfillment_confirmation_log(string $file): array {
    $stream = @fopen($file, 'r');
    if (!$stream) return [];
    $result = [];
    try {
        while (($line = fgets($stream)) !== false) {
            $pattern = '/\A(\S+) (OK|FAIL) +.* → (\S+) · (?:Заказ (RDM-[0-9]{6}-[0-9]{4}) · оплата получена|RUE DE MIRÓ — заказ (RDM-[0-9]{6}-[0-9]{4}))\r?\n?\z/u';
            if (!preg_match($pattern, $line, $match)) continue;
            $time = strtotime($match[1]);
            if ($time === false) continue;
            $id = $match[4] ?: $match[5];
            $format = $match[4] === '' ? 'legacy' : 'paid';
            $address = strtolower($match[3]);
            $state = $match[2] === 'OK' ? 'sent' : 'failed';
            $latest = $result[$id][$address][$format][$state] ?? 0;
            if ($time >= $latest) $result[$id][$address][$format][$state] = $time;
        }
    } finally {
        fclose($stream);
    }
    return $result;
}

function fulfillment_confirmation_status(array $order, array $log): array {
    if (($order['type'] ?? 'goods') !== 'goods') return ['state' => 'na', 'at' => null];
    if (($order['status'] ?? '') !== 'paid') return ['state' => 'unpaid', 'at' => null];

    $address = strtolower(trim((string)($order['customer']['email'] ?? '')));
    $events = $log[$order['id'] ?? ''][$address] ?? [];
    $paidAt = strtotime((string)($order['paid_at'] ?? ''));
    foreach (['sent', 'failed'] as $state) {
        $current = $events['paid'][$state] ?? 0;
        $legacy = $events['legacy'][$state] ?? 0;
        // Старое письмо с таким же заголовком могло быть отправлено до оплаты.
        if ($paidAt !== false && $legacy >= $paidAt) $current = max($current, $legacy);
        if ($current > 0) return ['state' => $state, 'at' => $current];
    }
    return ['state' => 'unknown', 'at' => null];
}

function fulfillment_tracking_status(array $order, array $data): array {
    if (!fulfillment_has_delivery($order)) return ['state' => 'na', 'at' => null];
    $track = (string)($data['tracking_number'] ?? '');
    if ($track === '') return ['state' => 'no-track', 'at' => null];
    $mail = $data['mail'][$track] ?? [];
    return ['state' => $mail['status'] ?? 'not-sent', 'at' => $mail['at'] ?? null];
}

function fulfillment_data_path(string $orderFile): string {
    return dirname($orderFile) . '/admin-' . basename($orderFile);
}

function fulfillment_read(string $orderFile): array {
    $path = fulfillment_data_path($orderFile);
    if (!is_file($path)) return [];
    $data = json_decode((string)file_get_contents($path), true);
    if (!is_array($data)) throw new RuntimeException('Cannot read fulfillment data');
    return $data;
}

function fulfillment_write(string $path, array $data): void {
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    $temp = tempnam(dirname($path), '.admin-');
    if ($temp === false) throw new RuntimeException('Cannot stage fulfillment data');
    try {
        if (file_put_contents($temp, $json) !== strlen($json) || !rename($temp, $path)) {
            throw new RuntimeException('Cannot save fulfillment data');
        }
    } finally {
        if (is_file($temp)) unlink($temp);
    }
}

function fulfillment_tracking_url(string $track): string {
    return 'https://cdek.ru/m/order/' . rawurlencode($track);
}

// Файл с согласованным письмом возвращает массив subject, text, html.
// Поля заказа подставляются отдельно для обычного текста и HTML.
function fulfillment_template(): ?array {
    $path = __DIR__ . '/tracking-email-template.php';
    if (!is_file($path)) return null;
    $template = require $path;
    if (!is_array($template) || !is_string($template['subject'] ?? null)
        || trim($template['subject']) === '' || preg_match('/[\r\n]/', $template['subject'])) {
        return null;
    }
    foreach (['text', 'html'] as $part) {
        if (!is_string($template[$part] ?? null)) return null;
        foreach (['{{order_id}}', '{{tracking_number}}', '{{tracking_url}}', '{{greeting}}', '{{delivery_method}}'] as $placeholder) {
            if (strpos($template[$part], $placeholder) === false) return null;
        }
    }
    return $template;
}

function fulfillment_mail(array $order, string $track, array $template): bool {
    require_once dirname(__DIR__) . '/api/lib.php';
    require_once dirname(__DIR__) . '/api/email/lib.php';
    $values = [
        '{{order_id}}' => $order['id'],
        '{{tracking_number}}' => $track,
        '{{tracking_url}}' => fulfillment_tracking_url($track),
        '{{greeting}}' => order_email_greeting($order),
        '{{delivery_method}}' => order_email_delivery($order),
    ];
    return mail_send_alternative(
        $order['customer']['email'],
        strtr($template['subject'], $values),
        strtr($template['text'], $values),
        strtr($template['html'], array_map('order_email_escape', $values)),
        cfg()['shop_email']
    );
}

function fulfillment_update(string $orderFile, array $order, array $input, string $action, ?array $template): string {
    $noteOnly = $action === 'save-note';
    $delivery = !$noteOnly && fulfillment_has_delivery($order);
    $trackInput = $noteOnly ? '' : ($input['tracking_number'] ?? '');
    $comment = $input['admin_comment'] ?? '';
    if (!is_string($trackInput) || !is_string($comment) || !mb_check_encoding($comment, 'UTF-8')) return 'invalid';
    $track = preg_replace('/[\s\x{00a0}\x{202f}]+/u', '', $trackInput);
    if ($track === null || ($track !== '' && !preg_match('/\A[0-9]{8,20}\z/', $track))) return 'bad-track';
    if (mb_strlen($comment) > 2000) return 'long-comment';
    if ($action === 'send' && !$template) return 'draft';
    if ($action === 'send' && (!$delivery || $track === '' || !filter_var($order['customer']['email'] ?? '', FILTER_VALIDATE_EMAIL))) return 'missing-mail-data';

    $path = fulfillment_data_path($orderFile);
    $lock = fopen($path . '.lock', 'c');
    if (!$lock) throw new RuntimeException('Cannot lock fulfillment data');
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock fulfillment data');
        $data = fulfillment_read($orderFile);
        $data['comment'] = trim($comment);
        if ($delivery) {
            $data['tracking_number'] = $track;
            $data['shipped_at'] = ($input['shipped'] ?? '') === '1' ? (($data['shipped_at'] ?? null) ?: date('c')) : null;
        }
        if ($action !== 'send') {
            fulfillment_write($path, $data);
            return 'saved';
        }

        $mailState = $data['mail'][$track]['status'] ?? '';
        if ($mailState === 'sent' || $mailState === 'pending') {
            fulfillment_write($path, $data);
            return $mailState === 'sent' ? 'already-sent' : 'mail-pending';
        }
        // Записываем попытку до обращения к почте, чтобы один трек не ушёл дважды при повторном запросе.
        $data['mail'][$track] = ['status' => 'pending', 'at' => date('c')];
        fulfillment_write($path, $data);
        $sent = fulfillment_mail($order, $track, $template);
        $data['mail'][$track] = ['status' => $sent ? 'sent' : 'failed', 'at' => date('c')];
        fulfillment_write($path, $data);
        return $sent ? 'sent' : 'mail-failed';
    } finally {
        fclose($lock);
    }
}

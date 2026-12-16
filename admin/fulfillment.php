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
    return 'https://www.cdek.ru/ru/tracking/?order_id=' . rawurlencode($track);
}

// Файл с согласованным письмом возвращает массив subject, text, html.
// В text и html используются {{order_id}}, {{tracking_number}}, {{tracking_url}}.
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
        foreach (['{{order_id}}', '{{tracking_number}}', '{{tracking_url}}'] as $placeholder) {
            if (strpos($template[$part], $placeholder) === false) return null;
        }
    }
    return $template;
}

function fulfillment_mail(array $order, string $track, array $template): bool {
    require_once dirname(__DIR__) . '/api/lib.php';
    $values = [
        '{{order_id}}' => $order['id'],
        '{{tracking_number}}' => $track,
        '{{tracking_url}}' => fulfillment_tracking_url($track),
    ];
    $escaped = array_map(static function (string $value): string {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }, $values);
    $boundary = 'rdm-' . bin2hex(random_bytes(16));
    $body = '';
    foreach (['text/plain' => strtr($template['text'], $values), 'text/html' => strtr($template['html'], $escaped)] as $type => $content) {
        $body .= "--$boundary\r\nContent-Type: $type; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($content));
    }
    $body .= "--$boundary--\r\n";
    return mail_out($order['customer']['email'], strtr($template['subject'], $values),
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"', $body, cfg()['shop_email']);
}

function fulfillment_update(string $orderFile, array $order, array $input, string $action, ?array $template): string {
    $delivery = fulfillment_has_delivery($order);
    $trackInput = $input['tracking_number'] ?? '';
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

<?php
declare(strict_types=1);

function order_email_escape(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function order_email_greeting(array $order): string {
    $name = trim((string)($order['customer']['name'] ?? ''));
    return $name === '' ? 'Здравствуйте!' : 'Здравствуйте, ' . $name . '!';
}

function order_email_delivery(array $order): string {
    $delivery = $order['delivery'] ?? [];
    switch ($delivery['method'] ?? '') {
        case 'cdek_courier': return 'Доставка курьером';
        case 'cdek_pvz': return 'Самовывоз из пункта выдачи';
    }
    return trim((string)($delivery['title'] ?? '')) ?: 'Доставка СДЭК';
}

function order_email_layout(string $kind, array $values): string {
    $assetBase = rtrim(cfg()['site'], '/') . '/img/email/v1';
    $assets = [
        '{{asset_base}}' => order_email_escape($assetBase),
        '{{logo}}' => order_email_escape($assetBase . '/logo.png'),
        '{{seal}}' => order_email_escape($assetBase . '/seal.png'),
        '{{photo}}' => order_email_escape($assetBase . '/' . $kind . '.jpg'),
    ];
    $layout = file_get_contents(__DIR__ . '/layout.html');
    $details = file_get_contents(__DIR__ . '/' . $kind . '.html');
    if ($layout === false || $details === false) throw new RuntimeException('Cannot load order email template');
    $layout = str_replace('{{details}}', $details, $layout);
    return strtr($layout, $assets + $values);
}

function order_email_amount(int $kopecks): string {
    $rubles = intdiv($kopecks, 100);
    $fraction = abs($kopecks % 100);
    $amount = number_format($rubles, 0, ',', "\u{00a0}");
    if ($fraction) $amount .= ',' . str_pad((string)$fraction, 2, '0', STR_PAD_LEFT);
    return $amount . "\u{00a0}₽";
}

function order_email_paid_html(array $order): string {
    $delivery = $order['delivery'] ?? [];
    $place = trim((string)($delivery['pvz']['address'] ?? ''))
        ?: trim((string)($delivery['pvzManual'] ?? ''))
        ?: trim((string)($delivery['address'] ?? ''));
    $city = trim((string)($delivery['city']['name'] ?? ''));
    $address = trim($city . ', ' . $place, ', ');
    if (!empty($delivery['pvz']['code'])) $address .= ' · ПВЗ ' . $delivery['pvz']['code'];
    $price = (int)($delivery['price'] ?? 0);
    $nameStyle = 'padding:4px 8px 7px 0';
    $amountStyle = 'padding:4px 0 7px;white-space:nowrap;font-family:IBM Plex Mono,Courier New,monospace';
    $rows = '';
    foreach ($order['lines'] ?? [] as $line) {
        $name = order_email_escape((string)($line['name'] ?? $line['code'] ?? ''));
        $quantity = (int)($line['qty'] ?? 1);
        $amount = order_email_amount((int)($line['amount'] ?? 0));
        $rows .= "<tr><td style=\"$nameStyle\">$name <span style=\"color:#4A4846;white-space:nowrap\">× $quantity</span></td>"
            . "<td align=\"right\" style=\"$amountStyle\">$amount</td></tr>";
    }
    $notes = [];
    if (!empty($order['cert_used']['amount'])) {
        $notes[] = 'Сертификатом оплачено ' . order_email_amount((int)$order['cert_used']['amount'] * 100)
            . ', картой — ' . order_email_amount((int)($order['to_pay'] ?? 0) * 100) . '.';
    }
    if (!empty($order['promo']['applied'])) {
        $notes[] = 'Промокод ' . $order['promo']['code'] . ' (−' . (int)$order['promo']['percent'] . '%) учтён в стоимости заказа.';
    }
    if (!empty($order['comment'])) $notes[] = 'Комментарий к заказу: ' . $order['comment'];
    $notes[] = 'Кассовый чек придёт отдельным письмом.';
    return order_email_layout('confirmation', [
        '{{title}}' => 'Оплата получена',
        '{{heading}}' => 'Спасибо за заказ',
        '{{preheader}}' => 'Оплата получена. Состав и сумма заказа внутри.',
        '{{order_id}}' => order_email_escape($order['id']),
        '{{greeting}}' => order_email_escape(order_email_greeting($order)),
        '{{intro}}' => 'Оплата получена. Соберём и передадим заказ в доставку в течение 1–3 рабочих дней. Затем пришлём трек-номер СДЭК.',
        '{{items}}' => $rows,
        '{{delivery_method}}' => order_email_escape(mb_strtolower(order_email_delivery($order), 'UTF-8')),
        '{{delivery_address}}' => $address === '' ? '' : '<br><span style="font-size:11px;color:#4A4846">' . order_email_escape($address) . '</span>',
        '{{shipping_price}}' => $price > 0 ? order_email_amount($price * 100) : 'бесплатно',
        '{{total_label}}' => 'ОПЛАЧЕНО',
        '{{total}}' => order_email_amount((int)$order['total'] * 100),
        '{{receipt_note}}' => implode('<br>', array_map('order_email_escape', $notes)),
        '{{photo_alt}}' => 'Флаконы, упаковка и открытка RUE DE MIRÓ',
    ]);
}

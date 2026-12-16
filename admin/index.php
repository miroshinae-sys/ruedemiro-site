<?php
// Заказы, сертификаты и подписчики RUE DE MIRÓ.
// Доступ — по логину и паролю (admin/.htaccess, файл паролей вне папки сайта).
declare(strict_types=1);
date_default_timezone_set('Europe/Moscow');

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

// если сервер почему-то не спросил пароль — не показываем ничего
$user = $_SERVER['REMOTE_USER'] ?? $_SERVER['REDIRECT_REMOTE_USER'] ?? $_SERVER['PHP_AUTH_USER'] ?? '';
if ($user === '') { http_response_code(403); exit('Доступ закрыт'); }

$dir = dirname(__DIR__) . '/api/orders';
require __DIR__ . '/fulfillment.php';
function jread(string $f): array { $d = is_file($f) ? json_decode((string)file_get_contents($f), true) : null; return is_array($d) ? $d : []; }
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function admin_rub($v): string { return is_numeric($v) ? number_format((float)$v, 0, ',', ' ') . ' ₽' : ''; }
function dt($v): string { if ($v === null || $v === '') return ''; $t = is_numeric($v) ? (int)$v : strtotime((string)$v); return $t ? date('d.m.Y H:i', $t) : (string)$v; }
function d($v): string { if (!$v) return ''; $t = strtotime((string)$v); return $t ? date('d.m.Y', $t) : (string)$v; }

$requestedOrder = is_string($_GET['order'] ?? null) ? $_GET['order'] : '';
$orderFile = fulfillment_order_file($dir, $requestedOrder);
$selectedOrder = $orderFile ? jread($orderFile) : [];
if (($selectedOrder['id'] ?? '') !== $requestedOrder) $selectedOrder = [];
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$csrf = '';
$template = null;
if ($requestMethod === 'POST' || $selectedOrder) {
    session_name('rdm_order_admin');
    session_start(['cookie_path' => '/admin/', 'cookie_secure' => true, 'cookie_httponly' => true,
        'cookie_samesite' => 'Strict', 'use_strict_mode' => 1]);
    if ($requestMethod !== 'POST' && empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    $csrf = $_SESSION['csrf'] ?? '';
    session_write_close();
    $template = fulfillment_template();
}
if ($requestMethod === 'POST') {
    $submittedToken = $_POST['csrf'] ?? null;
    if ($csrf === '' || !is_string($submittedToken) || !hash_equals($csrf, $submittedToken)) {
        http_response_code(403);
        exit('Обновите страницу заказа и попробуйте ещё раз.');
    }
    $action = $_POST['action'] ?? '';
    if (!$selectedOrder || !in_array($action, ['save', 'send'], true)) {
        http_response_code(400);
        exit('Не удалось определить заказ или действие.');
    }
    try {
        $notice = fulfillment_update($orderFile, $selectedOrder, $_POST, $action, $template);
    } catch (Throwable $err) {
        error_log('[RDM admin] ' . $requestedOrder . ': ' . $err->getMessage());
        $notice = 'error';
    }
    $returnQuery = ['order' => $requestedOrder, 'notice' => $notice];
    foreach (['q', 'st'] as $name) {
        if (is_string($_GET[$name] ?? null) && $_GET[$name] !== '') $returnQuery[$name] = $_GET[$name];
    }
    header('Location: /admin/?' . http_build_query($returnQuery) . '#order-editor', true, 303);
    exit;
}
$notices = [
    'saved' => 'Изменения сохранены.',
    'sent' => 'Письмо с трек-номером отправлено покупателю.',
    'already-sent' => 'Изменения сохранены. Этот трек-номер уже отправлен покупателю.',
    'mail-pending' => 'Изменения сохранены. Статус предыдущей отправки письма ещё не подтверждён.',
    'mail-failed' => 'Изменения сохранены. Почтовый сервер не принял письмо. Попробуйте снова.',
    'draft' => 'Отправка станет доступна после согласования письма.',
    'missing-mail-data' => 'Для отправки письма укажите трек-номер и проверьте почту покупателя.',
    'bad-track' => 'Укажите трек-номер СДЭК из 8–20 цифр.',
    'long-comment' => 'Сократите комментарий до 2000 символов.',
    'invalid' => 'Проверьте введённые данные.',
    'error' => 'Действие не завершилось. Обновите страницу и проверьте данные заказа.',
];
$notice = is_string($_GET['notice'] ?? null) ? $_GET['notice'] : '';

$ORDER_ST = ['new' => 'ждёт оплаты', 'accepted' => 'принят, без онлайн-оплаты', 'paid' => 'оплачен', 'failed' => 'оплата не прошла', 'error' => 'ошибка банка'];

$MAIL_ST = [
    'sent' => 'Отправлено', 'failed' => 'Ошибка отправки', 'pending' => 'Статус уточняется',
    'unknown' => 'Нет записи об отправке', 'unpaid' => 'Оплата не подтверждена',
    'no-track' => 'Трек не указан', 'not-sent' => 'Не отправлено', 'na' => '—',
];

// --- заказы
$mailLog = fulfillment_confirmation_log($dir . '/mail.log');
$orders = [];
foreach (glob($dir . '/RDM-*.json') ?: [] as $f) {
    $o = jread($f); if (!$o) continue;
    $fulfillment = fulfillment_read($f);
    $confirmation = fulfillment_confirmation_status($o, $mailLog);
    $tracking = fulfillment_tracking_status($o, $fulfillment);
    $dl = $o['delivery'] ?? []; $cu = $o['customer'] ?? [];
    $where = trim(($dl['city']['name'] ?? '') . ', ' . ($dl['pvz']['address'] ?? ($dl['pvzManual'] ?? '') ?: ($dl['address'] ?? '')), ', ');
    if (!empty($dl['pvz']['code'])) $where .= ' (' . $dl['pvz']['code'] . ')';
    $lines = [];
    foreach ($o['lines'] ?? [] as $l) $lines[] = ($l['name'] ?? $l['code'] ?? '') . ' × ' . ($l['qty'] ?? 1);
    $disc = [];
    if (!empty($o['promo']['code'])) $disc[] = 'промокод ' . $o['promo']['code'];
    if (!empty($o['cert_used']['code'])) $disc[] = 'сертификат ' . $o['cert_used']['code'] . ' (' . admin_rub($o['cert_used']['amount'] ?? 0) . ')';
    $orders[] = [
        'created' => $o['created_at'] ?? '', 'Дата' => dt($o['created_at'] ?? ''), 'Номер' => $o['id'] ?? basename($f, '.json'),
        'Тип' => ($o['type'] ?? '') === 'cert' ? 'сертификат' : 'товары',
        'Статус' => $ORDER_ST[$o['status'] ?? ''] ?? ($o['status'] ?? ''), '_st' => $o['status'] ?? '',
        'Подтверждение оплаты' => $MAIL_ST[$confirmation['state']],
        'Трек СДЭК' => $fulfillment['tracking_number'] ?? '',
        'Письмо с треком' => $MAIL_ST[$tracking['state']] ?? $MAIL_ST['unknown'],
        'Обработка' => !fulfillment_has_delivery($o) ? '' : (!empty($fulfillment['shipped_at']) ? 'Отправлен / закрыт' : 'Открыт'),
        'Мой комментарий' => $fulfillment['comment'] ?? '',
        'Оплачен' => dt($o['paid_at'] ?? ''),
        'Итого' => admin_rub($o['total'] ?? 0), 'К оплате картой' => admin_rub($o['to_pay'] ?? ($o['total'] ?? 0)),
        'Покупатель' => $cu['name'] ?? '', 'Телефон' => $cu['phone'] ?? '', 'Почта' => $cu['email'] ?? '', 'Telegram' => $cu['telegram'] ?? '',
        'Доставка' => trim(($dl['title'] ?? '') . ($where !== '' ? ': ' . $where : '')), 'Цена доставки' => isset($dl['price']) ? admin_rub($dl['price']) : '',
        'Состав' => implode('; ', $lines), 'Скидки' => implode('; ', $disc), 'Комментарий' => $o['comment'] ?? '',
    ];
}
usort($orders, function ($a, $b) { return strcmp($b['created'], $a['created']); });

// --- сертификаты
$CERT_ST = ['active' => 'действует', 'used' => 'израсходован', 'expired' => 'истёк', 'blocked' => 'заблокирован'];
$certs = [];
foreach (jread($dir . '/certs.json') as $k => $x) {
    $hist = [];
    foreach ($x['history'] ?? [] as $h) if (is_array($h)) $hist[] = trim(dt($h['at'] ?? '') . ' ' . ($h['order'] ?? '') . ' ' . (isset($h['amount']) ? '−' . admin_rub($h['amount']) : ''));
    $certs[] = [
        'Код' => $x['code'] ?? $k, 'Статус' => $CERT_ST[$x['status'] ?? ''] ?? ($x['status'] ?? ''),
        'Номинал' => admin_rub($x['amount'] ?? 0), 'Остаток' => admin_rub($x['balance'] ?? 0), 'Действует до' => d($x['until'] ?? ''),
        'Кому' => $x['to_name'] ?? '', 'Почта получателя' => $x['to_email'] ?? '', 'От кого' => $x['from'] ?? '', 'Почта покупателя' => $x['buyer_email'] ?? '',
        'Дата отправки' => d($x['send_date'] ?? ''), 'Отправлен' => dt($x['sent_at'] ?? ''), 'Заказ' => $x['order'] ?? '',
        'Пожелание' => $x['note'] ?? '', 'Списания' => implode('; ', $hist), '_until' => $x['until'] ?? '',
    ];
}
usort($certs, function ($a, $b) { return strcmp($b['_until'], $a['_until']); });

// --- подписчики
$subs = [];
foreach (jread($dir . '/subscribers.json') as $em => $s) {
    $st = !empty($s['unsub_at']) ? 'отписался' : (!empty($s['confirmed_at']) ? 'подтверждён' : 'не подтвердил адрес');
    $subs[] = [
        'Почта' => $s['email'] ?? $em, 'Имя' => $s['name'] ?? '', 'Статус' => $st, 'Подписался' => dt($s['consent_at'] ?? ($s['created_at'] ?? '')),
        'Подтвердил' => dt($s['confirmed_at'] ?? ''), 'Код −10%' => $s['code'] ?? '', 'Код до' => d($s['code_until'] ?? ''),
        'Код использован' => is_array($s['code_used'] ?? null) ? trim(($s['code_used']['order'] ?? '') . ' ' . dt($s['code_used']['at'] ?? '')) : (string)($s['code_used'] ?? ''),
        'Отписался' => dt($s['unsub_at'] ?? ''), 'Страница' => $s['page'] ?? '', 'created' => $s['created_at'] ?? '',
    ];
}
usort($subs, function ($a, $b) { return strcmp($b['created'], $a['created']); });

// --- вкладка, поиск, фильтр
$tabs = ['orders' => ['Заказы', $orders], 'certs' => ['Сертификаты', $certs], 'subs' => ['Подписчики', $subs]];
$tab = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
$t = isset($tabs[$tab]) ? $tab : 'orders';
$q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$only = is_string($_GET['st'] ?? null) ? $_GET['st'] : '';
$rows = $tabs[$t][1];
if ($t === 'orders' && isset($ORDER_ST[$only])) $rows = array_values(array_filter($rows, function ($r) use ($only) { return $r['_st'] === $only; }));
if ($q !== '') {
    $ql = mb_strtolower($q); $qd = preg_replace('/\D/', '', $q);
    $rows = array_values(array_filter($rows, function ($r) use ($ql, $qd) {
        $hay = mb_strtolower(implode(' ', $r));
        return mb_strpos($hay, $ql) !== false || (strlen($qd) >= 4 && strpos(preg_replace('/\D/', '', $hay), $qd) !== false);
    }));
}
$cols = array_values(array_filter(array_keys($rows[0] ?? $tabs[$t][1][0] ?? []), function ($c) { return $c[0] !== '_' && $c !== 'created'; }));

// --- выгрузка для Excel: CSV в UTF-8 с BOM, разделитель «;»
if (!empty($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="ruedemiro-' . $t . '-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $exportCols = array_values(array_diff($cols, ['Мой комментарий']));
    fputcsv($out, $exportCols, ';');
    foreach ($rows as $r) {
        $line = [];
        foreach ($exportCols as $c) { $v = (string)($r[$c] ?? ''); if ($v !== '' && strpos('=+-@', $v[0]) !== false) $v = "'" . $v; $line[] = $v; }
        fputcsv($out, $line, ';');
    }
    exit;
}

$paid = array_filter($orders, function ($o) { return $o['_st'] === 'paid'; });
$paidSum = 0; foreach (glob($dir . '/RDM-*.json') ?: [] as $f) { $o = jread($f); if (($o['status'] ?? '') === 'paid') $paidSum += (int)($o['total'] ?? 0); }
$link = function (array $p) use ($t, $q, $only) { return '?' . http_build_query(array_filter(array_merge(['t' => $t, 'q' => $q, 'st' => $only], $p), function ($v) { return $v !== '' && $v !== null; })); };
$fulfillment = $selectedOrder ? fulfillment_read($orderFile) : [];
$selectedTrack = $fulfillment['tracking_number'] ?? '';
$selectedConfirmation = fulfillment_confirmation_status($selectedOrder, $mailLog);
$selectedTracking = fulfillment_tracking_status($selectedOrder, $fulfillment);
$hasDelivery = $selectedOrder && fulfillment_has_delivery($selectedOrder);
$canSend = $hasDelivery && $template && filter_var($selectedOrder['customer']['email'] ?? '', FILTER_VALIDATE_EMAIL);
?><!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title>Заказы — RUE DE MIRÓ</title>
<style>
:root{--ink:#1B1A19;--muted:#4A4846;--line:#D6D2CB;--bg:#F6F4F0;--card:#FFFFFF}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:14px/1.5 -apple-system,'Helvetica Neue',Arial,sans-serif}
header{padding:20px 24px 0}h1{margin:0 0 4px;font-size:20px;font-weight:500;letter-spacing:.04em}.sub{color:var(--muted);font-size:13px}
nav{display:flex;gap:8px;flex-wrap:wrap;padding:16px 24px}nav a{padding:8px 14px;border:1px solid var(--line);color:var(--ink);text-decoration:none;background:transparent}nav a.on{background:var(--card);border:2px solid var(--ink);padding:7px 13px}
form{display:flex;gap:8px;flex-wrap:wrap;align-items:center;padding:0 24px 12px}input[type=search]{flex:1;min-width:200px;min-height:40px;padding:0 12px;border:1px solid var(--line);font:inherit;background:var(--card)}
button,.btn{min-height:40px;padding:0 16px;border:1px solid var(--ink);background:var(--ink);color:#fff;font:inherit;font-size:12px;letter-spacing:.12em;text-transform:uppercase;text-decoration:none;display:inline-flex;align-items:center;cursor:pointer}.btn.o{background:transparent;color:var(--ink)}
.chips{display:flex;gap:6px;flex-wrap:wrap;padding:0 24px 12px}.chips a{font-size:12px;padding:4px 10px;border:1px solid var(--line);color:var(--ink);text-decoration:none}.chips a.on{border-color:var(--ink);background:var(--card)}
.wrap{margin:0 24px 24px;overflow:auto;border:1px solid var(--line);background:var(--card);max-height:calc(100vh - 230px)}
table{border-collapse:collapse;min-width:100%}th,td{padding:8px 10px;border-bottom:1px solid #ECE8E1;text-align:left;vertical-align:top}
th{position:sticky;top:0;background:var(--card);font-size:11px;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--muted);white-space:nowrap;border-bottom:1px solid var(--line)}
td{max-width:340px}td.n{white-space:nowrap}td.admin-note{min-width:190px;max-width:300px;white-space:pre-wrap;overflow-wrap:anywhere}.st-paid{font-weight:600}.st-failed,.st-error{color:#9A2B2B}.empty{padding:24px;color:var(--muted)}
td a,.order-editor a{color:inherit;text-underline-offset:3px}
.order-editor{max-width:680px;margin:0 24px 20px;padding:20px;border:1px solid var(--line);background:var(--card)}
.order-editor h2{margin:0 0 6px;font-size:19px;font-weight:500}.order-editor p{margin:8px 0}
.order-editor form{padding:12px 0 0;display:grid;gap:12px}.order-editor label{display:grid;gap:5px}
.order-editor label.check{display:flex;align-items:center;gap:8px}
.order-editor input[type=text],.order-editor textarea{width:100%;padding:8px 10px;border:1px solid var(--line);font:inherit;color:var(--ink);background:var(--card)}
.order-editor textarea{resize:vertical}.order-actions{display:flex;gap:8px;flex-wrap:wrap}
.order-mail{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr));gap:10px;margin:12px 0 0}.order-mail div{padding:10px 12px;border:1px solid var(--line);background:var(--bg)}
.order-mail dd{margin:3px 0 0}.mail-sent{color:#315545}.mail-failed{color:#9A2B2B}.order-mail time{display:inline-block;margin-left:4px}
.order-editor button[disabled]{opacity:.5;cursor:default}.notice{padding:9px 12px;background:var(--bg)}
@media (max-width:600px){header,nav,form,.chips{padding-left:16px;padding-right:16px}.order-editor,.wrap{margin:0 16px 16px}.wrap{max-height:none}}
</style></head><body>
<header><h1>RUE DE MIRÓ — заказы</h1>
<div class="sub">Заказов: <?= count($orders) ?> · оплачено: <?= count($paid) ?> на <?= admin_rub($paidSum) ?> · сертификатов: <?= count($certs) ?> · подписчиков: <?= count($subs) ?></div></header>
<nav><?php foreach ($tabs as $k => $v): ?><a href="?t=<?= $k ?>" class="<?= $k === $t ? 'on' : '' ?>"><?= e($v[0]) ?> · <?= count($v[1]) ?></a><?php endforeach; ?><a href="/admin/giveaway.php">Розыгрыш</a></nav>
<form method="get"><input type="hidden" name="t" value="<?= e($t) ?>"><?php if ($only !== ''): ?><input type="hidden" name="st" value="<?= e($only) ?>"><?php endif; ?>
<input type="search" name="q" value="<?= e($q) ?>" placeholder="Поиск: имя, телефон, почта, номер, код" aria-label="Поиск">
<button type="submit">Найти</button><?php if ($q !== ''): ?><a class="btn o" href="<?= e($link(['q' => ''])) ?>">Сбросить</a><?php endif; ?>
<a class="btn o" href="<?= e($link(['csv' => 1])) ?>">Скачать для Excel</a></form>
<?php if ($t === 'orders'): ?><div class="chips"><a href="<?= e($link(['st' => ''])) ?>" class="<?= $only === '' ? 'on' : '' ?>">все</a><?php foreach ($ORDER_ST as $k => $v): ?><a href="<?= e($link(['st' => $k])) ?>" class="<?= $only === $k ? 'on' : '' ?>"><?= e($v) ?></a><?php endforeach; ?></div><?php endif; ?>
<?php if ($t === 'orders' && $selectedOrder): ?>
<section class="order-editor" id="order-editor" aria-labelledby="order-editor-title">
<h2 id="order-editor-title">Заказ <?= e($requestedOrder) ?></h2>
<p class="sub"><?= e($selectedOrder['customer']['name'] ?? '') ?> · <?= e($selectedOrder['customer']['email'] ?? '') ?></p>
<dl class="order-mail">
<?php foreach (['Подтверждение оплаты' => $selectedConfirmation, 'Письмо с треком' => $selectedTracking] as $label => $status): ?>
<?php if ($status['state'] === 'na') continue; ?>
<div>
<dt class="sub"><?= e($label) ?></dt>
<dd><strong class="mail-<?= e($status['state']) ?>"><?= e($MAIL_ST[$status['state']] ?? $MAIL_ST['unknown']) ?></strong>
<?php if ($status['at']): ?><time class="sub" datetime="<?= e(is_int($status['at']) ? date('c', $status['at']) : $status['at']) ?>"><?= e(dt($status['at'])) ?></time><?php endif; ?>
</dd>
</div>
<?php endforeach; ?>
</dl>
<?php if (isset($notices[$notice])): ?><p class="notice" role="status"><?= e($notices[$notice]) ?></p><?php endif; ?>
<form method="post" action="<?= e('/admin/' . $link(['order' => $requestedOrder])) ?>#order-editor">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<?php if ($hasDelivery): ?>
<label>Трек-номер СДЭК
<input type="text" name="tracking_number" value="<?= e($selectedTrack) ?>" inputmode="numeric" maxlength="28" autocomplete="off"></label>
<?php if ($selectedTrack !== ''): ?>
<p class="sub"><a href="<?= e(fulfillment_tracking_url($selectedTrack)) ?>" target="_blank" rel="noopener noreferrer">Отследить в СДЭК ↗</a></p>
<?php endif; ?>
<label class="check"><input type="checkbox" name="shipped" value="1" <?= !empty($fulfillment['shipped_at']) ? 'checked' : '' ?>> Заказ отправлен / закрыт</label>
<?php if (!empty($fulfillment['shipped_at'])): ?><div class="sub">Отмечен <?= e(dt($fulfillment['shipped_at'])) ?></div><?php endif; ?>
<?php endif; ?>
<label>Мой комментарий
<textarea name="admin_comment" maxlength="2000" rows="3"><?= e($fulfillment['comment'] ?? '') ?></textarea>
<span class="sub">Внутренняя заметка. Видна только в админке.</span></label>
<div class="order-actions">
<button type="submit" name="action" value="save">Сохранить</button>
<?php if ($hasDelivery): ?><button type="submit" name="action" value="send" <?= $canSend ? '' : 'disabled' ?>>Отправить письмо с треком</button><?php endif; ?>
</div>
<?php if ($hasDelivery && !$template): ?><div class="sub">Кнопка станет доступна после согласования письма.</div>
<?php elseif ($hasDelivery && !$canSend): ?><div class="sub">В заказе нет корректного e-mail покупателя.</div><?php endif; ?>

</form>
<p><a href="<?= e($link([])) ?>">Вернуться к списку заказов</a></p>
</section>
<?php elseif ($t === 'orders' && $requestedOrder !== ''): ?><div class="order-editor" role="status">Заказ не найден.</div><?php endif; ?>
<div class="wrap"><?php if (!$rows): ?><div class="empty"><?= $q !== '' || $only !== '' ? 'Ничего не найдено.' : 'Пока пусто.' ?></div><?php else: ?>
<table><thead><tr><?php foreach ($cols as $c): ?><th><?= e($t === 'orders' && $c === 'Комментарий' ? 'Комментарий покупателя' : $c) ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><?php foreach ($cols as $c): $v = (string)($r[$c] ?? ''); ?><td class="<?= in_array($c, ['Дата', 'Номер', 'Итого', 'К оплате картой', 'Телефон', 'Код', 'Номинал', 'Остаток', 'Оплачен', 'Отправлен', 'Подписался', 'Подтвердил'], true) ? 'n' : '' ?><?= $c === 'Статус' && isset($r['_st']) ? ' st-' . e($r['_st']) : '' ?><?= $c === 'Мой комментарий' ? ' admin-note' : '' ?>"><?php
  if ($t === 'orders' && $c === 'Номер' && fulfillment_order_file($dir, $v)) {
      echo '<a href="' . e($link(['order' => $v])) . '#order-editor">' . e($v) . '</a>';
  }
  elseif ($c === 'Почта' || $c === 'Почта получателя' || $c === 'Почта покупателя') echo $v !== '' ? '<a href="mailto:' . e($v) . '">' . e($v) . '</a>' : '';
  elseif ($c === 'Телефон') echo $v !== '' ? '<a href="tel:' . e(preg_replace('/[^\d+]/', '', $v)) . '">' . e($v) . '</a>' : '';
  elseif ($c === 'Мой комментарий') echo e($v === '' ? '—' : $v);
  else echo e($v); ?></td><?php endforeach; ?></tr>
<?php endforeach; ?></tbody></table><?php endif; ?></div>
</body></html>

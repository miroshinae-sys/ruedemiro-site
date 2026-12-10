<?php
// Защищённый просмотр и экспорт заявок розыгрыша. Доступ регулируется admin/.htaccess.
declare(strict_types=1);
date_default_timezone_set('Europe/Moscow');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
$user = $_SERVER['REMOTE_USER'] ?? $_SERVER['REDIRECT_REMOTE_USER'] ?? $_SERVER['PHP_AUTH_USER'] ?? '';
if ($user === '') { http_response_code(403); exit('Доступ закрыт'); }

$path = dirname(__DIR__, 2) . '/giveaway-data/veter-winter-2026/entries.json';
$rows = is_file($path) ? json_decode((string)file_get_contents($path), true) : [];
if (!is_array($rows)) { http_response_code(500); exit('Не удалось прочитать заявки'); }
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function cell($v): string {
    $s = (string)$v;
    return preg_match('/^[=+\-@\t\r\n]/', $s) ? "'" . $s : $s;
}
function yes($v): string { return $v ? 'Да' : 'Нет'; }
$columns = ['Дата (МСК)', 'Имя', 'Telegram', 'Instagram', 'Почта', 'Телефон', 'Масло 1', 'Масло 2', 'Условия подтверждены', 'ПД', 'Новости', 'Версия согласий', 'Источник', 'Канал', 'Кампания', 'Метка'];
function row_values(array $r): array {
    return [
        date('d.m.Y H:i:s', strtotime($r['created_at'])), $r['name'], $r['telegram'], $r['instagram'],
        $r['email'], $r['phone'], strtoupper($r['oils'][0]), strtoupper($r['oils'][1]),
        yes($r['telegram_follow'] && $r['instagram_follow'] && $r['story'] && $r['rules']),
        yes($r['personal']), yes($r['marketing']), $r['consent_version'],
        $r['source']['utm_source'] ?? '', $r['source']['utm_medium'] ?? '', $r['source']['utm_campaign'] ?? '', $r['source']['utm_content'] ?? '',
    ];
}
if (isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="ruedemiro-giveaway-veter-winter-2026.csv"');
    $out = fopen('php://output', 'w');
    echo "\xEF\xBB\xBF";
    fputcsv($out, $columns, ';');
    foreach ($rows as $row) fputcsv($out, array_map('cell', row_values($row)), ';');
    fclose($out);
    exit;
}
?>
<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Заявки — RUE DE MIRÓ</title>
<style>
*{box-sizing:border-box}body{margin:0;font:14px/1.5 Arial,sans-serif;color:#1B1A19;background:#F6F4F0}main{padding:24px}h1{font-weight:400;font-size:26px;margin:0 0 10px}a{color:inherit}nav{display:flex;align-items:center;gap:18px;flex-wrap:wrap;margin:18px 0}.btn{display:inline-block;padding:10px 18px;background:#1B1A19;color:#fff;text-decoration:none}.wrap{overflow:auto;border:1px solid #D6D2CB;background:#fff}table{border-collapse:collapse;min-width:100%}th,td{border-bottom:1px solid #E8E4DE;text-align:left;padding:9px 12px;white-space:nowrap}th{background:#EAE8E4;font-weight:500}.empty{padding:20px}@media(max-width:600px){main{padding:16px}}
</style></head><body><main><h1>RUE DE MIRÓ — розыгрыш Veter Winter Fest</h1><div>Заявок: <?= count($rows) ?></div>
<nav><a href="/admin/">← К заказам</a><a class="btn" href="?csv=1">Скачать для Excel</a></nav>
<div class="wrap"><?php if (!$rows): ?><div class="empty">Пока нет заявок.</div><?php else: ?>
<table><thead><tr><?php foreach ($columns as $c): ?><th><?= e($c) ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><?php foreach (row_values($r) as $v): ?><td><?= e($v) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
</tbody></table><?php endif; ?></div></main></body></html>

<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/api/lib.php';
require_once dirname(__DIR__) . '/api/email/lib.php';

return [
    'subject' => 'Заказ {{order_id}} · трек-номер СДЭК',
    'text' => "{{greeting}}\n\nГотовим заказ № {{order_id}} к отправке. СДЭК уже присвоил вашей посылке трек-номер.\n\n"
        . "Трек-номер СДЭК — {{tracking_number}}\n{{delivery_method}}\nОтследить заказ: {{tracking_url}}\n\n"
        . "Данные о движении посылки появятся после передачи в СДЭК.\n\n"
        . "Если у вас есть вопросы о заказе, ответьте на это письмо или напишите нам в Telegram: https://t.me/ruedemiro_salut\n\n"
        . "С теплом,\nRUE DE MIRÓ\nsalut@ruedemiro.com\nhttps://ruedemiro.com/",
    'html' => order_email_layout('tracking', [
        '{{title}}' => 'Готовим заказ к отправке',
        '{{heading}}' => 'Готовим заказ<br>к отправке',
        '{{preheader}}' => 'СДЭК присвоил посылке трек-номер.',
        '{{intro}}' => 'СДЭК уже присвоил вашей посылке трек-номер.',
        '{{photo_alt}}' => 'Флаконы RUE DE MIRÓ и стальной поднос на снегу',
    ]),
];

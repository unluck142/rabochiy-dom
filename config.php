<?php

/**
 * Рабочий Дом — настройки сайта по умолчанию.
 *
 * Этот файл можно спокойно хранить в репозитории: секретов в нём нет.
 * Личные настройки (пароль админки, случайная строка admin_secret, ключ ВК и т. п.)
 * хранятся рядом в файле config.local.php — он создаётся только на хостинге
 * и не попадает в git (см. README).
 *
 * Подробности — в README.md, раздел «Как приходят заявки».
 */

$config = [
    // Куда приходят заявки
    'send_to_email' => true,
    'email_to' => 'kachkaryov2011@yandex.ru',
    'email_from' => 'noreply@xn----btbhbvqepdsvn0mqa.xn--p1ai',

    // ВКонтакте — необязательный дополнительный канал.
    // Чтобы включить: вписать в config.local.php ключ сообщества и получателей.
    'vk_group_token' => '',
    'vk_recipient_user_ids' => [],
    'vk_chat_id' => 0,

    // Админка (https://дом-трудолюбия.рф/admin.php).
    // Задаётся в config.local.php: admin_password — пароль, admin_secret — случайная строка 32+ символов.
    'admin_password' => '',
    'admin_secret' => '',

    // Откуда разрешено принимать заявки (без схемы, в нижнем регистре).
    'allowed_origins' => [
        'xn----btbhbvqepdsvn0mqa.xn--p1ai',
        'www.xn----btbhbvqepdsvn0mqa.xn--p1ai',
        'rabochiydom.ru',
        'www.rabochiydom.ru',
        'unluck142.github.io',
        '127.0.0.1',
        'localhost',
    ],

    'site_name' => 'Рабочий Дом',
    'site_url' => 'https://xn----btbhbvqepdsvn0mqa.xn--p1ai/',

    // Сайты, с которых принимаются заявки.
    // dom — основной сайт; craftum — старый сайт на Craftum (форма встраивается через zayavka.html).
    // 'short' попадает в тему письма (для dom используется название «Рабочий Дом»).
    'sources' => [
        'dom' => ['label' => 'дом-трудолюбия.рф (новый сайт)', 'short' => '', 'host' => 'xn----btbhbvqepdsvn0mqa.xn--p1ai'],
        'craftum' => ['label' => 'rabochiydom.ru (Craftum)', 'short' => 'rabochiydom.ru', 'host' => 'rabochiydom.ru'],
    ],

    // Папка с журналом заявок, блок-листом и кэшем (закрыта от веба через .htaccess).
    'data_dir' => __DIR__ . '/rd_data',

    'timezone' => 'Europe/Moscow',

    // Защита от частых отправок с одного IP, секунд.
    'min_interval_seconds' => 20,

    // Определять страну/город/провайдера по IP (через бесплатный сервис ipwho.is).
    'geo_lookup' => true,

    // ВКонтакте API
    'api_url' => 'https://api.vk.com/method/',
    'api_version' => '5.131',
];

$local = __DIR__ . '/config.local.php';
if (is_file($local)) {
    $override = require $local;
    if (is_array($override)) {
        $config = array_merge($config, $override);
    }
}

return $config;

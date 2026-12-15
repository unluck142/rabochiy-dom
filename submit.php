<?php

declare(strict_types=1);

/**
 * Рабочий Дом — обработчик формы «Оставьте номер — перезвоним».
 *
 * Заявка уходит в ВКонтакте (от имени сообщества — ключ доступа в config.php),
 * опционально дублируется на e-mail и всегда пишется в файл leads.log.
 * Если ВК недоступен, отвечает success:false — тогда страница-сайт сама
 * пробует запасной вариант (форма на FormSubmit / предложение позвонить).
 *
 * Проверка настроек:  submit.php?check=1
 * Отправка тестовой заявки:  submit.php?check=1&sendtest=1
 */

$CONFIG = require __DIR__ . '/config.php';

if (!is_array($CONFIG)) {
    $CONFIG = [];
}

date_default_timezone_set($CONFIG['timezone'] ?? 'Europe/Moscow');

$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
$origin = isset($_SERVER['HTTP_ORIGIN']) ? (string) $_SERVER['HTTP_ORIGIN'] : '';
$originHost = strtolower((string) (parse_url($origin, PHP_URL_HOST) ?: ''));
$allowed = array_map('strtolower', isset($CONFIG['allowed_origins']) && is_array($CONFIG['allowed_origins']) ? $CONFIG['allowed_origins'] : []);
$originOk = ($origin === '' || in_array($originHost, $allowed, true));

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
if ($originOk && $origin !== '') {
    header('Access-Control-Allow-Origin: https://' . $originHost);
    header('Vary: Origin');
}

if ($method === 'OPTIONS') {
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Accept, X-Requested-With');
    header('Access-Control-Max-Age: 600');
    http_response_code(204);
    exit;
}

/**
 * Ответ JSON и остановка скрипта.
 */
function rd_out(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * mbstring может быть отключён — используем простые аналоги.
 */
function rd_len(string $s): int
{
    return function_exists('mb_strlen') ? (int) mb_strlen($s, 'UTF-8') : strlen($s);
}

function rd_cut(string $s, int $limit): string
{
    if (function_exists('mb_substr')) {
        return (string) mb_substr($s, 0, $limit, 'UTF-8');
    }
    return strlen($s) > $limit ? substr($s, 0, $limit) : $s;
}

/**
 * POST-данные: JSON или обычная форма.
 */
function rd_input(): array
{
    $raw = file_get_contents('php://input');
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    return $_POST;
}

/**
 * Запрос к API ВКонтакте через cURL (или через потоки, если cURL нет).
 */
function rd_vk_request(string $apiUrl, string $method, array $params, string $token): array
{
    $params['v'] = $params['v'] ?? '5.131';
    $url = rtrim($apiUrl, '/') . '/' . $method;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
        ]);
        $body = curl_exec($ch);
        $error = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false) {
            return ['ok' => false, 'error' => 'network: ' . $error];
        }
    } else {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\nAuthorization: Bearer {$token}\r\n",
                'content' => http_build_query($params),
                'timeout' => 15,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            return ['ok' => false, 'error' => 'network: запрос не прошёл'];
        }
        $httpCode = 0;
        if (isset($http_response_header)) {
            foreach ($http_response_header as $line) {
                if (preg_match('/^HTTP\/[\d.]+ (\d{3})/', $line, $m)) {
                    $httpCode = (int) $m[1];
                }
            }
        }
    }

    $json = json_decode((string) $body, true);
    if (is_array($json) && isset($json['response'])) {
        return ['ok' => true, 'response' => $json['response']];
    }
    $code = is_array($json) && isset($json['error']['error_code']) ? $json['error']['error_code'] : 'http' . $httpCode;
    $text = is_array($json) && isset($json['error']['error_msg']) ? $json['error']['error_msg'] : 'неожиданный ответ API';

    return ['ok' => false, 'error' => $code . ': ' . $text];
}

/**
 * Отправка текста заявки получателям в ВК.
 */
function rd_send_vk(array $config, string $text): array
{
    $token = trim((string) ($config['vk_group_token'] ?? ''));
    if ($token === '') {
        return ['ok' => false, 'error' => 'ключ доступа сообщества не заполнен (config.php)'];
    }

    $chatId = (int) ($config['vk_chat_id'] ?? 0);
    $users = array_values(array_filter(array_map('intval', (array) ($config['vk_recipient_user_ids'] ?? []))));

    if (!$chatId && !$users) {
        return ['ok' => false, 'error' => 'не указан получатель: vk_chat_id или vk_recipient_user_ids'];
    }

    $params = [
        'message' => $text,
        'random_id' => random_int(1, 2000000000),
        'disable_mentions' => 1,
        'dont_parse_links' => 1,
        'v' => (string) ($config['api_version'] ?? '5.131'),
    ];

    if ($chatId) {
        $params['peer_id'] = 2000000000 + $chatId;
    } else {
        // messages.send умеет отправлять нескольким пользователям ключом сообщества
        $params['user_ids'] = implode(',', $users);
    }

    return rd_vk_request((string) ($config['api_url'] ?? 'https://api.vk.com/method/'), 'messages.send', $params, $token);
}

/**
 * Дублирование на e-mail (нужно, чтобы на хостинге была подключена почта домена).
 */
function rd_send_mail(array $config, string $name, string $phone): array
{
    if (empty($config['send_to_email'])) {
        return ['ok' => false, 'skipped' => true];
    }
    $to = trim((string) ($config['email_to'] ?? ''));
    if ($to === '' || !function_exists('mail')) {
        return ['ok' => false, 'error' => 'почта не настроена на хостинге'];
    }
    $subject = '=?UTF-8?B?' . base64_encode('Заявка с сайта ' . ($config['site_name'] ?? 'Рабочий Дом')) . '?=';
    $bodyPlain = "Имя: {$name}\nТелефон: {$phone}\n\n" . ($config['site_url'] ?? '');
    $headers = implode("\r\n", [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'From: ' . ($config['site_name'] ?? 'Рабочий Дом') . ' <' . ($config['email_from'] ?? $to) . '>',
    ]);

    return ['ok' => @mail($to, $subject, $bodyPlain, $headers)];
}

/**
 * Запись в журнал заявок.
 */
function rd_log(array $config, array $row): void
{
    $file = (string) ($config['log_file'] ?? '');
    if ($file === '') {
        return;
    }
    $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($line === false) {
        return;
    }
    @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
}

$input = rd_input();
$ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
$ua = isset($_SERVER['HTTP_USER_AGENT']) ? rd_cut((string) $_SERVER['HTTP_USER_AGENT'], 180) : '';
$isAjax = (strpos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false)
    || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

// ---- Режим проверки настроек: submit.php?check=1 ----
if (isset($_GET['check'])) {
    $token = trim((string) ($CONFIG['vk_group_token'] ?? ''));
    $chatId = (int) ($CONFIG['vk_chat_id'] ?? 0);
    $users = array_values(array_filter(array_map('intval', (array) ($CONFIG['vk_recipient_user_ids'] ?? []))));
    $logFile = (string) ($CONFIG['log_file'] ?? '');

    $report = [
        'php' => PHP_VERSION,
        'curl' => function_exists('curl_init'),
        'mail' => function_exists('mail'),
        'mbstring' => function_exists('mb_strlen'),
        'token_set' => $token !== '',
        'token_prefix' => $token !== '' ? rd_cut($token, 6) . '…' : null,
        'recipients_users' => $users,
        'recipients_chat' => $chatId,
        'log_writable' => is_file($logFile) ? is_writable($logFile) : @is_writable(dirname($logFile)),
        'site_url' => $CONFIG['site_url'] ?? null,
    ];

    if ($token !== '') {
        $ping = rd_vk_request(
            (string) ($CONFIG['api_url'] ?? 'https://api.vk.com/method/'),
            'groups.get',
            ['group_id' => 0, 'v' => (string) ($CONFIG['api_version'] ?? '5.131')],
            $token
        );
        $report['vk_token_works'] = $ping['ok'];
        if (!$ping['ok']) {
            $report['vk_error'] = $ping['error'];
        }
    }

    if (isset($_GET['sendtest'])) {
        $report['test_send'] = rd_send_vk($CONFIG, '✅ Проверка формы сайта ' . ($CONFIG['site_name'] ?? 'Рабочий Дом') . ': заявки будут приходить в ВК. Перезвоните по тестовому номеру не нужно.');
    }

    rd_out(['success' => true, 'check' => $report]);
}

if (!$originOk) {
    rd_out(['success' => false, 'error' => 'origin_not_allowed'], 403);
}

if ($method !== 'POST') {
    rd_out(['success' => false, 'error' => 'method_not_allowed'], 405);
}

// Ловушка для спам-ботов: заполненное скрытое поле = молча «принимаем» и ничего не шлём.
if (trim((string) ($input['_honey'] ?? '')) !== '') {
    rd_out(['success' => true, 'ignored' => true]);
}

$name = trim((string) ($input['name'] ?? ''));
$name = preg_replace('/\s+/u', ' ', $name) ?? $name;
$name = rd_cut($name, 60);

$phone = trim((string) ($input['phone'] ?? ''));
$phone = preg_replace('/[^\d+\-\s()]/u', '', $phone) ?? $phone;
$phone = trim(preg_replace('/\s+/u', ' ', $phone) ?? $phone);
$digits = preg_replace('/\D/', '', $phone) ?? '';

$consent = !empty($input['consent']);

$errors = [];
if (rd_len($name) < 2) {
    $errors['name'] = 'Укажите, как к вам обращаться.';
}
if (strlen($digits) < 10 || strlen($digits) > 15) {
    $errors['phone'] = 'Укажите корректный номер телефона.';
}
if (!$consent) {
    $errors['consent'] = 'Нет согласия на обработку данных.';
}
if ($errors) {
    rd_out(['success' => false, 'errors' => $errors], 422);
}

// Простая защита от частых отправок с одного адреса.
$interval = max(0, (int) ($CONFIG['min_interval_seconds'] ?? 20));
if ($interval > 0 && $ip !== '') {
    $bucket = sys_get_temp_dir() . '/rd_' . substr(md5($ip), 0, 16);
    $last = (int) @file_get_contents($bucket);
    if ($last > 0 && (time() - $last) < $interval) {
        rd_out(['success' => false, 'error' => 'too_often'], 429);
    }
    @file_put_contents($bucket, (string) time());
}

$page = rd_cut((string) ($input['_url'] ?? ($CONFIG['site_url'] ?? '')), 200);
$messageText = '🔔 Новая заявка с сайта ' . ($CONFIG['site_name'] ?? 'Рабочий Дом') . "\n"
    . 'Имя: ' . $name . "\n"
    . 'Телефон: ' . $phone . "\n"
    . 'Страница: ' . $page . "\n"
    . 'Время: ' . date('d.m.Y H:i') . ' (МСК)';

$vk = rd_send_vk($CONFIG, $messageText);
$mail = rd_send_mail($CONFIG, $name, $phone);
$success = !empty($vk['ok']) || !empty($mail['ok']);

rd_log($CONFIG, [
    'time' => date('c'),
    'name' => $name,
    'phone' => $phone,
    'ip' => $ip,
    'ua' => $ua,
    'page' => $page,
    'vk_ok' => !empty($vk['ok']),
    'vk_error' => $vk['error'] ?? null,
    'mail_ok' => !empty($mail['ok']),
]);

if (!$success && !$isAjax) {
    header('Location: ' . rtrim((string) ($CONFIG['site_url'] ?? '/'), '/') . '/index.html?error=1#form');
    exit;
}

if ($success && !$isAjax) {
    header('Location: ' . (string) ($CONFIG['thanks_url'] ?? ($CONFIG['site_url'] ?? '/')));
    exit;
}

rd_out([
    'success' => $success,
    'channels' => [
        'vk' => !empty($vk['ok']),
        'mail' => !empty($mail['ok']),
        'log' => true,
    ],
    'error' => $success ? null : ($vk['error'] ?? 'не удалось отправить заявку'),
]);

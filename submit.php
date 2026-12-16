<?php

declare(strict_types=1);

/**
 * Рабочий Дом — приём заявки с формы «Оставьте номер — перезвоним».
 *
 * Что делает:
 *  1) проверяет блок-лист (IP, телефон, ID посетителя) — заблокированному отправителю
 *     отвечает «успешно», но заявку не отправляет, а только записывает попытку в журнал;
 *  2) проверяет поля (имя, телефон, согласие), ловушку для ботов и частоту отправок;
 *  3) собирает сведения об отправителе (IP, география, устройство, экран, время заполнения);
 *  4) отправляет письмо на e-mail из настроек (с кнопками «заблокировать» и ссылкой в админку);
 *     при желании дублирует в ВКонтакте;
 *  5) всегда пишет заявку в журнал rd_data/leads.jsonl (виден в admin.php).
 *
 * Если отправка не удалась (success:false), сайт сам пробует запасной канал через FormSubmit.
 */

$CONFIG = require __DIR__ . '/config.php';
if (!is_array($CONFIG)) {
    $CONFIG = [];
}
require __DIR__ . '/lib.php';

date_default_timezone_set((string) ($CONFIG['timezone'] ?? 'Europe/Moscow'));

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
$originHost = strtolower((string) (parse_url($origin, PHP_URL_HOST) ?: ''));
$allowed = array_map('strtolower', is_array($CONFIG['allowed_origins'] ?? null) ? $CONFIG['allowed_origins'] : []);
$originOk = ($origin === '' || in_array($originHost, $allowed, true));

if ($originOk && preg_match('~^https?://~', $origin)) {
    header('Access-Control-Allow-Origin: ' . $origin);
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
 * Клиентские сведения о браузере — только известные поля, без мусора.
 */
function rd_clean_client($raw): array
{
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach (['screen', 'viewport', 'tz', 'lang', 'platform'] as $key) {
        if (isset($raw[$key]) && is_scalar($raw[$key])) {
            $out[$key] = rd_cut(trim((string) $raw[$key]), 40);
        }
    }
    foreach (['touch', 'webdriver'] as $key) {
        if (array_key_exists($key, $raw)) {
            $out[$key] = (bool) $raw[$key];
        }
    }
    if (isset($raw['elapsed']) && is_numeric($raw['elapsed'])) {
        $out['elapsed'] = max(0, min(86400, round((float) $raw['elapsed'], 1)));
    }
    return $out;
}

$input = rd_input();
$isAjax = (stripos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false)
    || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

$siteUrl = rtrim((string) ($CONFIG['site_url'] ?? ''), '/') . '/';
$thanksUrl = $siteUrl . 'thanks.html';
$failUrl = $siteUrl . 'index.html?error=1#form';

if (!$originOk) {
    rd_out(['success' => false, 'error' => 'origin_not_allowed'], 403);
}

if ($method !== 'POST') {
    rd_out(['success' => false, 'error' => 'method_not_allowed'], 405);
}

// Ловушка для спам-ботов: заполненное скрытое поле — молча «принимаем» и ничего не шлём.
if (trim((string) ($input['_honey'] ?? '')) !== '') {
    rd_out(['success' => true, 'ignored' => true]);
}

$ip = rd_client_ip();
$userAgent = rd_cut(trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 400);
$acceptLang = rd_cut(trim((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')), 120);
$page = rd_cut(trim((string) ($input['_url'] ?? $siteUrl)), 200);
$vid = rd_vid_clean((string) ($input['vid'] ?? ''));
$client = rd_clean_client($input['client'] ?? null);

// Источник заявки: dom (новый сайт) или craftum (старый сайт на Craftum, форма в iframe zayavka.html).
$sources = is_array($CONFIG['sources'] ?? null) ? $CONFIG['sources'] : [];
$source = 'dom';
$sourceInput = strtolower(trim((string) ($input['source'] ?? '')));
if ($sourceInput !== '' && isset($sources[$sourceInput])) {
    $source = $sourceInput;
}
foreach ($sources as $srcKey => $srcInfo) {
    $srcHost = strtolower(trim((string) ($srcInfo['host'] ?? '')));
    if ($srcHost !== '' && $originHost === $srcHost) {
        $source = (string) $srcKey;
        break;
    }
}

$name = trim((string) ($input['name'] ?? ''));
$name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
$name = rd_cut($name, 60);

$rawPhone = (string) ($input['phone'] ?? '');
$phone = rd_norm_phone(rd_cut($rawPhone, 40));
$consent = !empty($input['consent']);

$blocks = rd_blocklist_load($CONFIG);
$hits = rd_blocklist_hit($blocks, $ip, $phone['key'], $vid);

$dataDir = rd_data_dir($CONFIG);
$leadsFile = rd_leads_file($CONFIG);

$newId = date('Ymd-His') . '-' . bin2hex(random_bytes(3));

/**
 * Базовая запись журнала.
 */
function rd_base_lead(string $id, string $name, array $phone, bool $consent, string $ip, string $vid, string $page, string $ua, string $acceptLang, array $client): array
{
    return [
        'id' => $id,
        'time' => date('c'),
        'status' => 'error',
        'blocked_by' => [],
        'name' => $name,
        'phone' => $phone['display'],
        'phone_key' => $phone['key'],
        'consent' => $consent,
        'ip' => $ip,
        'vid' => $vid,
        'page' => $page,
        'geo' => null,
        'ua' => $ua,
        'ua_info' => rd_parse_ua($ua),
        'client' => $client,
        'accept_lang' => $acceptLang,
        'flags' => ['fast' => false, 'webdriver' => false, 'bot_ua' => false, 'repeat_ip' => false],
        'channels' => ['email' => false, 'vk' => false],
        'error' => null,
    ];
}

// ---------------------------------------------------------------------------
// 1. Заблокированный отправитель: заявку не отправляем, попытку записываем.
// ---------------------------------------------------------------------------
if ($hits) {
    $lead = rd_base_lead($newId, $name, $phone, $consent, $ip, $vid, $page, $userAgent, $acceptLang, $client);
    $lead['source'] = $source;
    $lead['status'] = 'blocked';
    $lead['blocked_by'] = $hits;
    $lead['geo'] = rd_geo_lookup($ip, $CONFIG);
    rd_lead_append($CONFIG, $lead);
    if ($isAjax) {
        rd_out(['success' => true, 'ignored' => true]);
    }
    header('Location: ' . $thanksUrl);
    exit;
}

// ---------------------------------------------------------------------------
// 2. Проверка полей.
// ---------------------------------------------------------------------------
$errors = [];
if (rd_len($name) < 2) {
    $errors['name'] = 'Укажите, как к вам обращаться.';
}
if (strlen($phone['digits']) < 10 || strlen($phone['digits']) > 15) {
    $errors['phone'] = 'Укажите корректный номер телефона.';
}
if (!$consent) {
    $errors['consent'] = 'Нет согласия на обработку данных.';
}
if ($errors) {
    if ($isAjax) {
        rd_out(['success' => false, 'errors' => $errors], 422);
    }
    header('Location: ' . $failUrl);
    exit;
}

// ---------------------------------------------------------------------------
// 3. Защита от слишком частых отправок с одного IP.
// ---------------------------------------------------------------------------
$interval = max(0, (int) ($CONFIG['min_interval_seconds'] ?? 20));
if ($interval > 0 && $ip !== '') {
    $rateDir = $dataDir . '/rate';
    if (!is_dir($rateDir)) {
        @mkdir($rateDir, 0755, true);
    }
    $bucket = $rateDir . '/' . md5($ip);
    $last = (int) @file_get_contents($bucket);
    if ($last > 0 && (time() - $last) < $interval) {
        if ($isAjax) {
            rd_out(['success' => false, 'error' => 'too_often'], 429);
        }
        header('Location: ' . $failUrl);
        exit;
    }
    @file_put_contents($bucket, (string) time(), LOCK_EX);
}

// ---------------------------------------------------------------------------
// 4. Сведения об отправителе: география, флаги.
// ---------------------------------------------------------------------------
$lead = rd_base_lead($newId, $name, $phone, $consent, $ip, $vid, $page, $userAgent, $acceptLang, $client);
$lead['source'] = $source;
$lead['geo'] = rd_geo_lookup($ip, $CONFIG);

$uaInfo = rd_parse_ua($userAgent);
$flags = ['fast' => false, 'webdriver' => false, 'bot_ua' => !empty($uaInfo['bot']), 'repeat_ip' => false];
if (isset($client['elapsed']) && is_numeric($client['elapsed']) && (float) $client['elapsed'] < 2.0) {
    $flags['fast'] = true;
}
if (!empty($client['webdriver'])) {
    $flags['webdriver'] = true;
}
if ($ip !== '') {
    $recent = 0;
    $dayAgo = time() - 86400;
    foreach (rd_leads_all($CONFIG) as $row) {
        if (($row['ip'] ?? '') !== $ip || ($row['status'] ?? '') === 'blocked') {
            continue;
        }
        $ts = strtotime((string) ($row['time'] ?? ''));
        if ($ts && $ts >= $dayAgo) {
            $recent++;
        }
    }
    if ($recent >= 1) {
        $flags['repeat_ip'] = true;
    }
}
$lead['flags'] = $flags;

// ---------------------------------------------------------------------------
// 5. Отправка: почта (основной канал) + ВК (если настроен).
// ---------------------------------------------------------------------------
$mailResult = rd_send_mail($CONFIG, $lead);
$lead['channels']['email'] = !empty($mailResult['ok']);

$vkResult = ['ok' => false, 'error' => 'не настроен'];
if (rd_vk_configured($CONFIG)) {
    $geoText = rd_geo_text(is_array($lead['geo']) ? $lead['geo'] : null);
    $vkSourceInfo = is_array($CONFIG['sources'][$source] ?? null) ? $CONFIG['sources'][$source] : [];
    $vkSourceLabel = (string) ($vkSourceInfo['label'] ?? '');
    $vkText = '🔔 Новая заявка с сайта «' . (string) ($CONFIG['site_name'] ?? 'Рабочий Дом') . "»\n"
        . ($vkSourceLabel !== '' ? 'Сайт: ' . $vkSourceLabel . "\n" : '')
        . 'Имя: ' . $name . "\n"
        . 'Телефон: ' . $phone['display'] . "\n"
        . 'IP: ' . ($ip !== '' ? $ip : '—') . ($geoText !== 'не определено' ? ' (' . $geoText . ')' : '') . "\n"
        . 'Устройство: ' . (string) ($lead['ua_info']['text'] ?? 'не определено') . "\n"
        . 'Время: ' . date('d.m.Y H:i') . ' (МСК)' . "\n"
        . 'Админка: ' . rd_admin_url($CONFIG);
    $vkResult = rd_send_vk($CONFIG, $vkText);
    $lead['channels']['vk'] = !empty($vkResult['ok']);
}

$success = !empty($mailResult['ok']) || !empty($vkResult['ok']);
$lead['status'] = $success ? 'delivered' : 'error';
$lead['error'] = $success ? null : trim(($mailResult['error'] ?? 'письмо не отправлено') . '; ВК: ' . ($vkResult['error'] ?? 'не настроен'));

rd_lead_append($CONFIG, $lead);

if ($isAjax) {
    rd_out([
        'success' => $success,
        'channels' => $lead['channels'],
        'error' => $success ? null : $lead['error'],
    ]);
}
header('Location: ' . ($success ? $thanksUrl : $failUrl));
exit;

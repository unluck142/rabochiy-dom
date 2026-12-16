<?php

declare(strict_types=1);

/**
 * Рабочий Дом — общие функции для submit.php и admin.php.
 * Напрямую из браузера файл ничего не выводит (доступ к нему закрыт в .htaccess).
 */

/* -------------------------------------------------------------------------
 * Строки и данные
 * ---------------------------------------------------------------------- */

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

function rd_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * POST-данные: JSON (fetch) или обычная HTML-форма.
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

function rd_valid_ip(string $ip): bool
{
    return $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false;
}

function rd_is_public_ip(string $ip): bool
{
    return rd_valid_ip($ip)
        && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

/**
 * Реальный IP посетителя.
 * На shared-хостинге PHP часто работает за nginx-прокси: тогда REMOTE_ADDR —
 * внутренний адрес (127.0.0.1 или приватный), а настоящий IP приходит в
 * заголовках X-Real-IP / X-Forwarded-For. Если REMOTE_ADDR публичный — берём его.
 */
function rd_client_ip(): string
{
    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if (rd_is_public_ip($remote)) {
        return $remote;
    }

    // Заголовок, который nginx ставит сам (подделать из браузера нельзя)
    $real = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
    if (rd_is_public_ip($real)) {
        return $real;
    }

    // В X-Forwarded-For настоящий клиент — последний публичный адрес в цепочке
    $xff = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($xff !== '') {
        $parts = array_reverse(array_map('trim', explode(',', $xff)));
        foreach ($parts as $candidate) {
            if (rd_is_public_ip($candidate)) {
                return $candidate;
            }
        }
    }

    // Локальные тесты и частные сети — оставляем как есть
    return rd_valid_ip($remote) ? $remote : '';
}

/**
 * Телефон: как показать, только цифры и ключ для блокировки.
 * 89641234567, +7 964 123-45-67 и 7 (964) 123-45-67 дают один ключ 79641234567.
 */
function rd_norm_phone(string $raw): array
{
    $clean = preg_replace('/[^\d+\-\s()]/u', '', $raw) ?? $raw;
    $display = trim(preg_replace('/\s+/u', ' ', $clean) ?? $clean);
    $digits = preg_replace('/\D/', '', $clean) ?? '';
    $key = $digits;
    if (strlen($digits) === 11 && $digits[0] === '8') {
        $key = '7' . substr($digits, 1);
    } elseif (strlen($digits) === 10) {
        $key = '7' . $digits;
    }
    return ['display' => $display, 'digits' => $digits, 'key' => $key];
}

function rd_vid_clean(string $raw): string
{
    $raw = strtolower(trim($raw));
    return preg_match('/^[a-z0-9]{12,32}$/', $raw) ? $raw : '';
}

/* -------------------------------------------------------------------------
 * Файлы данных (rd_data/)
 * ---------------------------------------------------------------------- */

function rd_data_dir(array $config): string
{
    $dir = trim((string) ($config['data_dir'] ?? ''));
    if ($dir === '') {
        $dir = __DIR__ . '/rd_data';
    }
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents(
            $ht,
            "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n"
        );
    }
    return $dir;
}

function rd_json_read(string $file, array $default = []): array
{
    if (!is_file($file)) {
        return $default;
    }
    $raw = @file_get_contents($file);
    if (!is_string($raw) || $raw === '') {
        return $default;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : $default;
}

function rd_json_write(string $file, array $data): bool
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) {
        return false;
    }
    return @file_put_contents($file, $json, LOCK_EX) !== false;
}

function rd_leads_file(array $config): string
{
    return rd_data_dir($config) . '/leads.jsonl';
}

/**
 * Добавить запись о заявке (или о заблокированной попытке) в журнал.
 */
function rd_lead_append(array $config, array $lead): void
{
    $line = json_encode($lead, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($line !== false) {
        @file_put_contents(rd_leads_file($config), $line . "\n", FILE_APPEND | LOCK_EX);
    }
}

/**
 * Все записи журнала (в порядке добавления).
 */
function rd_leads_all(array $config): array
{
    $file = rd_leads_file($config);
    if (!is_file($file)) {
        return [];
    }
    $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return [];
    }
    $out = [];
    foreach ($lines as $line) {
        $row = json_decode($line, true);
        if (is_array($row)) {
            $out[] = $row;
        }
    }
    return $out;
}

/* -------------------------------------------------------------------------
 * Блок-лист (IP, телефон, посетитель)
 * ---------------------------------------------------------------------- */

function rd_blocklist_load(array $config): array
{
    $data = rd_json_read(rd_data_dir($config) . '/blocklist.json', []);
    return [
        'ip' => is_array($data['ip'] ?? null) ? $data['ip'] : [],
        'phone' => is_array($data['phone'] ?? null) ? $data['phone'] : [],
        'vid' => is_array($data['vid'] ?? null) ? $data['vid'] : [],
    ];
}

function rd_blocklist_save(array $config, array $blocks): bool
{
    return rd_json_write(rd_data_dir($config) . '/blocklist.json', $blocks);
}

/**
 * Какие признаки из блок-листа совпали с отправителем.
 */
function rd_blocklist_hit(array $blocks, string $ip, string $phoneKey, string $vid): array
{
    $hits = [];
    if ($ip !== '' && isset($blocks['ip'][$ip])) {
        $hits[] = 'ip';
    }
    if ($phoneKey !== '' && isset($blocks['phone'][$phoneKey])) {
        $hits[] = 'phone';
    }
    if ($vid !== '' && isset($blocks['vid'][$vid])) {
        $hits[] = 'vid';
    }
    return $hits;
}

/* -------------------------------------------------------------------------
 * Подписи и авторизация администратора
 * ---------------------------------------------------------------------- */

function rd_secret(array $config): string
{
    $secret = trim((string) ($config['admin_secret'] ?? ''));
    return $secret !== '' ? $secret : 'rabochiy-dom-change-admin-secret';
}

function rd_sign(string $data, array $config): string
{
    return hash_hmac('sha256', $data, rd_secret($config));
}

function rd_verify(string $data, string $sign, array $config): bool
{
    return $sign !== '' && hash_equals(rd_sign($data, $config), $sign);
}

function rd_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function rd_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('rdadmin');
    $params = ['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax'];
    if (rd_is_https()) {
        $params['secure'] = true;
    }
    session_set_cookie_params($params);
    @session_start();
}

function rd_admin_configured(array $config): bool
{
    return trim((string) ($config['admin_password'] ?? '')) !== '';
}

function rd_remember_cookie_name(): string
{
    return 'rd_admin_remember';
}

function rd_admin_logged_in(array $config): bool
{
    rd_session_start();
    if (!empty($_SESSION['rd_admin'])) {
        return true;
    }
    $cookie = $_COOKIE[rd_remember_cookie_name()] ?? '';
    if (is_string($cookie) && strpos($cookie, '.') !== false) {
        [$exp, $sig] = explode('.', $cookie, 2);
        $sig = (string) $sig;
        $exp = (string) $exp;
        if (ctype_digit($exp) && (int) $exp > time() && rd_verify('remember|' . $exp, $sig, $config)) {
            $_SESSION['rd_admin'] = true;
            return true;
        }
    }
    return false;
}

function rd_admin_login(array $config, string $password, bool $remember): bool
{
    if (!rd_admin_configured($config)) {
        return false;
    }
    if (!hash_equals((string) $config['admin_password'], $password)) {
        return false;
    }
    rd_session_start();
    session_regenerate_id(true);
    $_SESSION['rd_admin'] = true;
    if ($remember) {
        $exp = time() + 30 * 86400;
        $value = $exp . '.' . rd_sign('remember|' . $exp, $config);
        setcookie(rd_remember_cookie_name(), $value, [
            'expires' => $exp,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => rd_is_https(),
        ]);
    }
    return true;
}

function rd_admin_logout(): void
{
    rd_session_start();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $p['path'] ?: '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => !empty($p['secure']),
        ]);
    }
    setcookie(rd_remember_cookie_name(), '', ['expires' => time() - 3600, 'path' => '/']);
    session_destroy();
}

function rd_csrf_token(): string
{
    rd_session_start();
    if (empty($_SESSION['rd_csrf']) || !is_string($_SESSION['rd_csrf'])) {
        $_SESSION['rd_csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['rd_csrf'];
}

function rd_csrf_check(string $token): bool
{
    rd_session_start();
    return !empty($_SESSION['rd_csrf']) && is_string($_SESSION['rd_csrf']) && hash_equals($_SESSION['rd_csrf'], $token);
}

/* -------------------------------------------------------------------------
 * Устройство и география отправителя
 * ---------------------------------------------------------------------- */

function rd_parse_ua(string $ua): array
{
    $u = ' ' . $ua . ' ';
    $os = 'не определено';
    $device = 'ПК';
    $browser = 'не определён';
    $bot = (bool) preg_match('/bot|crawl|spider|slurp|yandex(?:images|metrika|bot)|curl|wget|python|php|go-http|headless|scrapy|axios|node-fetch|okhttp|facebookexternalhit/i', $u);

    if (preg_match('/iPhone/i', $u)) {
        $os = 'iPhone';
        $device = 'Смартфон';
        if (preg_match('/OS (\d+[_\d]*) like Mac OS X/i', $u, $m)) {
            $os .= ' · iOS ' . str_replace('_', '.', $m[1]);
        }
    } elseif (preg_match('/iPad/i', $u)) {
        $os = 'iPad';
        $device = 'Планшет';
    } elseif (preg_match('/Android\s*([\d.]+)?/i', $u, $m)) {
        $os = 'Android' . (!empty($m[1]) ? ' ' . $m[1] : '');
        $device = preg_match('/Mobile/i', $u) ? 'Смартфон' : 'Планшет';
    } elseif (preg_match('/Windows NT 10\.0/i', $u)) {
        $os = 'Windows 10/11';
    } elseif (preg_match('/Windows NT 6\.3/i', $u)) {
        $os = 'Windows 8.1';
    } elseif (preg_match('/Windows NT 6\.1/i', $u)) {
        $os = 'Windows 7';
    } elseif (preg_match('/Windows/i', $u)) {
        $os = 'Windows';
    } elseif (preg_match('/Mac OS X/i', $u)) {
        $os = 'macOS';
        $device = 'Mac';
    } elseif (preg_match('/Linux/i', $u)) {
        $os = 'Linux';
    }

    if (preg_match('/YaBrowser\/([\d.]+)/i', $u, $m)) {
        $browser = 'Яндекс Браузер ' . $m[1];
    } elseif (preg_match('/Edg(?:A|iOS)?\/([\d.]+)/i', $u, $m)) {
        $browser = 'Edge ' . $m[1];
    } elseif (preg_match('/OPR\/([\d.]+)/i', $u, $m)) {
        $browser = 'Opera ' . $m[1];
    } elseif (preg_match('/VKAndroid|VKIO|VK\/[\d.]+/i', $u)) {
        $browser = 'VK Browser';
    } elseif (preg_match('/Firefox\/([\d.]+)/i', $u, $m)) {
        $browser = 'Firefox ' . $m[1];
    } elseif (preg_match('/Chrome\/([\d.]+)/i', $u, $m)) {
        $browser = 'Chrome ' . $m[1];
    } elseif (preg_match('/Version\/([\d.]+).*Safari/i', $u, $m)) {
        $browser = 'Safari ' . $m[1];
    } elseif (preg_match('/Safari/i', $u)) {
        $browser = 'Safari';
    }

    if ($bot) {
        $device = 'Бот / скрипт';
    }

    return [
        'os' => rd_cut($os, 60),
        'browser' => rd_cut($browser, 60),
        'device' => $device,
        'bot' => $bot,
        'text' => rd_cut($browser . ' · ' . $os . ' · ' . $device, 160),
    ];
}

/**
 * География IP через ipwho.is (бесплатно, без ключа). Результат кэшируется.
 */
function rd_geo_lookup(string $ip, array $config): ?array
{
    if (empty($config['geo_lookup']) || !rd_is_public_ip($ip)) {
        return null;
    }
    $cacheFile = rd_data_dir($config) . '/geo_cache.json';
    $cache = rd_json_read($cacheFile, []);
    if (array_key_exists($ip, $cache)) {
        return is_array($cache[$ip]) ? $cache[$ip] : null;
    }

    $url = 'https://ipwho.is/' . rawurlencode($ip) . '?fields=success,country,country_code,region,city,connection';
    $body = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_USERAGENT => 'RabochiyDom/1.0',
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => 3, 'header' => "User-Agent: RabochiyDom/1.0\r\n"]]);
        $body = @file_get_contents($url, false, $ctx);
    }

    $geo = null;
    if (is_string($body) && $body !== '') {
        $d = json_decode($body, true);
        if (is_array($d) && !empty($d['success'])) {
            $conn = is_array($d['connection'] ?? null) ? $d['connection'] : [];
            $geo = [
                'country' => rd_cut((string) ($d['country'] ?? ''), 80),
                'country_code' => strtoupper(rd_cut((string) ($d['country_code'] ?? ''), 2)),
                'region' => rd_cut((string) ($d['region'] ?? ''), 100),
                'city' => rd_cut((string) ($d['city'] ?? ''), 100),
                'isp' => rd_cut((string) ($conn['org'] ?? ($conn['isp'] ?? '')), 120),
            ];
        }
    }

    $cache[$ip] = $geo;
    if (count($cache) > 2000) {
        $cache = array_slice($cache, -1500, null, true);
    }
    rd_json_write($cacheFile, $cache);
    return $geo;
}

function rd_flag_emoji(string $countryCode): string
{
    $cc = strtoupper($countryCode);
    if (!preg_match('/^[A-Z]{2}$/', $cc) || !function_exists('mb_ord') || !function_exists('mb_chr')) {
        return '';
    }
    $a = mb_ord($cc[0], 'UTF-8') + 127397;
    $b = mb_ord($cc[1], 'UTF-8') + 127397;
    return mb_chr($a, 'UTF-8') . mb_chr($b, 'UTF-8');
}

function rd_geo_text(?array $geo): string
{
    if (!$geo) {
        return 'не определено';
    }
    $parts = [];
    $flag = rd_flag_emoji((string) ($geo['country_code'] ?? ''));
    if (!empty($geo['country'])) {
        $parts[] = trim($flag . ' ' . $geo['country']);
    }
    $region = (string) ($geo['region'] ?? '');
    $city = (string) ($geo['city'] ?? '');
    if ($city !== '' && $city !== $region) {
        $parts[] = $city;
    }
    if ($region !== '') {
        $parts[] = $region;
    }
    if (!empty($geo['isp'])) {
        $parts[] = $geo['isp'];
    }
    return $parts ? implode(', ', $parts) : 'не определено';
}

/* -------------------------------------------------------------------------
 * Описание заявки: флаги, письмо
 * ---------------------------------------------------------------------- */

function rd_flags_list(array $lead): array
{
    $flags = is_array($lead['flags'] ?? null) ? $lead['flags'] : [];
    $out = [];
    if (!empty($flags['bot_ua'])) {
        $out[] = 'необычный User-Agent (похоже на бота или скрипт)';
    }
    if (!empty($flags['webdriver'])) {
        $out[] = 'браузер сообщает о признаках автоматизации (webdriver)';
    }
    if (!empty($flags['fast'])) {
        $out[] = 'форма заполнена быстрее 2 секунд после открытия страницы';
    }
    if (!empty($flags['repeat_ip'])) {
        $out[] = 'повторные заявки с этого IP за последние сутки';
    }
    return $out;
}

function rd_is_suspicious(array $lead): bool
{
    return count(rd_flags_list($lead)) > 0;
}

function rd_lead_time(array $lead, string $format = 'd.m.Y, H:i'): string
{
    $ts = strtotime((string) ($lead['time'] ?? ''));
    return $ts ? date($format, $ts) : '—';
}

function rd_client_text(?array $client): string
{
    if (!$client) {
        return '';
    }
    $parts = [];
    if (!empty($client['screen'])) {
        $parts[] = 'экран ' . $client['screen'];
    }
    if (!empty($client['tz'])) {
        $parts[] = 'часовой пояс ' . $client['tz'];
    }
    if (!empty($client['lang'])) {
        $parts[] = 'язык ' . $client['lang'];
    }
    if (array_key_exists('elapsed', $client) && is_numeric($client['elapsed'])) {
        $parts[] = 'заполнение ' . $client['elapsed'] . ' с';
    }
    if (!empty($client['touch'])) {
        $parts[] = 'сенсорный экран';
    }
    return implode(', ', $parts);
}

function rd_admin_url(array $config, string $query = ''): string
{
    return rtrim((string) ($config['site_url'] ?? ''), '/') . '/admin.php' . ($query !== '' ? '?' . $query : '');
}

/**
 * Ссылка на админку с предложением заблокировать отправителя (не выполняет действие сама —
 * нужна ещё одна кнопка «Заблокировать» в админке, чтобы ссылку не сработал почтовый сканер).
 */
function rd_admin_ban_url(array $config, string $type, string $value): string
{
    if ($value === '') {
        return '';
    }
    return rd_admin_url($config, 'ban=' . rawurlencode($type) . '&v=' . rawurlencode($value) . '&t=' . rd_sign('ban|' . $type . '|' . $value, $config));
}

function rd_lead_from(array $config, string $leadId): ?array
{
    if ($leadId === '') {
        return null;
    }
    $all = rd_leads_all($config);
    for ($i = count($all) - 1; $i >= 0; $i--) {
        if (($all[$i]['id'] ?? '') === $leadId) {
            return $all[$i];
        }
    }
    return null;
}

/**
 * Письмо с заявкой: тема, HTML и текстовая версия.
 */
function rd_build_email(array $lead, array $config): array
{
    $siteName = (string) ($config['site_name'] ?? 'Рабочий Дом');
    $sourceKey = (string) ($lead['source'] ?? 'dom');
    $sources = is_array($config['sources'] ?? null) ? $config['sources'] : [];
    $sourceInfo = is_array($sources[$sourceKey] ?? null) ? $sources[$sourceKey] : [];
    $sourceLabel = (string) ($sourceInfo['label'] ?? $siteName);
    $sourceShort = trim((string) ($sourceInfo['short'] ?? ''));
    $siteCaption = $sourceShort !== '' ? $sourceShort : '«' . $siteName . '»';
    $name = (string) ($lead['name'] ?? '');
    $phone = (string) ($lead['phone'] ?? '');
    $ip = (string) ($lead['ip'] ?? '');
    $vid = (string) ($lead['vid'] ?? '');
    $phoneKey = (string) ($lead['phone_key'] ?? '');
    $isTest = !empty($lead['is_test']);
    $suspicious = !$isTest && rd_is_suspicious($lead);
    $flags = $isTest ? [] : rd_flags_list($lead);
    $geoText = rd_geo_text(is_array($lead['geo'] ?? null) ? $lead['geo'] : null);
    $uaInfo = is_array($lead['ua_info'] ?? null) ? $lead['ua_info'] : rd_parse_ua((string) ($lead['ua'] ?? ''));
    $clientText = rd_client_text(is_array($lead['client'] ?? null) ? $lead['client'] : null);
    $page = (string) ($lead['page'] ?? '');
    $timeText = rd_lead_time($lead, 'd.m.Y H:i:s');

    if ($isTest) {
        $subject = 'Проверка писем с сайта «' . $siteName . '» — всё работает';
    } else {
        $subject = ($suspicious ? '⚠️ Подозрительная заявка' : 'Новая заявка') . ' с сайта ' . $siteCaption . ': ' . $name . ', ' . $phone;
    }
    $subject = trim(preg_replace('/[\r\n]+/', ' ', $subject) ?? $subject);

    $banIpUrl = (!$isTest && $ip !== '') ? rd_admin_ban_url($config, 'ip', $ip) : '';
    $banPhoneUrl = (!$isTest && $phoneKey !== '') ? rd_admin_ban_url($config, 'phone', $phoneKey) : '';
    $banVidUrl = (!$isTest && $vid !== '') ? rd_admin_ban_url($config, 'vid', $vid) : '';
    $adminUrl = rd_admin_url($config);

    $channels = [];
    if (!empty($lead['channels']['email'])) {
        $channels[] = 'почта';
    }
    if (!empty($lead['channels']['vk'])) {
        $channels[] = 'ВК';
    }

    $rows = [
        ['Имя', $name],
        ['Телефон', $phone],
        ['Согласие на обработку данных', !empty($lead['consent']) ? 'да' : 'нет'],
        ['Время (МСК)', $timeText],
    ];
    if (!$isTest) {
        $rows[] = ['Сайт', $sourceLabel];
    }
    if ($page !== '') {
        $rows[] = ['Страница', $page];
    }

    $visitorRows = [
        ['IP-адрес', $ip !== '' ? $ip : '—'],
        ['География', $geoText],
        ['Устройство', (string) ($uaInfo['text'] ?? 'не определено')],
    ];
    if ($clientText !== '') {
        $visitorRows[] = ['Экран и язык', $clientText];
    }
    $visitorRows[] = ['User-Agent', (string) ($lead['ua'] ?? '—')];
    if ($vid !== '') {
        $visitorRows[] = ['ID посетителя', $vid];
    }
    if ($isTest) {
        $visitorRows[] = ['Отправка', 'почта: да' . (!empty($lead['channels']['vk']) ? ', ВК: да' : '')];
    }

    $html = '<!doctype html><html lang="ru"><head><meta charset="utf-8"><title>' . rd_h($subject) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#F2F3EF;font-family:Arial,Helvetica,sans-serif;color:#17201C;">'
        . '<div style="max-width:600px;margin:0 auto;padding:20px 12px;">'
        . '<div style="background:#17201C;color:#F2F3EF;border-radius:18px 18px 0 0;padding:22px 26px;">'
        . '<div style="font-size:13px;color:#A3E635;font-weight:bold;letter-spacing:.02em;">' . rd_h($siteName) . ' · сообщение с сайта' . ($sourceShort !== '' ? ' · ' . rd_h($sourceShort) : '') . '</div>'
        . '<div style="font-size:23px;font-weight:bold;margin-top:8px;line-height:1.25;">' . ($isTest ? 'Проверка писем' : ($suspicious ? '⚠️ Подозрительная заявка' : 'Новая заявка')) . '</div>'
        . '</div>'
        . '<div style="background:#FFFFFF;padding:24px 26px;border:1px solid #DADDD6;border-top:0;">';

    if ($isTest) {
        $html .= '<p style="margin:0 0 14px;font-size:15px;line-height:1.5;">Это тестовое письмо: почта с сайта настроена и доставляет сообщения на этот адрес. Ничего блокировать не нужно.</p>';
    }
    if ($flags) {
        $html .= '<div style="background:#FFF4E5;border:1px solid #F0B35A;border-radius:12px;padding:12px 14px;margin:0 0 16px;font-size:14px;line-height:1.5;"><b>На что обратить внимание:</b><ul style="margin:6px 0 0;padding-left:18px;">';
        foreach ($flags as $f) {
            $html .= '<li>' . rd_h($f) . '</li>';
        }
        $html .= '</ul></div>';
    }

    $html .= '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;font-size:15px;line-height:1.45;">';
    foreach ($rows as $row) {
        $val = $row[0] === 'Телефон'
            ? '<a href="tel:' . rd_h(preg_replace('/[^\d+]/', '', $phone) ?? '') . '" style="color:#17201C;font-size:20px;font-weight:bold;text-decoration:none;">' . rd_h($phone) . '</a>'
            : ($row[0] === 'Страница' ? '<a href="' . rd_h($row[1]) . '" style="color:#3E5E14;">' . rd_h($row[1]) . '</a>' : rd_h($row[1]));
        $html .= '<tr><td style="padding:6px 12px 6px 0;color:#6A726D;white-space:nowrap;vertical-align:top;">' . rd_h($row[0]) . '</td><td style="padding:6px 0;font-weight:bold;">' . $val . '</td></tr>';
    }
    $html .= '</table>';

    $html .= '<div style="height:1px;background:#E3E6E0;margin:18px 0;"></div>'
        . '<div style="font-size:13px;font-weight:bold;color:#535B56;text-transform:uppercase;letter-spacing:.04em;margin-bottom:8px;">Кто отправил</div>'
        . '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;font-size:14px;line-height:1.5;">';
    foreach ($visitorRows as $row) {
        $html .= '<tr><td style="padding:4px 12px 4px 0;color:#6A726D;white-space:nowrap;vertical-align:top;">' . rd_h($row[0]) . '</td><td style="padding:4px 0;word-break:break-word;">' . rd_h($row[1]) . '</td></tr>';
    }
    $html .= '</table>';

    if (!$isTest) {
        $btn = 'display:inline-block;margin:0 8px 8px 0;padding:10px 16px;border-radius:999px;font-size:14px;font-weight:bold;text-decoration:none;';
        $html .= '<div style="margin-top:20px;">';
        if ($banIpUrl !== '') {
            $html .= '<a href="' . rd_h($banIpUrl) . '" style="' . $btn . 'background:#17201C;color:#FFFFFF;">Заблокировать IP ' . rd_h($ip) . '</a>';
        }
        if ($banPhoneUrl !== '') {
            $html .= '<a href="' . rd_h($banPhoneUrl) . '" style="' . $btn . 'background:#17201C;color:#FFFFFF;">Заблокировать телефон</a>';
        }
        if ($banVidUrl !== '') {
            $html .= '<a href="' . rd_h($banVidUrl) . '" style="' . $btn . 'background:#E8EBE6;color:#17201C;">Заблокировать посетителя</a>';
        }
        $html .= '</div>'
            . '<p style="margin:8px 0 0;font-size:13px;color:#6A726D;line-height:1.5;">Кнопка откроет админку и предложит подтвердить блокировку. Если это обычный человек — просто проигнорируйте. '
            . 'Все заявки и заблокированные попытки видны в <a href="' . rd_h($adminUrl) . '" style="color:#3E5E14;font-weight:bold;">админке</a>.</p>';
    } else {
        $html .= '<p style="margin:18px 0 0;font-size:13px;color:#6A726D;">Админка: <a href="' . rd_h($adminUrl) . '" style="color:#3E5E14;">' . rd_h($adminUrl) . '</a></p>';
    }

    $html .= '</div>'
        . '<div style="padding:14px 26px 4px;font-size:12px;color:#7A827D;line-height:1.5;">Письмо отправлено автоматически с сайта ' . rd_h((string) ($config['site_url'] ?? '')) . '</div>'
        . '</div></body></html>';

    /* Текстовая версия для почтовых программ без HTML */
    $text = ($isTest ? "Проверка писем с сайта «{$siteName}» — всё работает.\n\nЭто тестовое письмо, ничего блокировать не нужно." : "Заявка с сайта «{$siteName}»") . "\n\n";
    if ($flags) {
        $text .= "На что обратить внимание:\n";
        foreach ($flags as $f) {
            $text .= " - {$f}\n";
        }
        $text .= "\n";
    }
    $text .= "Имя: {$name}\nТелефон: {$phone}\nСогласие: " . (!empty($lead['consent']) ? 'да' : 'нет') . "\nВремя (МСК): {$timeText}\n";
    if (!$isTest) {
        $text .= "Сайт: {$sourceLabel}\n";
    }
    if ($page !== '') {
        $text .= "Страница: {$page}\n";
    }
    $text .= "\n--- Кто отправил ---\nIP-адрес: " . ($ip !== '' ? $ip : '—') . "\nГеография: {$geoText}\nУстройство: " . ($uaInfo['text'] ?? 'не определено') . "\n";
    if ($clientText !== '') {
        $text .= "Экран и язык: {$clientText}\n";
    }
    $text .= 'User-Agent: ' . (string) ($lead['ua'] ?? '—') . "\n";
    if ($vid !== '') {
        $text .= "ID посетителя: {$vid}\n";
    }
    if (!$isTest) {
        $text .= "\nЗаблокировать отправителя (откроет админку и попросит подтверждение):\n";
        if ($banIpUrl !== '') {
            $text .= " - IP {$ip}: {$banIpUrl}\n";
        }
        if ($banPhoneUrl !== '') {
            $text .= " - телефон {$phone}: {$banPhoneUrl}\n";
        }
        if ($banVidUrl !== '') {
            $text .= " - посетитель {$vid}: {$banVidUrl}\n";
        }
        $text .= "Все заявки: {$adminUrl}\n";
    } else {
        $text .= "\nАдминка: {$adminUrl}\n";
    }

    return [
        'subject' => $subject,
        'html' => $html,
        'text' => $text,
        'boundary' => 'rd_' . bin2hex(random_bytes(8)),
    ];
}

/**
 * Отправка письма с заявкой через mail() хостинга.
 */
function rd_send_mail(array $config, array $lead): array
{
    if (empty($config['send_to_email'])) {
        return ['ok' => false, 'error' => 'отправка на почту отключена в настройках'];
    }
    $to = trim((string) ($config['email_to'] ?? ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'не указан корректный e-mail получателя'];
    }
    if (!function_exists('mail')) {
        return ['ok' => false, 'error' => 'функция mail() недоступна на хостинге'];
    }

    $mail = rd_build_email($lead, $config);
    $from = trim((string) ($config['email_from'] ?? 'noreply@localhost'));
    $fromName = (string) ($config['site_name'] ?? 'Рабочий Дом');
    $headers = implode("\r\n", [
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $mail['boundary'] . '"',
        'From: =?UTF-8?B?' . base64_encode($fromName) . '?= <' . $from . '>',
        'X-Mailer: RabochiyDom',
        'Auto-Submitted: auto-generated',
    ]);
    $body = "--{$mail['boundary']}\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($mail['text'])) . "\r\n"
        . "--{$mail['boundary']}\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($mail['html'])) . "\r\n"
        . "--{$mail['boundary']}--";
    $subject = '=?UTF-8?B?' . base64_encode($mail['subject']) . '?=';

    $ok = (DIRECTORY_SEPARATOR === '\\')
        ? @mail($to, $subject, $body, $headers)
        : @mail($to, $subject, $body, $headers, '-f' . $from);

    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'mail() не смог отправить письмо'];
}

/* -------------------------------------------------------------------------
 * ВКонтакте (необязательный дополнительный канал)
 * ---------------------------------------------------------------------- */

function rd_vk_request(string $apiUrl, string $method, array $params, string $token): array
{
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

function rd_vk_configured(array $config): bool
{
    $token = trim((string) ($config['vk_group_token'] ?? ''));
    $chatId = (int) ($config['vk_chat_id'] ?? 0);
    $users = array_filter(array_map('intval', (array) ($config['vk_recipient_user_ids'] ?? [])));
    return $token !== '' && ($chatId > 0 || count($users) > 0);
}

function rd_send_vk(array $config, string $text): array
{
    $token = trim((string) ($config['vk_group_token'] ?? ''));
    if ($token === '') {
        return ['ok' => false, 'error' => 'ключ доступа сообщества не заполнен'];
    }
    $chatId = (int) ($config['vk_chat_id'] ?? 0);
    $users = array_values(array_filter(array_map('intval', (array) ($config['vk_recipient_user_ids'] ?? []))));
    if (!$chatId && !$users) {
        return ['ok' => false, 'error' => 'не указан получатель заявок в ВК'];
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
        $params['user_ids'] = implode(',', $users);
    }

    return rd_vk_request((string) ($config['api_url'] ?? 'https://api.vk.com/method/'), 'messages.send', $params, $token);
}

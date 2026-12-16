<?php

declare(strict_types=1);

/**
 * Рабочий Дом — админка: заявки, кто отправил, блокировка спамеров.
 *
 * Вход по паролю из config.local.php (admin_password).
 * Здесь же — проверка почты и кнопка тестового письма.
 */

$CONFIG = require __DIR__ . '/config.php';
if (!is_array($CONFIG)) {
    $CONFIG = [];
}
require __DIR__ . '/lib.php';

date_default_timezone_set((string) ($CONFIG['timezone'] ?? 'Europe/Moscow'));

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

rd_session_start();

$dataDir = rd_data_dir($CONFIG);
$configured = rd_admin_configured($CONFIG);
$loggedIn = $configured && rd_admin_logged_in($CONFIG);
$https = rd_is_https();
$siteUrl = rtrim((string) ($CONFIG['site_url'] ?? ''), '/') . '/';

$selfQuery = (string) ($_SERVER['QUERY_STRING'] ?? '');
$selfUrl = 'admin.php' . ($selfQuery !== '' ? '?' . $selfQuery : '');
if (!preg_match('/^admin\.php(\?[^\r\n]*)?$/', $selfUrl)) {
    $selfUrl = 'admin.php';
}

$loginError = '';

/* -------------------------------------------------------------------------
 * Вход / выход
 * ---------------------------------------------------------------------- */
if ($loggedIn && isset($_GET['logout'])) {
    rd_admin_logout();
    header('Location: admin.php');
    exit;
}

if (!$loggedIn && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'login') {
    $attemptsFile = $dataDir . '/login_attempts.json';
    $attempts = rd_json_read($attemptsFile, []);
    $ip = rd_client_ip();
    $key = md5($ip !== '' ? $ip : 'unknown');
    $now = time();
    $entry = (is_array($attempts[$key] ?? null)) ? $attempts[$key] : ['count' => 0, 'first' => $now];
    if ($now - (int) ($entry['first'] ?? 0) > 900) {
        $entry = ['count' => 0, 'first' => $now];
    }

    if (!$configured) {
        $loginError = 'Админка не настроена: задайте admin_password в config.local.php на хостинге.';
    } elseif ((int) $entry['count'] >= 5) {
        $left = max(1, (int) ceil((900 - ($now - (int) $entry['first'])) / 60));
        $loginError = 'Слишком много неудачных попыток входа. Попробуйте снова через ' . $left . ' мин.';
    } else {
        $password = (string) ($_POST['password'] ?? '');
        $remember = !empty($_POST['remember']);
        if (rd_admin_login($CONFIG, $password, $remember)) {
            unset($attempts[$key]);
            rd_json_write($attemptsFile, $attempts);
            $next = (string) ($_POST['next'] ?? 'admin.php');
            if (!preg_match('/^admin\.php(\?[^\r\n]*)?$/', $next)) {
                $next = 'admin.php';
            }
            header('Location: ' . $next);
            exit;
        }
        $entry['count'] = (int) $entry['count'] + 1;
        $entry['first'] = $entry['first'] ?: $now;
        $attempts[$key] = $entry;
        rd_json_write($attemptsFile, $attempts);
        $loginError = 'Неверный пароль.';
        $loggedIn = false;
    }
}

/* -------------------------------------------------------------------------
 * Действия администратора (только после входа + CSRF)
 * ---------------------------------------------------------------------- */
function rd_redirect_admin(string $query): void
{
    header('Location: admin.php' . ($query !== '' ? '?' . $query : ''), true, 303);
    exit;
}

function rd_block_label(string $type): string
{
    return $type === 'ip' ? 'IP-адрес' : ($type === 'phone' ? 'Телефон' : 'Посетитель');
}

function rd_block_value(string $type, string $raw): string
{
    if ($type === 'ip') {
        $raw = trim($raw);
        return rd_valid_ip($raw) ? $raw : '';
    }
    if ($type === 'phone') {
        $norm = rd_norm_phone($raw);
        return strlen($norm['key']) >= 10 ? $norm['key'] : '';
    }
    if ($type === 'vid') {
        return rd_vid_clean($raw);
    }
    return '';
}

$flash = null; // ['type' => 'ok'|'err'|'warn', 'text' => '...']

if ($loggedIn && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') !== 'login') {
    if (!rd_csrf_check((string) ($_POST['csrf'] ?? ''))) {
        $flash = ['type' => 'err', 'text' => 'Сессия устарела. Обновите страницу и попробуйте снова.'];
    } else {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'block') {
            $type = (string) ($_POST['type'] ?? '');
            $value = rd_block_value($type, (string) ($_POST['value'] ?? ''));
            if (!in_array($type, ['ip', 'phone', 'vid'], true) || $value === '') {
                rd_redirect_admin('ok=bad');
            }
            $note = rd_cut(trim((string) ($_POST['note'] ?? '')), 160);
            if ($note === '') {
                $note = 'Заблокировано вручную';
            }
            $blocks = rd_blocklist_load($CONFIG);
            if (!isset($blocks[$type][$value])) {
                $blocks[$type][$value] = ['at' => date('c'), 'note' => $note];
                rd_blocklist_save($CONFIG, $blocks);
            }
            rd_redirect_admin('ok=blocked&b=' . rawurlencode($type));
        }

        if ($action === 'unblock') {
            $type = (string) ($_POST['type'] ?? '');
            $value = rd_block_value($type, (string) ($_POST['value'] ?? ''));
            if (in_array($type, ['ip', 'phone', 'vid'], true) && $value !== '') {
                $blocks = rd_blocklist_load($CONFIG);
                unset($blocks[$type][$value]);
                rd_blocklist_save($CONFIG, $blocks);
            }
            rd_redirect_admin('ok=unblocked');
        }

        if ($action === 'test_email') {
            $testLead = [
                'id' => 'test',
                'time' => date('c'),
                'status' => 'delivered',
                'name' => 'Проверка настроек (не заявка)',
                'phone' => '+7 000 000-00-00',
                'phone_key' => '',
                'consent' => true,
                'ip' => '127.0.0.1',
                'vid' => '',
                'page' => $siteUrl,
                'geo' => null,
                'ua' => 'Проверка из админки',
                'ua_info' => ['text' => 'Проверка из админки'],
                'client' => [],
                'flags' => [],
                'channels' => ['email' => true, 'vk' => false],
                'is_test' => true,
            ];
            $res = rd_send_mail($CONFIG, $testLead);
            rd_redirect_admin('test=' . (!empty($res['ok']) ? 'email_ok' : 'email_fail'));
        }

        if ($action === 'test_vk') {
            if (!rd_vk_configured($CONFIG)) {
                rd_redirect_admin('test=vk_none');
            }
            $res = rd_send_vk($CONFIG, '✅ Проверка: сообщения с сайта «' . (string) ($CONFIG['site_name'] ?? 'Рабочий Дом') . '» будут приходить сюда. Это тест, отвечать не нужно.');
            rd_redirect_admin('test=' . (!empty($res['ok']) ? 'vk_ok' : 'vk_fail'));
        }
    }
}

/* -------------------------------------------------------------------------
 * Сообщения после действий
 * ---------------------------------------------------------------------- */
$okMessages = [
    'blocked' => 'Отправитель заблокирован. Его новые заявки не будут приходить на почту — в журнале появится пометка «Заблокирован».',
    'unblocked' => 'Блокировка снята.',
    'bad' => 'Не удалось распознать значение для блокировки.',
];
if (isset($_GET['ok'], $okMessages[$_GET['ok']])) {
    $flash = ['type' => ($_GET['ok'] === 'bad') ? 'err' : 'ok', 'text' => (string) $okMessages[$_GET['ok']]];
}

$testMessages = [
    'email_ok' => ['ok', 'Тестовое письмо отправлено на ' . (string) ($CONFIG['email_to'] ?? '') . '. Проверьте почту (и папку «Спам»).'],
    'email_fail' => ['err', 'Почта не смогла отправить письмо. Проверьте настройки почты в панели хостинга или используйте запасной канал (сайт отправит заявку через FormSubmit).'],
    'vk_ok' => ['ok', 'Тестовое сообщение отправлено в ВКонтакте.'],
    'vk_fail' => ['err', 'ВКонтакте не принял сообщение. Проверьте ключ и права сообщества.'],
    'vk_none' => ['warn', 'ВКонтакте не настроен — это дополнительный канал, он не обязателен.'],
];
if (isset($_GET['test'], $testMessages[$_GET['test']])) {
    $flash = ['type' => $testMessages[$_GET['test']][0], 'text' => $testMessages[$_GET['test']][1]];
}

/* -------------------------------------------------------------------------
 * Данные для страницы
 * ---------------------------------------------------------------------- */
$csrf = rd_csrf_token();
$leads = $loggedIn ? rd_leads_all($CONFIG) : [];
$leads = array_reverse($leads); // новые сверху
$blocks = $loggedIn ? rd_blocklist_load($CONFIG) : ['ip' => [], 'phone' => [], 'vid' => []];

$totalLeads = count($leads);
$todayLeads = 0;
$blockedAttempts = 0;
$suspiciousLeads = 0;
$today = date('Y-m-d');
foreach ($leads as $row) {
    $ts = strtotime((string) ($row['time'] ?? ''));
    if ($ts && date('Y-m-d', $ts) === $today) {
        $todayLeads++;
    }
    if (($row['status'] ?? '') === 'blocked') {
        $blockedAttempts++;
    } elseif (rd_is_suspicious($row)) {
        $suspiciousLeads++;
    }
}

$perPage = 40;
$page = max(1, (int) ($_GET['page'] ?? 1));
$pages = max(1, (int) ceil($totalLeads / $perPage));
$page = min($page, $pages);
$slice = array_slice($leads, ($page - 1) * $perPage, $perPage);

$totalBlocked = count($blocks['ip']) + count($blocks['phone']) + count($blocks['vid']);

/* Предложение заблокировать кого-то по ссылке из письма (нужно подтверждение кнопкой) */
$pendingBan = null;
if ($loggedIn && isset($_GET['ban'], $_GET['v'], $_GET['t'])) {
    $bType = (string) $_GET['ban'];
    $bValue = rd_block_value($bType, (string) $_GET['v']);
    $bSign = (string) $_GET['t'];
    if (in_array($bType, ['ip', 'phone', 'vid'], true) && $bValue !== '' && rd_verify('ban|' . $bType . '|' . $bValue, $bSign, $CONFIG)) {
        $already = isset($blocks[$bType][$bValue]);
        $note = '';
        foreach ($leads as $row) {
            $matchValue = $bType === 'ip' ? (string) ($row['ip'] ?? '') : ($bType === 'phone' ? (string) ($row['phone_key'] ?? '') : (string) ($row['vid'] ?? ''));
            if ($matchValue === $bValue) {
                $note = trim(((string) ($row['name'] ?? '')) . ', ' . ((string) ($row['phone'] ?? '')) . ' (' . rd_lead_time($row) . ')');
                break;
            }
        }
        $pendingBan = ['type' => $bType, 'value' => $bValue, 'already' => $already, 'note' => $note];
    }
}

$mailAvailable = function_exists('mail');
$vkConfigured = rd_vk_configured($CONFIG);
$emailTo = (string) ($CONFIG['email_to'] ?? '');
$sendEmailOn = !empty($CONFIG['send_to_email']);
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Заявки с сайта — Рабочий Дом</title>
<style>
:root{--ink:#17201C;--lime:#A3E635;--paper:#F2F3EF;--white:#fff;--muted:#5B635E;--line:#D9DDD6;--red:#B91C1C;--green:#3F7A17}
*{box-sizing:border-box}
body{margin:0;font-family:system-ui,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;font-size:15px;line-height:1.45;color:var(--ink);background:#EEF0EB}
a{color:#3E5E14}
.wrap{max-width:1060px;margin:0 auto;padding:0 16px}
.top{background:var(--ink);color:#F2F3EF}
.top .wrap{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px 16px;padding-top:10px;padding-bottom:10px}
.brand{display:flex;align-items:center;gap:10px;font-weight:700;font-size:16px}
.brand i{display:inline-flex;width:32px;height:32px;border-radius:50%;align-items:center;justify-content:center;background:var(--lime);color:var(--ink);font-style:normal;font-size:17px}
.nav{display:flex;flex-wrap:wrap;gap:8px 16px;font-size:14px;align-items:center}
.nav a{color:#F2F3EF;text-decoration:none}
.nav a:hover{color:var(--lime)}
main{padding:22px 0 56px}
h1{font-size:22px;margin:0 0 4px}
.sub{color:var(--muted);margin:0 0 16px;font-size:14px}
.flash{padding:12px 16px;border-radius:12px;margin:0 0 14px;font-weight:600;font-size:14px}
.flash--ok{background:#E7F5D4;border:1px solid #9CCB5A;color:#2D4B0B}
.flash--err{background:#FDE4E4;border:1px solid #EFA3A3;color:#7A1616}
.flash--warn{background:#FFF4E0;border:1px solid #E9B969;color:#6B3F05}
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin:0 0 16px}
.stat{background:#fff;border:1px solid var(--line);border-radius:14px;padding:12px 14px}
.stat b{display:block;font-size:24px;line-height:1.1}
.stat span{font-size:13px;color:var(--muted)}
.panel{background:#fff;border:1px solid var(--line);border-radius:16px;padding:16px 18px;margin:0 0 16px}
.panel h2{font-size:17px;margin:0 0 10px}
.status-line{display:flex;flex-wrap:wrap;gap:8px 18px;align-items:center;font-size:13px;color:var(--muted)}
.ok{color:var(--green);font-weight:600}
.bad{color:var(--red);font-weight:600}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:36px;padding:0 14px;border:1px solid var(--ink);border-radius:999px;background:var(--ink);color:#fff!important;font:inherit;font-size:13px;font-weight:600;line-height:1.2;text-decoration:none;cursor:pointer;white-space:nowrap}
.btn:hover{opacity:.88}
.btn--lime{background:var(--lime);border-color:var(--lime);color:var(--ink)!important}
.btn--ghost{background:#fff;color:var(--ink)!important}
.btn--danger{background:#fff;border-color:#D9A0A0;color:#8A1C1C!important}
.btn--sm{min-height:30px;padding:0 11px;font-size:12px}
.lead{background:#fff;border:1px solid var(--line);border-left:5px solid #9AA39D;border-radius:14px;padding:14px 16px;margin:0 0 12px}
.lead--delivered{border-left-color:#6FA52B}
.lead--error{border-left-color:#D29A2E}
.lead--blocked{border-left-color:#C44747;background:#FBF7F7}
.lead__head{display:flex;flex-wrap:wrap;align-items:flex-start;justify-content:space-between;gap:6px 14px;margin-bottom:10px}
.lead__name{font-size:17px;font-weight:700;display:flex;flex-wrap:wrap;align-items:center;gap:6px}
.lead__phone{font-weight:700;font-size:16px;text-decoration:none;color:var(--ink);display:inline-block;margin-top:2px}
.lead time{font-size:13px;color:var(--muted);white-space:nowrap}
.badge{display:inline-flex;align-items:center;padding:2px 9px;border-radius:999px;font-size:11.5px;font-weight:700;line-height:1.6;white-space:nowrap}
.badge--delivered{background:#E7F5D4;color:#2D4B0B}
.badge--error{background:#FFF1D6;color:#6B3F05}
.badge--blocked{background:#FADCDC;color:#7A1616}
.badge--suspicious{background:#FFE7C2;color:#6B3F05}
.badge--note{background:var(--paper);color:var(--muted)}
.lead__grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:8px 18px;font-size:13px;margin:0 0 10px}
.lead__grid div{min-width:0}
.lead__grid span{display:block;color:var(--muted);font-size:12px}
.lead__grid b{font-weight:600;word-break:break-word}
.lead__grid small{display:block;color:var(--muted);font-size:12px;word-break:break-word}
.lead__actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center;padding-top:10px;border-top:1px dashed var(--line)}
.lead__actions form{margin:0}
.done-label{font-size:12px;color:var(--muted);background:var(--paper);border-radius:999px;padding:4px 10px}
.blocks-group{margin-bottom:12px}
.blocks-group h3{font-size:14px;margin:0 0 6px;color:var(--muted)}
.block-row{display:flex;flex-wrap:wrap;gap:6px 12px;align-items:center;justify-content:space-between;padding:8px 0;border-bottom:1px solid #EEF0EB;font-size:14px}
.block-row:last-child{border-bottom:0}
.block-row code{font-family:ui-monospace,Consolas,monospace;font-size:13px;background:var(--paper);padding:2px 6px;border-radius:6px}
.block-row form{margin:0}
.muted{color:var(--muted)}
.pager{display:flex;flex-wrap:wrap;gap:6px;align-items:center;justify-content:center;margin:14px 0 0;font-size:13px}
.pager a,.pager span{padding:5px 10px;border-radius:8px;text-decoration:none;background:#fff;border:1px solid var(--line)}
.pager .cur{background:var(--ink);color:#fff;border-color:var(--ink)}
.ban-box{background:#FFF4E0;border:1px solid #E9B969;border-radius:14px;padding:14px 16px;margin:0 0 14px}
.ban-box p{margin:0 0 10px}
.ban-box form{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.ban-box input[type=text]{min-height:36px;padding:0 10px;border:1px solid #D3B98A;border-radius:10px;font:inherit;font-size:13px;min-width:220px;flex:1 1 220px}
.login{max-width:420px;margin:7vh auto 0;background:#fff;border:1px solid var(--line);border-radius:18px;padding:26px 22px}
.login h1{font-size:22px;margin-bottom:6px}
.login p{color:var(--muted);font-size:14px;margin:0 0 14px}
.login label{display:block;font-size:13px;font-weight:600;margin-bottom:12px}
.login input[type=password]{width:100%;margin-top:5px;min-height:44px;padding:0 12px;border:1px solid #BFC6BF;border-radius:10px;font:inherit}
.login .check{display:flex;align-items:center;gap:8px;font-weight:400;font-size:13px}
.login .btn{width:100%;min-height:44px;font-size:15px}
.login form{margin-bottom:14px}
.login .footer-note{text-align:center;margin-top:16px}
.footer-note{font-size:12px;color:var(--muted);margin-top:18px;line-height:1.55}
@media(max-width:560px){.panel{padding:14px 12px}.lead{padding:12px}.lead__head{align-items:flex-start;flex-direction:column}.lead time{white-space:normal}.lead__actions .btn{flex:1 1 auto}}
</style>
</head>
<body>

<?php if (!$loggedIn): ?>
  <main class="wrap">
    <div class="login">
      <div class="brand" style="margin-bottom:14px"><i aria-hidden="true">⌂</i> Рабочий Дом · заявки</div>
      <?php if (!$configured): ?>
        <h1>Админка не настроена</h1>
        <p>В файле <code>config.local.php</code> на хостинге задайте <code>admin_password</code> (пароль для входа) и <code>admin_secret</code> (случайная строка из 32+ символов). После этого обновите страницу.</p>
      <?php else: ?>
        <h1>Вход в админку</h1>
        <p>Здесь видны все заявки, кто их отправил, и можно заблокировать спамера. Введите пароль из <code>config.local.php</code>.</p>
        <?php if ($loginError !== ''): ?>
          <div class="flash flash--err"><?= rd_h($loginError) ?></div>
        <?php endif; ?>
        <form method="post" action="<?= rd_h($selfUrl) ?>">
          <input type="hidden" name="action" value="login">
          <input type="hidden" name="next" value="<?= rd_h($selfUrl) ?>">
          <label>Пароль
            <input type="password" name="password" autocomplete="current-password" required autofocus>
          </label>
          <label class="check"><input type="checkbox" name="remember" value="1" checked> Запомнить меня на 30 дней</label>
          <button class="btn btn--lime" type="submit" style="margin-top:6px">Войти</button>
        </form>
      <?php endif; ?>
      <p class="footer-note"><a href="index.html">← Вернуться на сайт</a></p>
    </div>
  </main>
<?php else: ?>

  <header class="top">
    <div class="wrap">
      <div class="brand"><i aria-hidden="true">⌂</i> Рабочий Дом · заявки</div>
      <nav class="nav">
        <a href="index.html" target="_blank" rel="noopener">Открыть сайт</a>
        <a href="admin.php">Заявки</a>
        <a href="admin.php?logout=1">Выйти</a>
      </nav>
    </div>
  </header>

  <main class="wrap">
    <h1>Заявки с сайта</h1>
    <p class="sub">Здесь видно, кто отправил заявку (IP, город, устройство), и можно заблокировать спамера. Заблокированный отправитель больше не попадёт на почту — его попытки только отмечаются в журнале.</p>
    <?php if (isset($_GET['page']) && $pages > 1): ?>
      <p class="sub"><a href="admin.php">← К последним заявкам</a></p>
    <?php endif; ?>

    <?php if ($flash): ?>
      <div class="flash flash--<?= rd_h($flash['type']) ?>"><?= rd_h($flash['text']) ?></div>
    <?php endif; ?>

    <?php if ($pendingBan): ?>
      <div class="ban-box">
        <?php if ($pendingBan['already']): ?>
          <p><b><?= rd_h(rd_block_label($pendingBan['type'])) ?> уже заблокирован.</b></p>
          <a class="btn btn--ghost btn--sm" href="admin.php#leads">Понятно</a>
        <?php else: ?>
          <p><b>Заблокировать <?= rd_h(strtolower(rd_block_label($pendingBan['type']))) ?> <code><?= rd_h($pendingBan['value']) ?></code>?</b>
            <?php if ($pendingBan['note'] !== ''): ?><br><span class="muted">Заявка: <?= rd_h($pendingBan['note']) ?></span><?php endif; ?>
          </p>
          <form method="post" action="admin.php">
            <input type="hidden" name="action" value="block">
            <input type="hidden" name="csrf" value="<?= rd_h($csrf) ?>">
            <input type="hidden" name="type" value="<?= rd_h($pendingBan['type']) ?>">
            <input type="hidden" name="value" value="<?= rd_h($pendingBan['value']) ?>">
            <input type="text" name="note" value="<?= rd_h($pendingBan['note'] !== '' ? $pendingBan['note'] : 'Заблокировано из письма') ?>" maxlength="160" aria-label="Комментарий к блокировке">
            <button class="btn" type="submit">Да, заблокировать</button>
            <a class="btn btn--ghost" href="admin.php#leads">Отмена</a>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <div class="stats" id="leads">
      <div class="stat"><b><?= $totalLeads ?></b><span>всего записей в журнале</span></div>
      <div class="stat"><b><?= $todayLeads ?></b><span>за сегодня</span></div>
      <div class="stat"><b><?= $suspiciousLeads ?></b><span>подозрительных заявок</span></div>
      <div class="stat"><b><?= $blockedAttempts ?></b><span>попыток от заблокированных</span></div>
      <div class="stat"><b><?= $totalBlocked ?></b><span>в блок-листе (IP / тел. / посетители)</span></div>
    </div>

    <div class="panel">
      <h2>Проверка работы</h2>
      <div class="status-line">
        <span>Почта: <span class="<?= $mailAvailable ? 'ok' : 'bad' ?>"><?= $mailAvailable ? 'PHP mail() доступна' : 'mail() недоступна' ?></span></span>
        <span>Получатель: <b><?= rd_h($emailTo !== '' ? $emailTo : 'не указан') ?></b> <?= $sendEmailOn ? '' : '(отправка на почту выключена)' ?></span>
        <span>ВК: <span class="<?= $vkConfigured ? 'ok' : 'muted' ?>"><?= $vkConfigured ? 'настроен' : 'не настроен (необязательно)' ?></span></span>
      </div>
      <div class="lead__actions" style="margin-top:10px">
        <form method="post" action="admin.php">
          <input type="hidden" name="action" value="test_email">
          <input type="hidden" name="csrf" value="<?= rd_h($csrf) ?>">
          <button class="btn btn--sm" type="submit">Отправить тестовое письмо</button>
        </form>
        <?php if ($vkConfigured): ?>
          <form method="post" action="admin.php">
            <input type="hidden" name="action" value="test_vk">
            <input type="hidden" name="csrf" value="<?= rd_h($csrf) ?>">
            <button class="btn btn--ghost btn--sm" type="submit">Тест в ВК</button>
          </form>
        <?php endif; ?>
        <span class="muted" style="font-size:12px">Запасной канал, если PHP-почта не сработает: сайт отправит заявку через FormSubmit на этот же адрес (нужно один раз нажать «Activate Form» в письме от FormSubmit).</span>
      </div>
    </div>

    <h2 style="font-size:18px;margin:22px 0 10px">Заявки и попытки <span class="muted" style="font-weight:400;font-size:13px">— новые сверху</span></h2>

    <?php if (!$slice): ?>
      <div class="panel"><p class="muted" style="margin:0">Пока нет ни одной заявки. Как только кто-то отправит форму на сайте, запись появится здесь.</p></div>
    <?php endif; ?>

    <?php foreach ($slice as $lead): ?>
      <?php
        $status = (string) ($lead['status'] ?? 'error');
        $leadId = (string) ($lead['id'] ?? '');
        $lName = (string) ($lead['name'] ?? '');
        $lPhone = (string) ($lead['phone'] ?? '');
        $lPhoneKey = (string) ($lead['phone_key'] ?? '');
        $lIp = (string) ($lead['ip'] ?? '');
        $lVid = (string) ($lead['vid'] ?? '');
        $lGeo = is_array($lead['geo'] ?? null) ? $lead['geo'] : null;
        $lUaInfo = is_array($lead['ua_info'] ?? null) ? $lead['ua_info'] : [];
        $lClientText = rd_client_text(is_array($lead['client'] ?? null) ? $lead['client'] : null);
        $lFlags = $status === 'blocked' ? [] : rd_flags_list($lead);
        $lFlagsText = $lFlags ? implode('; ', $lFlags) : '';
        $lChannels = is_array($lead['channels'] ?? null) ? $lead['channels'] : [];
        $blockNote = trim($lName . ', ' . $lPhone . ' (' . rd_lead_time($lead) . ')');
        $blockedBy = is_array($lead['blocked_by'] ?? null) ? $lead['blocked_by'] : [];
        $statusLabels = ['delivered' => 'Доставлена', 'error' => 'Не доставлена', 'blocked' => 'Заблокирован'];
        $statusLabel = $statusLabels[$status] ?? 'Не доставлена';
        $statusClass = in_array($status, ['delivered', 'error', 'blocked'], true) ? $status : 'error';
        $uaText = (string) ($lUaInfo['text'] ?? 'не определено');
        $errorText = (string) ($lead['error'] ?? '');
        $lSource = (string) ($lead['source'] ?? 'dom');
        $lSourceInfo = is_array($CONFIG['sources'][$lSource] ?? null) ? $CONFIG['sources'][$lSource] : [];
        $lSourceLabel = (string) ($lSourceInfo['label'] ?? '');
      ?>
      <article class="lead lead--<?= rd_h($statusClass) ?>" id="lead-<?= rd_h($leadId) ?>">
        <div class="lead__head">
          <div>
            <div class="lead__name">
              <?= rd_h($lName !== '' ? $lName : 'Без имени') ?>
              <span class="badge badge--<?= rd_h($statusClass) ?>"><?= rd_h($statusLabel) ?></span>
              <?php if ($lSource !== 'dom' && $lSourceLabel !== ''): ?>
                <span class="badge badge--note"><?= rd_h($lSourceLabel) ?></span>
              <?php endif; ?>
              <?php if ($status === 'blocked' && $blockedBy): ?>
                <span class="badge badge--blocked">причина: <?= rd_h(implode(', ', array_map('rd_block_label', $blockedBy))) ?></span>
              <?php endif; ?>
              <?php if ($lFlags): ?>
                <span class="badge badge--suspicious">⚠ Подозрительная</span>
              <?php endif; ?>
              <?php if (!empty($lead['consent'])): ?>
                <span class="badge badge--note">согласие дано</span>
              <?php endif; ?>
            </div>
            <?php if ($lPhone !== ''): ?>
              <a class="lead__phone" href="tel:<?= rd_h(preg_replace('/[^\d+]/', '', $lPhone) ?? '') ?>"><?= rd_h($lPhone) ?></a>
            <?php endif; ?>
          </div>
          <time datetime="<?= rd_h((string) ($lead['time'] ?? '')) ?>"><?= rd_h(rd_lead_time($lead)) ?></time>
        </div>

        <div class="lead__grid">
          <div>
            <span>IP-адрес</span>
            <b><?= rd_h($lIp !== '' ? $lIp : '—') ?></b>
            <small><?= rd_h(rd_geo_text($lGeo)) ?></small>
          </div>
          <div>
            <span>Устройство и браузер</span>
            <b><?= rd_h($uaText) ?></b>
            <small><?= rd_h($lClientText !== '' ? $lClientText : 'дополнительных данных нет') ?></small>
          </div>
          <div>
            <span>Страница и посетитель</span>
            <b><?= rd_h($lVid !== '' ? 'ID ' . $lVid : 'ID посетителя не передан') ?></b>
            <small><?= rd_h((string) ($lead['page'] ?? '—')) ?></small>
          </div>
          <div>
            <span>Отправка</span>
            <b><?= $status === 'blocked' ? 'заявка не отправлялась (заблокирован)' : ('почта: ' . (!empty($lChannels['email']) ? 'да' : 'нет') . ' · ВК: ' . (!empty($lChannels['vk']) ? 'да' : 'нет')) ?></b>
            <small>
              <?php if ($lFlagsText !== ''): ?>
                На что обратить внимание: <?= rd_h($lFlagsText) ?>
              <?php elseif ($errorText !== '' && $status === 'error'): ?>
                Ошибка: <?= rd_h($errorText) ?>
              <?php elseif ($status === 'blocked'): ?>
                Попытка записана в журнал, письмо не отправлялось
              <?php else: ?>
                Подозрительных признаков нет
              <?php endif; ?>
            </small>
          </div>
        </div>

        <?php if ($status !== 'blocked'): ?>
          <div class="lead__actions">
            <?php if ($lIp !== ''): ?>
              <?php if (isset($blocks['ip'][$lIp])): ?>
                <span class="done-label">IP уже заблокирован</span>
              <?php else: ?>
                <form method="post" action="admin.php">
                  <input type="hidden" name="action" value="block">
                  <input type="hidden" name="csrf" value="<?= rd_h($csrf) ?>">
                  <input type="hidden" name="type" value="ip">
                  <input type="hidden" name="value" value="<?= rd_h($lIp) ?>">
                  <input type="hidden" name="note" value="<?= rd_h($blockNote) ?>">
                  <button class="btn btn--sm" type="submit">Заблокировать IP</button>
                </form>
              <?php endif; ?>
            <?php endif; ?>

            <?php if ($lPhoneKey !== ''): ?>
              <?php if (isset($blocks['phone'][$lPhoneKey])): ?>
                <span class="done-label">Телефон уже заблокирован</span>
              <?php else: ?>
                <form method="post" action="admin.php">
                  <input type="hidden" name="action" value="block">
                  <input type="hidden" name="csrf" value="<?= rd_h($csrf) ?>">
                  <input type="hidden" name="type" value="phone">
                  <input type="hidden" name="value" value="<?= rd_h($lPhoneKey) ?>">
                  <input type="hidden" name="note" value="<?= rd_h($blockNote) ?>">
                  <button class="btn btn--ghost btn--sm" type="submit">Заблокировать телефон</button>
                </form>
              <?php endif; ?>
            <?php endif; ?>

            <?php if ($lVid !== ''): ?>
              <?php if (isset($blocks['vid'][$lVid])): ?>
                <span class="done-label">Посетитель уже заблокирован</span>
              <?php else: ?>
                <form method="post" action="admin.php">
                  <input type="hidden" name="action" value="block">
                  <input type="hidden" name="csrf" value="<?= rd_h($csrf) ?>">
                  <input type="hidden" name="type" value="vid">
                  <input type="hidden" name="value" value="<?= rd_h($lVid) ?>">
                  <input type="hidden" name="note" value="<?= rd_h($blockNote) ?>">
                  <button class="btn btn--ghost btn--sm" type="submit">Заблокировать посетителя</button>
                </form>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>

    <?php if ($pages > 1): ?>
      <nav class="pager" aria-label="Страницы журнала">
        <?php for ($p = 1; $p <= $pages; $p++): ?>
          <?php if ($p === $page): ?>
            <span class="cur"><?= $p ?></span>
          <?php else: ?>
            <a href="admin.php?page=<?= $p ?>#leads"><?= $p ?></a>
          <?php endif; ?>
        <?php endfor; ?>
      </nav>
    <?php endif; ?>

    <h2 id="blocks" style="font-size:18px;margin:26px 0 10px">Заблокированные отправители</h2>
    <div class="panel">
      <?php if ($totalBlocked === 0): ?>
        <p class="muted" style="margin:0">Пока никого не блокировали. Нажмите «Заблокировать IP» или «Заблокировать телефон» в карточке заявки — и заявки от этого отправителя перестанут приходить на почту.</p>
      <?php else: ?>
        <?php foreach (['ip' => 'IP-адреса', 'phone' => 'Телефоны', 'vid' => 'Посетители (по ID в браузере)'] as $bType => $bTitle): ?>
          <?php if (!empty($blocks[$bType])): ?>
            <div class="blocks-group">
              <h3><?= rd_h($bTitle) ?> · <?= count($blocks[$bType]) ?></h3>
              <?php foreach (array_reverse($blocks[$bType], true) as $bValue => $bInfo): ?>
                <div class="block-row">
                  <div>
                    <code><?= rd_h((string) $bValue) ?></code>
                    <?php if (!empty($bInfo['note'])): ?><span class="muted"> — <?= rd_h((string) $bInfo['note']) ?></span><?php endif; ?>
                    <?php if (!empty($bInfo['at'])): ?><span class="muted"> · <?= rd_h(date('d.m.Y H:i', strtotime((string) $bInfo['at']) ?: time())) ?></span><?php endif; ?>
                  </div>
                  <form method="post" action="admin.php">
                    <input type="hidden" name="action" value="unblock">
                    <input type="hidden" name="csrf" value="<?= rd_h($csrf) ?>">
                    <input type="hidden" name="type" value="<?= rd_h($bType) ?>">
                    <input type="hidden" name="value" value="<?= rd_h((string) $bValue) ?>">
                    <button class="btn btn--ghost btn--sm" type="submit">Разблокировать</button>
                  </form>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <p class="footer-note">
      Как это работает: при отправке формы скрипт сохраняет IP-адрес, город и провайдера (по IP), устройство и браузер, ID посетителя в этом браузере и время заполнения.
      Если IP, телефон или посетитель есть в блок-листе, заявка не отправляется на почту — в журнале появляется запись «Заблокирован».
      Блокировка по IP действует на все устройства с этим адресом, по телефону — на любые номера с теми же цифрами (8XXX и +7XXX считаются одним номером), по посетителю — на этот браузер.
      Пароль и настройки хранятся в файле <code>config.local.php</code> на хостинге. Журнал и блок-лист — в папке <code>rd_data/</code> (закрыта от сайта).
    </p>
  </main>
<?php endif; ?>

</body>
</html>

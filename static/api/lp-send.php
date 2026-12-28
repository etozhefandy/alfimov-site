<?php
// Приём заявки с рекламной страницы заказчика (/lp/<заказчик>/<страница>/) → Telegram (см. _lp.php).
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

function reply(bool $ok, int $code = 200): void
{
    http_response_code($code);
    echo json_encode(['ok' => $ok]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') reply(false, 405);
require __DIR__ . '/_phone.php';
require __DIR__ . '/_lp.php';
require_once __DIR__ . '/_crm_retry.php';

// Антиспам: скрытое поле должно быть пустым, опрос не проходится быстрее 3 секунд.
if (trim((string) ($_POST['website'] ?? '')) !== '') reply(true);
$ts = (int) ($_POST['ts'] ?? 0);
if ($ts > 0 && (microtime(true) * 1000 - $ts) < 3000) reply(true);

$client = (string) ($_POST['client'] ?? '');
$page = (string) ($_POST['page'] ?? '');
if (!isset(lp_clients()[$client]['pages'][$page])) reply(false, 422);
if (trim((string) ($_POST['name'] ?? '')) === '') reply(false, 422);
$phone = lead_phone(mb_substr((string) ($_POST['phone'] ?? ''), 0, 80));
if ($phone === null) reply(false, 422);
if (lead_rate_limited()) reply(false, 429);

$cfg = tg_cfg();
if (empty($cfg['tg_token']) || empty($cfg['tg_chat'])) reply(false, 503);
lp_register_sites();
$geo = lead_geo((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
$text = lp_lead_text($client, $page, $_POST, $phone, $geo);
$sent = tg_on_site(lp_tg_site($client), fn() => tg_send_lead($text));
if (!$sent) reply(false, 502);

// Человеку отвечаем сразу, а в CRM заказчика (если подключена в пульте) отправляем уже после ответа.
http_response_code(200);
echo json_encode(['ok' => true]);
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
else { header('Connection: close'); header('Content-Length: ' . ob_get_length()); @ob_end_flush(); @flush(); }
$data = lp_lead_data($client, $page, $_POST, $phone, $geo);
$r = crm_send($client, $data);
$meta = array_filter(array_map(fn($k) => mb_substr((string) (is_string($_COOKIE[$k] ?? null) ? $_COOKIE[$k] : ''), 0, 600), ['_fbp' => '_fbp', '_fbc' => '_fbc']));
$row = hub_lead_add($data + ['meta' => $meta], true, $r);   // журнал заявок заказчика в пульте
$again = crm_retry_add($client, $data, $r, $row, $sent, $text);   // CRM не ответила — повторим сами (_crm_retry.php)
// то же событие Lead в Meta с сервера (если в пульте подключён Conversions API) — с id пикселя, чтобы не задвоилось
capi_send($client, capi_event($data, ['ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''), 'ua' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
    'url' => (string) ($_SERVER['HTTP_REFERER'] ?? ''), 'cookies' => $_COOKIE, 'event_id' => (string) ($_POST['event_id'] ?? '')]));
// статус CRM дописывается в то же сообщение (а не вторым) — молчим, только если CRM вообще не подключена
if ($status = $again ? crm_retry_status_text($client) : lp_crm_status_text($client, $r)) {
    tg_on_site(lp_tg_site($client), fn() => tg_edit_lead($sent, $text . "\n\n" . $status));
}
if ($again) crm_retry_linger();
exit;

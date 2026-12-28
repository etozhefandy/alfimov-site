<?php
// Приём заявки с собственной формы внешнего сайта заказчика (не на нашем движке — например guestory.kz).
// Публичный адрес, кросс-доменный: CORS разрешён только для адреса сайта, сохранённого в пульте
// («Внешние сайты»). Поля формы — обычные: name, phone, message, product (необязательно), page/page_title
// (необязательно, для какой страницы заявка), метки рекламы utm_source/utm_medium/utm_campaign/utm_content/utm_term и
// fbclid (необязательно: по ним заявка помечается «Реклама», без них — SEO), плюс антиспам (скрытое поле website, время ts в мс).
//
// Код заказчика передаётся параметром ?c=<код> (можно и в теле формы — client=<код>): его показывает пульт
// после добавления сайта, вместе с готовым адресом приёма.
declare(strict_types=1);
require_once __DIR__ . '/pult.php';
require_once is_file(__DIR__ . '/_crm.php') ? __DIR__ . '/_crm.php' : dirname(__DIR__) . '/static/api/_crm.php';
require_once is_file(__DIR__ . '/_ext.php') ? __DIR__ . '/_ext.php' : dirname(__DIR__) . '/static/api/_ext.php';
require_once is_file(__DIR__ . '/_phone.php') ? __DIR__ . '/_phone.php' : dirname(__DIR__) . '/static/api/_phone.php';
require_once is_file(__DIR__ . '/_geo.php') ? __DIR__ . '/_geo.php' : dirname(__DIR__) . '/static/api/_geo.php';
require_once is_file(__DIR__ . '/_hub.php') ? __DIR__ . '/_hub.php' : dirname(__DIR__) . '/static/api/_hub.php';
require_once is_file(__DIR__ . '/_crm_retry.php') ? __DIR__ . '/_crm_retry.php' : dirname(__DIR__) . '/static/api/_crm_retry.php';
pult_env();   // путь к общей папке бота (tg-config.php, группы) — без него Telegram «без токена» и каждая заявка 502 (так было 18–21.12)

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

function ext_reply(bool $ok, int $code = 200): void
{
    http_response_code($code);
    echo json_encode(['ok' => $ok]);
    exit;
}

$slug = (string) ($_GET['c'] ?? $_POST['client'] ?? '');
$client = ext_clients()[$slug] ?? null;
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
// Доверенный серверный вызов (например guestory-api, не браузер клиента) — опознаётся по общему
// секрету в заголовке, подтверждает подлинность не хуже Origin, и не обязан его присылать вовсе.
$trustedServer = $client !== null && ext_secret_ok($slug, (string) ($_SERVER['HTTP_X_GUESTORY_SECRET'] ?? ''));
$allowed = $client !== null && ($trustedServer || ext_origin_ok((string) ($client['origin'] ?? ''), $origin));
if ($allowed && $origin !== '') {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    if ($allowed) {
        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
    }
    http_response_code(204);
    exit;
}
if ($client === null) ext_reply(false, 404);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') ext_reply(false, 405);
if (!$allowed) ext_reply(false, 403);

// Антиспам (только для браузерных вызовов — honeypot и тайминг рассчитаны на форму в браузере;
// доверенный серверный вызов их не проходит и в них не нуждается, подлинность уже подтверждена секретом).
if (!$trustedServer) {
    if (trim((string) ($_POST['website'] ?? '')) !== '') ext_reply(true);
    $ts = (int) ($_POST['ts'] ?? 0);
    if ($ts > 0 && (microtime(true) * 1000 - $ts) < 2000) ext_reply(true);
}

if (trim((string) ($_POST['name'] ?? '')) === '') ext_reply(false, 422);
$phone = lead_phone(mb_substr((string) ($_POST['phone'] ?? ''), 0, 80));
if ($phone === null) ext_reply(false, 422);
if (lead_rate_limited(5, 'ext-' . $slug)) ext_reply(false, 429);

// Повтор того же серверного вызова (после обрыва соединения) — уже обработан, второй раз не заводим.
$externalId = $trustedServer ? trim((string) ($_POST['external_id'] ?? '')) : '';
if ($externalId !== '' && ext_seen_before($slug, $externalId)) ext_reply(true);

ext_register_sites();
$geo = lead_geo((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
$data = ext_lead_data($slug, $_POST, $phone, $geo);
$text = ext_lead_text($data);
$sent = tg_on_site(ext_tg_site($slug), fn() => tg_send_lead($text));
if (!$sent) {
    $why = tg_last_error();
    error_log("ext-lead $slug: Telegram не принял заявку — 502, отправитель повторит ($why)");
    if ($trustedServer) {   // серверу заказчика — причина для журнала (без данных клиента); браузеру — нет
        http_response_code(502);
        echo json_encode(['ok' => false, 'error' => 'telegram: ' . $why], JSON_UNESCAPED_UNICODE);
        exit;
    }
    ext_reply(false, 502);   // id не отмечен принятым — повтор отправителя заведёт заявку заново
}
ext_mark_seen($slug, $externalId);

// Человеку отвечаем сразу, а в CRM заказчика (если подключена в пульте) отправляем уже после ответа.
http_response_code(200);
echo json_encode(['ok' => true]);
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
else { header('Connection: close'); header('Content-Length: ' . ob_get_length()); @ob_end_flush(); @flush(); }

$crmLead = $data + ['note_head' => 'Заявка с сайта'];
$r = crm_send(ext_crm_slug($slug), $crmLead);
$row = hub_lead_add($data, true, $r);
$again = crm_retry_add(ext_crm_slug($slug), $crmLead, $r, $row, $sent, $text);   // CRM не ответила — повторим сами
if ($status = $again ? crm_retry_status_text(ext_crm_slug($slug)) : ext_crm_status_text($slug, $r)) {
    tg_on_site(ext_tg_site($slug), fn() => tg_edit_lead($sent, $text . "\n\n" . $status));
}
if ($again) crm_retry_linger();
exit;

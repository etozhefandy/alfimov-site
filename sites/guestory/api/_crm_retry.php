<?php
// Повтор заявки, если Kommo/amoCRM не ответила (обрыв связи, перегрузка): заявка ждёт в hub-data/crm-retry/<id>.json и
// уходит ещё раз сама. Перед повтором смотрим, не создалась ли сделка в прошлый раз (ответ мог потеряться) — без дублей.
// Запускают: сама заявка после ответа человеку (crm_retry_linger), пульт по ?tick (его будят посетители, _hub.php).
// Нужны _crm.php, _hub.php и _tg.php. Другие CRM не повторяем: проверить дубль там нечем.
declare(strict_types=1);
require_once __DIR__ . '/_crm.php';
require_once __DIR__ . '/_hub.php';

const CRM_RETRY_STEPS = [60, 300, 900, 3600, 7200];   // пауза перед каждой попыткой, сек; всего около 3,5 часов

/** Поставить на повтор. $r — итог crm_send, $crm — чей CRM, $journal — id строки журнала заказчика $lead['client'],
 *  $sent и $text — сообщение в Telegram, куда дописать итог. → поставлена ли. */
function crm_retry_add(string $crm, array $lead, array $r, ?string $journal, array $sent, string $text, ?int $now = null): bool
{
    if (empty($r['retry'])) return false;
    $now ??= time();
    return crm_retry_save(['id' => date('ymdHis', $now) . '-' . bin2hex(random_bytes(4)), 'crm' => $crm, 'lead' => $lead, 'journal' => $journal,
        'sent' => $sent, 'text' => $text, 't' => $now, 'try' => 0, 'next' => $now + CRM_RETRY_STEPS[0]]);
}

function crm_retry_save(array $q): bool
{
    $dir = hub_retry_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) return false;
    $tmp = "$dir/{$q['id']}.tmp";
    if (@file_put_contents($tmp, json_encode($q, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) return false;
    @chmod($tmp, 0600);
    return @rename($tmp, "$dir/{$q['id']}.json");
}

/** Что дописать к заявке в Telegram, пока ждём повтора. */
function crm_retry_status_text(string $crm): string
{
    return '⏳ ' . (CRM_TYPES[crm_config($crm)['type'] ?? ''] ?? 'CRM') . ' не ответила, заявка пока только здесь. Отправим ещё раз сами, вручную пока не переносите.';
}

/** Повторить всё, чему пришло время. Одновременно работает только один запуск. → сколько заявок обработано. */
function crm_retry_run(?int $now = null): int
{
    $now ??= time();
    $files = glob(hub_retry_dir() . '/*.json') ?: [];
    if (!$files) return 0;
    $lock = @fopen(hub_retry_dir() . '/.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return 0;
    $n = 0;
    foreach ($files as $f) {
        $q = json_decode((string) @file_get_contents($f), true);   // мог обработать другой запуск — тогда файла нет
        if (!is_array($q) || $q['next'] > $now) continue;
        $n++;
        $q['try']++;
        try { $r = crm_retry_one($q); } catch (Throwable $e) { $r = ['ok' => false, 'error' => 'сбой: ' . $e->getMessage()]; }
        if (!$r['ok'] && !empty($r['retry']) && isset(CRM_RETRY_STEPS[$q['try']])) {
            $q['next'] = $now + CRM_RETRY_STEPS[$q['try']];
            crm_retry_save($q);
            continue;
        }
        @unlink($f);   // сначала убираем из очереди: сбой Telegram не должен отправить заявку в CRM второй раз
        if ($q['journal']) hub_lead_crm($q['lead']['client'], $q['journal'], $r);
        crm_retry_tell($q, $r);
    }
    flock($lock, LOCK_UN);
    return $n;
}

/** Одна попытка: сделка уже есть — берём её, иначе отправляем. */
function crm_retry_one(array $q): array
{
    $c = crm_config($q['crm']);
    if (!crm_enabled($c) || !in_array($c['type'], ['kommo', 'amocrm'], true)) return ['ok' => false, 'error' => 'CRM в пульте отключили или сменили'];
    $found = crm_amo_find($c, $q['lead'], (int) $q['t'] - 180);   // запас: заявка создаётся чуть раньше постановки в очередь
    if (isset($found['error'])) return ['ok' => false, 'error' => $found['error'], 'retry' => $found['retry']];
    if (!$found['id']) return crm_send($q['crm'], $q['lead']);
    crm_amo($c, 'POST', "/leads/{$found['id']}/notes", [['note_type' => 'common', 'params' => ['text' => crm_note($q['lead'])]]]);   // до примечания в прошлый раз не дошло
    return ['ok' => true, 'id' => (string) $found['id']];
}

/** Итог — в то же сообщение; если не вышло совсем, ещё и новым сообщением, чтобы его заметили. */
function crm_retry_tell(array $q, array $r): void
{
    $type = CRM_TYPES[crm_config($q['crm'])['type'] ?? ''] ?? 'CRM';
    if ($r['ok']) {
        tg_edit_lead($q['sent'], $q['text'] . "\n\n✅ Заявка ушла в $type" . (!empty($r['id']) ? " · №{$r['id']}" : '') . ' (с повторной попытки)');
        return;
    }
    $esc = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    tg_edit_lead($q['sent'], $q['text'] . "\n\n⚠️ <b>Заявка не попала в $type</b>: " . $esc($r['error'] ?? '') . "\n\nПеренесите её вручную.");
    foreach ($q['sent'] as $m) {
        tg_send($m['chat'], "⚠️ <b>Заявка так и не попала в $type</b>, перенесите вручную\n\n👤 " . $esc($q['lead']['name']) . "\n📞 +" . $esc($q['lead']['phone'])
            . "\n📄 " . $esc($q['lead']['page_title']) . "\n\nПричина: " . $esc($r['error'] ?? ''));
    }
}

/** Первые две попытки — прямо в процессе заявки (человек ответ уже получил). Прервут — очередь доделает пульт. */
function crm_retry_linger(?callable $sleep = null): void
{
    ignore_user_abort(true);
    @set_time_limit(900);
    foreach (array_slice(CRM_RETRY_STEPS, 0, 2) as $s) {
        if (!glob(hub_retry_dir() . '/*.json')) return;
        $sleep ? $sleep($s + 2) : sleep($s + 2);
        crm_retry_run();
    }
}

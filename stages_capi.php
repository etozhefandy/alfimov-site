<?php
// Пульт: хорошие заявки в Meta. Когда сделка впервые дошла до хорошего этапа (hub/stages.php), один раз отправляем событие
// QualifiedLead в пиксель заказчика (Conversions API, _capi.php). B2C, отказы без квалификации и удалённые не уходят.
// По умолчанию выключено; после включения — только заявки, ставшие хорошими позже этого момента, прошлые не досылаем.
declare(strict_types=1);

const QCAPI_EVENT = 'QualifiedLead';
const QCAPI_MAX_AGE = 6 * 86400;   // Meta не принимает события старше 7 дней — берём с запасом

/** → время включения или 0 (выключено) */
function qcapi_on(string $slug): int { return (int) (crm_read('qcapi')[$slug]['on'] ?? 0); }

function qcapi_switch(string $slug, bool $on, ?int $now = null): void
{
    $all = crm_read('qcapi');
    if ($on) $all[$slug] = ['on' => $now ?? time()]; else unset($all[$slug]);
    crm_write('qcapi', $all);
}

function qcapi_key(string $slug): string { return 'qcapi-sent-' . preg_replace('/[^a-z0-9-]/', '', $slug); }

/** Событие по заявке из журнала. system_generated: сайт в этот момент человек не открывал. Поля event_source=crm не ставим —
 *  этот формат Meta только для лид-форм, а у нас заявки с посадочных. */
function qcapi_event(array $lead, int $goodAt): array
{
    $user = ['ph' => [capi_hash((string) $lead['phone'])]];
    if (preg_match('/^7[07]\d{9}$/', (string) $lead['phone'])) $user['country'] = [capi_hash('kz')];
    $first = mb_strtolower(trim(explode(' ', trim((string) $lead['name']))[0] ?? ''));
    if ($first !== '') $user['fn'] = [capi_hash($first)];
    $meta = (array) ($lead['meta'] ?? []);
    if (preg_match('/^fb\.\d\.\d+\.\d+$/', (string) ($meta['_fbp'] ?? ''))) $user['fbp'] = $meta['_fbp'];
    $fbc = capi_fbc($meta, (string) (((array) ($lead['utm'] ?? []))['fbclid'] ?? ''), (int) $lead['t']);   // время клика ≈ время заявки
    if ($fbc !== '') $user['fbc'] = $fbc;
    return ['event_name' => QCAPI_EVENT, 'event_time' => $goodAt, 'action_source' => 'system_generated', 'event_id' => 'q-' . $lead['id'],
        'user_data' => $user, 'custom_data' => ['content_name' => (string) $lead['page']]];
}

/** Отправить всё новое. → ['sent' => сколько ушло, 'error' => '' или причина]. Не ушло из-за сбоя — попробуем при следующем обновлении. */
function qcapi_run(string $slug, ?int $now = null): array
{
    $now ??= time();
    $on = qcapi_on($slug);
    $x = $on ? stages_context($slug) : null;
    if (!$x || $x['q']['good'] === '' || !capi_enabled(capi_config($slug))) return ['sent' => 0, 'error' => ''];
    $lock = @fopen(crm_dir() . '/.' . qcapi_key($slug) . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return ['sent' => 0, 'error' => ''];
    $done = crm_read(qcapi_key($slug));
    $n = 0;
    $error = '';
    $from = date('Y-m', strtotime(date('Y-m-01', $now) . ' -' . (STAGES_MONTHS - 1) . ' months'));
    foreach (hub_lead_months($slug) as $m) {
        if ($m < $from) continue;
        foreach (hub_leads($slug, $m) as $l) {
            $id = !empty($l['crm']['ok']) ? (int) $l['crm']['id'] : 0;
            if (!$id || isset($done[$id]) || !isset($x['deals'][$id]) || !empty($x['deals'][$id]['gone'])) continue;
            $at = stages_rate($x['deals'][$id], $x['q'], $x['lists'])['good_at'];
            if ($at === null || $at < $on || $at < $now - QCAPI_MAX_AGE) continue;
            $r = capi_send($slug, qcapi_event($l, $at));
            if (!$r['ok']) { $error = (string) ($r['error'] ?? ''); break 2; }   // ключ или связь — остальным сейчас тоже не поможет
            $done[$id] = $now;
            crm_write(qcapi_key($slug), $done);   // после каждой: прервут — второй раз не уйдёт
            $n++;
        }
    }
    flock($lock, LOCK_UN);
    return ['sent' => $n, 'error' => $error];
}

/** Блок на странице заказчика. */
function pult_client_qcapi(array $client): string
{
    $slug = $client['slug'];
    $x = stages_context($slug);
    if (!$x) return '';
    $on = qcapi_on($slug);
    $c = capi_config($slug);
    $miss = !capi_enabled($c) ? 'Сначала сохраните выше ID пикселя и токен.' : ($x['q']['good'] === '' ? 'Сначала выберите этап хорошей заявки в блоке «Качество заявок».' : '');
    $done = crm_read(qcapi_key($slug));
    $state = $on ? '<span class="pill ok">включено</span> с ' . date('d.m H:i', $on) . '. Отправлено в Meta: <b>' . count(array_filter($done, fn($t) => $t >= $on)) . '</b>.'
        : '<span class="pill">выключено</span> В Meta ничего не уходит.';
    return '<h2>Хорошие заявки в Meta</h2>'
        . '<p class="muted">Когда сделка дойдёт до этапа хорошей заявки, пульт один раз отправит в Meta событие «' . QCAPI_EVENT . '». B2C не уходят. '
        . 'Прошлые заявки не отправляются, только новые после включения. Этапы проверяются несколько раз в сутки.</p>'
        . '<form class="card crm" method="post"><input type="hidden" name="c" value="' . pult_h($slug) . '"><p>' . $state . '</p>'
        . ($miss !== '' ? '<p class="muted">' . $miss . '</p>' : '')
        . '<div class="row">' . ($on ? '<button class="btn" name="do" value="qcapi_off">Выключить</button>'
            : ($miss === '' ? '<button class="btn main" name="do" value="qcapi_on" onclick="return confirm(\'Начать отправлять хорошие заявки в Meta?\')">Включить</button>' : ''))
        . (capi_enabled($c) ? '<button class="btn" name="do" value="qcapi_test">Проверить в тестовом режиме</button>' : '') . '</div>'
        . '<span class="hint">Для проверки нужен тестовый код в блоке выше. Проверка на рекламу и статистику не влияет.</span></form>';
}

/** Кнопки блока. → [сообщение, хорошо ли] или null, если кнопка не наша. */
function pult_qcapi_action(array $client, string $do, ?int $now = null): ?array
{
    $slug = $client['slug'];
    if ($do === 'qcapi_off') { qcapi_switch($slug, false); return ['Отправка хороших заявок в Meta выключена.', true]; }
    if ($do === 'qcapi_on') {
        if (!capi_enabled(capi_config($slug)) || stages_quality($slug)['good'] === '') return ['Нужны пиксель, токен и выбранный этап хорошей заявки.', false];
        if (!qcapi_on($slug)) qcapi_switch($slug, true, $now);
        return ['Включено: заявки, которые станут хорошими с этого момента, уйдут в Meta.', true];
    }
    if ($do !== 'qcapi_test') return null;
    $now ??= time();
    $ev = qcapi_event(['id' => 'test-' . bin2hex(random_bytes(4)), 't' => $now, 'phone' => '77000000000', 'name' => 'Тест', 'page' => 'test'], $now);
    $r = capi_send($slug, $ev, true);
    if (!empty($r['skipped'])) return ['Сначала сохраните ID пикселя и токен.', false];
    return $r['ok'] ? ['Meta приняла проверочное событие «' . QCAPI_EVENT . '». Через минуту оно появится в «Тестовых событиях» Events Manager.', true]
        : ['Не получилось: ' . ($r['error'] ?? ''), false];
}

<?php
// Пульт: до какого этапа в Kommo/amoCRM дошли заявки с рекламных страниц (хорошая / отличная / B2C). ТОЛЬКО ЧТЕНИЕ CRM.
// Берём номера сделок из журнала заявок (hub-data/leads), спрашиваем у CRM текущий этап и историю переходов
// и складываем в hub-data/stages-<заказчик>.json. Какие этапы считать хорошими — настройка заказчика
// (hub-data/quality.json), в коде нет ничего про конкретного заказчика. Оценка считается при показе, поэтому
// новые настройки действуют сразу на все заявки.
declare(strict_types=1);

const STAGES_MONTHS = 6;        // за сколько последних месяцев журнала следим (цикл сделки в B2B долгий)
const STAGES_EVERY = 21600;     // сами обновляем не чаще раза в 6 часов
const STAGES_BUDGET = 60;       // секунд на одно обновление — остальное доберём в следующий раз
const STAGE_WON = 142;
const STAGE_LOST = 143;

function stages_key(string $slug): string { return 'stages-' . preg_replace('/[^a-z0-9-]/', '', $slug); }

function stages_supported(array $c): bool { return crm_enabled($c) && in_array($c['type'], ['kommo', 'amocrm'], true); }

/** Запрос на чтение: другого способа обратиться к CRM в этом файле нет. */
function stages_get(array $c, string $path): array
{
    if (!isset($GLOBALS['CRM_HTTP'])) usleep(200000);   // у Kommo предел — 7 запросов в секунду на аккаунт
    return crm_amo($c, 'GET', $path);
}

// ---------------------------------------------------------------- настройки: какой этап что значит

/** → ['good' => 'воронка:этап'|'', 'great' => то же, 'b2c' => 'воронка:этап' | '' (сам, по названиям — stages_b2c)] */
function stages_quality(string $slug): array
{
    $q = (array) (crm_read('quality')[$slug] ?? []) + ['good' => '', 'great' => '', 'b2c' => '', 'target' => ''];
    if (!str_contains((string) $q['b2c'], ':')) $q['b2c'] = '';   // до 28.12.2026 здесь был номер воронки
    return $q;
}

/** Название говорит о рознице: B2C (латиницей или кириллицей), «розница», «физ. лица» — и не B2B. */
function stages_retail_name(string $name): bool
{
    return preg_match('/[bвб]2[cс]|розниц|физ[\W_]*лиц/iu', $name) === 1 && preg_match('/[bвб]2[bвб]/iu', $name) !== 1;
}

/** Этапы B2C: выбранный или, если не выбран, все, у которых сам этап или его воронка названы розничными. → ['воронка:этап' => название] */
function stages_b2c(array $q, array $lists): array
{
    $out = [];
    foreach ((array) ($lists['pipelines'] ?? []) as $p) foreach ($p['statuses'] as [$sid, $name]) {
        $k = "{$p['id']}:$sid";
        if ($q['b2c'] !== '' ? $k === $q['b2c'] : ($k !== $q['good'] && $k !== $q['great'] && !preg_match('/[bвб]2[bвб]/iu', $name)
            && (stages_retail_name($name) || stages_retail_name($p['name'])))) $out[$k] = $p['name'] . ' → ' . $name;
    }
    return $out;
}

/** Сохранить выбор из формы: только этапы, которые есть в списках CRM. → текст ошибки или ''. */
function stages_quality_save(string $slug, array $post, array $lists): string
{
    $known = [];
    foreach ((array) ($lists['pipelines'] ?? []) as $p) foreach ($p['statuses'] as [$sid]) $known[] = "{$p['id']}:$sid";
    $q = ['good' => (string) ($post['good'] ?? ''), 'great' => (string) ($post['great'] ?? ''), 'b2c' => (string) ($post['b2c'] ?? ''),
        'target' => str_replace(',', '.', trim((string) ($post['target'] ?? '')))];
    if ($q['target'] !== '' && (!is_numeric($q['target']) || $q['target'] <= 0 || $q['target'] > 10000)) return 'Целевая цена — число в долларах, например 5.';
    foreach (['good', 'great', 'b2c'] as $k) if ($q[$k] !== '' && !in_array($q[$k], $known, true)) return 'Такого этапа в CRM нет. Нажмите «Обновить из CRM» и выберите заново.';
    if ($q['good'] !== '' && $q['good'] === $q['great']) return 'Хорошая и отличная заявка не могут быть одним и тем же этапом.';
    if ($q['b2c'] !== '' && in_array($q['b2c'], [$q['good'], $q['great']], true)) return 'Этап B2C не может быть этапом хорошей или отличной заявки.';
    $all = crm_read('quality');
    $all[$slug] = $q;
    crm_write('quality', $all);
    return '';
}

// ---------------------------------------------------------------- чтение из CRM

/** Номера сделок заказчика из журнала за последние месяцы. */
function stages_deal_ids(string $slug, int $now): array
{
    $from = date('Y-m', strtotime(date('Y-m-01', $now) . ' -' . (STAGES_MONTHS - 1) . ' months'));
    $ids = [];
    foreach (hub_lead_months($slug) as $m) {
        if ($m < $from) continue;
        foreach (hub_leads($slug, $m) as $l) if (!empty($l['crm']['ok']) && ctype_digit((string) ($l['crm']['id'] ?? ''))) $ids[(int) $l['crm']['id']] = true;
    }
    return array_keys($ids);
}

/** Переходы сделок по этапам. → [id сделки => [[время, воронка, этап], …] от старых к новым] или ['error' => …]. */
function stages_history(array $c, array $ids): array
{
    $out = array_fill_keys($ids, []);
    $q = http_build_query(['limit' => 100, 'filter' => ['entity' => 'lead', 'type' => 'lead_status_changed', 'entity_id' => array_values($ids)]]);
    for ($page = 1; $page <= 20; $page++) {
        [$code, $b, $err] = stages_get($c, "/events?page=$page&$q");
        if ($code === 204) break;   // переходов не было
        if ($code !== 200) return ['error' => crm_http_error($code, $b, $err)];
        foreach ((array) ($b['_embedded']['events'] ?? []) as $e) {
            $id = (int) ($e['entity_id'] ?? 0);
            if (!isset($out[$id])) continue;
            $st = fn($k) => $e[$k][0]['lead_status'] ?? null;
            if ($a = $st('value_after')) $out[$id][] = [(int) $e['created_at'], (int) $a['pipeline_id'], (int) $a['id'], $st('value_before')];
        }
        if (empty($b['_links']['next'])) break;
        if ($page === 20) return ['error' => 'слишком длинная история сделок'];
    }
    foreach ($out as &$ev) usort($ev, fn($x, $y) => $x[0] <=> $y[0]);
    return $out;
}

/** Обновить этапы сделок заказчика. → ['ok', 'error'?, 'count'?, 'left'?]. Прошлые данные при сбое не теряются. */
function stages_refresh(string $slug, ?int $now = null): array
{
    $now ??= time();
    if (!stages_supported(crm_config($slug))) return ['ok' => false, 'error' => 'этапы читаем только из Kommo и amoCRM — она не подключена'];
    $lock = @fopen(crm_dir() . '/.' . stages_key($slug) . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return ['ok' => false, 'error' => 'обновление уже идёт, подождите минуту'];
    try {
        $r = stages_refresh_run($slug, $now);
    } catch (Throwable $e) {
        $r = ['ok' => false, 'error' => 'сбой: ' . $e->getMessage()];
    } finally {
        flock($lock, LOCK_UN);
    }
    $d = crm_read(stages_key($slug));
    $d['tried'] = $now;
    $d['error'] = $r['error'] ?? '';
    if ($r['ok']) $d['t'] = $now;
    crm_write(stages_key($slug), $d);
    return $r;
}

function stages_refresh_run(string $slug, int $now): array
{
    $c = crm_config($slug);
    $started = microtime(true);
    $lists = crm_amo_lists($c);
    if (isset($lists['error'])) return ['ok' => false, 'error' => $lists['error']];
    $fresh = crm_config($slug);   // пока ждали ответ, настройки могли сохранить — меняем только списки
    if (($fresh['host'] ?? '') === ($c['host'] ?? '')) crm_save($slug, ['lists' => $lists] + $fresh);

    $d = crm_read(stages_key($slug));
    if (($d['host'] ?? $c['host']) !== $c['host']) $d = [];   // подключили другой аккаунт — старые номера ничего не значат
    $d['host'] = $c['host'];
    $deals = (array) ($d['deals'] ?? []);
    $ids = stages_deal_ids($slug, $now);
    $changed = [];
    foreach (array_chunk($ids, 50) as $part) {
        [$code, $b, $err] = stages_get($c, '/leads?' . http_build_query(['limit' => 250, 'filter' => ['id' => $part]]));
        if ($code !== 200 && $code !== 204) return ['ok' => false, 'error' => crm_http_error($code, $b, $err)];
        $seen = [];
        foreach ((array) ($b['_embedded']['leads'] ?? []) as $l) {
            $id = (int) $l['id'];
            $seen[$id] = true;
            if (isset($deals[$id]) && empty($deals[$id]['gone']) && $deals[$id]['updated'] === (int) $l['updated_at']) continue;   // ничего не менялось
            $changed[$id] = ['pipeline' => (int) $l['pipeline_id'], 'status' => (int) $l['status_id'],
                'created' => (int) $l['created_at'], 'updated' => (int) $l['updated_at']];
        }
        foreach ($part as $id) if (!isset($seen[$id])) $deals[$id] = ['gone' => true] + (array) ($deals[$id] ?? []);   // удалили или объединили
    }
    $left = count($changed);
    $error = '';
    foreach (array_chunk($changed, 10, true) as $part) {   // не больше 10 сделок в одном запросе истории
        if (microtime(true) - $started > STAGES_BUDGET) break;
        $h = stages_history($c, array_keys($part));
        if (isset($h['error'])) { $error = 'история этапов: ' . $h['error']; break; }
        foreach ($part as $id => $deal) {
            $ev = $h[$id];
            $first = $ev ? $ev[0][3] : ['pipeline_id' => $deal['pipeline'], 'id' => $deal['status']];   // с какого этапа сделка началась
            $path = $first ? [[$deal['created'], (int) $first['pipeline_id'], (int) $first['id']]] : [];
            foreach ($ev as [$t, $p, $s]) $path[] = [$t, $p, $s];
            $deals[$id] = $deal + ['path' => $path];
            $left--;
        }
    }
    $d['deals'] = $deals;
    $d['left'] = $left;
    crm_write(stages_key($slug), $d);
    return $error !== '' ? ['ok' => false, 'error' => $error] : ['ok' => true, 'count' => count($ids), 'left' => $left];
}

/** По ?tick: обновить этапы у всех заказчиков, где выбран хотя бы хороший этап. */
function pult_stages_tick(?int $now = null): void
{
    $now ??= time();
    foreach (pult_landings() as $cl) {
        $slug = $cl['slug'];
        if (stages_quality($slug)['good'] === '' || !stages_supported(crm_config($slug))) continue;
        if ((int) (crm_read(stages_key($slug))['tried'] ?? 0) > $now - STAGES_EVERY) continue;
        if (stages_refresh($slug, $now)['ok']) qcapi_run($slug, $now);   // новые хорошие — в Meta, если включено (hub/stages_capi.php)
    }
}

// ---------------------------------------------------------------- оценка заявки

/** Оценка сделки по её пути. → ['level' => great|good|b2c|work|lost|gone, 'good_at' => время|null, 'great_at' => время|null].
 *  Хорошая — побывала на хорошем этапе или уже в воронке отличных (это «дальше»). Отличная — на отличном этапе или
 *  дальше него в той же воронке. Отказ (143) сам по себе не «дальше». B2C — побывала на этапе B2C и после него на хороший не
 *  вернулась (отказ после B2C — тоже B2C); хорошей такая не считается.
 *  Более поздние этапы воронки хорошего НЕ засчитываем: в воронке-распределителе следом могут стоять этапы B2C. */
function stages_rate(array $deal, array $q, array $lists): array
{
    $out = ['level' => 'work', 'good_at' => null, 'great_at' => null];
    if (empty($deal['path'])) return ['level' => !empty($deal['gone']) ? 'gone' : 'work'] + $out;
    $retail = stages_b2c($q, $lists);
    $b2c = false;
    [$gp, $gs] = $q['good'] !== '' ? array_map('intval', explode(':', $q['good'])) : [0, 0];
    [$xp, $xs] = $q['great'] !== '' ? array_map('intval', explode(':', $q['great'])) : [0, 0];
    $greatSet = [];
    foreach ((array) ($lists['pipelines'] ?? []) as $p) if ((int) $p['id'] === $xp) {
        $idsInOrder = array_map(fn($s) => (int) $s[0], $p['statuses']);
        $pos = array_search($xs, $idsInOrder, true);
        if ($pos !== false) $greatSet = array_slice($idsInOrder, $pos);
    }
    $greatSet = array_merge($greatSet, [$xs, STAGE_WON]);
    foreach ($deal['path'] as [$t, $p, $s]) {
        if (isset($retail["$p:$s"])) { $b2c = true; continue; }
        $great = $xp && $p === $xp && in_array($s, $greatSet, true);
        $good = $gp && (($p === $gp && $s === $gs) || ($xp && $xp !== $gp && $p === $xp && $s !== STAGE_LOST) || $great);
        if ($good) { $out['good_at'] ??= $t; $b2c = false; }
        if ($great) $out['great_at'] ??= $t;
    }
    if ($b2c) return ['level' => 'b2c', 'good_at' => null, 'great_at' => null];
    if ($out['great_at'] !== null) $out['level'] = 'great';
    elseif ($out['good_at'] !== null) $out['level'] = 'good';
    elseif (!empty($deal['gone'])) $out['level'] = 'gone';
    elseif ($deal['status'] === STAGE_LOST) $out['level'] = 'lost';
    return $out;
}

/** «Воронка → этап» словами. */
function stages_name(array $deal, array $lists): string
{
    if (!isset($deal['status'])) return '';
    foreach ((array) ($lists['pipelines'] ?? []) as $p) {
        if ((int) $p['id'] !== $deal['pipeline']) continue;
        foreach ($p['statuses'] as [$sid, $name]) if ((int) $sid === $deal['status']) return $p['name'] . ' → ' . $name;
        return $p['name'] . ' → ' . ([STAGE_WON => 'успешно', STAGE_LOST => 'отказ'][$deal['status']] ?? 'этап удалён');
    }
    return 'воронка удалена';
}

// ---------------------------------------------------------------- страница заказчика

const STAGE_LEVELS = ['great' => ['отличная', 'ok'], 'good' => ['хорошая', 'ok'], 'b2c' => ['некачественная · B2C', 'bad'], 'work' => ['в работе', ''],
    'lost' => ['отказ', 'bad'], 'gone' => ['сделка удалена', 'bad']];

/** Ячейка «Этап в CRM» для заявки из журнала; '' — номера сделки нет. $ctx — из stages_context(). */
function stages_cell(array $lead, array $ctx): string
{
    if (empty($lead['crm']['ok']) || ($lead['crm']['id'] ?? '') === '') return '<span class="muted">—</span>';
    $deal = $ctx['deals'][(int) $lead['crm']['id']] ?? null;
    if (!$deal) return '<span class="muted">ещё не читали</span>';
    [$label, $cls] = STAGE_LEVELS[stages_rate($deal, $ctx['q'], $ctx['lists'])['level']];
    $name = stages_name($deal, $ctx['lists']);
    return ($ctx['q']['good'] !== '' || !empty($deal['gone']) ? '<span class="pill ' . $cls . '">' . $label . '</span>' : '') . ($name !== '' ? '<div class="muted">' . pult_h($name) . '</div>' : '');
}

/** Всё для показа этапов или null, если CRM заказчика не Kommo/amoCRM. */
function stages_context(string $slug): ?array
{
    $c = crm_config($slug);
    if (!stages_supported($c)) return null;
    $d = crm_read(stages_key($slug));
    if (($d['host'] ?? $c['host']) !== $c['host']) $d = [];
    return ['q' => stages_quality($slug), 'lists' => (array) ($c['lists'] ?? []), 'deals' => (array) ($d['deals'] ?? []), 'data' => $d];
}

/** Блок «Качество заявок»: итоги за месяц и выбор этапов. */
function pult_client_stages(array $client, string $month): string
{
    $slug = $client['slug'];
    $x = stages_context($slug);
    if (!$x) return '';
    $q = $x['q'];
    $btn = '<button class="btn" name="do" value="stages_refresh">Обновить из CRM</button>';
    $opt = fn($v, $label, $sel) => '<option value="' . pult_h((string) $v) . '"' . ($sel ? ' selected' : '') . '>' . pult_h($label) . '</option>';
    $stages = function (string $cur, string $none = '— не выбран —') use ($x, $opt): string {
        $o = $opt('', $none, $cur === '');
        $found = $cur === '';
        foreach ((array) ($x['lists']['pipelines'] ?? []) as $p) {
            $o .= '<optgroup label="' . pult_h($p['name']) . '">';
            foreach ($p['statuses'] as [$sid, $name]) { $v = "{$p['id']}:$sid"; $found = $found || $v === $cur; $o .= $opt($v, $name, $v === $cur); }
            $o .= '</optgroup>';
        }
        return $o . ($found ? '' : $opt($cur, '⚠️ этап удалён в CRM — выберите заново', true));
    };
    $retail = stages_b2c($q, $x['lists']);

    $n = array_fill_keys(array_keys(STAGE_LEVELS), 0);
    $known = 0;
    foreach (hub_leads($slug, $month) as $l) {
        $deal = !empty($l['crm']['ok']) ? ($x['deals'][(int) $l['crm']['id']] ?? null) : null;
        if ($deal) { $known++; $n[stages_rate($deal, $q, $x['lists'])['level']]++; }
    }
    $sum = $q['good'] === '' ? '<p class="muted">Выберите ниже, какой этап считать хорошей заявкой, — появятся итоги.</p>'
        : '<p>За ' . pult_h($month) . ': <b>хороших ' . ($n['good'] + $n['great']) . '</b>, из них отличных ' . $n['great'] . ' · некачественных (B2C) ' . $n['b2c']
          . ' · в работе ' . $n['work'] . ' · отказ ' . $n['lost'] . ($n['gone'] ? ' · удалены ' . $n['gone'] : '') . '. Всего с этапом: ' . $known . '.</p>';
    $d = $x['data'];
    $when = !empty($d['t']) ? 'Обновлено ' . date('d.m H:i', (int) $d['t']) . '.' : 'Из CRM ещё не читали.';
    if (!empty($d['left'])) $when .= ' Ещё не дочитано сделок: ' . (int) $d['left'] . ' — нажмите «Обновить из CRM» ещё раз.';
    $bad = !empty($d['error']) ? '<p class="flash bad">Последнее обновление не удалось: ' . pult_h($d['error']) . '. Показаны прошлые данные.</p>' : '';
    return '<h2>Качество заявок</h2>' . $bad . $sum
        . '<form class="card crm" method="post"><input type="hidden" name="c" value="' . pult_h($slug) . '">'
        . '<p class="muted">Пульт только смотрит этапы сделок, в CRM ничего не меняет. ' . pult_h($when) . '</p>'
        . (empty($x['lists']['pipelines']) ? '' : '<label>Хорошая заявка — дошла до этапа<select name="good">' . $stages($q['good']) . '</select></label>'
            . '<label>Отличная заявка — дошла до этапа<select name="great">' . $stages($q['great']) . '</select></label>'
            . '<label>Некачественная заявка (B2C, розница) — попала на этап<select name="b2c">' . $stages($q['b2c'], 'Сам: по словам «B2C», «розница», «физ. лица» в названии') . '</select>'
            . '<span class="hint">' . ($retail ? 'Сейчас некачественными считаются: ' . pult_h(implode('; ', $retail)) . '.' : 'Этапов B2C по названию не нашлось — выберите этап вручную.') . '</span></label>'
            . '<label>Целевая цена хорошей заявки, $ (необязательно)<input name="target" inputmode="decimal" value="' . pult_h($q['target']) . '" placeholder="5"></label>')
        . '<div class="row">' . (empty($x['lists']['pipelines']) ? '' : '<button class="btn main" name="do" value="stages_save">Сохранить этапы</button>') . $btn . '</div>' . ($q['good'] !== '' ? pult_feed_html() : '') . '</form>';
}

/** Кнопки блока. → [сообщение, хорошо ли] или null, если кнопка не наша. */
function pult_stages_action(array $client, string $do, array $post): ?array
{
    if ($do !== 'stages_save' && $do !== 'stages_refresh') return null;
    $slug = $client['slug'];
    if ($do === 'stages_save') {
        $err = stages_quality_save($slug, $post, (array) (crm_config($slug)['lists'] ?? []));
        return $err !== '' ? [$err, false] : ['Этапы сохранены.', true];
    }
    @set_time_limit(180);
    $r = stages_refresh($slug);
    $m = $r['ok'] ? qcapi_run($slug) : ['sent' => 0, 'error' => ''];
    if ($m['error'] !== '') return ['Из CRM прочитано, но хорошие заявки не ушли в Meta: ' . $m['error'], false];
    return $r['ok'] ? ['Прочитано из CRM. Сделок с рекламных страниц: ' . $r['count'] . '.' . ($m['sent'] ? ' Хороших отправлено в Meta: ' . $m['sent'] . '.' : ''), true] : ['Не получилось: ' . $r['error'], false];
}

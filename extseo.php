<?php
// Пульт: еженедельная SEO-проверка внешних сайтов заказчиков (kind=ext, не на нашем движке — например guestory.kz на Next.js).
// Наш SEO-автопилот живёт внутри сайта и сюда не встаёт, поэтому снаружи делаем то, что не требует кода сайта:
//   — сторожок страниц из карты сайта: слепок title/описание/H1/canonical/noindex/телефонная вёрстка и сравнение с прошлой
//     неделей (общие функции _seo_watch.php: drift_*, те же, что у автопилота наших сайтов);
//   — скорость главной на телефоне по Google PageSpeed (бесплатно, без ключа).
// Включается на странице сайта в пульте. Раз в неделю (с понедельника 9:00) пульт, проснувшись по ?tick, проверяет включённые
// сайты и присылает владельцу в Telegram один отчёт простыми словами. Слепок — hub-data/extseo/<код>.json.
declare(strict_types=1);

const EXTSEO_PSI_TIMEOUT = 60;        // PageSpeed думает долго; больше — не успеем в один заход пульта
const EXTSEO_RETRY_AFTER = 6 * 3600;  // оборванную проверку (хостинг прервал) повторяем не раньше, чем через 6 часов

function pult_extseo_cfg(): array { return pult_read('extseo'); }

function pult_extseo_on(string $slug): bool { return !empty(pult_extseo_cfg()[$slug]['on']); }

function pult_extseo_file(string $slug): string { return pult_data() . '/extseo/' . preg_replace('/[^a-z0-9-]/', '', $slug) . '.json'; }

function pult_extseo_state(string $slug): array
{
    $f = pult_extseo_file($slug);
    $v = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    return is_array($v) ? $v : [];
}

function pult_extseo_save(string $slug, array $st): void
{
    $dir = dirname(pult_extseo_file($slug));
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    $f = pult_extseo_file($slug);
    $tmp = "$f.tmp-" . bin2hex(random_bytes(4));
    file_put_contents($tmp, json_encode($st, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    @chmod($tmp, 0600);
    rename($tmp, $f);
}

/** GET → [код, тело]. В тестах подменяется $GLOBALS['CRM_HTTP'] (как у Clarity): fn(метод, адрес, заголовки, тело) → [код, json|null, сырой]. */
function pult_extseo_get(string $url, int $timeout): array
{
    if (isset($GLOBALS['CRM_HTTP'])) { $r = $GLOBALS['CRM_HTTP']('GET', $url, [], null); return [(int) $r[0], (string) ($r[2] ?? '')]; }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_USERAGENT => 'Mozilla/5.0 (alfimov-pult seo check)']);
    $raw = (string) curl_exec($ch);
    return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $raw];
}

/**
 * Одна проверка сайта: сторожок по карте сайта + скорость главной. Слепок страниц запоминается для следующей недели.
 * $pages — подмена скачивания страниц в тестах (как у drift_fetch). → ['t', 'site', 'drift' => […], 'speed' => […], 'errors' => […]].
 */
function pult_extseo_run(string $slug, string $origin, ?callable $pages = null): array
{
    $origin = rtrim($origin, '/');
    $host = (string) parse_url($origin, PHP_URL_HOST);
    $res = ['t' => time(), 'site' => $origin, 'errors' => []];
    $st = pult_extseo_state($slug);

    [$code, $xml] = pult_extseo_get("$origin/sitemap.xml", 30);
    $all = $code === 200 ? sitemap_urls_of($xml, $origin, PHP_INT_MAX) : [];
    if (!$all) {
        $res['errors'][] = "карта сайта $origin/sitemap.xml не открылась" . ($code ? " (ответ $code)" : '') . ' — страницы не проверены';
    } else {
        $prev = $st['drift']['pages'] ?? null;
        $snap = drift_fetch(array_slice($all, 0, DRIFT_MAX_PAGES), $pages, $host);
        $changes = drift_diff(is_array($prev) ? $prev : [], $snap);   // первый раз — только явные поломки
        $st['drift'] = ['date' => date('Y-m-d H:i'), 'pages' => $snap];
        $res['drift'] = ['pages' => count($snap), 'total' => count($all), 'changes' => array_slice($changes, 0, 30), 'first' => !is_array($prev)];
    }

    [$code, $raw] = pult_extseo_get(speed_url("$origin/"), EXTSEO_PSI_TIMEOUT);
    $d = json_decode($raw, true);
    if ($code === 200 && is_array($d)) $res['speed'] = speed_parse("$origin/", $d);
    else $res['errors'][] = $code === 429 ? 'Google PageSpeed: лимит бесплатных проверок, скорость проверим через неделю'
        : 'скорость не проверена: Google PageSpeed ' . ($code ? "ответил ошибкой $code" : 'не ответил');

    $st['last'] = $res;
    pult_extseo_save($slug, $st);
    return $res;
}

/** Отчёт по одному сайту для Telegram — для владельца без SEO-знаний. */
function pult_extseo_text(string $name, array $r): string
{
    $h = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $site = preg_replace('~^https?://~', '', (string) ($r['site'] ?? ''));
    $lines = ['🔎 <b>' . $h($name) . '</b> (' . $h($site) . ')'];
    $dr = $r['drift'] ?? null;
    $bad = $dr ? array_values(array_filter($dr['changes'], fn($c) => $c['bad'])) : [];
    $tidy = $dr ? array_values(array_filter($dr['changes'], fn($c) => !empty($c['tidy']))) : [];
    $soft = $dr ? array_values(array_filter($dr['changes'], fn($c) => !$c['bad'] && empty($c['tidy']))) : [];
    $lines[] = $bad ? '🔴 Есть поломки — нужно передать разработчику' : ($r['errors'] ? '🟡 Проверено не всё' : '🟢 Всё в порядке');
    if ($dr) {
        $lines[] = 'Проверено страниц: ' . $dr['pages'] . ($dr['total'] > $dr['pages'] ? ' из ' . $dr['total'] . ' в карте сайта' : '');
        foreach (array_slice($bad, 0, 6) as $c) $lines[] = '• ' . $h($c['url']) . ' — ' . $h($c['what']);
        if (count($bad) > 6) $lines[] = '…и ещё ' . (count($bad) - 6);
        if ($tidy) $lines[] = 'Лишние адреса в карте сайта (перекидывают на другие страницы): ' . count($tidy)
            . ', например ' . $h($tidy[0]['url']) . ' — разработчику убрать их из карты сайта';
        if ($dr['first']) $lines[] = 'Первая проверка: запомнили, как страницы выглядят сейчас. Со следующей недели пришлём, что на них поменялось.';
        elseif ($soft) {
            $lines[] = 'Изменилось (возможно, специально): ' . count($soft);
            foreach (array_slice($soft, 0, 3) as $c) $lines[] = '• ' . $h($c['url']) . ' — ' . $h($c['what']);
        } elseif (!$bad) $lines[] = 'За неделю на страницах ничего важного для поиска не поменялось.';
    }
    if (!empty($r['speed'])) {
        $sp = $r['speed'];
        $s = 'Скорость главной на телефоне: ' . ($sp['score'] === null ? 'нет оценки' : $sp['score'] . ' из 100')
            . ($sp['lcp'] !== null ? ', главное видно через ' . $sp['lcp'] . ' с' : '');
        if ($sp['field']) $s .= '. У реальных посетителей: ' . implode(', ', array_map(fn($k, $v) => "$k — $v", array_keys($sp['field']), $sp['field']));
        $lines[] = $h($s);
    }
    foreach ($r['errors'] as $e) $lines[] = '⚠️ ' . $h($e);
    return implode("\n", $lines);
}

/** Начало текущей «недели отчёта» — понедельник 9:00 (до него — прошлый понедельник). */
function pult_extseo_week_start(int $now): int
{
    $mon = strtotime('monday this week 09:00', $now);
    return $mon > $now ? $mon - 7 * 86400 : $mon;
}

/** По ?tick: если на этой неделе отчёта ещё не было — проверить включённые сайты и прислать один отчёт. */
function pult_extseo_weekly(bool $force = false, ?int $now = null, ?callable $pages = null): bool
{
    $now ??= time();
    $on = array_keys(array_filter(pult_extseo_cfg(), fn($c) => !empty($c['on'])));
    if (!$on) return false;
    $rep = pult_read('extseo-report');
    if (!$force) {
        if ((int) ($rep['t'] ?? 0) >= pult_extseo_week_start($now)) return false;      // на этой неделе уже отправлен
        if ((int) ($rep['try'] ?? 0) > $now - EXTSEO_RETRY_AFTER) return false;          // идёт или недавно оборвалась
    }
    pult_write('extseo-report', ['t' => (int) ($rep['t'] ?? 0), 'try' => $now]);
    @set_time_limit(300);
    $clients = ext_clients();
    $parts = [];
    foreach ($on as $slug) {
        $c = $clients[$slug] ?? null;
        if (!$c || empty($c['origin'])) continue;
        $parts[] = pult_extseo_text((string) $c['name'], pult_extseo_run($slug, (string) $c['origin'], $pages));
    }
    if (!$parts) return false;
    $ok = pult_tg_send("📈 <b>SEO-проверка внешних сайтов за неделю</b>\n\n" . implode("\n\n", $parts));
    if ($ok) pult_write('extseo-report', ['t' => $now, 'try' => $now]);
    return $ok;
}

/** Блок на странице внешнего сайта в пульте: включить/выключить, итог последней проверки, проверить сейчас. */
function pult_extseo_block(array $client): string
{
    $slug = $client['slug'];
    $on = pult_extseo_on($slug);
    $last = pult_extseo_state($slug)['last'] ?? null;
    $status = !$on ? '<span class="pill">выключена</span>' : '<span class="pill ok">включена — отчёт по понедельникам в Telegram</span>';
    $sum = '';
    if ($last) {
        $dr = $last['drift'] ?? null;
        $bad = $dr ? count(array_filter($dr['changes'], fn($c) => $c['bad'])) : 0;
        $sum = '<p class="muted">Последняя проверка ' . date('d.m H:i', (int) $last['t']) . ': '
            . ($dr ? 'страниц ' . (int) $dr['pages'] . ', ' . ($bad ? '<b>поломок ' . $bad . '</b>' : 'поломок нет') : 'страницы не проверены')
            . (!empty($last['speed']['score']) ? ', скорость на телефоне ' . (int) $last['speed']['score'] . '/100' : '')
            . ($last['errors'] ? ' · ' . pult_h(implode('; ', $last['errors'])) : '') . '</p>';
    }
    return '<h2>SEO-проверка сайта</h2>'
        . '<p class="muted">Раз в неделю пульт сам проверяет страницы из карты сайта (не пропали ли заголовки и описания для поиска, '
        . 'не закрыли ли страницу от Google, не сломалась ли она) и скорость главной на телефоне, и присылает итог в Telegram. '
        . 'Доступ к коду сайта для этого не нужен.</p>'
        . '<div class="card crm"><div class="pills">' . $status . '</div>' . $sum
        . '<form method="post" class="row"><input type="hidden" name="c" value="' . pult_h($slug) . '">'
        . '<button class="btn' . ($on ? '' : ' main') . '" name="do" value="extseo_toggle" type="submit">' . ($on ? 'Выключить' : 'Включить') . '</button>'
        . ($on ? '<button class="btn" name="do" value="extseo_run" type="submit" onclick="this.textContent=\'Проверяю… до 2 минут\'">Проверить сейчас и прислать в Telegram</button>' : '')
        . '</form></div>';
}

/** Действия блока. → текст для владельца или null, если действие не наше. */
function pult_extseo_action(array $client, string $do): ?string
{
    $slug = $client['slug'];
    if ($do === 'extseo_toggle') {
        $cfg = pult_extseo_cfg();
        $cfg[$slug] = ['on' => !pult_extseo_on($slug)];
        pult_write('extseo', $cfg);
        return $cfg[$slug]['on'] ? 'SEO-проверка включена. Нажмите «Проверить сейчас», чтобы получить первый отчёт сразу.' : 'SEO-проверка выключена.';
    }
    if ($do === 'extseo_run') {
        @set_time_limit(300);
        $r = pult_extseo_run($slug, (string) $client['site']);
        $sent = pult_tg_send(pult_extseo_text((string) $client['name'], $r));
        return 'Проверка готова' . ($sent ? ', отчёт отправлен в Telegram.' : ', но в Telegram отправить не получилось.');
    }
    return null;
}

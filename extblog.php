<?php
// Пульт: «безголовые» блоги заказчиков (SITE_HEADLESS) — наш движок без своего домена, статьи которого уходят на чужой сайт
// по его API (первый — guestory.kz: папка sites/guestory в пульте, данные — guestory-data рядом с hub-data).
//
// Управление статьями — обычная админка движка в пульте (/s/<host>/admin/: темы, очередь, автопилот, ритм выхода).
// Посетителей у такого движка нет, поэтому очередь и публикацию будит пульт: сайты подписки раз в 30 минут
// стучатся в ?tick=ext (_hub.php hub_tick_kick), пульт дёргает /t/<host>/api/ext-tick.php каждого безголового блога
// (index.php пропускает только служебные адреса движка, секрет проверяет сам файл движка).
//
// Связь с сайтом заказчика: ключ интеграции лежит у движка (<данные>/ext/key.txt, создаёт пульт), заказчику
// отдаём только его SHA-256. Итоги публикаций движок пишет в <данные>/ext/status.json — блок на странице
// внешнего сайта в пульте их показывает.
declare(strict_types=1);

const PULT_TICK_ENDPOINTS = ['queue-tick', 'cover-tick', 'seo-tick', 'ext-tick'];

/** Безголовый блог для внешнего сайта заказчика (по домену из его настроек) или null. */
function pult_extblog_site(array $client): ?array
{
    $host = strtolower((string) parse_url((string) (ext_clients()[$client['slug']]['origin'] ?? ''), PHP_URL_HOST));
    $s = $host !== '' ? (pult_sites()[$host] ?? null) : null;
    return $s && !empty($s['headless']) ? $s : null;
}

function pult_extblog_key_file(array $site): string { return $site['data'] . '/ext/key.txt'; }

/** Разбудить все безголовые блоги (запрос без ожидания ответа). → сколько разбудили. */
function pult_ext_kick(?callable $fire = null): int
{
    $n = 0;
    $hosts = [];
    foreach (pult_sites() as $s) {
        if (empty($s['headless'])) continue;
        $hosts[] = $s['host'];
        $p = json_decode((string) @file_get_contents($s['root'] . '/_blog/parts.json'), true);
        $q = json_decode((string) @file_get_contents($s['data'] . '/queue.json'), true);
        $base = (string) ($p['tick_url'] ?? '');
        $k = (string) ($q['secret'] ?? '');   // появляется, когда админку блога впервые откроют
        if ($base === '' || !preg_match('/^[a-f0-9]{32}$/', $k)) continue;
        $url = "$base/api/ext-tick.php?k=$k";
        $n++;
        if ($fire) { $fire($url); continue; }
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 1500, CURLOPT_NOSIGNAL => true, CURLOPT_CONNECTTIMEOUT_MS => 1000]);
        @curl_exec($ch);
    }
    // метка для сайтов подписки: есть кого будить раз в 30 минут (без неё они будят пульт только раз в 12 часов)
    $flag = pult_data() . '/headless.json';
    if ($hosts) pult_write('headless', ['hosts' => $hosts]);
    elseif (is_file($flag)) @unlink($flag);
    return $n;
}

/** Блок на странице внешнего сайта: статьи из нашего движка на сайт заказчика. */
function pult_extblog_block(array $client): string
{
    $site = pult_extblog_site($client);
    if (!$site) return '';
    if (!is_file(pult_data() . '/headless.json')) pult_write('headless', ['hosts' => [$site['host']]]);   // сайты начнут будить пульт раз в 30 минут
    $slug = $client['slug'];
    $keyFile = pult_extblog_key_file($site);
    $key = is_file($keyFile) ? trim((string) file_get_contents($keyFile)) : '';
    $st = json_decode((string) @file_get_contents($site['data'] . '/ext/status.json'), true) ?: [];
    $posts = array_slice((array) ($st['posts'] ?? []), 0, 8);
    $list = '';
    foreach ($posts as $p) {
        $list .= '<li>' . date('d.m H:i', (int) ($p['at'] ?? 0)) . ' — <a href="' . pult_h((string) ($p['url'] ?? '')) . '" target="_blank" rel="noopener">'
            . pult_h((string) ($p['title'] ?? '')) . '</a></li>';
    }
    $err = (string) ($st['error'] ?? '');
    $pending = (array) ($st['pending'] ?? []);
    $keyHtml = $key === ''
        ? '<p class="muted">Ключа для публикации ещё нет.</p><form method="post" class="row"><input type="hidden" name="c" value="' . pult_h($slug) . '">'
            . '<button class="btn main" name="do" value="extblog_key" type="submit">Создать ключ</button></form>'
        : '<p class="muted">Ключ создан и хранится только у нас. Разработчику сайта нужна не сам ключ, а его отпечаток (он не секретный) — '
            . 'настройки для API сайта:</p><pre style="white-space:pre-wrap;word-break:break-all;background:#f5f6f7;padding:10px;border-radius:6px;font-size:13px">'
            . 'BlogDrafts__ApiKeySha256=' . hash('sha256', $key) . "\nBlogDrafts__AllowPublish=true</pre>"
            . '<form method="post" class="row"><input type="hidden" name="c" value="' . pult_h($slug) . '">'
            . '<button class="btn" name="do" value="extblog_probe" type="submit">Проверить связь с сайтом</button>'
            . '<span class="muted">ничего не публикует: сайт только отвечает, принял ли ключ</span></form>';
    return '<h2>Статьи на сайт</h2>'
        . '<p class="muted">Статьи пишет наш движок, как на alfimov.kz: темы, очередь, автопилот и ритм выхода — в админке блога. '
        . 'В день выхода статья переводится на казахский, английский и китайский и сама публикуется на ' . pult_h($site['host']) . '.</p>'
        . '<div class="card crm"><div class="row"><a class="btn main" href="/s/' . pult_h($site['host']) . '/admin/">Блог: темы, очередь, расписание</a></div>'
        . $keyHtml
        . ($pending ? '<p class="muted">Готовятся к выходу (перевод): ' . pult_h(implode(', ', array_map('strval', $pending))) . '</p>' : '')
        . pult_extblog_translations($site)
        . ($err !== '' ? '<p class="err">Последняя ошибка: ' . pult_h($err) . '</p>' : '')
        . ($list !== '' ? '<p class="muted" style="margin-bottom:4px">Опубликовано:</p><ul style="margin:0;padding-left:18px;font-size:14px">' . $list . '</ul>' : '<p class="muted">Опубликованных статей пока нет.</p>')
        . '</div>';
}

/** Действия блока → текст для владельца или null, если действие не наше. */
function pult_extblog_action(array $client, string $do): ?string
{
    if ($do !== 'extblog_key' && $do !== 'extblog_probe') return null;
    $site = pult_extblog_site($client);
    if (!$site) return 'Для этого сайта блога нет';
    if ($do === 'extblog_probe') return pult_extblog_probe($site);
    $f = pult_extblog_key_file($site);
    if (is_file($f) && trim((string) file_get_contents($f)) !== '') return 'Ключ уже есть — новый не создаю, чтобы не сломать публикацию';
    if (!is_dir(dirname($f))) @mkdir(dirname($f), 0750, true);
    file_put_contents($f, bin2hex(random_bytes(32)), LOCK_EX);   // 64 символа — столько ждёт API сайта
    @chmod($f, 0600);
    return 'Ключ создан. Отпечаток ниже — его можно передать разработчику сайта';
}

/**
 * Проверить связь с сайтом, ничего не публикуя: шлём заведомо неполную статью (без переводов) с просьбой
 * «опубликовать сразу». Сайт проверяет по порядку: ключ (401), разрешение публиковать (403), содержимое (400) —
 * значит 400 = ключ принят и публикация разрешена, а статья не создаётся. Адрес API и заголовок ключа — из parts.json блога.
 */
function pult_extblog_probe(array $site, ?callable $http = null): string
{
    $key = is_file(pult_extblog_key_file($site)) ? trim((string) file_get_contents(pult_extblog_key_file($site))) : '';
    if ($key === '') return 'Сначала создайте ключ';
    $p = json_decode((string) @file_get_contents($site['root'] . '/_blog/parts.json'), true) ?: [];
    $api = (string) ($p['ext_api'] ?? '');
    $hdr = (string) ($p['ext_key_header'] ?? '');
    if (!preg_match('#^https://[a-z0-9.-]+/#', $api) || !preg_match('/^[A-Za-z0-9-]+$/', $hdr)) return 'У блога не указан адрес API сайта';
    $body = json_encode(['title' => 'Проверка связи', 'slug' => 'alfimov-connection-check', 'contentJson' => '{"type":"doc","content":[]}',
        'translations' => [], 'publish' => true], JSON_UNESCAPED_UNICODE);
    $headers = ["$hdr: $key", 'Content-Type: application/json', 'Accept: application/json'];
    if ($http) [$code] = $http($api . '/admin/blog/drafts', $headers, $body);
    else {
        $ch = curl_init($api . '/admin/blog/drafts');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    }
    return match (true) {
        $code === 400 => '✅ Связь есть: сайт принял ключ и разрешает публиковать статьи сразу',
        $code === 403 => 'Ключ сайт принял, но публиковать сразу пока не разрешено — разработчику нужно добавить BlogDrafts__AllowPublish=true',
        $code === 401 => 'Сайт не принял ключ — разработчику нужно вписать отпечаток ключа (BlogDrafts__ApiKeySha256) ровно как показан ниже',
        $code === 404 => 'На сайте нет адреса для приёма статей — обновление сайта ещё не выложено',
        $code === 429 => 'Сайт просит подождать (много запросов) — попробуйте через минуту',
        $code === 0 => 'Сайт не ответил — попробуйте позже',
        default => "Неожиданный ответ сайта (код $code) — напишите разработчику",
    };
}

/** Какие переводы уже готовы (файлы <данные>/ext/tr/<адрес>.<язык>.json) — по статьям, которые ещё не вышли. */
function pult_extblog_translations(array $site): string
{
    $st = json_decode((string) @file_get_contents($site['data'] . '/ext/status.json'), true) ?: [];
    $done = (array) ($st['done'] ?? []);
    $by = [];
    foreach (glob($site['data'] . '/ext/tr/*.json') ?: [] as $f) {
        if (!preg_match('/^([a-z0-9-]+)\.([a-z]{2})\.json$/', basename($f), $m) || isset($done[$m[1]])) continue;
        $by[$m[1]][] = $m[2];
    }
    if (!$by) return '';
    $rows = '';
    foreach ($by as $slug => $langs) {
        usort($langs, fn($a, $b) => array_search($a, ['kk', 'en', 'zh']) <=> array_search($b, ['kk', 'en', 'zh']));
        $rows .= '<li>' . pult_h($slug) . ': ' . pult_h(implode(', ', $langs)) . '</li>';
    }
    return '<p class="muted" style="margin-bottom:4px">Переводы готовы (из kk, en, zh):</p><ul style="margin:0 0 8px;padding-left:18px;font-size:14px">' . $rows . '</ul>';
}

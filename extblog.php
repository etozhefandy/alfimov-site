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
            . 'BlogDrafts__ApiKeySha256=' . hash('sha256', $key) . "\nBlogDrafts__AllowPublish=true</pre>";
    return '<h2>Статьи на сайт</h2>'
        . '<p class="muted">Статьи пишет наш движок, как на alfimov.kz: темы, очередь, автопилот и ритм выхода — в админке блога. '
        . 'В день выхода статья переводится на казахский, английский и китайский и сама публикуется на ' . pult_h($site['host']) . '.</p>'
        . '<div class="card crm"><div class="row"><a class="btn main" href="/s/' . pult_h($site['host']) . '/admin/">Блог: темы, очередь, расписание</a></div>'
        . $keyHtml
        . ($pending ? '<p class="muted">Готовятся к выходу (перевод): ' . pult_h(implode(', ', array_map('strval', $pending))) . '</p>' : '')
        . ($err !== '' ? '<p class="err">Последняя ошибка: ' . pult_h($err) . '</p>' : '')
        . ($list !== '' ? '<p class="muted" style="margin-bottom:4px">Опубликовано:</p><ul style="margin:0;padding-left:18px;font-size:14px">' . $list . '</ul>' : '<p class="muted">Опубликованных статей пока нет.</p>')
        . '</div>';
}

/** Действия блока → текст для владельца или null, если действие не наше. */
function pult_extblog_action(array $client, string $do): ?string
{
    if ($do !== 'extblog_key') return null;
    $site = pult_extblog_site($client);
    if (!$site) return 'Для этого сайта блога нет';
    $f = pult_extblog_key_file($site);
    if (is_file($f) && trim((string) file_get_contents($f)) !== '') return 'Ключ уже есть — новый не создаю, чтобы не сломать публикацию';
    if (!is_dir(dirname($f))) @mkdir(dirname($f), 0750, true);
    file_put_contents($f, bin2hex(random_bytes(32)), LOCK_EX);   // 64 символа — столько ждёт API сайта
    @chmod($f, 0600);
    return 'Ключ создан. Отпечаток ниже — его можно передать разработчику сайта';
}

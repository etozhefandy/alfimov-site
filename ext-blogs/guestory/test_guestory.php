<?php
// Тесты блога guestory.kz (наш движок без своего домена), без сети:
//   php ext-blogs/guestory/test_guestory.php <собранная папка блога>   (deploy-hub.sh собирает её сам)
declare(strict_types=1);
$dist = rtrim($argv[1] ?? '', '/');
if ($dist === '' || !is_file("$dist/_blog/site.php")) { echo "usage: test_guestory.php <папка после build.py>\n"; exit(2); }
$tmp = sys_get_temp_dir() . '/guestory-blog-' . bin2hex(random_bytes(4));
mkdir("$tmp/data", 0777, true);
mkdir("$tmp/alfimov-data", 0777, true);
putenv("ALFIMOV_SITE=$dist");
putenv("ALFIMOV_DATA=$tmp/data");
putenv("ALFIMOV_TG_HUB=$tmp");
putenv("ALFIMOV_TG_CONFIG=$tmp/none.php");
putenv('ALFIMOV_NOW=2026-12-21T12:00:00+05:00');   // понедельник
putenv('ALFIMOV_OFFLINE=1');
require "$dist/_blog/queue.php";
require_once "$dist/_blog/seo.php";

$fails = 0;
function check(bool $ok, string $name): void { global $fails; echo ($ok ? '  ok   ' : '  FAIL ') . "$name\n"; if (!$ok) $fails++; }
$sse = fn(array $data) => [200, 'data: ' . json_encode(['type' => 'content_block_delta', 'delta' => ['type' => 'text_delta', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE)]]) . "\n"
    . "data: {\"type\":\"message_delta\",\"delta\":{\"stop_reason\":\"end_turn\"}}\n"];

echo "безголовый сайт: пинки через пульт, ключи ИИ — от alfimov.kz\n";
check(headless() && tick_base() === 'https://admin.alfimov.kz/t/guestory.kz', 'пинки очереди идут на адрес в пульте');
check(admin_url() === 'https://admin.alfimov.kz/s/guestory.kz/admin', 'ссылки «админка» в Telegram — на пульт');
$fired = [];
queue_fire('s3cret', function ($u) use (&$fired) { $fired[] = $u; });
check($fired === ['https://admin.alfimov.kz/t/guestory.kz/api/queue-tick.php?k=s3cret'], 'очередь будит себя через пульт');
file_put_contents("$tmp/alfimov-data/settings.json", json_encode(['anthropic_key' => 'sk-ant', 'openai_key' => 'sk-oa', 'password_hash' => 'x',
    'gsc_key' => ['client_email' => 'robot@alfimov.iam.gserviceaccount.com', 'private_key' => 'k', 'token_uri' => 'https://oauth2.googleapis.com/token']]));
$s = settings();
check($s['anthropic_key'] === 'sk-ant' && $s['openai_key'] === 'sk-oa' && !isset($s['password_hash']), 'ключи Claude и OpenAI — от alfimov.kz (больше ничего оттуда не берём)');
check(queue_settings()['ready'], 'автопилот готов к работе без отдельного ввода ключей');
check((gsc_account()['client_email'] ?? '') === 'robot@alfimov.iam.gserviceaccount.com', 'Search Console — тот же робот, что у alfimov.kz');
check(GSC_SITE === 'https://guestory.kz/', 'ресурс guestory в Search Console — по префиксу URL');
$seoFired = [];
seo_maybe_kick(function ($u) use (&$seoFired) { $seoFired[] = $u; });
check(count($seoFired) === 1 && str_starts_with($seoFired[0], 'https://admin.alfimov.kz/t/guestory.kz/api/seo-tick.php?k='), 'SEO-проверку guestory будит пульт через свой адрес');
check(indexnow_send(['https://guestory.kz/ru/blog/x'], fn() => true) === false, 'IndexNow не шлём — страницы на чужом сайте');

$k = [];
check(!ext_kick_after_save(['status' => 'scheduled'], function ($u) use (&$k) { $k[] = $u; }), 'секрета очереди ещё нет — будить нечем');
write_json(queue_file(), ['secret' => str_repeat('c3', 16)]);
check(ext_kick_after_save(['status' => 'scheduled'], function ($u) use (&$k) { $k[] = $u; })
    && $k === ['https://admin.alfimov.kz/t/guestory.kz/api/ext-tick.php?k=' . str_repeat('c3', 16)], '«Опубликовать сейчас» — сразу будим отправку на сайт');
check(!ext_kick_after_save(['status' => 'draft'], function ($u) use (&$k) { $k[] = $u; }) && count($k) === 1, 'черновик — не будим');


$plan = seo_plan(true);
check(!in_array('drift', $plan, true) && !in_array('speed', $plan, true) && !array_filter($plan, fn($x) => str_starts_with($x, 'links:') || $x === 'tune')
    && count(array_filter($plan, fn($x) => str_starts_with($x, 'geo:'))) === 2 * count(NICHE_GEO_QUESTIONS) && end($plan) === 'report',
    'SEO-автопилот guestory: ответы ChatGPT и Claude и отчёт; правок вышедших статей, сторожка и скорости нет (их делает пульт)');
check(seo_plan(false) === [], 'между полными проверками — ничего');

echo "каталог guestory.kz для ссылок в статьях\n";
$api = [
    '/catalog/categories' => [['name' => 'Товары', 'slug' => 'tovary', 'description' => null, 'children' => [
        ['name' => 'Текстиль', 'slug' => 'tekstil', 'children' => [['name' => 'Постельное бельё', 'slug' => 'postelnoe-belyo', 'children' => []],
            ['name' => 'Матрасы', 'slug' => 'matrasy', 'children' => []]]]]]],
    '/catalog/products?pageSize=500' => [
        ['name' => 'Полотенце 70×140', 'slug' => 'polotence-70-140', 'shortDescription' => 'Махра 500 г/м²', 'price' => 4200.0, 'isPriceOnRequest' => false, 'categoryName' => 'Полотенца'],
        ['name' => 'Сейф', 'slug' => 'seyf', 'shortDescription' => '', 'price' => null, 'isPriceOnRequest' => true, 'categoryName' => 'Техника']],
    '/blog/posts?pageSize=100' => [['slug' => 'hotel-linen-stock-calculation', 'title' => 'Как рассчитать запас белья', 'excerpt' => 'Считаем бельё']],
    '/blog/categories' => [['id' => 'c-guides', 'name' => 'Гайды для отелей'], ['id' => 'c-buy', 'name' => 'Закупки']],
];
$calls = [];
$posted = null;
$uploaded = null;
$routes = [];   // ответы на запись: [метод путь] => [код, тело]
$indexnow = [];
$indexnowCode = 403;   // файла-ключа на сайте ещё нет
$http = function ($method, $url, $headers, $body) use (&$calls, &$posted, &$uploaded, &$routes, &$indexnow, &$indexnowCode, $api) {
    if (str_starts_with($url, 'https://api.indexnow.org/')) { $indexnow[] = json_decode($body, true); return [$indexnowCode, '']; }
    $path = substr($url, strlen(GS_API));
    $calls[] = "$method $path";
    if (isset($routes["$method $path"])) {
        if ($method === 'POST' && $path === '/admin/blog/drafts') $posted = ['headers' => $headers, 'body' => json_decode($body, true)];
        if ($method === 'POST' && $path === '/admin/blog/drafts/assets' && ($body['file'] ?? null) instanceof CURLFile) $uploaded = ['mime' => $body['file']->getMimeType(), 'name' => $body['file']->getPostFilename()];
        return $routes["$method $path"];
    }
    if ($method === 'GET' && array_key_exists($path, $api)) return [200, json_encode(['success' => true, 'data' => $api[$path]])];
    return [404, '{"success":false}'];
};
$cat = gs_catalog($http);
$slugs = array_column($cat['services'], 'slug');
check($slugs === ['ru/catalog/tovary', 'ru/catalog/tovary/tekstil', 'ru/catalog/tovary/tekstil/postelnoe-belyo', 'ru/catalog/tovary/tekstil/matrasy', 'ru/product/polotence-70-140', 'ru/product/seyf', 'ru/blog/hotel-linen-stock-calculation'],
    'разделы каталога (с вложенными адресами), товары и их статьи');
check(str_contains($cat['services'][4]['short'], 'от 4 200 ₸') && str_contains($cat['services'][5]['short'], 'цена по запросу'), 'у товаров — цена с сайта или «по запросу»');
$n = count($calls);
gs_catalog($http);
check(count($calls) === $n && services() === $cat['services'], 'кэш на сутки; автор статей получает этот список (services)');
check(str_contains(writer_system_prompt(), '/ru/product/polotence-70-140/') && str_contains(writer_system_prompt(), 'ТАБЛИЦЫ НЕ ИСПОЛЬЗУЙ'), 'в задании автору — товары guestory и запрет таблиц');

echo "окно с формой по теме статьи\n";
$o = site_article_offer(['body_md' => "Про [текстиль](/ru/catalog/tovary/tekstil/) и [бельё](/ru/catalog/tovary/tekstil/postelnoe-belyo/), ещё раз [бельё](https://guestory.kz/ru/catalog/tovary/tekstil/postelnoe-belyo/)."]);
check($o['product'] === 'Постельное бельё' && $o['title'] === 'Подберём постельное бельё для вашего отеля', 'тема окна — раздел каталога, на который статья ссылается чаще');
$o = site_article_offer(['body_md' => "[текстиль](/ru/catalog/tovary/tekstil/) и [бельё](/ru/catalog/tovary/tekstil/postelnoe-belyo/)"]);
check($o['product'] === 'Постельное бельё', 'поровну ссылок — берём более узкий раздел');
$o = site_article_offer(['title' => 'Постельное бельё для гостиниц: как выбрать', 'body_md' => "[матрасы](/ru/catalog/tovary/tekstil/matrasy/) и [бельё](/ru/catalog/tovary/tekstil/postelnoe-belyo/), снова [матрасы](/ru/catalog/tovary/tekstil/matrasy/)"]);
check($o['product'] === 'Постельное бельё', 'раздел из заголовка статьи важнее, чем чаще упомянутый');
$o = site_article_offer(['body_md' => "Без ссылок на каталог, только [товар](/ru/product/seyf/)."]);
check($o['product'] === '' && str_contains($o['title'], 'Оснащаете отель'), 'ссылок на каталог нет — общее предложение');
check(offer_for(['body_md' => '', 'title' => 'x', 'category' => ''])['button'] === 'Получить подборку и цены', 'движок берёт текст окна у guestory (offer_for)');

echo "ссылки и формат редактора сайта\n";
check(gs_href('/ru/product/seyf/', 'ru') === '/ru/product/seyf', 'свои ссылки — без «/» в конце');
check(gs_href('/ru/catalog/tovary/tekstil/', 'kk') === '/kk/catalog/tovary/tekstil', 'в переводе — ссылка на страницу того же языка');
check(gs_href('https://guestory.kz/ru/blog/x/?a=1', 'en') === '/en/blog/x?a=1' && gs_href('/contacts', 'ru') === '/ru/contacts', 'полный адрес guestory.kz и адрес без языка');
check(gs_href('https://example.com/x', 'ru') === 'https://example.com/x' && gs_href('javascript:alert(1)', 'ru') === null, 'внешние ссылки — как есть, опасные — убираем');
$md = "Первый абзац с **жирным** и [полотенцами](/ru/product/polotence-70-140/).\n\n## Как выбрать\n\n- пункт *один*\n- пункт два\n\n1. шаг\n2. шаг\n\n"
    . "| Размер | Где |\n|---|---|\n| 70×140 | ванная |\n\n> Совет\n\n### Подраздел\n\nТекст";
$doc = gs_doc($md, [['q' => 'Сколько нужно?', 'a' => 'Три комплекта.']], 'ru');
$types = array_map(fn($b) => $b['type'] . (isset($b['attrs']['level']) ? $b['attrs']['level'] : ''), $doc['content']);
check($types === ['paragraph', 'heading2', 'bulletList', 'orderedList', 'bulletList', 'blockquote', 'heading3', 'paragraph', 'heading2', 'heading3', 'paragraph'], 'абзацы, заголовки, списки, цитата; таблица → список; FAQ в конце');
$p0 = $doc['content'][0]['content'];
$link = array_values(array_filter($p0, fn($n) => isset($n['marks']) && $n['marks'][0]['type'] === 'link'))[0] ?? null;
check($link && $link['marks'][0]['attrs']['href'] === '/ru/product/polotence-70-140' && $link['text'] === 'полотенцами', 'ссылка на товар');
check((array_values(array_filter($p0, fn($n) => ($n['text'] ?? '') === 'жирным'))[0]['marks'][0]['type'] ?? '') === 'bold', 'жирный текст');
check(($doc['content'][4]['content'][0]['content'][0]['content'][0]['marks'][0]['type'] ?? '') === 'bold'
    && str_contains(json_encode($doc['content'][4], JSON_UNESCAPED_UNICODE), '70×140'), 'строка-заголовок таблицы — жирным, строки — пунктами');
check($doc['content'][8]['content'][0]['text'] === 'Частые вопросы' && gs_doc('Текст', [['q' => 'Q', 'a' => 'A']], 'zh')['content'][1]['content'][0]['text'] === '常见问题', 'заголовок FAQ на языке статьи');
$kk = gs_doc('[бельё](/ru/catalog/tovary/tekstil/postelnoe-belyo/)', [], 'kk');
check($kk['content'][0]['content'][0]['marks'][0]['attrs']['href'] === '/kk/catalog/tovary/tekstil/postelnoe-belyo', 'ссылки в казахской версии — на казахские страницы');

echo "перевод за 2 дня до выхода, публикация в день выхода\n";
$art = save_article(['slug' => 'polotenca-dlya-gostinicy', 'title' => 'Полотенца для гостиницы', 'seo_title' => 'Полотенца для гостиницы: как выбрать',
    'description' => 'Как выбрать полотенца для отеля.', 'lead' => 'Плотность, размеры и запас.', 'body_md' => "Ответ.\n\n## Размеры\n\n[Полотенце](/ru/product/polotence-70-140/)",
    'category' => 'Закупки', 'faq' => [['q' => 'Какая плотность?', 'a' => '450–550 г/м².']], 'status' => 'scheduled', 'publish_at' => '2026-12-23T10:00', 'cover_path' => '/blog/media/cover.webp']);
@mkdir("$tmp/data/media", 0777, true);
file_put_contents("$tmp/data/media/cover.webp", base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAAPoAAAD6AG1e1JrAAAADElEQVR4nGP4//8/AAX+Av4N70a4AAAAAElFTkSuQmCC'));   // внутри — PNG, хоть имя и .webp
save_article(['slug' => 'dalnyaya', 'title' => 'Статья через неделю', 'body_md' => 'Текст', 'status' => 'scheduled', 'publish_at' => '2026-12-30T10:00']);
$langs = [];
$post = function (array $body) use (&$langs, $sse) {
    preg_match('/на (\S+)/u', $body['messages'][0]['content'], $m);
    $lang = ['казахский' => 'kk', 'английский' => 'en', 'китайский' => 'zh'][$m[1]] ?? '?';
    $langs[] = $lang;
    return $sse(['title' => "T-$lang", 'seo_title' => "S-$lang", 'description' => "D-$lang", 'lead' => "L-$lang",
        'body_md' => "Answer $lang.\n\n## H\n\n[Towel](/ru/product/polotence-70-140/)", 'faq' => [['q' => "Q-$lang", 'a' => "A-$lang"]]]);
};
$now = (new DateTimeImmutable('2026-12-20T12:00:00+05:00'))->getTimestamp();
$r = site_ext_tick($http, $post, $now);
check($r['translated'] === [] && $r['published'] === [], 'за 3 дня до выхода — ещё ничего не делаем');
$now = (new DateTimeImmutable('2026-12-22T11:00:00+05:00'))->getTimestamp();
$r = site_ext_tick($http, $post, $now);
check($langs === ['kk', 'en', 'zh'] && count($r['translated']) === 3 && $r['published'] === [], 'за сутки до выхода — переведена на kk/en/zh, ещё не опубликована');
check(gs_status()['pending'] === ['Полотенца для гостиницы'], 'в пульте видно: готовится к выходу');
$r = site_ext_tick($http, $post, $now);
check(count($langs) === 3 && $r['translated'] === [], 'повторно не переводим, пока статью не правили');

$now = (new DateTimeImmutable('2026-12-23T10:20:00+05:00'))->getTimestamp();
$r = site_ext_tick($http, $post, $now);
check($r['published'] === [] && str_contains($r['error'], 'нет ключа публикации'), 'без ключа — не публикуем, ошибка понятная');
@mkdir(gs_dir(), 0777, true);
file_put_contents(gs_dir() . '/key.txt', str_repeat('ab', 32));
$routes = ['POST /admin/blog/drafts/assets' => [200, json_encode(['success' => true, 'data' => ['assetUrl' => 'https://files.guestory.kz/cms/c.webp', 'objectKey' => 'cms/c.webp']])],
    'POST /admin/blog/drafts' => [401, '']];
$r = site_ext_tick($http, $post, $now);
check($r['published'] === [] && str_contains($r['error'], 'не принял ключ') && !isset(gs_status()['done']['polotenca-dlya-gostinicy']), 'сайт не принял ключ — ошибка в пульте, статья ждёт');
$routes['POST /admin/blog/drafts'] = [201, json_encode(['success' => true, 'data' => ['id' => 'post-1']])];
$calls = [];
$r = site_ext_tick($http, $post, $now);
check($r['published'] === ['polotenca-dlya-gostinicy'] && $r['error'] === '', 'вышла по расписанию — опубликована');
check($calls === ['GET /blog/posts/polotenca-dlya-gostinicy', 'POST /admin/blog/drafts/assets', 'POST /admin/blog/drafts'], 'проверка адреса → обложка → статья');
check(($uploaded['mime'] ?? '') === 'image/png' && ($uploaded['name'] ?? '') === 'cover.png', 'тип обложки — по содержимому файла (сайт сверяет), не по расширению');
check(gs_image_kind(base64_decode('UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoBAAEAAUAmJaQAA3AA/vz0AAA=')) === ['image/webp', 'webp'] && gs_image_kind("\xFF\xD8\xFF\xDB" . str_repeat("\0", 12))[0] === 'image/jpeg'
    && gs_image_kind('<svg xmlns="http://www.w3.org/2000/svg"/>') === null, 'WebP и JPEG узнаём, всё остальное — без обложки');
$b = $posted['body'];
check(in_array('X-Guestory-Draft-Key: ' . str_repeat('ab', 32), $posted['headers'], true) && $b['publish'] === true, 'с ключом интеграции и флагом «публиковать сразу»');
check($b['slug'] === 'polotenca-dlya-gostinicy' && $b['title'] === 'Полотенца для гостиницы' && $b['excerpt'] === 'Плотность, размеры и запас.'
    && $b['seoTitle'] === 'Полотенца для гостиницы: как выбрать' && $b['categoryId'] === 'c-buy', 'заголовок, лид, SEO и рубрика «Закупки»');
check($b['coverImageUrl'] === 'https://files.guestory.kz/cms/c.webp' && $b['coverImageObjectKey'] === 'cms/c.webp', 'обложка — из хранилища сайта');
check(array_column($b['translations'], 'languageCode') === ['kk', 'en', 'zh'] && $b['translations'][2]['title'] === 'T-zh' && $b['translations'][0]['excerpt'] === 'L-kk', 'переводы на три языка');
check(str_contains($b['translations'][1]['contentJson'], '"href":"/en/product/polotence-70-140"') && str_contains($b['contentJson'], '"href":"/ru/product/polotence-70-140"'), 'ссылки в каждой версии — на свой язык');
$st = gs_status();
check(($st['done']['polotenca-dlya-gostinicy'] ?? '') === 'post-1' && $st['posts'][0]['url'] === 'https://guestory.kz/ru/blog/polotenca-dlya-gostinicy' && $st['error'] === '', 'в пульте: опубликовано со ссылкой, ошибки нет');
$in = $indexnow[0] ?? [];
check(count($indexnow) === 1 && $in['host'] === 'guestory.kz' && $in['keyLocation'] === 'https://guestory.kz/' . GS_INDEXNOW_KEY . '.txt'
    && $in['urlList'] === ['https://guestory.kz/ru/blog/polotenca-dlya-gostinicy', 'https://guestory.kz/kk/blog/polotenca-dlya-gostinicy',
        'https://guestory.kz/en/blog/polotenca-dlya-gostinicy', 'https://guestory.kz/zh/blog/polotenca-dlya-gostinicy'], 'IndexNow: сразу после выхода — все четыре языка');
$calls = [];
$r = site_ext_tick($http, $post, $now);
check($r['published'] === [] && $calls === [], 'второй раз не отправляем');
check(count($indexnow) === 1, 'IndexNow не принял — не долбим каждые полчаса');
$indexnowCode = 202;
site_ext_tick($http, $post, $now + GS_INDEXNOW_RETRY);
check(count($indexnow) === 2 && !empty(gs_status()['indexnow']['polotenca-dlya-gostinicy']), 'через 6 часов — повтор; принял — запомнили');
site_ext_tick($http, $post, $now + 2 * GS_INDEXNOW_RETRY);
check(count($indexnow) === 2, 'принятое больше не отправляем');

echo "защита от дублей\n";
$a2 = save_article(['slug' => 'hotel-linen-stock-calculation', 'title' => 'Как рассчитать запас белья', 'body_md' => 'Текст', 'status' => 'scheduled', 'publish_at' => '2026-12-23T09:00']);
foreach (array_keys(GS_LANGS) as $l) write_json(gs_tr_file($a2['slug'], $l), ['h' => gs_source_hash($a2), 'data' => ['title' => 't', 'seo_title' => '', 'description' => '', 'lead' => '', 'body_md' => 'x', 'faq' => []]]);
$api['/blog/posts/hotel-linen-stock-calculation'] = ['id' => 'theirs', 'title' => 'Как рассчитать запас белья'];
$http2 = function ($method, $url, $headers, $body) use ($http, $api) {
    $path = substr($url, strlen(GS_API));
    if ($method === 'GET' && isset($api[$path])) return [200, json_encode(['success' => true, 'data' => $api[$path]])];
    return $http($method, $url, $headers, $body);
};
$calls = [];
$r = site_ext_tick($http2, $post, $now);
check($r['published'] === ['hotel-linen-stock-calculation'] && gs_status()['done']['hotel-linen-stock-calculation'] === 'theirs' && !in_array('POST /admin/blog/drafts', $calls, true),
    'статья уже на сайте (прошлый ответ потерялся) — отмечаем, не дублируем');
$a3 = save_article(['slug' => 'hotel-linen-stock-calculation-2', 'title' => 'Другая статья', 'body_md' => 'Текст', 'status' => 'scheduled', 'publish_at' => '2026-12-23T09:30']);
foreach (array_keys(GS_LANGS) as $l) write_json(gs_tr_file($a3['slug'], $l), ['h' => gs_source_hash($a3), 'data' => ['title' => 't', 'seo_title' => '', 'description' => '', 'lead' => '', 'body_md' => 'x', 'faq' => []]]);
$api['/blog/posts/hotel-linen-stock-calculation-2'] = ['id' => 'other', 'title' => 'Совсем другое'];
$r = site_ext_tick(function ($m, $u, $h, $b) use ($http2, $api) {
    $path = substr($u, strlen(GS_API));
    if ($m === 'GET' && isset($api[$path])) return [200, json_encode(['success' => true, 'data' => $api[$path]])];
    return $http2($m, $u, $h, $b);
}, $post, $now);
check($r['published'] === [] && str_contains($r['error'], 'уже есть другая статья'), 'адрес занят чужой статьёй — не перезаписываем, просим поменять адрес');

echo "правка после перевода\n";
$langs = [];
$art = get_article('dalnyaya');
$now = (new DateTimeImmutable('2026-12-29T10:00:00+05:00'))->getTimestamp();
site_ext_tick($http, $post, $now);
$art['body_md'] = 'Новый текст';
save_article($art, 'dalnyaya');
site_ext_tick($http, $post, $now);
check(count($langs) === 6, 'статью поправили после перевода — переводим заново');

exec('rm -rf ' . escapeshellarg($tmp));
echo $fails ? "FAILED: $fails\n" : "Все проверки пройдены\n";
exit($fails ? 1 : 0);

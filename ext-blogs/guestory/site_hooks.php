<?php
// Блог guestory.kz — наш движок без своего домена (SITE_HEADLESS). Живёт в пульте: код — admin.alfimov.kz/sites/guestory,
// данные — guestory-data рядом с hub-data, админка — /s/guestory.kz/admin/ (темы, очередь, автопилот, ритм выхода).
// Сам сайт guestory.kz — чужой (Next.js + .NET); статьи попадают туда через их API ключом интеграции.
//
// Что здесь (движок вызывает сам, см. engine/static/_blog/lib.php):
//   site_services() — страницы guestory.kz для ссылок в статьях: разделы каталога, товары с ценами и их статьи
//                     (из публичного API сайта, кэш на сутки) — так автор упоминает товары и ставит внутренние ссылки;
//   site_ext_tick() — раз в ~30 минут (пинает пульт): за 2 дня до выхода переводит статью на kk/en/zh (Claude),
//                     в день выхода переводит markdown в формат редактора сайта (TipTap JSON), загружает обложку
//                     и публикует статью сразу со всеми переводами. Итоги — ext/status.json (их показывает пульт).
//
// Ключ интеграции — ext/key.txt в данных блога (создаёт пульт, у сайта — только SHA-256 ключа). Статья уходит
// один раз: правки после выхода на сайт сюда не возвращаются — их делают в админке guestory.
declare(strict_types=1);

const GS_API = 'https://guestory.kz/api';
const GS_SITE = 'https://guestory.kz';
const GS_LANGS = ['kk' => 'казахский', 'en' => 'английский', 'zh' => 'китайский (упрощённый, 简体中文)'];
const GS_FAQ_TITLE = ['ru' => 'Частые вопросы', 'kk' => 'Жиі қойылатын сұрақтар', 'en' => 'Frequently asked questions', 'zh' => '常见问题'];
const GS_CATALOG_TTL = 86400;          // каталог и статьи сайта для ссылок — раз в сутки
const GS_TRANSLATE_AHEAD = 172800;     // переводим за 2 дня до выхода: в день выхода статья уходит без ожидания
const GS_TICK_BUDGET = 200;            // секунд работы за один пинок (PHP-лимит хостинга 300 с, перевод — до 90 с)
const GS_CONTENT_MAX = 50000;          // ContentJson на сайте — не длиннее
const GS_DEFAULT_CATEGORY = 'Гайды для отелей';
// IndexNow (Bing — на нём поиск ChatGPT и Copilot — и Яндекс): ключ не секретный, он же лежит файлом на guestory.kz/<ключ>.txt
const GS_INDEXNOW_KEY = '49ecf5f35f922fbc09745994b81ff111';
const GS_INDEXNOW_RETRY = 21600;        // не приняли (например, файла-ключа ещё нет на сайте) — повторяем раз в 6 часов

class GsError extends RuntimeException {}

function gs_dir(): string { return DATA_DIR . '/ext'; }

function gs_status(): array { return read_json(gs_dir() . '/status.json') ?? []; }

function gs_status_save(array $s): void { write_json(gs_dir() . '/status.json', $s); }

function gs_key(): string
{
    $f = gs_dir() . '/key.txt';
    return is_file($f) ? trim((string) file_get_contents($f)) : '';
}

/** HTTP к guestory.kz → [код, тело]. $http — подмена в тестах: fn($method, $url, $headers, $body): [код, тело]. */
function gs_http(string $method, string $url, array $headers = [], $body = null, int $timeout = 30, ?callable $http = null): array
{
    if ($http) return $http($method, $url, $headers, $body);
    if (getenv('ALFIMOV_OFFLINE')) return [0, ''];
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; alfimov.kz blog engine)']);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $res = curl_exec($ch);
    return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), is_string($res) ? $res : ''];
}

/** data из ответа API сайта ({success, data}) или null. */
function gs_get(string $path, ?callable $http = null)
{
    [$code, $body] = gs_http('GET', GS_API . $path, ['Accept: application/json'], null, 20, $http);
    $d = $code === 200 ? json_decode($body, true) : null;
    return is_array($d) && !empty($d['success']) && array_key_exists('data', $d) ? $d['data'] : null;
}

/** IndexNow: сообщаем поисковикам о вышедших статьях — сразу на всех четырёх языках. → принял ли сервис (2xx). */
function gs_indexnow(array $slugs, ?callable $http = null): bool
{
    $urls = [];
    foreach ($slugs as $slug) foreach (['ru', 'kk', 'en', 'zh'] as $l) $urls[] = GS_SITE . "/$l/blog/$slug";
    if (!$urls) return false;
    $body = json_encode(['host' => parse_url(GS_SITE, PHP_URL_HOST), 'key' => GS_INDEXNOW_KEY,
        'keyLocation' => GS_SITE . '/' . GS_INDEXNOW_KEY . '.txt', 'urlList' => $urls], JSON_UNESCAPED_SLASHES);
    try {
        [$code] = gs_http('POST', 'https://api.indexnow.org/indexnow', ['Content-Type: application/json; charset=utf-8'], $body, 10, $http);
    } catch (Throwable $ex) {
        return false;
    }
    return $code >= 200 && $code < 300;
}

// ---------------------------------------------------------------- каталог для ссылок

/** Каталог, товары и статьи guestory.kz (кэш на сутки; сайт недоступен — старый кэш). */
function gs_catalog(?callable $http = null, ?int $now = null): array
{
    $now ??= time();
    $f = gs_dir() . '/catalog.json';
    $old = read_json($f);
    if (is_array($old) && $now - (int) ($old['t'] ?? 0) < GS_CATALOG_TTL) return $old;
    $cats = gs_get('/catalog/categories', $http);
    $products = gs_get('/catalog/products?pageSize=500', $http);
    if (!is_array($cats) || !is_array($products)) {
        return is_array($old) ? $old : ['t' => 0, 'services' => [], 'blog_categories' => []];
    }
    $posts = gs_get('/blog/posts?pageSize=100', $http);
    $bcats = gs_get('/blog/categories', $http);
    $cut = fn(string $s, int $n) => mb_strlen($s) > $n ? rtrim(mb_substr($s, 0, $n - 1)) . '…' : $s;
    $services = [];
    $walk = function (array $nodes, string $path) use (&$walk, &$services, $cut) {
        foreach ($nodes as $n) {
            if (!is_array($n) || !preg_match('/^[a-z0-9-]+$/', (string) ($n['slug'] ?? ''))) continue;
            $p = $path . '/' . $n['slug'];
            $services[] = ['slug' => 'ru/catalog' . $p, 'name' => (string) $n['name'] . ' — раздел каталога',
                'short' => $cut(trim((string) ($n['description'] ?? '')) ?: 'раздел каталога', 120), 'price' => ''];
            $walk((array) ($n['children'] ?? []), $p);
        }
    };
    $walk($cats, '');
    foreach ($products as $p) {
        if (!is_array($p) || !preg_match('/^[a-z0-9-]+$/', (string) ($p['slug'] ?? ''))) continue;
        $price = !empty($p['isPriceOnRequest']) || empty($p['price']) ? 'цена по запросу'
            : 'от ' . number_format((float) $p['price'], 0, '', ' ') . ' ₸';
        $short = trim((string) ($p['categoryName'] ?? '') . (trim((string) ($p['shortDescription'] ?? '')) !== '' ? '; ' . trim((string) $p['shortDescription']) : ''));
        $services[] = ['slug' => 'ru/product/' . $p['slug'], 'name' => (string) $p['name'], 'short' => $cut($short, 110) . "; $price", 'price' => $price];
    }
    foreach ((array) $posts as $p) {
        if (!is_array($p) || !preg_match('/^[a-z0-9-]+$/', (string) ($p['slug'] ?? ''))) continue;
        $services[] = ['slug' => 'ru/blog/' . $p['slug'], 'name' => 'Статья: ' . (string) $p['title'], 'short' => $cut((string) ($p['excerpt'] ?? ''), 120), 'price' => ''];
    }
    $c = ['t' => $now, 'services' => $services, 'blog_categories' => array_values(array_filter((array) $bcats, 'is_array'))];
    write_json($f, $c);
    return $c;
}

function site_services(): array { return gs_catalog()['services']; }

/**
 * Окно с формой посреди статьи (движок: _blog/offer.php, на сайт отдаёт api/offer.php — окно рисует сам guestory.kz).
 * Тема окна — раздел каталога из ссылок статьи: сначала тот, чьё название есть в заголовке статьи, потом — на который
 * ссылаются чаще, потом более узкий, потом тот, что раньше в тексте. Статья про постельное бельё → «Подберём постельное
 * бельё для вашего отеля», даже если в ней есть ссылки на матрасы и подушки. Ссылок на каталог нет — общее предложение.
 */
function site_article_offer(array $a): ?array
{
    $names = [];
    foreach (site_services() as $s) {
        if (str_starts_with((string) $s['slug'], 'ru/catalog/')) $names[$s['slug']] = preg_replace('/ — раздел каталога$/u', '', (string) $s['name']);
    }
    $title = mb_strtolower((string) ($a['title'] ?? ''));
    $inTitle = function (string $name) use ($title): int {   // первое слово названия (его основа) есть в заголовке статьи
        $w = preg_split('/[^\p{L}]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';
        return mb_strlen($w) >= 4 && str_contains($title, mb_substr($w, 0, max(4, mb_strlen($w) - 2))) ? 1 : 0;
    };
    $key = [];
    if (preg_match_all('~\]\((?:https://guestory\.kz)?/?(ru/catalog/[a-z0-9/-]+?)/?[)#?]~', (string) ($a['body_md'] ?? ''), $m)) {
        foreach ($m[1] as $i => $p) {
            if (!isset($names[$p])) continue;
            $key[$p] ??= [$inTitle($names[$p]), 0, substr_count($p, '/'), -$i];
            $key[$p][1]++;
        }
    }
    uasort($key, fn($x, $y) => $y <=> $x);
    $name = $key ? $names[array_key_first($key)] : '';
    $lead = 'Оставьте телефон — менеджер Guestory подберёт варианты под ваш номерной фонд и пришлёт цены. Бесплатно и без обязательств.';
    if ($name !== '') {
        return ['title' => 'Подберём ' . mb_strtolower($name) . ' для вашего отеля', 'lead' => $lead,
            'button' => 'Получить подборку и цены', 'product' => $name];
    }
    return ['title' => 'Оснащаете отель? Подберём всё под ваш номерной фонд', 'lead' => $lead,
        'button' => 'Получить подборку и цены', 'product' => ''];
}

// ---------------------------------------------------------------- markdown → редактор сайта (TipTap)

/** Ссылка в статье → адрес для сайта: свои страницы — относительный путь без «/» в конце (Next.js), на языке статьи. */
function gs_href(string $href, string $lang): ?string
{
    $href = trim(html_entity_decode($href, ENT_QUOTES, 'UTF-8'));
    if (preg_match('#^https?://(?:www\.)?guestory\.kz(/[^\s]*)?$#i', $href, $m)) $href = ($m[1] ?? '') !== '' ? $m[1] : '/';
    if (str_starts_with($href, '/') && !str_starts_with($href, '//')) {
        [$path, $tail] = array_pad(preg_split('/(?=[?#])/', $href, 2), 2, '');
        $path = rtrim($path, '/');
        if ($path === '') $path = '/ru';
        if (!preg_match('#^/(ru|kk|en|zh)(/|$)#', $path)) $path = '/ru' . $path;   // старые адреса без языка
        if ($lang !== 'ru') $path = preg_replace('#^/ru(?=/|$)#', "/$lang", $path);
        return $path . $tail;
    }
    return preg_match('#^https?://[^\s]+$#i', $href) ? $href : null;
}

/** Строчные узлы (текст с пометками: жирный, курсив, код, ссылка) из DOM. */
function gs_inline(DOMNode $node, string $lang, array $marks = []): array
{
    $out = [];
    foreach ($node->childNodes as $c) {
        if ($c instanceof DOMText) {
            $t = preg_replace('/\s+/u', ' ', $c->wholeText);
            if ($t === '' || $t === null) continue;
            $n = ['type' => 'text', 'text' => $t];
            if ($marks) $n['marks'] = $marks;
            $out[] = $n;
            continue;
        }
        if (!$c instanceof DOMElement) continue;
        $tag = strtolower($c->tagName);
        if ($tag === 'br') { $out[] = ['type' => 'hardBreak']; continue; }
        $m = $marks;
        if (in_array($tag, ['strong', 'b'], true)) $m[] = ['type' => 'bold'];
        elseif (in_array($tag, ['em', 'i'], true)) $m[] = ['type' => 'italic'];
        elseif ($tag === 'code') $m[] = ['type' => 'code'];
        elseif ($tag === 'a' && ($h = gs_href($c->getAttribute('href'), $lang)) !== null) $m[] = ['type' => 'link', 'attrs' => ['href' => $h]];
        array_push($out, ...gs_inline($c, $lang, $m));
    }
    return $out;
}

/** Обрезать пробелы по краям абзаца; пустой → []. */
function gs_trim_inline(array $nodes): array
{
    while ($nodes && ($nodes[0]['type'] ?? '') === 'text' && ($nodes[0]['text'] = ltrim($nodes[0]['text'])) === '') array_shift($nodes);
    while ($nodes && ($k = count($nodes) - 1) >= 0 && ($nodes[$k]['type'] ?? '') === 'text' && ($nodes[$k]['text'] = rtrim($nodes[$k]['text'])) === '') array_pop($nodes);
    return array_values(array_filter($nodes, fn($n) => ($n['type'] ?? '') !== 'text' || $n['text'] !== ''));
}

function gs_para(array $inline): ?array
{
    $inline = gs_trim_inline($inline);
    return $inline ? ['type' => 'paragraph', 'content' => $inline] : null;
}

/** Блоки (абзацы, заголовки, списки, цитаты) из DOM. Таблиц на сайте нет — строка таблицы становится пунктом списка. */
function gs_blocks(DOMNode $node, string $lang): array
{
    $out = [];
    $loose = [];   // строчный текст прямо внутри блока (например, в <li> без <p>)
    $flush = function () use (&$loose, &$out) {
        if ($p = gs_para($loose)) $out[] = $p;
        $loose = [];
    };
    foreach ($node->childNodes as $c) {
        if ($c instanceof DOMText) {
            $t = preg_replace('/\s+/u', ' ', $c->wholeText);
            if (trim((string) $t) !== '') $loose[] = ['type' => 'text', 'text' => $t];
            continue;
        }
        if (!$c instanceof DOMElement) continue;
        $tag = strtolower($c->tagName);
        if (in_array($tag, ['strong', 'b', 'em', 'i', 'code', 'a', 'br', 'span'], true)) {
            $tmp = $c->ownerDocument->createElement('x');
            $tmp->appendChild($c->cloneNode(true));
            array_push($loose, ...gs_inline($tmp, $lang));
            continue;
        }
        $flush();
        if (preg_match('/^h([1-6])$/', $tag, $m)) {
            $inline = gs_trim_inline(gs_inline($c, $lang));
            if ($inline) $out[] = ['type' => 'heading', 'attrs' => ['level' => (int) $m[1] <= 2 ? 2 : 3], 'content' => $inline];
        } elseif ($tag === 'p') {
            if ($p = gs_para(gs_inline($c, $lang))) $out[] = $p;
        } elseif ($tag === 'ul' || $tag === 'ol') {
            $items = [];
            foreach ($c->childNodes as $li) {
                if (!$li instanceof DOMElement || strtolower($li->tagName) !== 'li') continue;
                $inner = gs_blocks($li, $lang);
                if ($inner) $items[] = ['type' => 'listItem', 'content' => $inner];
            }
            if ($items) $out[] = ['type' => $tag === 'ul' ? 'bulletList' : 'orderedList', 'content' => $items];
        } elseif ($tag === 'blockquote') {
            $inner = gs_blocks($c, $lang);
            if ($inner) $out[] = ['type' => 'blockquote', 'content' => $inner];
        } elseif ($tag === 'hr') {
            $out[] = ['type' => 'horizontalRule'];
        } elseif ($tag === 'pre') {
            $t = trim($c->textContent);
            if ($t !== '') $out[] = ['type' => 'codeBlock', 'content' => [['type' => 'text', 'text' => $t]]];
        } elseif ($tag === 'table') {
            $items = [];
            foreach ($c->getElementsByTagName('tr') as $i => $tr) {
                $cells = [];
                foreach ($tr->childNodes as $td) {
                    if ($td instanceof DOMElement && in_array(strtolower($td->tagName), ['td', 'th'], true)) {
                        $cell = gs_trim_inline(gs_inline($td, $lang));
                        if ($cell) $cells[] = $cell;
                    }
                }
                if (!$cells) continue;
                $line = [];
                foreach ($cells as $k => $cell) {
                    if ($k) $line[] = ['type' => 'text', 'text' => ' — '];
                    array_push($line, ...$cell);
                }
                if ($i === 0 && $tr->getElementsByTagName('th')->length) {
                    $line = array_map(fn($n) => ($n['type'] ?? '') === 'text' ? $n + ['marks' => [['type' => 'bold']]] : $n, $line);
                }
                $items[] = ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => $line]]];
            }
            if ($items) $out[] = ['type' => 'bulletList', 'content' => $items];
        } elseif ($tag === 'img') {
            continue;   // картинки из тела статьи лежат у нас — на сайте их нет; обложка уходит отдельно
        } else {
            array_push($out, ...gs_blocks($c, $lang));   // div, section, figure, nav…
        }
    }
    $flush();
    return $out;
}

/** Тело статьи (markdown движка) + FAQ → документ редактора сайта. */
function gs_doc(string $md, array $faq, string $lang): array
{
    [$html] = markdown($md);
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?><div id="gs-root">' . $html . '</div>', LIBXML_NONET);
    libxml_clear_errors();
    $root = $dom->getElementById('gs-root');
    $blocks = $root ? gs_blocks($root, $lang) : [];
    $faq = array_values(array_filter($faq, fn($x) => is_array($x) && trim((string) ($x['q'] ?? '')) !== '' && trim((string) ($x['a'] ?? '')) !== ''));
    if ($faq) {
        $blocks[] = ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => GS_FAQ_TITLE[$lang] ?? GS_FAQ_TITLE['ru']]]];
        foreach ($faq as $x) {
            $blocks[] = ['type' => 'heading', 'attrs' => ['level' => 3], 'content' => [['type' => 'text', 'text' => trim((string) $x['q'])]]];
            $blocks[] = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => trim((string) $x['a'])]]];
        }
    }
    return ['type' => 'doc', 'content' => $blocks];
}

function gs_doc_json(string $md, array $faq, string $lang): string
{
    $json = json_encode(gs_doc($md, $faq, $lang), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (mb_strlen($json) > GS_CONTENT_MAX) throw new GsError("статья слишком длинная для сайта ($lang): сократите текст");
    return $json;
}

// ---------------------------------------------------------------- перевод

const GS_TR_SCHEMA = [
    'type' => 'object',
    'properties' => [
        'title' => ['type' => 'string'], 'seo_title' => ['type' => 'string'], 'description' => ['type' => 'string'],
        'lead' => ['type' => 'string'], 'body_md' => ['type' => 'string'],
        'faq' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string'], 'a' => ['type' => 'string']],
            'required' => ['q', 'a'], 'additionalProperties' => false]],
    ],
    'required' => ['title', 'seo_title', 'description', 'lead', 'body_md', 'faq'],
    'additionalProperties' => false,
];

/** Что переводим (и по чему видно, что статью поправили после перевода). */
function gs_source(array $a): array
{
    return ['title' => (string) $a['title'], 'seo_title' => (string) ($a['seo_title'] ?? ''), 'description' => (string) ($a['description'] ?? ''),
        'lead' => (string) ($a['lead'] ?? ''), 'body_md' => (string) $a['body_md'],
        'faq' => array_values(array_map(fn($x) => ['q' => (string) ($x['q'] ?? ''), 'a' => (string) ($x['a'] ?? '')], (array) ($a['faq'] ?? [])))];
}

function gs_source_hash(array $a): string { return hash('sha256', json_encode(gs_source($a), JSON_UNESCAPED_UNICODE)); }

function gs_tr_file(string $slug, string $lang): string { return gs_dir() . "/tr/$slug.$lang.json"; }

/** Готовый перевод этой версии статьи или null. */
function gs_tr_get(string $slug, string $lang, string $hash): ?array
{
    $t = read_json(gs_tr_file($slug, $lang));
    return is_array($t) && ($t['h'] ?? '') === $hash && is_array($t['data'] ?? null) ? $t['data'] : null;
}

function gs_translate(array $a, string $lang, ?callable $post = null): array
{
    $src = gs_source($a);
    $prompt = 'Переведи статью блога сайта Guestory (guestory.kz — оснащение отелей и гостиниц в Казахстане) на ' . GS_LANGS[$lang] . " язык.\n"
        . "Читатель — владелец, управляющий или закупщик отеля. Пиши естественно, как редактор-носитель языка, а не дословно; "
        . "термины гостиничного бизнеса — так, как их называют в отрасли.\n"
        . "Правила:\n"
        . "- body_md — markdown: сохрани структуру как есть (заголовки ##/###, списки, жирный, ссылки), ничего не добавляй и не выбрасывай.\n"
        . "- В ссылках [текст](адрес) переводи только текст, адрес оставь без изменений.\n"
        . "- Названия Guestory, Астана и другие города, числа, размеры, цены в ₸ — не меняй; бренды товаров не переводи.\n"
        . "- seo_title до 60 символов, description 140–160 символов (для китайского — короче, по смыслу).\n"
        . "- faq — те же вопросы и ответы в том же порядке.\n\n"
        . "Статья (JSON):\n" . json_encode($src, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    $data = claude_json([
        'max_tokens' => 32000,
        'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => GS_TR_SCHEMA]],
        'messages' => [['role' => 'user', 'content' => $prompt]],
    ], $post);
    if (trim((string) ($data['title'] ?? '')) === '' || trim((string) ($data['body_md'] ?? '')) === '') throw new GsError("пустой перевод ($lang)");
    return $data;
}

// ---------------------------------------------------------------- публикация

function gs_api_error(string $what, int $code, string $body): string
{
    $msg = '';
    $d = json_decode($body, true);
    if (is_array($d)) $msg = (string) ($d['error']['message'] ?? $d['message'] ?? $d['title'] ?? '');
    $hint = match (true) {
        $code === 0 => 'сайт не ответил',
        $code === 401 => 'сайт не принял ключ — разработчик ещё не вписал отпечаток ключа',
        $code === 403 => 'на сайте не включена публикация сразу (BlogDrafts__AllowPublish)',
        $code === 404 => 'на сайте ещё нет нужной доработки API',
        $code === 429 => 'лимит запросов сайта, повторю позже',
        default => "ошибка $code",
    };
    return "$what: $hint" . ($msg !== '' ? " ($msg)" : '');
}

function gs_blog_category_id(string $name, array $cats): ?string
{
    $find = fn(string $n) => array_values(array_filter($cats, fn($c) => mb_strtolower(trim((string) ($c['name'] ?? ''))) === mb_strtolower(trim($n))))[0]['id'] ?? null;
    return $find($name) ?? $find(GS_DEFAULT_CATEGORY);
}

function gs_cut(string $s, int $n): string { return mb_strlen($s) > $n ? rtrim(mb_substr($s, 0, $n - 1)) . '…' : $s; }

/** Тело запроса на сайт: русская версия + переводы kk/en/zh. */
function gs_payload(array $a, array $trs, ?array $cover, array $cats): array
{
    $ru = gs_source($a);
    $excerpt = fn(array $x) => gs_cut(trim($x['lead']) !== '' ? $x['lead'] : $x['description'], 800);
    $payload = [
        'title' => gs_cut($ru['title'], 250), 'slug' => $a['slug'], 'contentJson' => gs_doc_json($ru['body_md'], $ru['faq'], 'ru'),
        'excerpt' => $excerpt($ru), 'seoTitle' => gs_cut($ru['seo_title'] ?: $ru['title'], 250), 'seoDescription' => gs_cut($ru['description'], 500),
        'categoryId' => gs_blog_category_id((string) ($a['category'] ?? ''), $cats), 'publish' => true, 'translations' => [],
    ];
    if ($cover) { $payload['coverImageUrl'] = $cover['assetUrl']; $payload['coverImageObjectKey'] = $cover['objectKey']; }
    foreach (GS_LANGS as $lang => $_) {
        $t = $trs[$lang];
        $payload['translations'][] = ['languageCode' => $lang, 'title' => gs_cut((string) $t['title'], 250), 'excerpt' => $excerpt($t),
            'contentJson' => gs_doc_json((string) $t['body_md'], (array) $t['faq'], $lang),
            'seoTitle' => gs_cut((string) ($t['seo_title'] ?: $t['title']), 250), 'seoDescription' => gs_cut((string) $t['description'], 500)];
    }
    return $payload;
}

/** Тип картинки по первым байтам файла (как проверяет сайт) → [mime, расширение] или null. */
function gs_image_kind(string $h): ?array
{
    if (strlen($h) < 16) return null;
    if (str_starts_with($h, "\xFF\xD8\xFF")) return ['image/jpeg', 'jpg'];
    if (str_starts_with($h, "\x89PNG\r\n\x1A\n") && substr($h, 12, 4) === 'IHDR') return ['image/png', 'png'];
    if (str_starts_with($h, 'RIFF') && substr($h, 8, 4) === 'WEBP' && in_array(substr($h, 12, 4), ['VP8 ', 'VP8L', 'VP8X'], true)) return ['image/webp', 'webp'];
    return null;
}

/** Загрузить обложку статьи на сайт → ['assetUrl', 'objectKey'] или null (обложки нет). */
function gs_upload_cover(array $a, string $key, ?callable $http = null): ?array
{
    if (!preg_match('#^/blog/media/([a-z0-9][a-z0-9._-]{0,120}\.(webp|png|jpe?g))$#', (string) ($a['cover_path'] ?? ''), $m)) return null;
    $file = DATA_DIR . '/media/' . $m[1];
    if (!is_file($file)) return null;
    // сайт сверяет тип с содержимым файла, поэтому тип берём из самих байтов, а не из расширения
    $kind = gs_image_kind((string) @file_get_contents($file, false, null, 0, 16));
    if ($kind === null) return null;   // не картинка JPEG/PNG/WebP — публикуем без обложки, чем не публикуем вовсе
    [$mime, $ext] = $kind;
    $name = preg_replace('/\.[a-z]+$/', ".$ext", $m[1]);
    [$code, $body] = gs_http('POST', GS_API . '/admin/blog/drafts/assets', ['X-Guestory-Draft-Key: ' . $key, 'Accept: application/json'],
        ['file' => new CURLFile($file, $mime, $name)], 60, $http);
    $d = $code === 200 ? (json_decode($body, true)['data'] ?? null) : null;
    if (!is_array($d) || empty($d['assetUrl']) || empty($d['objectKey'])) throw new GsError(gs_api_error('обложка', $code, $body));
    return ['assetUrl' => (string) $d['assetUrl'], 'objectKey' => (string) $d['objectKey']];
}

/** Опубликовать статью на сайте → id статьи на сайте. */
function gs_publish(array $a, array $trs, ?callable $http = null): string
{
    $key = gs_key();
    if (strlen($key) !== 64) throw new GsError('нет ключа публикации — создайте его в пульте на странице «Внешний сайт Guestory»');
    // статья с этим адресом уже есть: прошлая попытка дошла, а ответ потерялся — не дублируем; чужая — не перезаписываем
    $have = gs_get('/blog/posts/' . rawurlencode($a['slug']), $http);
    if (is_array($have) && !empty($have['id'])) {
        if (trim((string) ($have['title'] ?? '')) === trim((string) $a['title'])) return (string) $have['id'];
        throw new GsError('на сайте уже есть другая статья с адресом /ru/blog/' . $a['slug'] . ' — поменяйте адрес статьи в админке блога');
    }
    $cover = gs_upload_cover($a, $key, $http);
    $payload = gs_payload($a, $trs, $cover, gs_catalog($http)['blog_categories']);
    [$code, $body] = gs_http('POST', GS_API . '/admin/blog/drafts',
        ['X-Guestory-Draft-Key: ' . $key, 'Accept: application/json', 'Content-Type: application/json'],
        json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 60, $http);
    $id = $code === 201 ? (string) (json_decode($body, true)['data']['id'] ?? '') : '';
    if ($id === '') throw new GsError(gs_api_error('публикация', $code, $body));
    return $id;
}

function gs_notify(string $text): void
{
    try {
        if (tg_owner() !== '') tg_send(tg_owner(), $text);
    } catch (Throwable $ex) {
        error_log('guestory notify: ' . $ex->getMessage());
    }
}

/** Пинок из пульта: перевести то, что скоро выходит, и опубликовать вышедшее. → итог (для тестов). */
function site_ext_tick(?callable $http = null, ?callable $post = null, ?int $now = null): array
{
    $now ??= now()->getTimestamp();
    $started = time();
    if (!is_dir(gs_dir() . '/tr')) @mkdir(gs_dir() . '/tr', 0750, true);
    $lock = fopen(gs_dir() . '/.tick.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return ['busy' => true];
    try {
        $st = gs_status();
        $done = (array) ($st['done'] ?? []);
        $at = (new DateTimeImmutable('@' . $now))->setTimezone(tz());
        $arts = array_values(array_filter(load_all(), fn($a) => ($a['status'] ?? '') === 'scheduled' && ($a['lang'] ?? 'ru') === 'ru'
            && !isset($done[$a['slug']]) && parse_dt($a['publish_at'] ?? '') !== null));
        usort($arts, fn($x, $y) => strcmp((string) $x['publish_at'], (string) $y['publish_at']));
        $out = ['translated' => [], 'published' => [], 'more' => false];
        $err = '';

        // 1. переводы — за 2 дня до выхода (и для уже вышедших, если их ещё нет)
        foreach ($arts as $a) {
            if (parse_dt($a['publish_at'])->getTimestamp() - $now > GS_TRANSLATE_AHEAD) continue;
            $h = gs_source_hash($a);
            foreach (GS_LANGS as $lang => $_) {
                if (gs_tr_get($a['slug'], $lang, $h)) continue;
                if (time() - $started > GS_TICK_BUDGET - 90) { $out['more'] = true; break 2; }
                try {
                    $data = gs_translate($a, $lang, $post);
                    write_json(gs_tr_file($a['slug'], $lang), ['h' => $h, 'data' => $data, 't' => $now]);
                    $out['translated'][] = "{$a['slug']}.$lang";
                } catch (Throwable $ex) {
                    $err = 'перевод «' . $a['title'] . "» ($lang): " . $ex->getMessage();
                    break 2;
                }
            }
        }

        // 2. публикация вышедших по расписанию, когда все переводы готовы
        foreach ($arts as $a) {
            if (!is_live($a, $at) || $err !== '') continue;
            $h = gs_source_hash($a);
            $trs = [];
            foreach (GS_LANGS as $lang => $_) {
                if (!($t = gs_tr_get($a['slug'], $lang, $h))) continue 2;
                $trs[$lang] = $t;
            }
            try {
                $id = gs_publish($a, $trs, $http);
            } catch (Throwable $ex) {
                $err = '«' . $a['title'] . '» — ' . $ex->getMessage();
                break;
            }
            $url = GS_SITE . '/ru/blog/' . $a['slug'];
            $done[$a['slug']] = $id;
            $st['posts'] = array_slice([['slug' => $a['slug'], 'title' => $a['title'], 'url' => $url, 'id' => $id, 'at' => $now], ...(array) ($st['posts'] ?? [])], 0, 50);
            $out['published'][] = $a['slug'];
            $e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            gs_notify("✅ <b>Статья вышла на guestory.kz</b>\n\n«" . $e($a['title']) . "»\nНа русском, казахском, английском и китайском.\n\n<a href=\"" . $e($url) . '">Открыть на сайте</a>');
        }

        // 3. IndexNow — о наших вышедших статьях; не приняли — повторим через 6 часов
        $sent = (array) ($st['indexnow'] ?? []);
        $fresh = array_values(array_filter(array_keys($done), fn($s) => $done[$s] !== 'theirs' && empty($sent[$s])));
        if ($fresh && (in_array(true, array_map(fn($s) => in_array($s, $out['published'], true), $fresh), true)
                || $now - (int) ($st['indexnow_try'] ?? 0) >= GS_INDEXNOW_RETRY)) {
            $st['indexnow_try'] = $now;
            if (gs_indexnow($fresh, $http)) foreach ($fresh as $s) $sent[$s] = $now;
            $st['indexnow'] = $sent;
        }

        // ошибку сообщаем в Telegram один раз (пока она та же), в пульте она видна всегда
        if ($err !== '' && $err !== ($st['error'] ?? '')) gs_notify("⚠️ <b>Блог guestory.kz: статья не ушла на сайт</b>\n\n" . htmlspecialchars($err, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . "\n\nПовторю сам через полчаса. Подробности — в пульте, страница «Внешний сайт Guestory».");
        $st['error'] = $err;
        $st['done'] = $done;
        $st['pending'] = array_values(array_map(fn($a) => $a['title'], array_filter($arts, fn($a) => !isset($done[$a['slug']])
            && parse_dt($a['publish_at'])->getTimestamp() - $now <= GS_TRANSLATE_AHEAD)));
        $st['run'] = $now;
        gs_status_save($st);
        if ($out['more'] && ($secret = (string) (queue_state()['secret'] ?? '')) !== '' && !$http) queue_fire($secret, null, 'ext-tick.php');
        return $out + ['error' => $err];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

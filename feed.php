<?php
// Пульт → бот autoalfimov: оценки заявок для пятничной сводки (?feed=quality, ключ в заголовке X-Pult-Feed).
// Отдаём только время, метки рекламы и оценку этапа — без имён, телефонов и номеров сделок. Ключ хранится хэшем,
// показывается один раз при создании; без верного ключа — 404 (не 403: пачка 403 включает защиту хостинга).
declare(strict_types=1);

const FEED_DAYS = 90;

function feed_key_new(): string
{
    $k = bin2hex(random_bytes(24));
    crm_write('feed', ['hash' => hash('sha256', $k), 't' => time()]);
    return $k;
}

function feed_key_ok(string $k): bool
{
    $h = (string) (crm_read('feed')['hash'] ?? '');
    return $h !== '' && $k !== '' && hash_equals($h, hash('sha256', trim($k)));
}

/** Все заказчики, у кого подключена Kommo/amoCRM и выбран этап хорошей заявки. */
function feed_quality(?int $now = null): array
{
    $now ??= time();
    $out = [];
    foreach (pult_landings() as $cl) {
        $slug = $cl['slug'];
        $x = stages_context($slug);
        if (!$x || $x['q']['good'] === '') continue;
        $leads = [];
        foreach (hub_lead_months($slug) as $m) {
            if ($m < date('Y-m', $now - FEED_DAYS * 86400)) continue;
            foreach (hub_leads($slug, $m) as $l) {
                if ($l['t'] < $now - FEED_DAYS * 86400) continue;
                $deal = !empty($l['crm']['ok']) ? ($x['deals'][(int) $l['crm']['id']] ?? null) : null;
                $r = $deal ? stages_rate($deal, $x['q'], $x['lists']) : ['level' => 'unknown', 'good_at' => null];
                $u = (array) ($l['utm'] ?? []);
                $leads[] = ['t' => (int) $l['t'], 'page' => (string) $l['page_title'], 'level' => $r['level'], 'good_at' => $r['good_at'],
                    'utm' => array_intersect_key($u, array_flip(['utm_campaign', 'utm_content', 'utm_term']))];
            }
        }
        $out[] = ['slug' => $slug, 'name' => (string) $cl['name'], 'target' => $x['q']['target'] !== '' ? (float) $x['q']['target'] : null,
            'updated' => (int) ($x['data']['t'] ?? 0), 'left' => (int) ($x['data']['left'] ?? 0), 'leads' => $leads];
    }
    return ['v' => 1, 'now' => $now, 'clients' => $out];
}

/** Строка в блоке «Качество заявок»: ключ для бота. */
function pult_feed_html(): string
{
    $t = (int) (crm_read('feed')['t'] ?? 0);
    return '<p class="muted">Пятничная сводка в Telegram: ' . ($t ? 'ключ для бота создан ' . date('d.m.Y H:i', $t) . '.' : 'ключа для бота ещё нет.') . '</p>'
        . '<button class="btn" name="do" value="feed_key"' . ($t ? ' onclick="return confirm(\'Старый ключ перестанет работать. Создать новый?\')"' : '') . '>'
        . ($t ? 'Создать новый ключ' : 'Создать ключ для бота') . '</button>';
}

function pult_feed_action(string $do): ?array
{
    if ($do !== 'feed_key') return null;
    return ['Ключ для бота (показан один раз, скопируйте сейчас): ' . feed_key_new(), true];
}

// ---------------------------------------------------------------- связь с ботом в два нажатия

const FEED_TARGET_START = 5;   // стартовая целевая цена, $ — подставляется в форму, владелец может исправить

/** Код для сверки: бот показывает такой же в своём сообщении. */
function feed_pair_code(string $hash): string { return strtoupper(substr($hash, 0, 3) . '-' . substr($hash, 3, 3)); }

/** Бот придумал ключ сам и прислал ссылку ?pair=<хэш>: в адресе только хэш, сам ключ бота не покидает. Только после входа. */
function pult_pair_page(string $hash, array $post = []): void
{
    $wrap = fn(string $b) => '<style>label{display:grid;gap:4px;font-size:14px;font-weight:600;margin-bottom:12px}label input{font:inherit;font-size:16px;padding:10px 12px;border:1px solid #cfd3d8;border-radius:6px}</style>'
        . '<div class="wrap" style="max-width:560px"><div class="top"><h1>Связь с ботом отчётов</h1></div>' . $b . '</div>';
    if (!preg_match('/^[a-f0-9]{64}$/', $hash)) { http_response_code(404); pult_page('Связь с ботом', $wrap('<p>Ссылка неполная. Отправьте боту /svodka ещё раз.</p>')); }
    $clients = array_values(array_filter(pult_landings(), fn($c) => stages_supported(crm_config($c['slug'])) && stages_quality($c['slug'])['good'] !== '' && stages_quality($c['slug'])['target'] === ''));
    if (($post['do'] ?? '') === 'pair') {
        $all = crm_read('quality');
        foreach ($clients as $c) {
            $v = str_replace(',', '.', trim((string) (((array) ($post['target'] ?? []))[$c['slug']] ?? '')));
            if (is_numeric($v) && $v > 0 && $v <= 10000) $all[$c['slug']]['target'] = $v;
        }
        crm_write('quality', $all);
        crm_write('feed', ['hash' => $hash, 't' => time()]);
        pult_page('Связь с ботом', $wrap('<div class="card"><h3>✅ Готово</h3><p>Бот подключён. Вернитесь в Telegram и нажмите «📊 Показать сводку».</p></div>'));
    }
    $in = '';
    foreach ($clients as $c) $in .= '<label>Целевая цена хорошей заявки ' . pult_h($c['name']) . ', $<input name="target[' . pult_h($c['slug']) . ']" inputmode="decimal" value="' . FEED_TARGET_START . '"></label>';
    pult_page('Связь с ботом', $wrap('<form class="card" method="post"><p>Бот будет получать оценки заявок для пятничной сводки. Имена и телефоны не передаются.</p>'
        . '<p>Код в сообщении бота должен быть такой же: <b style="font-size:20px">' . feed_pair_code($hash) . '</b></p>'
        . '<p class="muted">Подтверждайте, только если сами только что отправили боту /svodka и код совпал.</p>' . $in
        . '<button class="btn main" name="do" value="pair">Подтвердить</button></form>'));
}

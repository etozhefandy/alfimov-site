# Блог guestory.kz — наш движок без своего домена

Сайт guestory.kz чужой (Next.js + .NET, код у заказчика в GitLab). Статьи для него пишет **наш** движок, а управляется он
**только из пульта** admin.alfimov.kz — на стороне guestory от движка ничего нет, сайт лишь принимает готовую статью по API.

- **Где живёт:** собирается внутрь пульта (`deploy-hub.sh` → папка `sites/guestory` в admin.alfimov.kz); данные — `guestory-data`
  в корне подписки, рядом с `hub-data`. Снаружи файлы закрыты `.htaccess` пульта.
- **Админка блога:** пульт → выбор сайта guestory.kz (`/s/guestory.kz/admin/`): темы, очередь, автопилот, ритм выхода — как у alfimov.kz.
- **Ключи ИИ:** свои не нужны — берутся у alfimov.kz (`SITE_KEYS_FROM`).
- **Каталог для ссылок:** `site_hooks.php` → `site_services()` — разделы, товары с ценами и статьи guestory.kz из их публичного API (кэш сутки).
- **Публикация:** пульт раз в 30 минут будит блог (`/t/guestory.kz/api/ext-tick.php`). За 2 дня до выхода статья переводится
  на kk/en/zh (Claude), в день выхода — markdown → TipTap JSON, обложка загружается в их хранилище
  (`POST /api/admin/blog/drafts/assets`), статья публикуется со всеми переводами (`POST /api/admin/blog/drafts`, `publish: true`).
- **Ключ интеграции:** создаётся в пульте на странице «Внешний сайт Guestory», лежит в `guestory-data/ext/key.txt`.
  Разработчику guestory отдаём только SHA-256 (`BlogDrafts__ApiKeySha256`) и `BlogDrafts__AllowPublish=true`.
- **После выхода:** правки статьи сюда не возвращаются — их делают в админке guestory.

Тесты: `php ext-blogs/guestory/test_guestory.php <папка после build.py>` (deploy-hub.sh гоняет сам).

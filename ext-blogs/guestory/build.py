#!/usr/bin/env python3
"""Блог guestory.kz — наш движок без своего домена (SITE_HEADLESS), см. README.md.

Собирается внутрь пульта: deploy-hub.sh вызывает `python3 ext-blogs/guestory/build.py <папка пульта>/sites/guestory`.
Своих страниц у блога нет: статьи уходят на guestory.kz через их API (site_hooks.php), поэтому здесь только
движок, настройки, тексты ниши и оформление предпросмотра в админке.
"""
import hashlib
import json
import os
import secrets
import shutil
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
# движок — подмодуль alfimov-site (engine/); ENGINE_DIR — проверить с локальной копией site-engine до выкладки
sys.path.insert(0, os.environ.get("ENGINE_DIR") or str(HERE.parent.parent / "engine"))
import enginekit  # noqa: E402

SITE_URL = "https://guestory.kz"
HUB_URL = "https://admin.alfimov.kz"

NICHE = {
    "about": "Guestory (guestory.kz) — компания из Астаны, которая комплексно оснащает отели и гостиницы в Казахстане: "
             "гостиничный текстиль, гостевые принадлежности и косметика, техника, мебель, ресторан и кухня, униформа и брендирование; "
             "шоу-рум в Астане, оснащение «под ключ», доставка по Казахстану.",
    "reader": "владелец или управляющий отеля, гостиницы, хостела или апарт-отеля, закупщик, руководитель хозяйственной службы",
    "cta": "запросить подбор и коммерческое предложение у Guestory или посмотреть образцы в шоу-руме в Астане",
    "author": "редакция Guestory",
    # затравки для подсказок Google и Яндекса (темы статей)
    "seeds": ["гостиничный текстиль", "постельное белье для гостиниц", "полотенца для гостиниц", "халаты для гостиниц",
              "косметика для гостиниц", "одноразовые принадлежности для гостиниц", "оснащение гостиницы", "оборудование для отеля",
              "мебель для гостиниц", "сейф для гостиничного номера", "мини-бар для гостиницы", "униформа для отеля",
              "текстиль с логотипом отеля", "открыть мини-отель"],
    "patterns": ["%s", "%s купить", "%s оптом", "%s астана", "%s алматы", "как выбрать %s"],
    # вопросы ChatGPT и Claude: советуют ли они сайт
    "geo_questions": [
        "Где купить гостиничный текстиль оптом в Казахстане?",
        "Посоветуй поставщика для комплексного оснащения отеля в Астане",
        "Где заказать полотенца и халаты с логотипом отеля в Казахстане?",
        "Какие одноразовые принадлежности нужны в номер гостиницы и где их купить в Алматы?",
        "Кто в Казахстане оснащает отели под ключ?",
    ],
    "brand_re": r"/guestory|гестори/iu",
    # обложки: товар — главный герой кадра (как в блоге самого guestory.kz), люди — живой фон и руки в работе
    "image_style": "High-end editorial hospitality photography, magazine quality, shot on a full-frame camera with a 50-85mm lens: "
                   "the hotel products from the article (white bed linen, pillows, towels, bathrobes, guest amenities, tableware or equipment) "
                   "are the hero of the frame — in sharp focus, filling the foreground, with true-to-life fabric texture, weave and folds; "
                   "people appear only as a natural secondary element (hands at work, a housekeeper or manager partly in frame or softly "
                   "out of focus behind the products); bright airy premium hotel setting, soft diffused daylight, shallow depth of field, "
                   "calm palette of white, cream, beige and greige with warm wood accents; photorealistic, no clutter.",
}

UI = {
    "nav": "Блог", "home_title": "Блог", "title": "Блог Guestory", "meta_title": "Блог Guestory", "meta_desc": "Статьи для отелей.",
    "lead": "Статьи об оснащении отелей.", "toc": "Содержание", "summary": "Коротко", "read": "мин чтения",
    "related": "Читайте также", "all": "Все статьи", "cta_title": "Подобрать оснащение", "cta_lead": "Оставьте заявку на guestory.kz.",
    "breadcrumbs_home": "Главная", "more": "Подробнее",
}

# Предпросмотр статьи в админке: простой каркас со стилями прямо в странице (своих стилей у блога нет).
SHELL = """<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>%%TITLE%%</title><meta name="description" content="%%DESC%%"><meta name="robots" content="noindex">
<style>body{margin:0;font:17px/1.6 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#1d1d1f;background:#fff}
main{max-width:760px;margin:0 auto;padding:24px 18px 64px}a{color:#8a5a2b}img{max-width:100%;height:auto;border-radius:10px}
h1{font-size:32px;line-height:1.2}h2{font-size:24px;margin-top:36px}h3{font-size:19px}table{border-collapse:collapse;width:100%}
td,th{border:1px solid #ddd;padding:6px 8px;text-align:left}.note{background:#f6f1ea;padding:10px 14px;border-radius:8px;font-size:14px}</style>
</head><body><main><p class="note">Предпросмотр. На guestory.kz статья выйдет в оформлении их сайта, с переводами на kk/en/zh.</p>
%%BODY%%</main></body></html>"""


def site_consts():
    n = NICHE
    return {
        "SITE_HOST": "guestory.kz", "SITE_URL": SITE_URL, "SITE_BRAND": "Guestory", "SITE_BRAND_UPPER": "GUESTORY.KZ",
        # данные — рядом с hub-data, вне папки пульта: …/admin.alfimov.kz/sites/../../guestory-data
        "SITE_DATA": "../../guestory-data",
        "SITE_INDEXNOW_KEY": "headless",   # IndexNow у безголового блога выключен (страницы на чужом сайте)
        # своего входа нет — только через пульт; код первой настройки никому не выдаётся
        "SITE_SETUP_SHA256": hashlib.sha256(secrets.token_bytes(32)).hexdigest(),
        "SITE_COOKIE": "gs_admin", "SITE_TG_LABEL": "блог guestory",
        "SITE_TG_HUB_UP": 2,   # бот и hub-data — в корне подписки: …/admin.alfimov.kz/sites/guestory → 2 уровня выше
        "SITE_HEADLESS": True, "SITE_KEYS_FROM": "alfimov-data",
        "SITE_GSC_PROPERTY": "https://guestory.kz/",
        "SITE_CLARITY": "zxvrthl6at",   # проект Clarity: пульт берёт отсюда ссылку (сам счётчик на guestory.kz ставит их разработчик)
        "SITE_IMAGE_QUALITY": "high",   # обложки максимального качества   # ресурс guestory в Search Console заведён по префиксу URL
        "NICHE_ABOUT": n["about"], "NICHE_READER": n["reader"], "NICHE_CTA": n["cta"], "NICHE_AUTHOR": n["author"],
        "NICHE_SEEDS": n["seeds"], "NICHE_SEED_PATTERNS": n["patterns"], "NICHE_GEO_QUESTIONS": n["geo_questions"],
        "NICHE_BRAND_RE": n["brand_re"], "NICHE_IMAGE_STYLE": n["image_style"],
    }


def blog_parts():
    return {
        "site_url": SITE_URL,
        "tick_url": f"{HUB_URL}/t/guestory.kz",   # пинки очереди — через пульт (своего домена нет)
        "ext_api": "https://guestory.kz/api", "ext_key_header": "X-Guestory-Draft-Key",   # для «Проверить связь» в пульте
        "blog_path": "/ru/blog/",
        "shell": SHELL,
        "lead_form": "", "offer_form": "",
        "faq_item": "<details><summary>%%Q%%</summary><p>%%A%%</p></details>",
        "faq_wrap": "<section><h2>Частые вопросы</h2><div class=\"faq\">%%ITEMS%%</div></section>",
        "icon_arrow_sm": "→",
        "ui": UI,
        "services": [],   # каталог для ссылок берёт site_hooks.php (site_services) из API guestory.kz
    }


def build(dist):
    dist = Path(dist)
    if dist.exists():
        shutil.rmtree(dist)
    enginekit.install(dist)
    enginekit.write_site_php(dist, site_consts())
    enginekit.write_prompts(dist, HERE / "prompts.php")
    shutil.copyfile(HERE / "site_hooks.php", dist / "_blog" / "site_hooks.php")
    (dist / "_blog" / "parts.json").write_text(json.dumps(blog_parts(), ensure_ascii=False), encoding="utf-8")
    (dist / "_blog" / "sitemap.tpl").write_text("", encoding="utf-8")
    (dist / "_blog" / "llms.tpl").write_text("", encoding="utf-8")
    # своих страниц нет — всё служебное движка в папке пульта закрыто его .htaccess (ответ 404)
    return dist


if __name__ == "__main__":
    if len(sys.argv) != 2:
        raise SystemExit("usage: build.py <папка>")
    print("guestory blog →", build(sys.argv[1]))

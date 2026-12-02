(function () {
  // Откуда пришёл человек и с какой страницы начал — запоминаем на первой странице визита. Уходит в Telegram
  // вместе с заявкой (send.php: visit_from/visit_first) и при нажатии важных кнопок (api/click.php).
  var visit = (function () {
    var v = null;
    try { v = JSON.parse(sessionStorage.getItem("visit") || "null"); } catch (e) {}
    if (v && v.from) return v;
    var q = new URLSearchParams(location.search), ref = "";
    try { ref = document.referrer ? new URL(document.referrer).hostname.replace(/^www\./, "") : ""; } catch (e) {}
    if (ref === location.hostname) ref = "";
    var names = [[/2gis|^dgis/, "2ГИС"], [/google\./, "Google"], [/yandex\.|ya\.ru/, "Яндекс"], [/instagram\./, "Instagram"],
      [/facebook\.|fb\.|messenger\./, "Facebook"], [/^t\.me$|telegram/, "Telegram"], [/whatsapp|wa\.me/, "WhatsApp"],
      [/bing\./, "Bing"], [/chatgpt\.|openai\./, "ChatGPT"], [/perplexity\./, "Perplexity"], [/gemini\.|bard\./, "Gemini"],
      [/claude\.ai/, "Claude"], [/tiktok\./, "TikTok"], [/youtube\.|youtu\.be/, "YouTube"], [/olx\./, "OLX"], [/vk\.com/, "VK"]];
    var from = "";
    var nice = function (x) { var r = x; names.some(function (n) { if (n[0].test(x.toLowerCase())) { r = n[1]; return true; } }); return r; };
    if (q.get("utm_source")) from = nice(q.get("utm_source")) + (q.get("utm_medium") ? " / " + q.get("utm_medium") : "") + (q.get("utm_campaign") ? " / " + q.get("utm_campaign") : "");
    else if (q.get("fbclid")) from = "Реклама Meta (Facebook/Instagram)";
    else if (q.get("gclid")) from = "Реклама Google";
    else if (q.get("yclid")) from = "Реклама Яндекса";
    else if (ref) from = nice(ref);
    else from = "Прямой заход (набрали адрес, закладка или приложение)";
    v = { from: from.slice(0, 60), first: (location.pathname + location.search).slice(0, 200) };
    try { sessionStorage.setItem("visit", JSON.stringify(v)); } catch (e) {}
    return v;
  })();
  // Важные кнопки (WhatsApp, Telegram, звонок, Instagram, почта) → уведомление владельцу в Telegram
  document.addEventListener("click", function (ev) {
    var a = ev.target.closest && ev.target.closest("a[href]");
    if (!a || !navigator.sendBeacon) return;
    var h = a.getAttribute("href") || "", kind = "";
    if (/^(https?:\/\/)?(wa\.me|api\.whatsapp\.com|web\.whatsapp\.com)|^whatsapp:/i.test(h)) kind = "whatsapp";
    else if (/^(https?:\/\/)?(t\.me|telegram\.me)\/|^tg:/i.test(h)) kind = "telegram";
    else if (/^tel:/i.test(h)) kind = "call";
    else if (/^(https?:\/\/)?(www\.)?instagram\.com\//i.test(h)) kind = "instagram";
    else if (/^mailto:/i.test(h)) kind = "email";
    if (!kind) return;
    var d = new FormData();
    d.append("kind", kind); d.append("href", h.slice(0, 300)); d.append("page", location.pathname);
    d.append("first", visit.first); d.append("from", visit.from);
    try { navigator.sendBeacon("/api/click.php", d); } catch (e) {}
  }, true);
  // Шрифты грузятся как media="print" (не блокируют рендер), здесь включаем media="all" — раньше это было
  // inline onload="" на самом <link>, но CSP script-src-attr без unsafe-inline/unsafe-hashes такое блокирует.
  document.querySelectorAll(".js-async-css").forEach(function (l) {
    if (l.sheet) { l.media = "all"; return; }   // уже загружен (из кэша) — JS мог стартовать позже загрузки
    l.addEventListener("load", function () { l.media = "all"; });
  });

  // Мобильное меню
  var burger = document.querySelector(".burger");
  var nav = document.getElementById("nav");
  if (burger && nav) {
    burger.addEventListener("click", function () {
      var open = nav.classList.toggle("open");
      burger.setAttribute("aria-expanded", open ? "true" : "false");
    });
    nav.addEventListener("click", function (ev) {
      if (ev.target.closest("a")) {
        nav.classList.remove("open");
        burger.setAttribute("aria-expanded", "false");
      }
    });
  }

  // Появление блоков при прокрутке (CSS-переходы, без тяжёлых библиотек) — .type тот же механизм, своя анимация в CSS
  var items = document.querySelectorAll(".rv, .type");
  if ("IntersectionObserver" in window) {
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) {
        if (en.isIntersecting) { en.target.classList.add("in"); io.unobserve(en.target); }
      });
    }, { rootMargin: "0px 0px -8% 0px", threshold: 0.05 });
    items.forEach(function (el) { io.observe(el); });
  } else {
    items.forEach(function (el) { el.classList.add("in"); });
  }


  // Живые детали (style.css «живые детали»). Всё выключается при «уменьшить движение».
  var calm = window.matchMedia && matchMedia("(prefers-reduced-motion: reduce)").matches;
  var fine = window.matchMedia && matchMedia("(hover: hover) and (pointer: fine)").matches;

  // Шапка: полоска прочитанного + прячется при прокрутке вниз, возвращается при прокрутке вверх.
  var hdr = document.querySelector(".hdr");
  var sprog = document.querySelector(".sprog");
  var mcta = document.querySelector(".mcta");
  var leadForm = document.getElementById("lead-form");
  var heroForm = document.getElementById("hero-form");
  var lastY = window.scrollY, ticking = false, formsVisible = {};
  if (mcta && leadForm) {
    mcta.hidden = false;
    mcta.addEventListener("click", function () { if (window.clarity) clarity("event", "mcta_click"); });
    if ("IntersectionObserver" in window) {
      var fio = new IntersectionObserver(function (entries) {
        entries.forEach(function (en) { formsVisible[en.target.id] = en.isIntersecting; });
        onScrollFrame();
      });
      [leadForm, heroForm].forEach(function (f) { if (f) fio.observe(f); });
    }
  }
  function onScrollFrame() {
    ticking = false;
    var y = window.scrollY, doc = document.documentElement;
    var max = doc.scrollHeight - window.innerHeight;
    if (sprog) sprog.style.setProperty("--sp", max > 0 ? Math.min(1, y / max).toFixed(4) : 0);
    if (hdr && !calm) {
      var menuOpen = nav && nav.classList.contains("open");
      if (y > lastY + 6 && y > 200 && !menuOpen) hdr.classList.add("hide");
      else if (y < lastY - 6 || y < 200) hdr.classList.remove("hide");
    }
    if (mcta && !mcta.hidden) {
      var anyForm = formsVisible["lead-form"] || formsVisible["hero-form"];
      var pop = document.querySelector(".art-popup.on");
      mcta.classList.toggle("on", y > 500 && !anyForm && !pop);
    }
    lastY = y;
  }
  window.addEventListener("scroll", function () {
    if (!ticking) { ticking = true; requestAnimationFrame(onScrollFrame); }
  }, { passive: true });
  onScrollFrame();
  // Переход по ссылке-якорю (#lead-form и т.п.) не должен прятать шапку поверх формы — это нормально, шапка вернётся при прокрутке вверх.


  // Сменяющееся слово заголовка: data-rot="слово~секунды|…" (build.py type_words). Стартует, когда заголовок допечатался.
  var rot = document.querySelector(".rot[data-rot]");
  if (rot && !calm) {
    var rlist = rot.getAttribute("data-rot").split("|").map(function (x) {
      var p = x.split("~"); return { w: p[0], t: parseFloat(p[1]) || 2.5 };
    });
    if (rlist.length > 1) {
      rot.textContent = "";
      var rws = rlist.map(function (it, i) {
        var sp = document.createElement("span");
        sp.className = i ? "rw" : "rw on"; sp.textContent = it.w;
        if (i) sp.setAttribute("aria-hidden", "true");
        rot.appendChild(sp); return sp;
      });
      var rk = 0;
      var rnext = function () {
        var cur = rws[rk];
        rk = (rk + 1) % rws.length;
        var nx = rws[rk];
        cur.className = "rw off";
        nx.className = "rw"; void nx.offsetWidth; nx.className = "rw on";
        setTimeout(function () { if (cur !== rws[rk]) cur.className = "rw"; }, 450);
        setTimeout(rnext, rlist[rk].t * 1000);
      };
      setTimeout(rnext, rlist[0].t * 1000 + 1000);
    }
  }

  if (!calm && fine) {
    // Сетка первого экрана слегка следует за мышью.
    var hx = document.querySelector(".hx"), hxBg = document.querySelector(".hx-bg");
    if (hx && hxBg) {
      hx.addEventListener("mousemove", function (ev) {
        var r = hx.getBoundingClientRect();
        hxBg.style.setProperty("--px", ((ev.clientX - r.left) / r.width - .5) * -24 + "px");
        hxBg.style.setProperty("--py", ((ev.clientY - r.top) / r.height - .5) * -24 + "px");
      });
    }
    // Плитки услуг чуть наклоняются за курсором.
    document.querySelectorAll(".bento .tile").forEach(function (t) {
      t.addEventListener("mousemove", function (ev) {
        var r = t.getBoundingClientRect();
        var x = (ev.clientX - r.left) / r.width - .5, y = (ev.clientY - r.top) / r.height - .5;
        t.style.setProperty("--rx", (y * -5).toFixed(2) + "deg");
        t.style.setProperty("--ry", (x * 6).toFixed(2) + "deg");
      });
      t.addEventListener("mouseleave", function () { t.style.removeProperty("--rx"); t.style.removeProperty("--ry"); });
    });
  }

  // Попап под статьёй блога (_blog/popup.php сайта кладёт разметку, здесь — когда её показать).
  // Один раз за вкладку: не чаще, чем за визит, и не раньше, чем человек начал читать.
  (function () {
    var popup = document.querySelector(".art-popup");
    if (!popup) return;
    var mark = function (ev) { if (window.clarity) clarity("event", ev); };
    var shown = false;
    function show() {
      if (shown) return;
      shown = true;
      try { sessionStorage.setItem("popup_seen", "1"); } catch (e) {}
      popup.hidden = false;
      requestAnimationFrame(function () { popup.classList.add("on"); });
      mark("popup_shown");
      window.removeEventListener("scroll", onScroll);
    }
    function onScroll() {
      var doc = document.documentElement;
      var past = (window.scrollY + window.innerHeight) / doc.scrollHeight;
      if (past > 0.5) show();
    }
    var seen = false;
    try { seen = sessionStorage.getItem("popup_seen") === "1"; } catch (e) {}
    if (!seen) {
      window.addEventListener("scroll", onScroll, { passive: true });
      setTimeout(show, 20000);
    }
    popup.querySelector(".art-popup-close").addEventListener("click", function () {
      popup.classList.remove("on");
      mark("popup_close");
    });
    var cta = popup.querySelector("[data-popup-cta]");
    if (cta) cta.addEventListener("click", function () { mark("popup_click"); });
  })();

  // Маска телефона: +7 (7XX) XXX-XX-XX. 8 в начале → 7, вставка «+7 701…» и «8701…» тоже работает.
  function phoneDigits(v) {
    var d = String(v).replace(/\D/g, "");
    if (d.charAt(0) === "8") d = "7" + d.slice(1);
    if (d && d.charAt(0) !== "7") d = "7" + d;
    return d.slice(0, 11);
  }
  // Скобка и дефисы ставятся только когда за ними уже есть цифры — иначе Backspace «упирается» в них.
  function phoneFormat(d) {
    if (!d) return "";
    var r = "+7";
    if (d.length > 1) r += " (" + d.slice(1, 4);
    if (d.length > 4) r += ") " + d.slice(4, 7);
    if (d.length > 7) r += "-" + d.slice(7, 9);
    if (d.length > 9) r += "-" + d.slice(9, 11);
    return r;
  }
  // Простая маска — запасной вариант, пока грузится (или если не загрузилась) intl-tel-input.
  document.querySelectorAll("input[data-phone]").forEach(function (inp) {
    inp.addEventListener("focus", function () { if (!inp._iti && !inp.value) inp.value = "+7 ("; });
    inp.addEventListener("blur", function () { if (!inp._iti && phoneDigits(inp.value).length <= 1) inp.value = ""; });
    inp.addEventListener("input", function () {
      if (inp._iti) return;
      var raw = inp.value.replace(/\D/g, "");
      // вставили 10 цифр без кода страны (7012345678) — код 7 дописываем, а не принимаем первую 7 за него
      var d = inp.value.indexOf("+") < 0 && raw.length === 10 ? "7" + raw : phoneDigits(inp.value);
      inp.value = d.length > 1 ? phoneFormat(d) : (inp.value ? "+7 (" : "");
      inp.setCustomValidity("");
    });
  });

  // +7 — Казахстан и Россия. База Google пропускает зарезервированные, но пустые диапазоны (+7 666…),
  // поэтому сверяем с реальными кодами: KZ мобильные 700–708, 747, 771–778, городские 71x/72x; RU 3xx/4xx/8xx/9xx.
  // Та же проверка — на сервере (api/send.php).
  function kzRuOk(e164) {
    var d = String(e164 || "").replace(/\D/g, "");
    if (d.charAt(0) !== "7") return true;
    return d.length === 11 && /^7(?:70[0-8]|747|77[1-8]|7[12]\d|[3489]\d\d)/.test(d);
  }

  // Телефон: intl-tel-input (github.com/jackocnr/intl-tel-input) — флаг и выбор страны, по умолчанию Казахстан;
  // формат и проверка по базе Google libphonenumber (коды операторов: +7 707, +7 747… — да, +7 666 — нет).
  // Грузим после загрузки страницы, чтобы не тормозить первый показ.
  var ITI = "https://cdn.jsdelivr.net/npm/intl-tel-input@29.5.3/dist/";
  var phones = document.querySelectorAll("input[data-phone]");
  if (phones.length) window.addEventListener("load", function () {
    var css = document.createElement("link");
    css.rel = "stylesheet"; css.href = ITI + "css/intlTelInput.min.css";
    document.head.appendChild(css);
    var js = document.createElement("script");
    js.src = ITI + "js/intlTelInput.min.js";
    js.onload = function () {
      var kk = document.documentElement.lang === "kk";
      phones.forEach(function (inp) {
        var digits = phoneDigits(inp.value);
        inp.value = digits.length > 1 ? "+" + digits : "";
        inp.placeholder = "";
        inp.removeAttribute("maxlength");
        inp._iti = window.intlTelInput(inp, {
          initialCountry: "kz",
          countryOrder: ["kz", "ru", "uz", "kg"],
          separateDialCode: true,
          strictMode: true,
          countryNameLocale: kk ? "kk" : "ru",
          allowedNumberTypes: ["MOBILE", "FIXED_LINE"],
          uiTranslations: { searchPlaceholder: kk ? "Іздеу" : "Поиск", searchEmptyState: kk ? "Ештеңе табылмады" : "Ничего не найдено" },
          loadUtils: function () { return import(ITI + "js/utils.js"); }
        });
      });
    };
    document.head.appendChild(js);
  });

  // Форма заявки → /api/send.php → Telegram
  document.querySelectorAll("form.form").forEach(function (form) {
    var ts = form.querySelector('input[name="ts"]');
    if (ts) ts.value = String(Date.now());
    var status = form.querySelector(".form-status");
    var btn = form.querySelector('button[type="submit"]');
    var btnHtml = btn.innerHTML;

    form.addEventListener("submit", function (ev) {
      ev.preventDefault();
      var phone = form.querySelector("input[data-phone]");
      var iti = phone && phone._iti;
      // isValidNumber() = null, пока не догрузилась база номеров, — тогда проверит сервер
      var bad = phone && (iti ? iti.isValidNumber() === false || !phone.value.trim() || !kzRuOk(iti.getNumber())
                              : phoneDigits(phone.value).length !== 11 || !kzRuOk("+" + phoneDigits(phone.value)));
      if (bad) {
        status.className = "form-status err";
        status.textContent = phone.dataset.err;
        phone.focus();
        return;
      }
      var data = new FormData(form);
      data.append("visit_from", visit.from); data.append("visit_first", visit.first);
      if (iti) data.set("contact", iti.getNumber() || phone.value);
      btn.disabled = true;
      btn.textContent = form.dataset.sending;
      status.className = "form-status";
      status.textContent = "";

      fetch(form.action, { method: "POST", body: data, headers: { Accept: "application/json" } })
        .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
        .then(function (res) {
          if (!res.ok) throw new Error("send failed");
          if (window.clarity) clarity("event", "lead");   // заявка — отметка в Clarity для фильтра записей
          form.reset();
          if (iti) iti.setNumber("");
          if (ts) ts.value = String(Date.now());
          status.className = "form-status ok";
          status.textContent = form.dataset.ok;
        })
        .catch(function () {
          status.className = "form-status err";
          status.textContent = form.dataset.err;
        })
        .finally(function () {
          btn.disabled = false;
          btn.innerHTML = btnHtml;
        });
    });
  });
})();

// Примеры отчётов на главной: плашки сами переключаются каждые 6 с, по клику — вручную; наведение/фокус — пауза.
(function () {
  var box = document.querySelector("[data-tg]");
  if (!box) return;
  var tabs = [].slice.call(box.querySelectorAll('[role="tab"]'));
  var cards = [].slice.call(box.querySelectorAll(".tg-card"));
  var still = window.matchMedia && matchMedia("(prefers-reduced-motion: reduce)").matches;
  var MS = 6000, cur = 0, timer = null, paused = false;
  box.style.setProperty("--tg-ms", MS + "ms");
  function show(i) {
    cur = (i + cards.length) % cards.length;
    tabs.forEach(function (t, k) { t.setAttribute("aria-selected", k === cur ? "true" : "false"); t.tabIndex = k === cur ? 0 : -1; });
    cards.forEach(function (c, k) { c.hidden = k !== cur; c.classList.toggle("on", k === cur); });
    restart();
  }
  function restart() {
    clearTimeout(timer);
    if (still) return;
    box.removeAttribute("data-run"); void box.offsetWidth; box.setAttribute("data-run", "");
    if (!paused) timer = setTimeout(function () { show(cur + 1); }, MS);
  }
  tabs.forEach(function (t, k) {
    t.addEventListener("click", function () { show(k); });
    t.addEventListener("keydown", function (ev) {
      if (ev.key === "ArrowRight" || ev.key === "ArrowLeft") { ev.preventDefault(); show(cur + (ev.key === "ArrowRight" ? 1 : -1)); tabs[cur].focus(); }
    });
  });
  function pause(on) { paused = on; if (on) { clearTimeout(timer); box.setAttribute("data-paused", ""); } else { box.removeAttribute("data-paused"); restart(); } }
  box.addEventListener("mouseenter", function () { pause(true); });
  box.addEventListener("mouseleave", function () { pause(false); });
  box.addEventListener("focusin", function () { pause(true); });
  box.addEventListener("focusout", function () { pause(false); });
  // крутим только когда блок на экране
  if ("IntersectionObserver" in window) {
    new IntersectionObserver(function (en) { if (en[0].isIntersecting) { if (!paused) restart(); } else clearTimeout(timer); }).observe(box);
  }
  show(0);
})();

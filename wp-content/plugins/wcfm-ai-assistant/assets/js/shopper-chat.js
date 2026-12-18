/* Chat IA de compras - Amazonia Market. JS vanilla, sin dependencias.
 * Todo el contenido se pinta con createElement + textContent (nunca HTML dinamico). */
(function () {
  'use strict';

  if (window.__amzShopperChat) { return; }
  window.__amzShopperChat = true;

  var CFG = window.amzShopper || {};
  var BASE = typeof CFG.rest === 'string' ? CFG.rest : '';
  if (!BASE) { return; }
  var NONCE = typeof CFG.nonce === 'string' ? CFG.nonce : '';
  var USER_ID = parseInt(CFG.userId, 10) || 0;
  var WELCOME = typeof CFG.welcome === 'string' && CFG.welcome ? CFG.welcome : '¡Hola! Cuéntame qué estás buscando o pregúntame lo que necesites.';
  var WA = typeof CFG.whatsapp === 'string' ? CFG.whatsapp.replace(/\D/g, '') : '';
  // Imama (mascota): poses en lista blanca. La URL termina siempre en "/".
  var MOODS = ['base', 'feliz', 'sorpresa', 'envio', 'celebra'];
  var IMAMA_URL = typeof CFG.imamaUrl === 'string' && /^(https?:\/\/|\/)/i.test(CFG.imamaUrl) ? CFG.imamaUrl.replace(/\/?$/, '/') : '';
  var ASSISTANT = typeof CFG.assistantName === 'string' && CFG.assistantName.trim() ? CFG.assistantName.trim().slice(0, 40) : 'Imama';

  var KEY_VISITOR = 'amz_ai_chat_v1';
  var KEY_USER = 'amz_ai_chat_user_v1';
  var KEY_UI = 'amz_ai_chat_ui_v1';
  var PANEL_ID = 'amz-ai-panel';
  var MAX_MSGS = 30;
  var MAX_LEN = 500;
  var HISTORY_SEND = 10;
  var TTL_MS = 30 * 24 * 60 * 60 * 1000;
  var GENERIC_ERR = 'No pude responder en este momento. Intenta de nuevo en unos segundos.';

  var state = {
    token: '',
    conv: '',
    messages: [],
    busy: false,
    notice: '',
    open: false,
    draft: '',
    scroll: 0
  };
  var ui = {};
  var userCacheLoaded = false;

  /* ---------- utilidades ---------- */

  function isArr(v) { return Object.prototype.toString.call(v) === '[object Array]'; }
  function isObj(v) { return v !== null && typeof v === 'object' && !isArr(v); }
  function arr(v) { return isArr(v) ? v : []; }
  function safeUrl(u) { return typeof u === 'string' && /^https?:\/\//i.test(u) ? u : ''; }
  function validConv(id) {
    return typeof id === 'string' && /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/.test(id);
  }

  function newId() {
    var b = [];
    var i;
    try {
      if (window.crypto && typeof window.crypto.randomUUID === 'function') {
        return window.crypto.randomUUID();
      }
      if (window.crypto && window.crypto.getRandomValues) {
        b = Array.prototype.slice.call(window.crypto.getRandomValues(new Uint8Array(16)));
      }
    } catch (e) { b = []; }
    if (b.length !== 16) {
      b = [];
      for (i = 0; i < 16; i++) { b.push(Math.floor(Math.random() * 256)); }
    }
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    var h = '';
    for (i = 0; i < 16; i++) { h += ('0' + b[i].toString(16)).slice(-2); }
    return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
  }

  function fmtCop(n) {
    var s = String(Math.max(0, parseInt(n, 10) || 0));
    return '$' + s.replace(/\B(?=(\d{3})+(?!\d))/g, '.') + ' COP';
  }

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) { n.className = cls; }
    if (text !== undefined && text !== null) { n.textContent = String(text); }
    return n;
  }

  function icon(name) {
    var s = el('span', 'material-symbols-outlined', name);
    s.setAttribute('aria-hidden', 'true');
    return s;
  }

  function iconBtn(cls, label, iconName) {
    var b = el('button', cls);
    b.type = 'button';
    b.setAttribute('aria-label', label);
    b.title = label;
    b.appendChild(icon(iconName));
    return b;
  }

  function clear(node) {
    while (node.firstChild) { node.removeChild(node.firstChild); }
  }

  /* ---------- Imama (mascota, solo cosmetica) ---------- */

  function safeMood(v) { return MOODS.indexOf(v) >= 0 ? v : 'base'; }

  /* Imagen de una pose. kind 'avatar' (cara 128x128) o 'body' (cuerpo; px = alto).
   * Es decorativa (el nombre va en texto). Sin URL, o si la imagen falla, queda el icono chat. */
  function imamaImg(mood, kind, px, eager) {
    if (!IMAMA_URL) { return icon('chat'); }
    var body = kind === 'body';
    var img = el('img', 'amz-ai-pose ' + (body ? 'amz-ai-pose--body' : 'amz-ai-pose--avatar'));
    img.src = IMAMA_URL + 'imama-' + safeMood(mood) + (body ? '' : '-avatar') + '.webp';
    img.alt = '';
    img.setAttribute('aria-hidden', 'true');
    img.width = body ? Math.round(px * 276 / 360) : px;
    img.height = px;
    img.decoding = 'async';
    img.loading = eager ? 'eager' : 'lazy';
    img.addEventListener('error', function () {
      img.hidden = true;
      var p = img.parentNode;
      if (p && !p.querySelector('.material-symbols-outlined')) { p.appendChild(icon('chat')); }
    });
    return img;
  }

  function swapPose(holder, mood, px, eager, animate) {
    clear(holder);
    var n = imamaImg(mood, 'avatar', px, eager);
    if (animate) { n.classList.add('amz-ai-pose-in'); }
    holder.appendChild(n);
  }

  function miniAvatar(mood) {
    var av = el('span', 'amz-ai-mini');
    av.setAttribute('aria-hidden', 'true');
    av.appendChild(imamaImg(mood, 'avatar', 32));
    return av;
  }

  /* Pose del ultimo mensaje del asistente (base si no hay). */
  function lastMood() {
    for (var i = state.messages.length - 1; i >= 0; i--) {
      if (state.messages[i].role === 'assistant') { return safeMood(state.messages[i].mood); }
    }
    return 'base';
  }

  function paintLauncher(mood) {
    if (!ui.launcherIco || mood === ui.launcherMood) { return; }
    var animate = ui.launcherMood !== undefined;
    ui.launcherMood = mood;
    swapPose(ui.launcherIco, mood, 44, mood === 'base', animate);
  }

  function paintHead() {
    if (!ui.headAv) { return; }
    var mood = lastMood();
    if (mood === ui.headMood) { return; }
    var animate = ui.headMood !== undefined;
    ui.headMood = mood;
    swapPose(ui.headAv, mood, 48, false, animate);
  }

  function heroEl() {
    var hero = el('div', 'amz-ai-hero');
    hero.appendChild(imamaImg('base', 'body', 120));
    return hero;
  }

  function errorEl(text) {
    var row = el('div', 'amz-ai-error-row');
    row.appendChild(miniAvatar('sorpresa'));
    var n = el('p', 'amz-ai-error', text);
    n.setAttribute('role', 'alert');
    row.appendChild(n);
    return row;
  }

  /* ---------- almacenamiento (todo en try/catch) ---------- */

  function store(name) {
    try { return window[name] || null; } catch (e) { return null; }
  }
  function sGet(s, key) {
    if (!s) { return null; }
    try {
      var raw = s.getItem(key);
      return raw ? JSON.parse(raw) : null;
    } catch (e) { return null; }
  }
  function sSet(s, key, val) {
    if (!s) { return; }
    try { s.setItem(key, JSON.stringify(val)); } catch (e) { /* cuota o modo privado */ }
  }
  function sDel(s, key) {
    if (!s) { return; }
    try { s.removeItem(key); } catch (e) { /* ignorar */ }
  }
  function fresh(d) {
    return isObj(d) && typeof d.updatedAt === 'number' && Date.now() - d.updatedAt <= TTL_MS;
  }

  /* ---------- mensajes ---------- */

  function cleanMsgs(list) {
    var out = [];
    arr(list).forEach(function (m) {
      if (!isObj(m) || (m.role !== 'user' && m.role !== 'assistant')) { return; }
      if (typeof m.content !== 'string' || !m.content) { return; }
      var o = { role: m.role, content: m.content.slice(0, 1500) };
      if (m.role === 'assistant') {
        if (typeof m.sig === 'string' && m.sig) { o.sig = m.sig; }
        if (safeUrl(m.shopUrl)) { o.shopUrl = m.shopUrl; }
      }
      if (isObj(m.filters)) { o.filters = m.filters; }
      if (m.role === 'assistant' && typeof m.mode === 'string') { o.mode = m.mode; }
      if (m.role === 'assistant') { o.mood = safeMood(m.mood); }
      out.push(o);
    });
    return out.slice(-MAX_MSGS);
  }

  function addMsg(m) {
    state.messages.push(m);
    if (state.messages.length > MAX_MSGS) {
      state.messages.splice(0, state.messages.length - MAX_MSGS);
    }
  }

  function persistable(m) {
    var o = { role: m.role, content: m.content };
    if (m.sig) { o.sig = m.sig; }
    if (m.filters) { o.filters = m.filters; }
    if (m.shopUrl) { o.shopUrl = m.shopUrl; }
    if (m.mode) { o.mode = m.mode; }
    if (m.role === 'assistant') { o.mood = safeMood(m.mood); }
    return o;
  }

  function persistNow() {
    var local = store('localStorage');
    var sess = store('sessionStorage');
    // Visitante sin mensajes: no hay nada que guardar. El usuario registrado sí guarda
    // la conversación vacía, para que "Nueva conversación" sobreviva a un cambio de página.
    if (!USER_ID && !state.messages.length) {
      sDel(local, KEY_VISITOR);
      sDel(sess, KEY_USER);
      return;
    }
    var payload = {
      conversationId: state.conv,
      messages: state.messages.map(persistable),
      updatedAt: Date.now()
    };
    if (USER_ID) {
      payload.userId = USER_ID;
      sSet(sess, KEY_USER, payload);
    } else {
      sSet(local, KEY_VISITOR, payload);
    }
  }

  function saveUi() {
    sSet(store('sessionStorage'), KEY_UI, { open: state.open, draft: state.draft, scroll: state.scroll });
  }

  function loadVisitor() {
    var local = store('localStorage');
    var d = sGet(local, KEY_VISITOR);
    if (!fresh(d) || !validConv(d.conversationId)) {
      sDel(local, KEY_VISITOR);
      return;
    }
    state.conv = d.conversationId;
    state.messages = cleanMsgs(d.messages);
  }

  function loadUser() {
    var d = sGet(store('sessionStorage'), KEY_USER);
    if (!fresh(d) || d.userId !== USER_ID || !validConv(d.conversationId)) { return false; }
    state.conv = d.conversationId;
    state.messages = cleanMsgs(d.messages);
    return true;
  }

  /* ---------- red ---------- */

  function api(method, path, body) {
    var headers = {};
    if (body !== undefined) { headers['Content-Type'] = 'application/json'; }
    if (NONCE) { headers['X-WP-Nonce'] = NONCE; }
    var needsToken = path === 'message' || path.indexOf('products') === 0;
    if (needsToken && state.token) { headers['X-AMZ-Token'] = state.token; }
    var opts = { method: method, credentials: 'same-origin', headers: headers };
    if (body !== undefined) { opts.body = JSON.stringify(body); }
    return fetch(BASE + path, opts).then(function (res) {
      return res.text().then(function (txt) {
        var data = null;
        try { data = txt ? JSON.parse(txt) : null; } catch (e) { data = null; }
        return { ok: res.ok, status: res.status, data: isObj(data) ? data : {} };
      });
    }).catch(function () {
      return { ok: false, status: 0, data: {} };
    });
  }

  function ensureToken() {
    if (state.token) { return Promise.resolve(true); }
    return api('GET', 'session').then(function (r) {
      if (r.ok && typeof r.data.token === 'string' && r.data.token) {
        state.token = r.data.token;
        return true;
      }
      return false;
    });
  }

  /* Peticion con token; si el servidor lo rechaza (amz_bad_token) renueva y reintenta una vez. */
  function authed(method, path, body) {
    return ensureToken().then(function (ok) {
      if (!ok) { return { ok: false, status: 0, data: {} }; }
      return api(method, path, body).then(function (r) {
        if (r.status === 401 && r.data.code === 'amz_bad_token') {
          state.token = '';
          return ensureToken().then(function (ok2) {
            return ok2 ? api(method, path, body) : r;
          });
        }
        return r;
      });
    });
  }

  function errText(r) {
    if (r && r.status === 429 && typeof r.data.message === 'string' && r.data.message) {
      return r.data.message;
    }
    if (r && r.status === 403 && r.data.code === 'rest_cookie_invalid_nonce') {
      return 'Tu sesión caducó. Recarga la página para seguir chateando.';
    }
    return GENERIC_ERR;
  }

  /* ---------- historial de usuario registrado ---------- */

  function fetchHistory() {
    return api('GET', 'history').then(function (r) {
      if (!r.ok) { return; }
      if (validConv(r.data.conversation_id)) { state.conv = r.data.conversation_id; }
      state.messages = cleanMsgs(r.data.messages);
      userCacheLoaded = true;
      persistNow();
    });
  }

  function syncUser() {
    var local = store('localStorage');
    var pend = sGet(local, KEY_VISITOR);
    var chain = Promise.resolve(false);
    if (fresh(pend) && validConv(pend.conversationId)) {
      var msgs = cleanMsgs(pend.messages).map(function (m) {
        return { role: m.role, content: m.content, sig: m.sig };
      });
      if (msgs.length) {
        chain = api('POST', 'import', { conversation_id: pend.conversationId, messages: msgs }).then(function (r) {
          if (r.ok) { sDel(local, KEY_VISITOR); return true; }
          return false;
        });
      } else {
        sDel(local, KEY_VISITOR);
      }
    } else {
      sDel(local, KEY_VISITOR);
    }
    return chain.then(function (imported) {
      if (imported || !userCacheLoaded) { return fetchHistory(); }
      return null;
    }).then(function () {
      render();
    });
  }

  /* ---------- envio de mensajes ---------- */

  function buildAssistant(d) {
    var m = { role: 'assistant', content: String(d.reply).slice(0, 1500) };
    if (typeof d.sig === 'string' && d.sig) { m.sig = d.sig; }
    if (isObj(d.filters)) { m.filters = d.filters; }
    if (safeUrl(d.shop_url)) { m.shopUrl = d.shop_url; }
    m.intent = typeof d.intent === 'string' ? d.intent : '';
    m.degraded = d.degraded === true;
    // Modo de búsqueda (exact, without_text, fuzzy, none) y filtros efectivos que devuelve el servidor.
    m.mode = typeof d.mode === 'string' ? d.mode : '';
    // Pose de Imama: la que mande el servidor si es valida; sin ella, 'sorpresa' si no hubo resultados.
    m.mood = MOODS.indexOf(d.mood) >= 0 ? d.mood : (m.mode === 'none' ? 'sorpresa' : 'base');
    m.whatsapp = typeof d.whatsapp === 'string' ? d.whatsapp.replace(/\D/g, '') : '';
    if (isObj(d.products) && isArr(d.products.items)) {
      m._products = d.products.items;
      m._page = 1;
      m._hasMore = d.products.has_more === true;
    }
    return m;
  }

  function sendMessage(raw) {
    var text = String(raw || '').replace(/^\s+|\s+$/g, '').slice(0, MAX_LEN);
    if (!text || state.busy) { return; }

    var history = USER_ID ? null : state.messages.slice(-HISTORY_SEND).map(function (m) {
      return { role: m.role, content: m.content, sig: m.sig || undefined };
    });

    var userMsg = { role: 'user', content: text };
    addMsg(userMsg);
    state.busy = true;
    state.notice = '';
    state.draft = '';
    ui.input.value = '';
    saveUi();
    ui.pin = true;
    render();

    var body = { message: text, conversation_id: state.conv };
    if (history) { body.history = history; }

    authed('POST', 'message', body).then(function (r) {
      state.busy = false;
      if (r.ok && typeof r.data.reply === 'string') {
        var reply = buildAssistant(r.data);
        addMsg(reply);
        persistNow();
        // Con el panel cerrado, el lanzador muestra la pose de la respuesta.
        if (!state.open) { paintLauncher(reply.mood); }
      } else {
        var idx = state.messages.indexOf(userMsg);
        if (idx >= 0) { state.messages.splice(idx, 1); }
        if (!ui.input.value) { ui.input.value = text; }
        state.notice = errText(r);
      }
      ui.pin = true;
      render();
    });
  }

  function loadMore(m, btn) {
    if (state.busy) { return; }
    btn.disabled = true;
    var page = (m._page || 1) + 1;
    var f = encodeURIComponent(JSON.stringify(m.filters || {}));
    authed('GET', 'products?filters=' + f + '&page=' + page).then(function (r) {
      if (r.ok && isArr(r.data.items)) {
        m._products = arr(m._products).concat(r.data.items);
        m._page = page;
        m._hasMore = r.data.has_more === true;
        ui.pin = false;
        render();
      } else {
        btn.disabled = false;
        state.notice = errText(r);
        render();
      }
    });
  }

  function newConversation() {
    if (state.busy) { return; }
    state.conv = newId();
    state.messages = [];
    state.notice = '';
    ui.pin = true;
    persistNow();
    render();
  }

  function clearHistory() {
    if (state.busy) { return; }
    if (!window.confirm('¿Borrar el historial de esta conversación? No se puede deshacer.')) { return; }
    var done = function () {
      state.conv = newId();
      state.messages = [];
      state.notice = '';
      ui.pin = true;
      persistNow();
      render();
    };
    if (USER_ID) {
      api('DELETE', 'history').then(function (r) {
        if (r.ok) { done(); } else { state.notice = GENERIC_ERR; render(); }
      });
    } else {
      done();
    }
  }

  /* ---------- render ---------- */

  function isEmptyFilters(f) {
    return !f || (!f.search && !arr(f.categories).length && !arr(f.comunidades).length &&
      !arr(f.atributos).length && f.min_price == null && f.max_price == null);
  }

  function renderChips(f) {
    var row = el('div', 'amz-ai-chips');
    if (f.search) { row.appendChild(el('span', 'amz-ai-chip', 'Búsqueda: ' + f.search)); }
    arr(f.categories).forEach(function (s) { row.appendChild(el('span', 'amz-ai-chip', 'Categoría: ' + s)); });
    arr(f.comunidades).forEach(function (s) { row.appendChild(el('span', 'amz-ai-chip', 'Comunidad: ' + s)); });
    arr(f.atributos).forEach(function (s) { row.appendChild(el('span', 'amz-ai-chip', 'Atributo: ' + s)); });
    if (f.min_price != null || f.max_price != null) {
      var t;
      if (f.min_price != null && f.max_price != null) {
        t = fmtCop(f.min_price) + ' – ' + fmtCop(f.max_price);
      } else if (f.min_price != null) {
        t = 'desde ' + fmtCop(f.min_price);
      } else {
        t = 'hasta ' + fmtCop(f.max_price);
      }
      row.appendChild(el('span', 'amz-ai-chip', 'Precio: ' + t));
    }
    return row;
  }

  /* Marcador de producto sin imagen: iniciales sobre degradado suave (textContent). */
  function placeholderEl(name) {
    var words = String(name || '').trim().split(/\s+/).filter(Boolean);
    var ini = words.slice(0, 2).map(function (w) { return w.charAt(0); }).join('').toUpperCase();
    var ph = el('span', 'amz-ai-ph', ini || '•');
    ph.setAttribute('aria-hidden', 'true');
    return ph;
  }

  function productCard(p) {
    var item = isObj(p) ? p : {};
    var href = safeUrl(item.url);
    var name = typeof item.name === 'string' ? item.name : '';
    var card = el(href ? 'a' : 'div', 'amz-ai-card');
    if (href) { card.setAttribute('href', href); }
    var media = el('div', 'amz-ai-media');
    var img = safeUrl(item.image);
    if (img) {
      var im = el('img', 'amz-ai-img');
      im.src = img;
      im.alt = name;
      im.loading = 'lazy';
      // Si la imagen falla, se oculta y se muestra el marcador con iniciales.
      im.addEventListener('error', function () {
        im.hidden = true;
        if (!media.querySelector('.amz-ai-ph')) { media.appendChild(placeholderEl(name)); }
      });
      media.appendChild(im);
    } else {
      media.appendChild(placeholderEl(name));
    }
    card.appendChild(media);
    card.appendChild(el('span', 'amz-ai-name', name));
    card.appendChild(el('span', 'amz-ai-price', typeof item.price === 'string' ? item.price : ''));
    return card;
  }

  var MODE_NOTE = {
    without_text: 'No encontré con esa búsqueda exacta; te muestro lo de esa categoría:',
    fuzzy: 'No encontré exactamente eso, pero estos se parecen:'
  };
  var NONE_TEXT = 'No encontré productos parecidos. ¿Probamos con otras palabras?';

  function renderProducts(m) {
    var box = el('div', 'amz-ai-products');
    var items = arr(m._products);
    var mode = typeof m.mode === 'string' ? m.mode : '';
    if (!items.length) {
      if (!mode || mode === 'none') { box.appendChild(el('p', 'amz-ai-empty', NONE_TEXT)); }
      return box;
    }
    if (MODE_NOTE[mode]) { box.appendChild(el('p', 'amz-ai-empty', MODE_NOTE[mode])); }
    var grid = el('div', 'amz-ai-grid');
    items.forEach(function (p) { grid.appendChild(productCard(p)); });
    box.appendChild(grid);
    if (m._hasMore) {
      var more = el('button', 'amz-ai-more', 'Cargar más');
      more.type = 'button';
      more.addEventListener('click', function () { loadMore(m, more); });
      box.appendChild(more);
    }
    return box;
  }

  function linkEl(href, text, iconName, external) {
    var a = el('a', 'amz-ai-link');
    a.setAttribute('href', href);
    if (external) {
      a.setAttribute('target', '_blank');
      a.setAttribute('rel', 'noopener noreferrer');
    }
    a.appendChild(icon(iconName));
    a.appendChild(el('span', '', text));
    return a;
  }

  function renderMsg(m) {
    var wrap = el('div', 'amz-ai-msg amz-ai-msg--' + (m.role === 'user' ? 'user' : 'assistant'));
    var bubble = el('div', 'amz-ai-bubble', m.content);
    if (m.role !== 'assistant') {
      wrap.appendChild(bubble);
      return wrap;
    }
    var line = el('div', 'amz-ai-bubble-row');
    line.appendChild(miniAvatar(m.mood));
    line.appendChild(bubble);
    wrap.appendChild(line);

    if (m.filters && !isEmptyFilters(m.filters)) { wrap.appendChild(renderChips(m.filters)); }
    if (m._products) { wrap.appendChild(renderProducts(m)); }

    var row = el('div', 'amz-ai-links');
    var shop = safeUrl(m.shopUrl);
    if (shop) { row.appendChild(linkEl(shop, 'Ver todos en la tienda', 'arrow_forward', false)); }
    var waNum = String(m.whatsapp || WA).replace(/\D/g, '');
    if (waNum && (m.degraded || m.intent === 'question')) {
      var wa = linkEl('https://wa.me/' + waNum, 'Hablar por WhatsApp', 'chat', true);
      wa.classList.add('amz-ai-link--wa');
      row.appendChild(wa);
    }
    if (row.firstChild) { wrap.appendChild(row); }
    return wrap;
  }

  function typingEl() {
    var row = el('div', 'amz-ai-typing-row');
    var t = el('div', 'amz-ai-typing');
    t.setAttribute('role', 'status');
    t.setAttribute('aria-label', 'El asistente está escribiendo');
    t.appendChild(el('span'));
    t.appendChild(el('span'));
    t.appendChild(el('span'));
    row.appendChild(miniAvatar('base'));
    row.appendChild(t);
    return row;
  }

  /* Sugerencias del estado vacio: window.amzShopper.suggestions (max 6, 40 caracteres) o las de por defecto. */
  var DEFAULT_SUGGESTIONS = ['Ver aretes', 'Ver pulseras', '¿Hacen envíos?', '¿Cómo puedo pagar?'];

  function suggestionList() {
    var out = [];
    if (isArr(CFG.suggestions)) {
      CFG.suggestions.forEach(function (s) {
        if (typeof s === 'string' && s.trim() && out.length < 6) { out.push(s.trim().slice(0, 40)); }
      });
    }
    return out.length ? out : DEFAULT_SUGGESTIONS;
  }

  function suggestionsEl() {
    var row = el('div', 'amz-ai-suggest');
    suggestionList().forEach(function (text) {
      var b = el('button', 'amz-ai-suggest-btn', text);
      b.type = 'button';
      b.addEventListener('click', function () { sendMessage(text); });
      row.appendChild(b);
    });
    return row;
  }

  function render() {
    var log = ui.log;
    clear(log);
    var empty = !state.messages.length && !state.busy;
    if (empty) { log.appendChild(heroEl()); }
    log.appendChild(renderMsg({ role: 'assistant', content: WELCOME }));
    if (empty) { log.appendChild(suggestionsEl()); }
    state.messages.forEach(function (m) { log.appendChild(renderMsg(m)); });
    if (state.busy) { log.appendChild(typingEl()); }
    if (state.notice) { log.appendChild(errorEl(state.notice)); }
    if (ui.pin) {
      log.scrollTop = log.scrollHeight;
      ui.pin = false;
    } else {
      log.scrollTop = state.scroll;
    }
    ui.send.disabled = state.busy;
    paintHead();
  }

  function setOpen(v, mode) {
    state.open = !!v;
    ui.panel.hidden = !state.open;
    ui.launcher.hidden = state.open;
    ui.launcher.setAttribute('aria-expanded', state.open ? 'true' : 'false');
    if (state.open) { ui.pin = true; paintLauncher('base'); }
    render();
    if (state.open && mode === 'focusInput') { ui.input.focus(); }
    if (!state.open && mode === 'focusLauncher') { ui.launcher.focus(); }
    saveUi();
  }

  /* ---------- construccion del DOM ---------- */

  function build() {
    var root = el('div', 'amz-ai-chat');
    root.id = 'amz-ai-chat-root';

    var launcher = el('button', 'amz-ai-launcher');
    launcher.type = 'button';
    launcher.setAttribute('aria-label', 'Abrir asistente de compras');
    launcher.setAttribute('aria-expanded', 'false');
    launcher.setAttribute('aria-controls', PANEL_ID);
    var lIco = el('span', 'amz-ai-launcher-ico');
    launcher.appendChild(lIco);
    launcher.appendChild(el('span', 'amz-ai-label', '¿Dudas? Pregúntame'));

    var panel = el('section', 'amz-ai-panel');
    panel.id = PANEL_ID;
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-label', ASSISTANT + ', guía virtual de Amazonia Market');
    panel.hidden = true;

    var head = el('header', 'amz-ai-head');
    var main = el('div', 'amz-ai-head-main');
    var avatar = el('span', 'amz-ai-avatar');
    avatar.setAttribute('aria-hidden', 'true');
    var titles = el('div', 'amz-ai-head-text');
    titles.appendChild(el('h2', 'amz-ai-title', ASSISTANT));
    titles.appendChild(el('p', 'amz-ai-subtitle', 'Guía virtual de Amazonia Market'));
    var status = el('p', 'amz-ai-status');
    status.appendChild(el('span', 'amz-ai-status-dot'));
    status.appendChild(el('span', '', 'En línea · responde al instante'));
    titles.appendChild(status);
    main.appendChild(avatar);
    main.appendChild(titles);
    head.appendChild(main);
    var tools = el('div', 'amz-ai-head-tools');
    var bNew = iconBtn('amz-ai-icon-btn', 'Nueva conversación', 'add');
    var bClear = iconBtn('amz-ai-icon-btn', 'Borrar historial', 'delete');
    var bMin = iconBtn('amz-ai-icon-btn', 'Minimizar', 'close');
    tools.appendChild(bNew);
    tools.appendChild(bClear);
    tools.appendChild(bMin);
    head.appendChild(tools);

    var notice = el('p', 'amz-ai-notice', 'Guardamos tu conversación para ayudarte mejor.');

    var log = el('div', 'amz-ai-log');
    log.setAttribute('aria-live', 'polite');

    var form = el('form', 'amz-ai-form');
    var field = el('div', 'amz-ai-field');
    var input = el('textarea', 'amz-ai-input');
    input.rows = 1;
    input.maxLength = MAX_LEN;
    input.placeholder = 'Busca un producto o pregunta…';
    input.setAttribute('aria-label', 'Escribe tu pregunta');
    var sendBtn = iconBtn('amz-ai-send', 'Enviar', 'arrow_forward');
    sendBtn.type = 'submit';
    field.appendChild(input);
    field.appendChild(sendBtn);
    form.appendChild(field);

    panel.appendChild(head);
    panel.appendChild(notice);
    panel.appendChild(log);
    panel.appendChild(form);
    root.appendChild(launcher);
    root.appendChild(panel);
    document.body.appendChild(root);

    ui.launcher = launcher;
    ui.panel = panel;
    ui.log = log;
    ui.input = input;
    ui.send = sendBtn;
    ui.pin = true;
    ui.launcherIco = lIco;
    ui.headAv = avatar;
    paintLauncher('base');

    launcher.addEventListener('click', function () { setOpen(true, 'focusInput'); });
    bMin.addEventListener('click', function () { setOpen(false, 'focusLauncher'); });
    bNew.addEventListener('click', newConversation);
    bClear.addEventListener('click', clearHistory);
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      sendMessage(input.value);
    });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
        e.preventDefault();
        sendMessage(input.value);
      }
    });
    input.addEventListener('input', function () {
      state.draft = input.value.slice(0, MAX_LEN);
      saveUi();
    });
    panel.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        e.stopPropagation();
        setOpen(false, 'focusLauncher');
      }
    });
    log.addEventListener('scroll', function () {
      state.scroll = log.scrollTop;
      saveUi();
    });
  }

  /* ---------- arranque ---------- */

  function init() {
    if (document.getElementById('amz-ai-chat-root')) { return; }

    state.conv = newId();
    var uiState = sGet(store('sessionStorage'), KEY_UI);
    if (isObj(uiState)) {
      state.open = uiState.open === true;
      state.draft = typeof uiState.draft === 'string' ? uiState.draft.slice(0, MAX_LEN) : '';
      state.scroll = typeof uiState.scroll === 'number' ? uiState.scroll : 0;
    }

    build();

    if (USER_ID) {
      userCacheLoaded = loadUser();
    } else {
      sDel(store('sessionStorage'), KEY_USER);
      loadVisitor();
    }

    ui.input.value = state.draft;
    setOpen(state.open);

    if (USER_ID) { syncUser(); }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();

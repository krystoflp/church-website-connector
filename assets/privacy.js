/* ChurchWeb privacy controls. Cached markup contains no executable provider. */
(() => {
  'use strict';
  const root = document.querySelector('[data-cwc-policy]');
  if (!root || root.dataset.started || !window.isSecureContext) return;
  root.dataset.started = '1';
  const cfg = JSON.parse(root.dataset.cwcPolicy);
  const words = cfg.labels;
  const keys = Object.keys(cfg.services);
  if (!keys.length) return;
  const get = (selector) => root.querySelector(selector);
  const editor = get('[data-editor]');
  const strip = get('[data-strip]');
  const announce = (text) => {
    get('[role=status]').textContent = text;
  };
  const boxes = [...editor.querySelectorAll('[data-purpose]')];
  const endpoint = new URL(cfg.endpoint);
  if (endpoint.origin !== location.origin) return;
  endpoint.searchParams.set('page_id', String(cfg.page));
  const until = (time) => {
    const d = new Date(time);
    const day = d.getUTCDate();
    d.setUTCDate(1);
    d.setUTCMonth(d.getUTCMonth() + 7);
    d.setUTCDate(0);
    d.setUTCDate(Math.min(day, d.getUTCDate()));
    return d.getTime();
  };
  const read = () => {
    const result = Object.create(null);
    try {
      const item = document.cookie
        .split('; ')
        .find((s) => s.startsWith(cfg.cookie + '='));
      if (!item) return result;
      const raw = JSON.parse(
        decodeURIComponent(item.slice(cfg.cookie.length + 1)),
      );
      if (raw.schema !== 1 || raw.site !== location.origin) return result;
      for (const key of keys) {
        const row = raw.choices[key];
        if (
          row &&
          row.purpose === cfg.services[key] &&
          typeof row.allow === 'boolean' &&
          Number.isSafeInteger(row.date) &&
          row.date > 0 &&
          row.date <= Date.now() &&
          until(row.date) > Date.now()
        )
          result[key] = row;
      }
    } catch {
      return Object.create(null);
    }
    return result;
  };
  const items = [];
  let choices = read(),
    ticket = 0,
    timer,
    opener,
    tag,
    queue,
    destination,
    channel,
    blocked = false;
  try {
    channel = new BroadcastChannel(cfg.cookie);
  } catch {
    /* Recheck on focus. */
  }
  const allowed = (key) =>
    !blocked &&
    choices[key]?.allow === true &&
    until(choices[key].date) > Date.now();
  const remove = (item) => {
    item.frame?.remove();
    item.frame = null;
    item.once = false;
    item.load.hidden = false;
    item.off.hidden = false;
    item.load.textContent = item.label;
    item.off.textContent = words[item.key + 'Off'];
  };
  const stopGA = () => {
    if (destination) {
      if (tag && window.dataLayer === queue) queue.length = 0;
      window['ga-disable-' + destination] = true;
      tag?.remove();
      tag = null;
    }
    try {
      const owned = destination || cfg.analytics;
      if (!/^G-[A-Z0-9]{6,16}$/.test(owned)) return;
      const host = location.hostname;
      for (const pair of document.cookie.split('; ')) {
        const key = pair.split('=')[0];
        if (key !== '_ga' && key !== '_ga_' + owned.slice(2)) continue;
        for (const scope of ['', '; Domain=' + host])
          document.cookie = key + '=; Path=/; Secure; Max-Age=0' + scope;
      }
    } catch {
      announce(words.message0);
    }
  };
  function stop() {
    ticket++;
    pending = null;
    clearTimeout(timer);
    for (const item of items) remove(item);
    if (destination) stopGA();
  }
  let pending;
  async function policy() {
    if (!pending) {
      const request = fetchPolicy().finally(() => {
        if (pending === request) pending = null;
      });
      pending = request;
    }
    return pending;
  }
  async function fetchPolicy() {
    const response = await fetch(endpoint, {
      cache: 'no-store',
      credentials: 'omit',
      referrerPolicy: 'no-referrer',
      redirect: 'error',
      mode: 'same-origin',
      signal: AbortSignal.timeout(6000),
    });
    if (
      !response.ok ||
      !/no-store/i.test(response.headers.get('cache-control') || '')
    )
      throw Error();
    const value = await response.json();
    if (
      value.revision !== cfg.revision ||
      value.cookie !== cfg.cookie ||
      value.page !== cfg.page ||
      JSON.stringify(value.services) !== JSON.stringify(cfg.services)
    )
      throw Error();
    return value;
  }
  function videoOrMap(item, p, once) {
    const { key, value } = item;
    if (
      item.frame ||
      (!once && item.dismissed) ||
      !p[key].includes(value) ||
      !(once || allowed(key))
    )
      return;
    const frame = document.createElement('iframe');
    frame.title = item.noun + ' — ' + item.title;
    frame.referrerPolicy = 'strict-origin';
    frame.allowFullscreen = true;
    frame.src =
      key === 'video'
        ? 'https://www.youtube-nocookie.com/embed/' + encodeURIComponent(value)
        : 'https://www.google.com/maps?output=embed&q=' +
          encodeURIComponent(value);
    item.frame = frame;
    item.once = once;
    item.container.append(frame);
    const focused = document.activeElement === item.load;
    item.load.hidden = true;
    item.off.hidden = false;
    item.off.textContent = words[item.key + 'Remove'];
    if (focused) item.off.focus();
  }
  function measure(p) {
    if (
      destination &&
      !tag &&
      allowed('analytics') &&
      p.destination === destination &&
      window.dataLayer
    ) {
      announce(words.message1);
      return;
    }
    if (
      tag ||
      !allowed('analytics') ||
      !/^G-[A-Z0-9]{6,16}$/.test(p.destination) ||
      p.destination !== cfg.analytics ||
      location.href !== p.location ||
      location.search ||
      location.hash ||
      document.querySelector('form:not([data-cwc-policy] form)') ||
      window.gtag ||
      window.dataLayer
    )
      return;
    destination = p.destination;
    window['ga-disable-' + destination] = false;
    queue = [];
    window.dataLayer = queue;
    function send() {
      window.dataLayer.push(arguments);
    }
    send('js', new Date());
    send('config', destination, {
      send_page_view: false,
      allow_google_signals: false,
      allow_ad_personalization_signals: false,
      cookie_domain: 'none',
      cookie_path: '/',
      page_referrer: '',
      page_location: p.location,
      page_title: 'Page ' + cfg.page,
    });
    send('event', 'page_view', {
      send_to: destination,
      page_location: p.location,
      page_title: 'Page ' + cfg.page,
      page_referrer: '',
    });
    tag = document.createElement('script');
    tag.referrerPolicy = 'no-referrer';
    tag.async = true;
    tag.src = 'https://www.googletagmanager.com/gtag/js?id=' + destination;
    tag.onerror = () => announce(words.message2);
    document.head.append(tag);
  }
  async function activate(one = null) {
    if (
      !one &&
      !(cfg.page && allowed('analytics')) &&
      !items.some((i) => !i.dismissed && allowed(i.key))
    )
      return;
    const current = ticket;
    try {
      const p = await policy();
      if (current !== ticket) return;
      if (!one) {
        const latest = read();
        if (JSON.stringify(choices) !== JSON.stringify(latest)) {
          choices = latest;
          sync();
          return;
        }
      }
      if (one && items.includes(one)) videoOrMap(one, p, true);
      else {
        if (allowed('analytics') && cfg.page) measure(p);
        for (const item of items) videoOrMap(item, p, false);
      }
      if (one && !one.frame) announce(words.message3);
    } catch {
      if (current === ticket) {
        stop();
        announce(words.message4);
      }
    }
  }
  function sync() {
    ticket++;
    pending = null;
    clearTimeout(timer);
    if (strip) strip.hidden = !!choices.analytics;
    if (cfg.analytics && !allowed('analytics')) stopGA();
    for (const item of items)
      if (!item.once && !item.dismissed && !allowed(item.key)) remove(item);
    const dates = Object.values(choices).map((v) => until(v.date));
    if (dates.length)
      timer = setTimeout(
        refresh,
        Math.min(2147480000, Math.max(1, Math.min(...dates) - Date.now())),
      );
    activate();
  }
  function refresh() {
    if (blocked) return;
    const latest = read();
    if (!editor.hidden && JSON.stringify(choices) !== JSON.stringify(latest)) {
      close();
      announce(words.changed);
    }
    choices = latest;
    sync();
  }
  function save(values) {
    const next = Object.assign(Object.create(null), read());
    if (JSON.stringify(next) !== JSON.stringify(choices)) {
      refresh();
      announce(words.changed);
      return;
    }
    for (const [key, allow] of Object.entries(values)) {
      next[key] = { purpose: cfg.services[key], allow, date: Date.now() };
      for (const item of items)
        if (item.key === key) {
          if (!allow) remove(item);
          else if (!allowed(key)) item.dismissed = false;
        }
    }
    if (values.analytics === false) stopGA();
    const expiry = Math.max(
      ...Object.values(next).map((row) => until(row.date)),
    );
    try {
      const encoded = encodeURIComponent(
        JSON.stringify({ schema: 1, site: location.origin, choices: next }),
      );
      document.cookie =
        cfg.cookie +
        '=' +
        encoded +
        '; Path=/; Secure; SameSite=Lax; Expires=' +
        new Date(expiry).toUTCString();
      choices = read();
      if (
        !Object.keys(next).every(
          (k) =>
            choices[k]?.date === next[k].date &&
            choices[k]?.allow === next[k].allow,
        )
      )
        throw Error();
      blocked = false;
      channel?.postMessage('changed');
      announce(words.message5);
    } catch {
      blocked = true;
      choices = Object.create(null);
      stop();
      channel?.postMessage('stop');
      announce(words.message6);
    }
    sync();
  }
  function close() {
    editor.hidden = true;
    opener?.focus();
  }
  for (const button of root.querySelectorAll('[data-act]')) {
    button.hidden = false;
    button.addEventListener('click', () => {
      const action = button.dataset.act;
      if (action === 'edit') {
        opener = button;
        editor.hidden = false;
        for (const box of boxes) {
          const key = box.dataset.purpose;
          box.checked = allowed(key);
          const date = choices[key]?.date;
          box.parentNode.nextElementSibling.textContent = date
            ? words.message10 +
              new Date(date).toLocaleDateString('en-GB') +
              words.message11 +
              new Date(until(date)).toLocaleDateString('en-GB')
            : '';
        }
        editor.querySelector('[data-temporary]').textContent =
          words.message9 + items.filter((i) => i.once).length;
        editor.querySelector('h2').focus();
      } else if (action === 'yes' || action === 'no') {
        close();
        save({ analytics: action === 'yes' });
        get('button[data-act=edit]:not([data-strip] *)')?.focus();
      } else {
        close();
        if (action !== 'cancel')
          save(
            Object.fromEntries(
              boxes.map((b) => [
                b.dataset.purpose,
                action === 'save' ? b.checked : action === 'accept',
              ]),
            ),
          );
      }
    });
  }
  editor.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') close();
  });
  for (const link of document.querySelectorAll(
    'a.cwc-video[href],a.cwc-map[href]',
  )) {
    const key = link.classList.contains('cwc-video') ? 'video' : 'map';
    if (!keys.includes(key)) continue;
    let url;
    try {
      url = new URL(link.href);
    } catch {
      continue;
    }
    const video = key === 'video';
    if (
      video
        ? url.origin !== 'https://www.youtube.com' || url.pathname !== '/watch'
        : url.origin !== 'https://www.google.com' ||
          !url.pathname.startsWith('/maps')
    )
      continue;
    const value = video ? url.searchParams.get('v') : link.textContent.trim();
    if (video && !/^[a-zA-Z0-9_-]{11}$/.test(value || '')) continue;
    if (!cfg.items[key].includes(value)) continue;
    const noun = words[key];
    const container = document.createElement('div');
    container.className = 'cwc-choice';
    container.textContent = words[key + 'Help'] + ' ';
    const info = document.createElement('a');
    info.href = cfg.notice;
    info.textContent = words.message7;
    const load = document.createElement('button'),
      off = document.createElement('button');
    load.type = off.type = 'button';
    const item = {
      key,
      value,
      title: link.textContent.trim(),
      label: words[key + 'Load'],
      noun,
      container,
      load,
      off,
    };
    remove(item);
    off.onclick = () => {
      ticket++;
      item.dismissed = true;
      remove(item);
      off.hidden = true;
      load.textContent = words.message8;
      load.focus();
    };
    load.onclick = () => {
      if (off.hidden) remove(item);
      else activate(item);
    };
    container.append(info, document.createElement('br'), load, off);
    link.after(container);
    items.push(item);
  }
  root.querySelector('form')?.addEventListener('submit', () => {
    blocked = true;
    stop();
    channel?.postMessage('stop');
  });
  if (channel)
    channel.onmessage = (e) => {
      if (e.data === 'stop') {
        blocked = true;
        stop();
        choices = Object.create(null);
        close();
        announce(words.changed);
        return;
      }
      for (const item of items) if (item.once) remove(item);
      refresh();
    };
  window.addEventListener('pagehide', () => {
    ticket++;
    pending = null;
    clearTimeout(timer);
    for (const item of items) remove(item);
  });
  window.addEventListener('pageshow', (e) => {
    if (e.persisted) refresh();
  });
  window.addEventListener('focus', refresh);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) refresh();
  });
  sync();
})();

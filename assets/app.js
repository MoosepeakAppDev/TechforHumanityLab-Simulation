/* Shared client behaviour for signed-in pages (loaded by renderTopNav). */
(() => {
  'use strict';
  const App = window.SimApp = window.SimApp || {};
  const config = window.SIM_APP_CONFIG || {};
  App.config = config;

  /* ---------- Submit once ----------
   * Forms marked data-submit-once disable their submit buttons while the post
   * is pending, so a double click or impatient retry cannot send it twice.
   * The clicked button's name/value (e.g. save_mode=draft) is preserved via a
   * hidden input because disabled buttons are not sent with the form. */
  const lockForm = (form, submitter) => {
    if (form.dataset.submitting === '1') {
      return false;
    }
    form.dataset.submitting = '1';
    form.setAttribute('aria-busy', 'true');
    if (submitter && submitter.name) {
      const carrier = document.createElement('input');
      carrier.type = 'hidden';
      carrier.name = submitter.name;
      carrier.value = submitter.value;
      carrier.dataset.submitCarrier = '1';
      form.appendChild(carrier);
    }
    form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((button) => {
      button.dataset.originalLabel = button.textContent;
      button.disabled = true;
      if (button === submitter) {
        button.textContent = button.dataset.pendingLabel || 'Saving…';
      }
    });
    return true;
  };

  const unlockForm = (form) => {
    delete form.dataset.submitting;
    form.removeAttribute('aria-busy');
    form.querySelectorAll('[data-submit-carrier]').forEach((node) => node.remove());
    form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((button) => {
      button.disabled = false;
      if (button.dataset.originalLabel) {
        button.textContent = button.dataset.originalLabel;
      }
    });
  };
  App.unlockForm = unlockForm;

  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-submit-once')) {
      return;
    }
    if (!lockForm(form, event.submitter)) {
      event.preventDefault();
    }
  }, true);

  /* ---------- JSON API helper ----------
   * Sends the CSRF token and X-Requested-With header. A stale token (e.g. after
   * signing in again in another tab) is refreshed from the 403 reply and the
   * request retried once. A 401 marks the page as signed out. */
  const apiUrl = (path) => (config.baseUrl || '/') + path.replace(/^\/+/, '');
  const updateCsrf = (token) => {
    if (!token) {
      return;
    }
    config.csrfToken = token;
    document.querySelectorAll('input[name="csrf_token"]').forEach((input) => { input.value = token; });
  };
  App.api = async (method, path, data = {}, options = {}) => {
    const send = async () => {
      const init = {
        method,
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' },
        keepalive: !!options.keepalive,
      };
      let url = apiUrl(path);
      if (method === 'GET') {
        const query = new URLSearchParams(data).toString();
        url += (url.includes('?') ? '&' : '?') + query;
      } else {
        const body = new URLSearchParams(data);
        body.set('csrf_token', config.csrfToken || '');
        init.body = body;
      }
      const response = await fetch(url, init);
      let payload = {};
      try { payload = await response.json(); } catch (error) { payload = {}; }
      return { response, payload };
    };
    let { response, payload } = await send();
    if (response.status === 403 && payload.error === 'csrf' && payload.csrf) {
      updateCsrf(payload.csrf);
      ({ response, payload } = await send());
    }
    App.lastServerContact = Date.now();
    App.setSignedOut(response.status === 401);
    if (response.ok) {
      if (payload.csrf) {
        updateCsrf(payload.csrf);
      }
      return payload;
    }
    const error = new Error(payload.message || ('Request failed (' + response.status + ')'));
    error.status = response.status;
    error.payload = payload;
    throw error;
  };

  /* ---------- Signed-out banner ---------- */
  let signedOutBanner = null;
  App.signedOut = false;
  App.setSignedOut = (isSignedOut) => {
    if (isSignedOut === App.signedOut) {
      return;
    }
    App.signedOut = isSignedOut;
    if (isSignedOut && !signedOutBanner) {
      signedOutBanner = document.createElement('div');
      signedOutBanner.className = 'session-banner';
      signedOutBanner.setAttribute('role', 'alert');
      const loginUrl = apiUrl('public/login.php');
      signedOutBanner.innerHTML = '<strong>You have been signed out.</strong> Your unsaved text is kept on this device. '
        + '<a href="' + loginUrl + '" target="_blank" rel="noopener">Sign in again in a new tab</a>, then come back here — saving resumes automatically.';
      (document.querySelector('main') || document.body).prepend(signedOutBanner);
    }
    if (signedOutBanner) {
      signedOutBanner.hidden = !isSignedOut;
    }
    document.dispatchEvent(new CustomEvent('sim:session', { detail: { signedOut: isSignedOut } }));
  };

  /* ---------- Autosave ----------
   * <form data-autosave="key" [data-autosave-draft="{json}"]> saves its named
   * fields to the server ~1.5s after typing stops and whenever the tab is
   * hidden. A copy is kept in localStorage until the server confirms, so text
   * typed while signed out (session expired, network down) is restored and
   * synced after signing in again. */
  const storage = {
    get(key) { try { return JSON.parse(localStorage.getItem(key) || 'null'); } catch (error) { return null; } },
    set(key, value) { try { localStorage.setItem(key, JSON.stringify(value)); } catch (error) { /* storage full or blocked */ } },
    remove(key) { try { localStorage.removeItem(key); } catch (error) { /* ignore */ } },
  };
  const SKIP_FIELDS = new Set(['csrf_token', 'message_nonce']);
  const collectFields = (form) => {
    const fields = {};
    Array.from(form.elements).forEach((element) => {
      const name = element.name;
      if (!name || element.disabled || SKIP_FIELDS.has(name) || element.dataset.submitCarrier) {
        return;
      }
      const type = (element.type || '').toLowerCase();
      if (['file', 'submit', 'button', 'password', 'reset'].includes(type)) {
        return;
      }
      if (type === 'checkbox') {
        if (name.endsWith('[]')) {
          fields[name] = fields[name] || [];
          if (element.checked) { fields[name].push(element.value); }
        } else {
          fields[name] = element.checked ? element.value : '';
        }
      } else if (type === 'radio') {
        if (element.checked) { fields[name] = element.value; }
      } else if (element.tagName === 'SELECT' && element.multiple) {
        fields[name] = Array.from(element.selectedOptions).map((option) => option.value);
      } else {
        fields[name] = element.value;
      }
    });
    return fields;
  };
  const applyFields = (form, fields) => {
    Array.from(form.elements).forEach((element) => {
      const name = element.name;
      if (!name || !(name in fields) || SKIP_FIELDS.has(name)) {
        return;
      }
      const value = fields[name];
      const type = (element.type || '').toLowerCase();
      if (type === 'checkbox') {
        element.checked = Array.isArray(value) ? value.includes(element.value) : value === element.value;
      } else if (type === 'radio') {
        element.checked = value === element.value;
      } else if (element.tagName === 'SELECT' && element.multiple && Array.isArray(value)) {
        Array.from(element.options).forEach((option) => { option.selected = value.includes(option.value); });
      } else if (!['file', 'submit', 'button', 'password'].includes(type) && typeof value === 'string') {
        element.value = value;
      }
    });
    form.dispatchEvent(new CustomEvent('sim:restored'));
  };
  const timeLabel = (date) => date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

  const initAutosave = (form) => {
    const key = form.dataset.autosave;
    const localKey = 'sim-draft:' + (config.userId || 0) + ':' + key;
    let status = form.querySelector('[data-autosave-status]');
    if (!status) {
      status = document.createElement('p');
      status.className = 'autosave-status';
      status.setAttribute('role', 'status');
      status.setAttribute('aria-live', 'polite');
      status.dataset.autosaveStatus = '';
      const actions = form.querySelector('.inline-actions') || form.querySelector('button[type="submit"]');
      (actions ? actions.parentNode : form).insertBefore(status, actions || null);
    }
    const setStatus = (text, state) => {
      status.textContent = text;
      status.dataset.state = state || '';
    };

    let timer = null;
    let lastSent = JSON.stringify(collectFields(form));
    let saving = false;

    const save = async (keepalive = false) => {
      clearTimeout(timer);
      const fields = collectFields(form);
      const serialized = JSON.stringify(fields);
      if (serialized === lastSent || saving) {
        return;
      }
      storage.set(localKey, { fields, savedAt: Date.now(), synced: false });
      saving = true;
      setStatus('Saving…', 'saving');
      try {
        await App.api('POST', 'public/api/autosave.php', { key, fields: serialized }, { keepalive });
        lastSent = serialized;
        storage.set(localKey, { fields, savedAt: Date.now(), synced: true });
        setStatus('Draft saved ' + timeLabel(new Date()), 'saved');
      } catch (error) {
        setStatus(error.status === 401
          ? 'Not saved to the server — you are signed out. Your text is kept on this device.'
          : 'Could not reach the server. Your text is kept on this device and will be saved when the connection returns.', 'error');
      } finally {
        saving = false;
        // Text typed while this save was in flight still needs saving.
        if (!App.signedOut && status.dataset.state === 'saved' && JSON.stringify(collectFields(form)) !== lastSent) {
          timer = setTimeout(save, 1500);
        }
      }
    };
    const schedule = () => {
      clearTimeout(timer);
      storage.set(localKey, { fields: collectFields(form), savedAt: Date.now(), synced: false });
      setStatus('Unsaved changes…', 'dirty');
      timer = setTimeout(save, 1500);
    };

    // Restore: an unsynced local copy is the newest text; otherwise the server draft.
    const serverDraft = form.dataset.autosaveDraft ? JSON.parse(form.dataset.autosaveDraft) : null;
    const localDraft = storage.get(localKey);
    const current = JSON.stringify(collectFields(form));
    let restored = null;
    if (localDraft && !localDraft.synced && localDraft.fields) {
      restored = { fields: localDraft.fields, label: 'Restored unsaved text from this device (' + timeLabel(new Date(localDraft.savedAt)) + ').' };
    } else if (serverDraft && serverDraft.fields) {
      const savedAt = serverDraft.updated_at_iso ? new Date(serverDraft.updated_at_iso) : null;
      const when = savedAt && !Number.isNaN(savedAt.getTime()) ? savedAt.toLocaleString([], { weekday: 'short', hour: '2-digit', minute: '2-digit' }) : serverDraft.updated_at;
      restored = { fields: serverDraft.fields, label: 'Restored your autosaved draft from ' + when + '.' };
    } else if (localDraft && localDraft.synced) {
      storage.remove(localKey); // The server cleared it after a successful submit.
    }
    if (restored && JSON.stringify(Object.assign(collectFields(form), restored.fields)) !== current) {
      applyFields(form, restored.fields);
      const notice = document.createElement('div');
      notice.className = 'autosave-restored';
      notice.setAttribute('role', 'status');
      notice.innerHTML = '<span></span> <button type="button" class="link-button">Discard draft</button>';
      notice.querySelector('span').textContent = restored.label;
      notice.querySelector('button').addEventListener('click', async () => {
        storage.remove(localKey);
        try { await App.api('POST', 'public/api/autosave.php', { key, action: 'discard' }); } catch (error) { /* ignore */ }
        window.location.reload();
      });
      form.prepend(notice);
      if (localDraft && !localDraft.synced) {
        lastSent = '';
        save();
      } else {
        lastSent = JSON.stringify(collectFields(form));
        setStatus('Draft restored', 'saved');
      }
    }

    form.addEventListener('input', schedule);
    form.addEventListener('change', schedule);
    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'hidden') {
        save(true);
      }
    });
    // Signed back in (another tab): push anything that failed to save.
    document.addEventListener('sim:session', (event) => {
      if (!event.detail.signedOut) {
        const local = storage.get(localKey);
        if (local && !local.synced) {
          lastSent = '';
          save();
        }
      }
    });
    form.addEventListener('submit', () => {
      clearTimeout(timer);
      // Keep an unsynced local copy until the server confirms the submit
      // succeeded (config.clearDrafts on the next page). If the submit is lost
      // to an expired session, this copy is restored after signing in.
      storage.set(localKey, { fields: collectFields(form), savedAt: Date.now(), synced: false });
    });
    App.autosave = App.autosave || {};
    App.autosave[key] = { save, collect: () => collectFields(form) };
  };
  (config.clearDrafts || []).forEach((key) => storage.remove('sim-draft:' + (config.userId || 0) + ':' + key));
  // This script is loaded from the page header, before <main> is parsed.
  const onReady = (fn) => (document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', fn) : fn());
  App.onReady = onReady;
  onReady(() => document.querySelectorAll('form[data-autosave]').forEach(initAutosave));

  /* ---------- Session heartbeat ----------
   * Every few minutes while the tab is visible (and whenever it becomes
   * visible again) ping the server. This slides the session expiry for
   * people reading or typing without submitting, and detects a sign-out
   * (e.g. from another tab) before work is lost. Other features that poll
   * (notifications) also count as activity. */
  App.lastServerContact = Date.now();
  const heartbeat = () => {
    if (document.visibilityState !== 'visible' || Date.now() - App.lastServerContact < 4 * 60 * 1000) {
      return;
    }
    App.lastServerContact = Date.now();
    App.api('GET', 'public/api/session.php').catch(() => {});
  };
  if (config.userId) {
    setInterval(heartbeat, 60 * 1000);
    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'visible') {
        App.lastServerContact = 0;
        heartbeat();
      }
    });
  }

  /* ---------- Fast change signal ----------
   * One tab per browser (the "leader", elected with the Web Locks API) asks
   * public/api/changes.php every ~3s which of this user's scopes changed
   * (their inbox "u<id>", chat channels "c-<channel>", incident threads
   * "i<id>", everything "g"). That check needs no database work. Only when a
   * scope changes do pages do a full fetch, so the server load stays small even
   * with hundreds of people signed in.
   *
   * - Checks only while some tab of this browser is visible.
   * - Slows to 10s after 5 minutes without keyboard/mouse activity in any tab,
   *   and to 30s after 20 minutes. Activity or a tab becoming visible checks
   *   again at once.
   * - Every 60s a "*" signal triggers a safety refresh, in case a change was
   *   missed.
   * - Results are shared with the other tabs over a BroadcastChannel.
   * Pages subscribe with App.changes.on(fn); fn receives a Set of changed
   * scopes ("*" means refresh everything). Without config.changes (signals
   * unavailable on the server) App.changes.enabled is false and pages fall
   * back to their own slower timers. */
  App.changes = (() => {
    const changeConfig = config.changes || null;
    const listeners = [];
    const handlers = {};
    const api = {
      enabled: !!(config.userId && changeConfig && changeConfig.versions),
      isLeader: false,
      tabId: Math.random().toString(36).slice(2) + Date.now().toString(36),
      on: (fn) => { listeners.push(fn); },
      onMessage: (type, fn) => { handlers[type] = fn; },
      post: () => {},
      toastTab: () => api.tabId,
    };
    if (!api.enabled) {
      return api;
    }
    const FAST = 3000;
    const IDLE_SHORT = 10000;
    const IDLE_LONG = 30000;
    const SAFETY = 60000;
    const PEER_TTL = 12000;
    let known = Object.assign({}, changeConfig.versions);
    let lastActivity = Date.now();
    let lastCheck = 0;
    let lastFull = Date.now();
    let timer = null;
    let checking = false;
    const peers = new Map();
    const channel = typeof BroadcastChannel === 'function' ? new BroadcastChannel('sim-changes-' + config.userId) : null;
    const visible = () => document.visibilityState === 'visible';
    const emit = (scopes) => listeners.forEach((fn) => { try { fn(scopes); } catch (error) { /* keep other listeners running */ } });

    api.post = (message) => { if (channel) { channel.postMessage(message); } };
    let lastAnnounce = 0;
    const announce = () => {
      lastAnnounce = Date.now();
      api.post({ type: 'alive', tab: api.tabId, visible: visible(), focused: document.hasFocus(), activity: lastActivity });
    };
    const livePeers = () => Array.from(peers.entries()).filter(([, peer]) => Date.now() - peer.at < PEER_TTL);
    const anyVisible = () => visible() || livePeers().some(([, peer]) => peer.visible);
    // The tab that should show toasts: a focused tab, else a visible one, else this one.
    api.toastTab = () => {
      if (visible() && document.hasFocus()) { return api.tabId; }
      const peerList = livePeers();
      const focused = peerList.find(([, peer]) => peer.visible && peer.focused);
      if (focused) { return focused[0]; }
      if (visible()) { return api.tabId; }
      const shown = peerList.find(([, peer]) => peer.visible);
      return shown ? shown[0] : api.tabId;
    };

    const interval = () => {
      const idle = Date.now() - lastActivity;
      const base = idle < 5 * 60000 ? FAST : (idle < 20 * 60000 ? IDLE_SHORT : IDLE_LONG);
      return Math.round(base * (0.8 + Math.random() * 0.4)); // jitter so browsers do not sync up
    };
    const schedule = (ms) => {
      clearTimeout(timer);
      timer = setTimeout(check, ms);
    };
    const wake = () => {
      if (api.isLeader && Date.now() - lastCheck > 1000) { schedule(0); }
    };
    const publish = (scopes) => {
      if (!scopes.length) { return; }
      api.post({ type: 'changes', scopes });
      emit(new Set(scopes));
    };
    async function check() {
      if (!api.isLeader || checking) { return; }
      if (!anyVisible()) {
        schedule(5000); // nobody is looking: no request, re-evaluate shortly
        return;
      }
      checking = true;
      lastCheck = Date.now();
      let changed = [];
      let nextDelay = null;
      try {
        const response = await fetch((config.baseUrl || '/') + 'public/api/changes.php', {
          credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' },
        });
        if (response.status === 401) {
          App.setSignedOut(true);
        } else if (response.ok) {
          const data = await response.json();
          if (data.disabled) {
            // Signals switched off on the server: refresh at the old 15s pace.
            changed = ['*'];
            nextDelay = 15000;
          } else if (data.stale) {
            changed = ['*'];
          } else if (data.v) {
            changed = Object.keys(data.v).filter((scope) => known[scope] !== data.v[scope]);
            known = data.v;
            if (changed.includes('g')) { changed = ['*']; }
          }
          if (App.signedOut) { App.setSignedOut(false); changed = ['*']; }
        }
      } catch (error) {
        // Offline or server busy: try again on the next tick.
      } finally {
        checking = false;
      }
      if (changed.includes('*') || Date.now() - lastFull >= SAFETY) {
        changed = ['*'];
        lastFull = Date.now();
      }
      publish(changed);
      schedule(nextDelay || interval());
    }

    const noteActivity = () => {
      const wasIdle = Date.now() - lastActivity > 5 * 60000;
      lastActivity = Date.now();
      if (Date.now() - lastAnnounce > 2000) { announce(); }
      if (wasIdle) { wake(); }
    };
    ['keydown', 'pointerdown', 'pointermove', 'scroll', 'focus'].forEach((type) => window.addEventListener(type, noteActivity, { passive: true, capture: true }));
    setInterval(() => { if (visible()) { announce(); } }, 5000);

    const lockName = 'sim-changes-' + config.userId;
    const canLock = !!(channel && navigator.locks && navigator.locks.request);
    const lead = (steal) => {
      navigator.locks.request(lockName, steal ? { steal: true } : {}, () => new Promise(() => {
        api.isLeader = true;
        schedule(steal ? 0 : 500);
      })).catch(() => {
        // Another (visible) tab took over; queue up to lead again later.
        api.isLeader = false;
        clearTimeout(timer);
        lead(false);
      });
    };
    document.addEventListener('visibilitychange', () => {
      announce();
      if (!visible()) { return; }
      lastActivity = Date.now();
      // Background tabs' timers are throttled by the browser, so the visible
      // tab takes over the checking.
      if (canLock && !api.isLeader) { lead(true); } else { wake(); }
    });
    window.addEventListener('pagehide', () => api.post({ type: 'gone', tab: api.tabId }));

    if (channel) {
      channel.onmessage = (event) => {
        const message = event.data || {};
        if (message.type === 'alive') {
          const wasHidden = !anyVisible();
          peers.set(message.tab, { visible: !!message.visible, focused: !!message.focused, at: Date.now() });
          lastActivity = Math.max(lastActivity, Number(message.activity) || 0);
          if (message.visible && wasHidden) { wake(); }
        } else if (message.type === 'gone') {
          peers.delete(message.tab);
        } else if (message.type === 'changes') {
          emit(new Set(message.scopes || []));
        } else if (handlers[message.type]) {
          handlers[message.type](message);
        }
      };
    }

    if (canLock) {
      lead(visible());
    } else {
      api.isLeader = true; // no coordination available: every tab checks for itself
      schedule(500);
    }
    announce();
    return api;
  })();

  /* ---------- Notifications: badges, dropdown, toasts ----------
   * Fetches public/api/notifications.php when App.changes reports a change
   * (or every 15s while visible if change signals are unavailable).
   * Muted types never toast and are left out of the bell badge; unread DMs
   * always show on the Messages badge. Toasts are announced politely and
   * never move keyboard focus. */
  const notif = config.notifications || null;
  if (notif && config.userId) {
    const state = {
      since: notif.latestId || 0,
      chatSince: notif.latestChatId || 0,
      muted: new Set(notif.muted || []),
    };
    const toastedKey = 'sim-toasted:' + config.userId;
    const lastToasted = () => Number(storage.get(toastedKey) || 0);

    let toastRegion = document.querySelector('.toast-region');
    if (!toastRegion) {
      toastRegion = document.createElement('div');
      toastRegion.className = 'toast-region';
      toastRegion.setAttribute('role', 'status');
      toastRegion.setAttribute('aria-live', 'polite');
      document.body.appendChild(toastRegion);
    }
    const showToast = (title, body, url) => {
      const toast = document.createElement('div');
      toast.className = 'toast';
      const text = document.createElement('div');
      const heading = document.createElement('strong');
      heading.textContent = title;
      text.appendChild(heading);
      if (body) {
        const detail = document.createElement('p');
        detail.textContent = body;
        text.appendChild(detail);
      }
      if (url) {
        const link = document.createElement('a');
        link.href = url;
        link.textContent = 'Open';
        text.appendChild(link);
      }
      const close = document.createElement('button');
      close.type = 'button';
      close.className = 'toast-close';
      close.setAttribute('aria-label', 'Dismiss: ' + title);
      close.textContent = '×';
      close.addEventListener('click', () => toast.remove());
      toast.append(text, close);
      toastRegion.appendChild(toast);
      while (toastRegion.children.length > 4) {
        toastRegion.firstElementChild.remove();
      }
      let remaining = 9000;
      let started = Date.now();
      let timer = setTimeout(() => toast.remove(), remaining);
      const pause = () => { clearTimeout(timer); remaining -= Date.now() - started; };
      const resume = () => { started = Date.now(); timer = setTimeout(() => toast.remove(), Math.max(2000, remaining)); };
      toast.addEventListener('mouseenter', pause);
      toast.addEventListener('mouseleave', resume);
      toast.addEventListener('focusin', pause);
      toast.addEventListener('focusout', resume);
    };
    App.showToast = showToast;

    const setBadge = (selector, linkSelector, label, count) => {
      document.querySelectorAll(selector).forEach((badge) => {
        badge.textContent = count > 99 ? '99+' : String(count);
        badge.hidden = count <= 0;
      });
      document.querySelectorAll(linkSelector).forEach((link) => {
        link.setAttribute('aria-label', label + (count > 0 ? ', ' + count + ' unread' : ''));
      });
    };
    const applyCounts = (data) => {
      if (typeof data.unread === 'number') { setBadge('[data-notification-badge]', '[data-notification-toggle]', 'Notifications', data.unread); }
      if (typeof data.unread_dm === 'number') { setBadge('[data-dm-badge]', '[data-dm-link]', 'Messages', data.unread_dm); }
      if (typeof data.chat_unread_total === 'number') { setBadge('[data-chat-badge]', '[data-chat-link]', 'Chat', data.chat_unread_total); }
      if (Array.isArray(data.muted)) { state.muted = new Set(data.muted); }
    };

    const panel = document.getElementById('notification-panel');
    const toggle = document.querySelector('[data-notification-toggle]');
    const list = document.querySelector('[data-notification-list]');
    const renderList = (items) => {
      if (!list) { return; }
      list.innerHTML = '';
      if (!items || !items.length) {
        const empty = document.createElement('li');
        empty.className = 'empty-state';
        empty.textContent = 'No notifications yet.';
        list.appendChild(empty);
        return;
      }
      items.forEach((item) => {
        const li = document.createElement('li');
        li.className = item.is_read ? '' : 'unread';
        const link = document.createElement('a');
        link.href = item.url;
        const title = document.createElement('strong');
        title.textContent = item.title;
        const meta = document.createElement('small');
        meta.textContent = item.type_label + ' · ' + item.created_at + (item.is_read ? '' : ' · unread');
        link.append(title, meta);
        li.appendChild(link);
        if (!item.is_read) {
          const mark = document.createElement('button');
          mark.type = 'button';
          mark.className = 'link-button';
          mark.textContent = 'Mark read';
          mark.setAttribute('aria-label', 'Mark read: ' + item.title);
          mark.addEventListener('click', async () => {
            const data = await App.api('POST', 'public/api/notifications.php', { action: 'mark_read', id: item.id });
            applyCounts(data);
            li.classList.remove('unread');
            mark.remove();
          });
          li.appendChild(mark);
        }
        list.appendChild(li);
      });
    };
    const closePanel = (returnFocus) => {
      if (!panel || panel.hidden) { return; }
      panel.hidden = true;
      toggle.setAttribute('aria-expanded', 'false');
      if (returnFocus) { toggle.focus(); }
    };
    if (toggle && panel) {
      toggle.addEventListener('click', async () => {
        if (!panel.hidden) { closePanel(false); return; }
        panel.hidden = false;
        toggle.setAttribute('aria-expanded', 'true');
        try {
          const data = await App.api('GET', 'public/api/notifications.php', { list: 1 });
          applyCounts(data);
          renderList(data.list);
        } catch (error) { /* banner handles sign-out */ }
      });
      panel.addEventListener('keydown', (event) => { if (event.key === 'Escape') { closePanel(true); } });
      toggle.addEventListener('keydown', (event) => { if (event.key === 'Escape') { closePanel(true); } });
      document.addEventListener('click', (event) => {
        if (!panel.hidden && !panel.contains(event.target) && !toggle.contains(event.target)) { closePanel(false); }
      });
      const markAll = panel.querySelector('[data-notification-mark-all]');
      if (markAll) {
        markAll.addEventListener('click', async () => {
          const data = await App.api('POST', 'public/api/notifications.php', { action: 'mark_all' });
          applyCounts(data);
          list.querySelectorAll('li.unread').forEach((li) => { li.classList.remove('unread'); li.querySelectorAll('button').forEach((b) => b.remove()); });
        });
      }
    }

    // Badges, cursors and toasts from one notifications.php response. With
    // change signals, the leader tab fetches and shares the result, and only
    // the tab chosen by App.changes.toastTab() shows toasts.
    const handleNotifications = (data, showToasts) => {
      applyCounts(data);
      const seen = lastToasted();
      if (showToasts) {
        const fresh = (data.items || []).filter((item) => item.id > seen && !state.muted.has(item.type));
        if (fresh.length > 3) {
          showToast(fresh.length + ' new notifications', fresh.map((item) => item.title).slice(0, 3).join(' · '), (config.baseUrl || '/') + 'public/notifications.php');
        } else {
          fresh.forEach((item) => showToast(item.title, item.body, item.url));
        }
        const viewingChannel = document.body.dataset.chatChannel || '';
        const chatFresh = (data.chat_items || []).filter((item) => item.channel !== viewingChannel);
        if (!state.muted.has('chat') && chatFresh.length) {
          if (chatFresh.length > 2) {
            showToast(chatFresh.length + ' new chat messages', chatFresh.map((item) => item.channel_label).filter((v, i, a) => a.indexOf(v) === i).join(', '), chatFresh[chatFresh.length - 1].url);
          } else {
            chatFresh.forEach((item) => showToast('New in ' + item.channel_label, item.sender + ': ' + item.message, item.url));
          }
        }
      }
      state.since = Math.max(state.since, data.latest_id || 0);
      state.chatSince = Math.max(state.chatSince, data.latest_chat_id || 0);
      if (showToasts) {
        // Another open tab may already have shown these.
        storage.set(toastedKey, Math.max(seen, state.since));
      }
    };

    const changes = App.changes;
    let polling = false;
    const pollNotifications = async () => {
      if (polling || (!changes.enabled && document.visibilityState !== 'visible')) { return; }
      polling = true;
      try {
        const data = await App.api('GET', 'public/api/notifications.php', { since: state.since, chat_since: state.chatSince });
        if (changes.enabled) {
          const toastTab = changes.toastTab();
          changes.post({ type: 'notifications', data, toastTab });
          handleNotifications(data, toastTab === changes.tabId);
        } else {
          handleNotifications(data, true);
        }
      } catch (error) {
        // Signed-out state is handled by App.api.
      } finally {
        polling = false;
      }
    };
    if (changes.enabled) {
      // Only the leader fetches, and only when this user's inbox, one of their
      // chat channels, or everything ("*") changed.
      changes.on((scopes) => {
        if (changes.isLeader && Array.from(scopes).some((scope) => scope === '*' || scope[0] === 'u' || scope.startsWith('c-'))) {
          pollNotifications();
        }
      });
      changes.onMessage('notifications', (message) => handleNotifications(message.data || {}, message.toastTab === changes.tabId));
    } else {
      setInterval(pollNotifications, 15000);
      document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') { pollNotifications(); } });
    }
  }

  /* ---------- Sticky header offset + incident panel tag status ---------- */
  onReady(() => {
    const topbar = document.querySelector('.topbar');
    const setOffset = () => {
      if (topbar) {
        document.documentElement.style.setProperty('--topbar-height', topbar.offsetHeight + 'px');
      }
    };
    setOffset();
    window.addEventListener('resize', setOffset);

    const panel = document.querySelector('.incident-panel');
    const form = panel && panel.closest('.report-workspace') ? panel.closest('.report-workspace').querySelector('form[data-submit-once]') : null;
    if (panel && form) {
      const refresh = () => {
        panel.querySelectorAll('[data-required-position]').forEach((item) => {
          const box = Array.from(form.querySelectorAll('input[name="collaborated_roles[]"]')).find((input) => input.value === item.dataset.requiredPosition);
          const state = item.querySelector('[data-tag-state]');
          const tagged = !!(box && box.checked);
          item.classList.toggle('is-tagged', tagged);
          if (state) {
            state.textContent = tagged ? '✓ Tagged' : (box ? 'Not tagged' : 'Your role');
          }
        });
      };
      form.addEventListener('change', refresh);
      form.addEventListener('sim:restored', refresh);
      refresh();
    }
  });

  /* ---------- Live chat feeds ----------
   * <div data-live-chat data-chat-channel="..." [data-chat-inject-id="N"]>
   * Fetches only messages newer than the last one shown, appends them, and
   * only while the tab is visible: when App.changes reports a post in this
   * feed's scope (data-chat-scope), or every 8s if change signals are off. Used by chat.php and incident pages. */
  const buildChatEntry = (item, isNew) => {
    const entry = document.createElement('article');
    entry.className = 'dispatch-entry ' + item.role_class + (isNew ? ' new-message' : '');
    entry.dataset.messageId = item.id;
    const meta = document.createElement('div');
    meta.className = 'dispatch-meta';
    const time = document.createElement('span');
    time.className = 'dispatch-time';
    time.textContent = item.created_at;
    const pill = document.createElement('span');
    pill.className = 'dispatch-role-pill';
    pill.textContent = item.role_label + ' · ' + item.channel_label;
    meta.append(time, pill);
    const thread = document.createElement('div');
    thread.className = 'dispatch-thread';
    const name = document.createElement('strong');
    const icon = document.createElement('span');
    icon.className = 'role-icon';
    icon.setAttribute('aria-hidden', 'true');
    icon.textContent = item.role_icon;
    name.append(icon, document.createTextNode(item.sender));
    const body = document.createElement('p');
    body.textContent = item.message;
    thread.append(name, body);
    entry.append(meta, thread);
    return entry;
  };
  const initLiveChat = (feed) => {
    const params = { channel: feed.dataset.chatChannel };
    if (feed.dataset.chatInjectId) {
      params.inject_id = feed.dataset.chatInjectId;
    } else {
      document.body.dataset.chatChannel = feed.dataset.chatChannel; // no toasts for the channel being read
    }
    const counter = feed.dataset.chatCount ? document.querySelector(feed.dataset.chatCount) : null;
    const older = feed.dataset.chatOlder ? document.querySelector(feed.dataset.chatOlder) : null;
    const MAX_MESSAGES = 200;
    const ids = () => Array.from(feed.querySelectorAll('[data-message-id]')).map((node) => Number(node.dataset.messageId));
    let lastId = Math.max(0, ...ids());
    const updateCount = () => {
      if (counter) { counter.textContent = 'Messages: ' + feed.querySelectorAll('.dispatch-entry').length; }
    };
    let busy = false;
    const poll = async () => {
      if (busy || document.visibilityState !== 'visible') { return; }
      busy = true;
      try {
        const data = await App.api('GET', 'public/api/chat.php', Object.assign({ after_id: lastId, mark_read: 1 }, params));
        if (data.messages && data.messages.length) {
          const nearBottom = window.innerHeight + window.scrollY >= document.body.scrollHeight - 120;
          const fragment = document.createDocumentFragment();
          data.messages.forEach((item) => {
            if (item.id > lastId) {
              fragment.append(buildChatEntry(item, true));
              lastId = item.id;
            }
          });
          feed.append(fragment);
          feed.querySelectorAll('.empty-state').forEach((node) => node.remove());
          while (feed.querySelectorAll('.dispatch-entry').length > MAX_MESSAGES) {
            feed.querySelector('.dispatch-entry').remove();
          }
          updateCount();
          if (nearBottom && feed.lastElementChild) { feed.lastElementChild.scrollIntoView({ block: 'end' }); }
        }
      } catch (error) {
        // Signed-out and network states are surfaced by App.api.
      } finally {
        busy = false;
      }
    };
    const scope = feed.dataset.chatScope || '';
    if (App.changes.enabled && scope) {
      // Fetch only when this channel or thread has a new post (or on the safety refresh).
      App.changes.on((scopes) => { if (scopes.has('*') || scopes.has(scope)) { poll(); } });
    } else {
      setInterval(poll, 8000);
    }
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') { poll(); } });
    if (older) {
      older.addEventListener('click', async () => {
        older.disabled = true;
        try {
          const data = await App.api('GET', 'public/api/chat.php', Object.assign({ before_id: Math.min(...ids()) }, params));
          const fragment = document.createDocumentFragment();
          data.messages.forEach((item) => fragment.append(buildChatEntry(item, false)));
          feed.prepend(fragment);
          updateCount();
          if (!data.has_more) { older.parentElement.remove(); }
        } finally {
          older.disabled = false;
        }
      });
    }
    updateCount();
  };
  onReady(() => document.querySelectorAll('[data-live-chat]').forEach(initLiveChat));

  /* ---------- "X is editing" presence on the report editor ---------- */
  onReady(() => {
    const note = document.querySelector('[data-edit-presence]');
    if (!note) { return; }
    const reportId = note.dataset.reportId;
    const beat = async () => {
      if (document.visibilityState !== 'visible') { return; }
      try {
        const data = await App.api('POST', 'public/api/report_presence.php', { report_id: reportId });
        const editors = data.editors || [];
        note.hidden = editors.length === 0;
        note.textContent = editors.length
          ? editors.join(', ') + (editors.length === 1 ? ' is' : ' are') + ' also editing this report. If they save first, you will be asked before your save replaces their changes.'
          : '';
      } catch (error) { /* ignore */ }
    };
    beat();
    setInterval(beat, 20000);
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') { beat(); } });
    window.addEventListener('pagehide', () => {
      App.api('POST', 'public/api/report_presence.php', { report_id: reportId, leave: 1 }, { keepalive: true }).catch(() => {});
    });
  });

  /* ---------- Report formatting toolbar + saved notes ---------- */
  const replaceSelection = (textarea, transform) => {
    const { selectionStart: start, selectionEnd: end, value } = textarea;
    const result = transform(value.slice(start, end), value, start, end);
    textarea.setRangeText(result.text, result.start ?? start, result.end ?? end, 'end');
    if (result.select) {
      textarea.setSelectionRange(result.select[0], result.select[1]);
    }
    textarea.focus();
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
  };
  const wrap = (textarea, marker, placeholder) => replaceSelection(textarea, (selected, value, start) => {
    const inner = selected || placeholder;
    return { text: marker + inner + marker, select: [start + marker.length, start + marker.length + inner.length] };
  });
  const prefixLines = (textarea, makePrefix) => replaceSelection(textarea, (selected, value, start, end) => {
    const lineStart = value.lastIndexOf('\n', start - 1) + 1;
    const lineEndIndex = value.indexOf('\n', end);
    const lineEnd = lineEndIndex === -1 ? value.length : lineEndIndex;
    const lines = value.slice(lineStart, lineEnd).split('\n');
    const text = lines.map((line, index) => makePrefix(index) + line.replace(/^\s*([-*•]|\d+[.)]|#{2,3})\s+/, '')).join('\n');
    return { text, start: lineStart, end: lineEnd };
  });
  const initToolbar = (textarea) => {
    if (!textarea.id) { textarea.id = 'format-' + Math.random().toString(36).slice(2); }
    const bar = document.createElement('div');
    bar.className = 'format-toolbar';
    bar.setAttribute('role', 'toolbar');
    bar.setAttribute('aria-label', 'Text formatting');
    bar.setAttribute('aria-controls', textarea.id);
    const buttons = [
      ['B', 'Bold (Ctrl or Command + B)', () => wrap(textarea, '**', 'bold text'), 'format-bold'],
      ['I', 'Italic (Ctrl or Command + I)', () => wrap(textarea, '_', 'italic text'), 'format-italic'],
      ['H', 'Heading', () => prefixLines(textarea, () => '## ')],
      ['• List', 'Bulleted list', () => prefixLines(textarea, () => '- ')],
      ['1. List', 'Numbered list', () => prefixLines(textarea, (index) => (index + 1) + '. ')],
    ];
    buttons.forEach(([label, name, action, className]) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.textContent = label;
      button.setAttribute('aria-label', name);
      button.title = name;
      if (className) { button.classList.add(className); }
      button.addEventListener('click', action);
      bar.appendChild(button);
    });
    textarea.parentNode.insertBefore(bar, textarea);
    textarea.addEventListener('keydown', (event) => {
      if (!(event.ctrlKey || event.metaKey) || event.altKey) { return; }
      const key = event.key.toLowerCase();
      if (key === 'b') { event.preventDefault(); wrap(textarea, '**', 'bold text'); }
      if (key === 'i') { event.preventDefault(); wrap(textarea, '_', 'italic text'); }
    });
  };
  onReady(() => {
    document.querySelectorAll('textarea[data-format-toolbar]').forEach(initToolbar);
    document.querySelectorAll('[data-insert-notes]').forEach((button) => {
      button.addEventListener('click', () => {
        const notes = document.getElementById('saved-notes');
        const target = document.getElementById(button.dataset.insertNotes);
        if (!notes || !target || !notes.value.trim()) { return; }
        replaceSelection(target, () => ({ text: (target.value && !target.value.endsWith('\n') ? '\n\n' : '') + notes.value.trim() + '\n' }));
        App.showToast && App.showToast('Notes inserted into the report', '', '');
      });
    });
  });

  /* ---------- "Show only filled roles" on the collaborator picker ---------- */
  onReady(() => {
    document.querySelectorAll('[data-filled-toggle]').forEach((toggle) => {
      const grid = toggle.closest('form').querySelector('[data-collaborator-grid]');
      if (!grid) { return; }
      const prefKey = 'sim-filled-only';
      const saved = storage.get(prefKey);
      if (saved === false) { toggle.checked = false; }
      const apply = () => {
        grid.querySelectorAll('[data-filled]').forEach((label) => {
          const box = label.querySelector('input');
          label.hidden = toggle.checked && label.dataset.filled === '0' && !(box && box.checked);
        });
      };
      toggle.addEventListener('change', () => { storage.set(prefKey, toggle.checked); apply(); });
      apply();
    });
  });

  // Restored from the back/forward cache: make the form usable again.
  window.addEventListener('pageshow', () => {
    document.querySelectorAll('form[data-submit-once][data-submitting="1"]').forEach(unlockForm);
  });
})();

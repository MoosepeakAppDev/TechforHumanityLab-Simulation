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
      restored = { fields: serverDraft.fields, label: 'Restored your autosaved draft from ' + serverDraft.updated_at + '.' };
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
  document.querySelectorAll('form[data-autosave]').forEach(initAutosave);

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

  // Restored from the back/forward cache: make the form usable again.
  window.addEventListener('pageshow', () => {
    document.querySelectorAll('form[data-submit-once][data-submitting="1"]').forEach(unlockForm);
  });
})();

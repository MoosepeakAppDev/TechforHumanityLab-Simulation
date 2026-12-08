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

  // Restored from the back/forward cache: make the form usable again.
  window.addEventListener('pageshow', () => {
    document.querySelectorAll('form[data-submit-once][data-submitting="1"]').forEach(unlockForm);
  });
})();

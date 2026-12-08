(() => {
  const storageKey = 'iss-theme';

  const preferredTheme = () => {
    try {
      return localStorage.getItem(storageKey) === 'light' ? 'light' : 'dark';
    } catch (error) {
      return 'dark';
    }
  };

  const saveTheme = theme => {
    try {
      localStorage.setItem(storageKey, theme);
    } catch (error) {}
  };

  const applyTheme = theme => {
    const isLight = theme === 'light';
    document.body.classList.toggle('theme-light', isLight);
    document.documentElement.style.colorScheme = isLight ? 'light' : 'dark';
    document.querySelectorAll('.theme-toggle').forEach(button => {
      button.textContent = isLight ? 'Dark Theme' : 'Light Theme';
      button.setAttribute('aria-pressed', isLight ? 'true' : 'false');
    });
  };

  const initTheme = () => {
    applyTheme(preferredTheme());
    document.querySelectorAll('.theme-toggle').forEach(button => {
      if (button.dataset.bound === '1') {
        return;
      }
      button.dataset.bound = '1';
      button.addEventListener('click', () => {
        const nextTheme = document.body.classList.contains('theme-light') ? 'dark' : 'light';
        saveTheme(nextTheme);
        applyTheme(nextTheme);
        const parentMenu = button.closest('details.nav-group');
        if (parentMenu) {
          parentMenu.open = false;
        }
      });
    });
  };

  applyTheme(preferredTheme());

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initTheme);
  } else {
    initTheme();
  }
})();

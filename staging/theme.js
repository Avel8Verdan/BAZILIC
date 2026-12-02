(() => {
  const key = 'bazilic-theme';
  const root = document.documentElement;
  const prefersDark = window.matchMedia('(prefers-color-scheme: dark)');
  const valid = (value) => value === 'light' || value === 'dark';
  let choice;
  try { choice = localStorage.getItem(key); } catch { /* Storage can be disabled. */ }

  const buttons = [];
  function applyTheme() {
    const dark = valid(choice) ? choice === 'dark' : prefersDark.matches;
    root.dataset.theme = dark ? 'dark' : 'light';
    for (const { button, icon } of buttons) {
      button.setAttribute('aria-pressed', String(dark));
      button.title = dark ? 'Включить светлую тему' : 'Включить тёмную тему';
      icon.textContent = dark ? '☾' : '☀';
    }
  }
  applyTheme();
  prefersDark.addEventListener('change', applyTheme);
  window.addEventListener('storage', (event) => {
    if (event.key !== key && event.key !== null) return;
    choice = event.newValue;
    applyTheme();
  });

  document.addEventListener('DOMContentLoaded', () => {
    const header = document.querySelector('.header-actions, .landing-header-inner');
    const footer = document.querySelector('.footer-links, .landing-footer .landing-wrap');
    for (const [container, showLabel] of [[header, false], [footer, true]]) {
      if (!container) continue;
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'theme-toggle';
      button.setAttribute('aria-label', 'Тёмная тема');
      const icon = document.createElement('span');
      icon.setAttribute('aria-hidden', 'true');
      button.append(icon);
      if (showLabel) {
        const label = document.createElement('span');
        label.className = 'theme-toggle-label';
        label.textContent = 'Тёмная тема';
        button.append(label);
      }
      button.addEventListener('click', () => {
        choice = root.dataset.theme === 'dark' ? 'light' : 'dark';
        try { localStorage.setItem(key, choice); } catch { /* Apply the choice for this page. */ }
        applyTheme();
      });
      buttons.push({ button, icon });
      const burger = container.querySelector('.burger-btn');
      container.insertBefore(button, burger);
    }
    applyTheme();
  }, { once: true });
})();

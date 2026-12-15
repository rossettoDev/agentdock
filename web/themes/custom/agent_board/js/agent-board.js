/**
 * @file
 * Collapses the navigation to an icon rail and opens the notification panel.
 */

(function (Drupal, once) {

  Drupal.behaviors.abShell = {
    attach(context) {
      once('ab-shell', '.ab-app', context).forEach((app) => {
        const navButton = app.querySelector('[data-ab-nav-toggle]');
        const railButton = app.querySelector('[data-ab-sidebar-toggle]');
        const sidebar = app.querySelector('#ab-sidebar');
        const narrow = window.matchMedia('(max-width: 768px)');
        const railKey = 'ab-sidebar';
        const storedRail = () => {
          try {
            return window.localStorage.getItem(railKey) === 'collapsed';
          }
          catch (error) {
            return false;
          }
        };
        const syncRail = (collapsed) => {
          if (!railButton) {
            return;
          }
          railButton.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
          const label = railButton.querySelector('[data-ab-sidebar-toggle-label]');
          const next = collapsed ? railButton.getAttribute('data-label-expand') : railButton.getAttribute('data-label-collapse');
          if (label && next) {
            label.textContent = next;
          }
        };
        const applyStoredRail = () => {
          const collapsed = !narrow.matches && storedRail();
          app.classList.toggle('is-sidebar-collapsed', collapsed);
          syncRail(collapsed);
        };
        const collapseForNarrow = () => {
          if (!navButton || !narrow.matches) {
            return;
          }
          app.classList.add('is-nav-collapsed');
          navButton.setAttribute('aria-expanded', 'false');
        };
        applyStoredRail();
        collapseForNarrow();
        if (typeof narrow.addEventListener === 'function') {
          narrow.addEventListener('change', () => {
            collapseForNarrow();
            applyStoredRail();
          });
        }
        window.setTimeout(() => {
          app.classList.add('is-sidebar-ready');
        }, 50);
        if (navButton) {
          navButton.addEventListener('click', () => {
            const collapsed = app.classList.toggle('is-nav-collapsed');
            navButton.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            if (!collapsed && sidebar) {
              const first = sidebar.querySelector('a');
              if (first) {
                first.focus();
              }
            }
            else {
              navButton.focus();
            }
          });
        }
        if (railButton) {
          railButton.addEventListener('click', () => {
            const collapsed = !app.classList.contains('is-sidebar-collapsed');
            app.classList.toggle('is-sidebar-collapsed', collapsed);
            syncRail(collapsed);
            try {
              window.localStorage.setItem(railKey, collapsed ? 'collapsed' : 'expanded');
            }
            catch (error) {
              // The choice still applies for this page when storage is blocked.
            }
          });
        }

        const bell = app.querySelector('[data-ab-bell]');
        const panel = app.querySelector('#ab-context');
        const close = panel ? panel.querySelector('[data-ab-context-close]') : null;
        const closePanel = () => {
          if (!panel || !bell) {
            return;
          }
          panel.hidden = true;
          bell.setAttribute('aria-expanded', 'false');
          bell.focus();
        };
        if (bell && panel) {
          bell.addEventListener('click', () => {
            const opening = panel.hidden;
            panel.hidden = !opening;
            bell.setAttribute('aria-expanded', opening ? 'true' : 'false');
            if (opening && close) {
              close.focus();
            }
            if (!opening) {
              bell.focus();
            }
          });
        }
        if (close) {
          close.addEventListener('click', closePanel);
        }
        if (panel) {
          panel.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
              event.preventDefault();
              closePanel();
            }
          });
        }

        const layout = app.closest('.ab-layout');
        const choices = app.querySelectorAll('[data-ab-layout]');
        const storageKey = 'ab-layout';
        const applyLayout = (mode) => {
          const fluid = mode !== 'boxed';
          if (layout) {
            layout.classList.toggle('is-fluid', fluid);
            layout.classList.toggle('is-boxed', !fluid);
          }
          choices.forEach((choice) => {
            const selected = choice.getAttribute('data-ab-layout') === (fluid ? 'fluid' : 'boxed');
            choice.setAttribute('aria-pressed', selected ? 'true' : 'false');
          });
        };
        let stored = 'fluid';
        try {
          stored = window.localStorage.getItem(storageKey) || 'fluid';
        }
        catch (error) {
          stored = 'fluid';
        }
        applyLayout(stored);
        choices.forEach((choice) => {
          choice.addEventListener('click', () => {
            const mode = choice.getAttribute('data-ab-layout') === 'boxed' ? 'boxed' : 'fluid';
            try {
              window.localStorage.setItem(storageKey, mode);
            }
            catch (error) {
              // The choice still applies for this page when storage is blocked.
            }
            applyLayout(mode);
          });
        });
      });
    },
  };

})(Drupal, once);

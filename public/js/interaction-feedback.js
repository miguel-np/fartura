(function () {
  'use strict';

  function closeMenu(menu, restoreFocus) {
    if (!menu.open) return;
    menu.removeAttribute('open');
    if (restoreFocus) {
      const trigger = menu.querySelector('.account-menu-trigger');
      if (trigger) trigger.focus();
    }
  }

  document.addEventListener('click', function (event) {
    document.querySelectorAll('details.account-menu[open]').forEach(function (menu) {
      if (!menu.contains(event.target)) {
        closeMenu(menu, false);
      }
    });
  });

  document.addEventListener('keydown', function (event) {
    if (event.key !== 'Escape') return;
    document.querySelectorAll('details.account-menu[open]').forEach(function (menu) {
      closeMenu(menu, true);
    });
  });
}());

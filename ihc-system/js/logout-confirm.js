'use strict';

(function () {
  const style = document.createElement('style');
  style.textContent = `
    .logout-confirm-overlay {
      position: fixed;
      inset: 0;
      z-index: 10000;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 20px;
      background: rgba(15, 23, 42, 0.58);
      backdrop-filter: blur(4px);
      opacity: 0;
      visibility: hidden;
      transition: opacity 0.2s ease, visibility 0.2s ease;
    }
    .logout-confirm-overlay.is-visible { opacity: 1; visibility: visible; }
    .logout-confirm-dialog {
      width: 100%;
      max-width: 400px;
      padding: 26px;
      border: 1px solid #e2e8f0;
      border-radius: 14px;
      background: #fff;
      color: #0f172a;
      box-shadow: 0 20px 50px rgba(15, 23, 42, 0.2);
      transform: translateY(8px) scale(0.98);
      transition: transform 0.2s ease;
      font-family: Inter, system-ui, -apple-system, sans-serif;
    }
    .logout-confirm-overlay.is-visible .logout-confirm-dialog { transform: translateY(0) scale(1); }
    .logout-confirm-dialog h2 { margin: 0 0 8px; font-size: 18px; font-weight: 700; }
    .logout-confirm-dialog p { margin: 0; color: #64748b; font-size: 13px; line-height: 1.6; }
    .logout-confirm-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 24px; }
    .logout-confirm-actions button {
      min-height: 38px;
      padding: 0 16px;
      border: 1px solid #e2e8f0;
      border-radius: 7px;
      background: #fff;
      color: #334155;
      font: inherit;
      font-size: 13px;
      font-weight: 600;
      cursor: pointer;
    }
    .logout-confirm-actions button:focus-visible { outline: 3px solid rgba(59, 130, 246, 0.35); outline-offset: 2px; }
    .logout-confirm-actions .logout-confirm-submit { border-color: #0f172a; background: #0f172a; color: #fff; }
    .logout-confirm-actions .logout-confirm-submit:hover { border-color: #1e293b; background: #1e293b; }
    @media (prefers-reduced-motion: reduce) {
      .logout-confirm-overlay, .logout-confirm-dialog { transition: none; }
    }
  `;
  document.head.appendChild(style);

  let modal;
  let resolveConfirmation;
  let returnFocus;

  function closeConfirmation(confirmed) {
    if (!resolveConfirmation) return;
    const resolve = resolveConfirmation;
    resolveConfirmation = null;
    modal.classList.remove('is-visible');
    document.removeEventListener('keydown', onKeyDown, true);
    resolve(confirmed);
    if (returnFocus && returnFocus.isConnected) returnFocus.focus();
    returnFocus = null;
  }

  function onKeyDown(event) {
    if (event.key === 'Escape') {
      event.preventDefault();
      closeConfirmation(false);
    } else if (event.key === 'Enter' && document.activeElement === modal.querySelector('.logout-confirm-submit')) {
      event.preventDefault();
      closeConfirmation(true);
    }
  }

  function createModal() {
    modal = document.createElement('div');
    modal.className = 'logout-confirm-overlay';
    modal.setAttribute('role', 'presentation');

    const dialog = document.createElement('section');
    dialog.className = 'logout-confirm-dialog';
    dialog.setAttribute('role', 'dialog');
    dialog.setAttribute('aria-modal', 'true');
    dialog.setAttribute('aria-labelledby', 'logoutConfirmTitle');
    dialog.setAttribute('aria-describedby', 'logoutConfirmMessage');

    const title = document.createElement('h2');
    title.id = 'logoutConfirmTitle';
    title.textContent = 'Confirm logout';

    const message = document.createElement('p');
    message.id = 'logoutConfirmMessage';
    message.textContent = 'Do you want to log out?';

    const actions = document.createElement('div');
    actions.className = 'logout-confirm-actions';

    const cancelButton = document.createElement('button');
    cancelButton.type = 'button';
    cancelButton.textContent = 'Cancel';
    cancelButton.addEventListener('click', () => closeConfirmation(false));

    const logoutButton = document.createElement('button');
    logoutButton.type = 'button';
    logoutButton.className = 'logout-confirm-submit';
    logoutButton.textContent = 'Log out';
    logoutButton.addEventListener('click', () => closeConfirmation(true));

    actions.append(cancelButton, logoutButton);
    dialog.append(title, message, actions);
    modal.appendChild(dialog);
    modal.addEventListener('click', (event) => {
      if (event.target === modal) closeConfirmation(false);
    });
    document.body.appendChild(modal);
  }

  window.confirmLogout = function () {
    if (resolveConfirmation) return Promise.resolve(false);
    if (!modal) createModal();

    returnFocus = document.activeElement;
    modal.classList.add('is-visible');
    document.addEventListener('keydown', onKeyDown, true);
    const cancelButton = modal.querySelector('.logout-confirm-actions button');
    setTimeout(() => cancelButton.focus(), 0);

    return new Promise((resolve) => {
      resolveConfirmation = resolve;
    });
  };
})();

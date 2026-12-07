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
      padding: 12px;
      background: rgba(2, 6, 23, 0.55);
      backdrop-filter: blur(1px);
      opacity: 0;
      visibility: hidden;
      transition: opacity 0.2s ease, visibility 0.2s ease;
    }
    .logout-confirm-overlay.is-visible { opacity: 1; visibility: visible; }
    .logout-confirm-dialog {
      width: 100%;
      max-width: 240px;
      overflow: hidden;
      border: 1px solid #e2e8f0;
      border-radius: 12px;
      background: #ffffff;
      color: #0f172a;
      box-shadow: 0 8px 24px rgba(15, 23, 42, 0.20);
      transform: translateY(6px) scale(0.98);
      transition: transform 0.2s ease;
      font-family: Inter, system-ui, -apple-system, sans-serif;
    }
    .logout-confirm-overlay.is-visible .logout-confirm-dialog { transform: translateY(0) scale(1); }
    .logout-confirm-content {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      padding: 12px 12px 10px;
      text-align: center;
    }
    .logout-confirm-icon {
      width: 24px;
      height: 24px;
      margin-bottom: 6px;
      color: #fbbf24;
    }
    .logout-confirm-icon svg { width: 24px; height: 24px; }
    .logout-confirm-dialog h2 {
      margin: 0 0 3px;
      font-size: 15px;
      line-height: 1.2;
      font-weight: 800;
      color: #0f172a;
    }
    .logout-confirm-dialog p {
      margin: 0;
      color: #64748b;
      font-size: 11px;
      line-height: 1.3;
    }
    .logout-confirm-actions {
      height: 38px;
      display: grid;
      grid-template-columns: 1fr 1fr;
      border-top: 1px solid #e2e8f0;
    }
    .logout-confirm-actions button {
      min-width: 0;
      border: 0;
      border-radius: 0;
      background: #ffffff;
      color: #0f172a;
      font: inherit;
      font-size: 11px;
      font-weight: 800;
      cursor: pointer;
    }
    .logout-confirm-actions button + button { border-left: 1px solid #e2e8f0; }
    .logout-confirm-actions button:focus-visible {
      position: relative;
      outline: 3px solid rgba(251, 191, 36, 0.45);
      outline-offset: -5px;
    }
    .logout-confirm-actions .logout-confirm-submit { color: #000000; }
    .logout-confirm-actions button:hover { background: #f1f5f9; }
    @media (max-width: 560px) {
      .logout-confirm-dialog { max-width: min(240px, calc(100vw - 24px)); }
    }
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

    const content = document.createElement('div');
    content.className = 'logout-confirm-content';

    const icon = document.createElement('div');
    icon.className = 'logout-confirm-icon';
    icon.setAttribute('aria-hidden', 'true');
    icon.innerHTML = `
      <svg viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg">
        <path d="M24 4.5L39 10.5V22.5C39 33.3 32.8 39.9 24 43.5C15.2 39.9 9 33.3 9 22.5V10.5L24 4.5Z" stroke="currentColor" stroke-width="3.2" stroke-linejoin="round"/>
        <circle cx="24" cy="21" r="6" stroke="currentColor" stroke-width="3"/>
        <path d="M24 27V32" stroke="currentColor" stroke-width="3" stroke-linecap="round"/>
        <circle cx="24" cy="36" r="1.7" fill="currentColor"/>
        <path d="M21.8 21.2C21.8 19.8 22.8 18.8 24.1 18.8C25.5 18.8 26.4 19.7 26.4 21C26.4 22.1 25.8 22.8 24.9 23.4C24.2 23.9 24 24.4 24 25.2" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/>
      </svg>
    `;

    const title = document.createElement('h2');
    title.id = 'logoutConfirmTitle';
    title.textContent = 'Log out?';

    const message = document.createElement('p');
    message.id = 'logoutConfirmMessage';
    message.textContent = 'Are you sure you want to log out?';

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

    content.append(icon, title, message);
    actions.append(cancelButton, logoutButton);
    dialog.append(content, actions);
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

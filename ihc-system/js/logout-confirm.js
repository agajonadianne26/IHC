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
      background: rgba(15, 23, 42, 0.18);
      backdrop-filter: blur(1px);
      opacity: 0;
      visibility: hidden;
      transition: opacity 0.2s ease, visibility 0.2s ease;
    }
    .logout-confirm-overlay.is-visible { opacity: 1; visibility: visible; }
    .logout-confirm-dialog {
      width: 100%;
      max-width: 520px;
      overflow: hidden;
      border: 1.5px solid #dfe3ea;
      border-radius: 24px;
      background: #fff;
      color: #0f172a;
      box-shadow: 0 12px 35px rgba(15, 23, 42, 0.12);
      transform: translateY(8px) scale(0.98);
      transition: transform 0.2s ease;
      font-family: Inter, system-ui, -apple-system, sans-serif;
    }
    .logout-confirm-overlay.is-visible .logout-confirm-dialog { transform: translateY(0) scale(1); }
    .logout-confirm-content {
      min-height: 230px;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      padding: 28px 30px 24px;
      text-align: center;
    }
    .logout-confirm-icon {
      width: 54px;
      height: 54px;
      margin-bottom: 20px;
      color: #6366f1;
    }
    .logout-confirm-icon svg { width: 54px; height: 54px; }
    .logout-confirm-dialog h2 {
      margin: 0 0 10px;
      font-size: 24px;
      line-height: 1.25;
      font-weight: 800;
      color: #111827;
    }
    .logout-confirm-dialog p {
      margin: 0;
      color: #6b7280;
      font-size: 17px;
      line-height: 1.5;
    }
    .logout-confirm-actions {
      height: 72px;
      display: grid;
      grid-template-columns: 1fr 1fr;
      border-top: 1.5px solid #dfe3ea;
    }
    .logout-confirm-actions button {
      min-width: 0;
      border: 0;
      border-radius: 0;
      background: #fff;
      color: #111827;
      font: inherit;
      font-size: 18px;
      font-weight: 800;
      cursor: pointer;
    }
    .logout-confirm-actions button + button { border-left: 1.5px solid #dfe3ea; }
    .logout-confirm-actions button:focus-visible {
      position: relative;
      outline: 3px solid rgba(99, 102, 241, 0.35);
      outline-offset: -5px;
    }
    .logout-confirm-actions .logout-confirm-submit { color: #111827; }
    .logout-confirm-actions button:hover { background: #f8fafc; }
    @media (max-width: 560px) {
      .logout-confirm-dialog { max-width: calc(100vw - 32px); border-radius: 20px; }
      .logout-confirm-content { min-height: 210px; padding: 24px 20px 20px; }
      .logout-confirm-dialog h2 { font-size: 22px; }
      .logout-confirm-dialog p { font-size: 15px; }
      .logout-confirm-actions { height: 68px; }
      .logout-confirm-actions button { font-size: 16px; }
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
    title.textContent = 'Are you sure?';

    const message = document.createElement('p');
    message.id = 'logoutConfirmMessage';
    message.textContent = 'You can always log in later to your account.';

    const actions = document.createElement('div');
    actions.className = 'logout-confirm-actions';

    const cancelButton = document.createElement('button');
    cancelButton.type = 'button';
    cancelButton.textContent = 'No';
    cancelButton.addEventListener('click', () => closeConfirmation(false));

    const logoutButton = document.createElement('button');
    logoutButton.type = 'button';
    logoutButton.className = 'logout-confirm-submit';
    logoutButton.textContent = 'Yes, Logout';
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

document.addEventListener('DOMContentLoaded', () => {

  /* ==========================================
     ORIGIN GUARD (safety net for the same guard in log in.html)
     Login must happen on the XAMPP origin: the lookup API, the session
     (localStorage) and every dashboard redirect assume http://localhost.
  ========================================== */
  const API_BASE = 'http://localhost/IHC/ihc-system';
  if (window.location.origin !== 'http://localhost') {
    window.location.replace(API_BASE + '/log%20in.html' + window.location.search + window.location.hash);
    return;
  }

  /* ==========================================
     AUTHENTICATION — php/api_auth.php verifies ALL roles against MySQL:
       staff  -> ihc.officers (bcrypt password_hash, migration 004)
       client -> ihc.client_accounts (bcrypt, migration 003)
     The PHP session authorizes API requests; localStorage is display state only.
  ========================================== */

  /* ==========================================
     SESSION CHECK — skip login if already authed
  ========================================== */
  const existingUser = localStorage.getItem('IHC_USER');
  if (existingUser) {
    fetch(API_BASE + '/php/api_auth.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify({ action: 'session' })
    }).then(async (res) => {
      const data = await res.json();
      if (!res.ok || !data.success || !data.authenticated || !data.user || !data.csrfToken) {
        throw new Error('No active server session.');
      }
      sessionStorage.setItem('IHC_CSRF_TOKEN', data.csrfToken);
      localStorage.setItem('IHC_USER', JSON.stringify(data.user));
      redirectByRole(data.user.role);
    }).catch(() => {
      localStorage.removeItem('IHC_USER');
      sessionStorage.removeItem('IHC_CSRF_TOKEN');
    });
  }

  /* ==========================================
     DOM ELEMENTS
  ========================================== */
  const loginForm     = document.getElementById('loginForm');
  const emailInput    = document.getElementById('email');
  const passwordInput = document.getElementById('password');
  const togglePassword = document.getElementById('togglePassword');
  const errorMessage  = document.getElementById('errorMessage');
  const loginParams   = new URLSearchParams(window.location.search);
  const requestedRedirect = loginParams.get('redirect');
  const emailFromLink = loginParams.get('email');

  if (emailFromLink) emailInput.value = emailFromLink;

  /* ==========================================
     PASSWORD TOGGLE
  ========================================== */
  togglePassword.addEventListener('click', () => {
    const isPassword = passwordInput.getAttribute('type') === 'password';
    passwordInput.setAttribute('type', isPassword ? 'text' : 'password');
    togglePassword.classList.toggle('fa-eye');
    togglePassword.classList.toggle('fa-eye-slash');
  });

  /* ==========================================
     FORM SUBMISSION
  ========================================== */
  loginForm.addEventListener('submit', async (e) => {
    e.preventDefault();

    const email    = emailInput.value.trim();
    const password = passwordInput.value.trim();

    if (!email || !password) {
      showError('Please fill in all required fields.');
      return;
    }

    const submitBtn = loginForm.querySelector('button[type="submit"]');
    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.textContent = 'Signing in\u2026';
    }

    try {
      // 1) Verify the credentials server-side (single endpoint for admin,
      //    clerk and client). Absolute URL + explicit failure handling: a
      //    network/parse problem must NEVER be reported as bad credentials.
      let authResult = null; // { ok:true, user } | { ok:false, message } | { error:'unreachable' }
      try {
        const res = await fetch(API_BASE + '/php/api_auth.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
          body: JSON.stringify({ email, password })
        });
        const data = await res.json();
        if (data && data.success && data.user && typeof data.csrfToken === 'string') {
          authResult = { ok: true, user: data.user, csrfToken: data.csrfToken };
        } else {
          authResult = {
            ok: false,
            locked: res.status === 429,
            retryAfterSeconds: Number(data && data.retryAfterSeconds) || 0,
            lockedUntilEpoch: Number(data && data.lockedUntilEpoch) || 0,
            serverTimeEpoch: Number(data && data.serverTimeEpoch) || 0,
            message: (data && data.message) || 'Invalid email or password. Please try again.'
          };
        }
      } catch (authErr) {
        console.error('Login request failed:', authErr);
        authResult = { error: 'unreachable' };
      }

      if (authResult.ok) {
        const u = authResult.user;
        sessionStorage.setItem('IHC_CSRF_TOKEN', authResult.csrfToken);
         if (u.mustChangePassword && u.role !== 'client') {
          const newPassword = await window.ihcRequirePasswordChange(email, password);
          if (!newPassword) {
            passwordInput.value = '';
            showError('You must set a new password before you can sign in.');
            return;
          }
          passwordInput.value = newPassword;
          errorMessage.classList.add('hidden');
          setTimeout(() => loginForm.requestSubmit(), 0); // normal sign-in with the new password
          return;
        }
        const session = {
          role: u.role,
          name: u.name,
          email: u.email || email,
          avatar: u.avatar || email.charAt(0).toUpperCase()
        };
        if (u.officerId != null) session.officerId = u.officerId;
        if (u.contractId != null) session.contractId = Number(u.contractId);
        localStorage.setItem('IHC_USER', JSON.stringify(session));
        errorMessage.classList.add('hidden');
        redirectByRole(u.role);
        return;
      }

      if (authResult.locked) {
        startLoginLockout(
          authResult.retryAfterSeconds || 0,
          authResult.lockedUntilEpoch || 0,
          authResult.serverTimeEpoch || 0
        );
        return;
      }

      // 2) The server did not grant access (or was unreachable): try the
      //    localStorage demo seeds so advertised demo client credentials
      //    keep working offline / in demo mode. This does not create an API
      //    session, so protected server data remains inaccessible.
      const demoClient = window.portalStore && portalStore.findClientByLogin(email, password);
      if (demoClient) {
        sessionStorage.removeItem('IHC_CSRF_TOKEN');
        const initials = demoClient.name.split(' ').map(w => w.charAt(0)).join('').slice(0, 2).toUpperCase();
        localStorage.setItem('IHC_USER', JSON.stringify({
          role: portalStore.CLIENT_ROLE,
          name: demoClient.name,
          email: demoClient.email,
          contractId: Number(demoClient.contractId),
          avatar: initials
        }));
        errorMessage.classList.add('hidden');
        redirectByRole(portalStore.CLIENT_ROLE);
        return;
      }

      if (authResult.error === 'unreachable') {
        showError('Could not reach the login server at ' + API_BASE + '. Make sure XAMPP Apache is running, then try again.');
        return;
      }
      showError(authResult.message || 'Invalid email or password. Please try again.');
    } finally {
      if (submitBtn && !loginLockoutTimer) {
        submitBtn.disabled = false;
        submitBtn.textContent = 'Sign In';
      }
    }
  });

  /* ==========================================
     ROLE-BASED REDIRECT
  ========================================== */
  function redirectByRole(role) {
    if (role === 'client' && requestedRedirect === 'client-dashboard') {
      window.location.href = 'html/client-dashboard.html';
      return;
    }

    switch (role) {
      case 'admin':
        window.location.href = 'html/admin-dashboard.html';
        break;
      case 'inventory_admin':
        // Property Inventory management lives under the admin section. The
        // admin dashboard scopes the UI down to the Property Inventory view
        // for this role (see applyRoleScope in admin-dashboard.html).
        window.location.href = 'html/admin-dashboard.html';
        break;
      case 'clerk':
        window.location.href = 'html/clerk-dashboard.html';
        break;
      case 'client':
        window.location.href = 'html/client-dashboard.html';
        break;
      default:
        window.location.href = 'html/admin-dashboard.html';
    }
  }

  /* ==========================================
     ERROR DISPLAY
  ========================================== */
  function showError(message) {
    errorMessage.textContent = message;
    errorMessage.classList.remove('hidden');
  }

  /* ==========================================
     LOGIN LOCKOUT HANDLING
  ========================================== */
  let loginLockoutTimer = null;

  function formatLockoutTime(seconds) {
    const safeSeconds = Math.max(0, Math.ceil(seconds));
    const minutes = Math.floor(safeSeconds / 60);
    const remainder = safeSeconds % 60;
    return String(minutes).padStart(2, '0') + ':' + String(remainder).padStart(2, '0');
  }

  function startLoginLockout(seconds, lockedUntilEpoch, serverTimeEpoch) {
    if (loginLockoutTimer) clearInterval(loginLockoutTimer);

    const submitBtn = loginForm.querySelector('button[type="submit"]');
    submitBtn.disabled = true;

    // Use the server timestamp to avoid depending on or trusting the device clock.
    // The offset preserves the exact server expiration after a page refresh.
    const serverOffsetMs = serverTimeEpoch ? (Date.now() - serverTimeEpoch * 1000) : 0;
    const unlockAtMs = lockedUntilEpoch
      ? lockedUntilEpoch * 1000 - serverOffsetMs
      : Date.now() + Math.max(1, Math.ceil(seconds)) * 1000;

    const update = () => {
      const remaining = Math.max(0, Math.ceil((unlockAtMs - Date.now()) / 1000));

      if (remaining === 0) {
        clearInterval(loginLockoutTimer);
        loginLockoutTimer = null;
        submitBtn.disabled = false;
        submitBtn.textContent = 'Sign In';
        errorMessage.classList.add('hidden');
        return;
      }

      showError('Too many failed attempts. Try again in ' + formatLockoutTime(remaining) + '.');
    };

    update();
    loginLockoutTimer = setInterval(update, 1000);
  }

  async function checkExistingIpLockout() {
    try {
      const res = await fetch(API_BASE + '/php/api_auth.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ action: 'lockout_status' })
      });
      const data = await res.json();
      if (data && data.locked) {
        startLoginLockout(
          Number(data.retryAfterSeconds) || 0,
          Number(data.lockedUntilEpoch) || 0,
          Number(data.serverTimeEpoch) || 0
        );
      }
    } catch (e) {
      // The normal login submission will still enforce the server-side protection.
    }
  }

  checkExistingIpLockout();
});

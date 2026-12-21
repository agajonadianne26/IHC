'use strict';

(function () {
  const nativeFetch = window.fetch.bind(window);
  let csrfBootstrap;
  let nodeTokenPromise;
  let nodeTokenExpiresAt = 0;

  async function getCsrfToken() {
    const storedToken = sessionStorage.getItem('IHC_CSRF_TOKEN');
    if (storedToken) return storedToken;

    if (!csrfBootstrap) {
      csrfBootstrap = nativeFetch('/IHC/ihc-system/php/api_auth.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ action: 'session' })
      }).then(async response => {
        if (response.status === 401) {
          csrfBootstrap = null;
          return null;
        }
        if (!response.ok) throw new Error('Could not restore the security token for this session.');

        const result = await response.json();
        if (typeof result.csrfToken !== 'string' || result.csrfToken === '') {
          throw new Error('The server did not return a security token for this session.');
        }
        sessionStorage.setItem('IHC_CSRF_TOKEN', result.csrfToken);
        return result.csrfToken;
      }).catch(error => {
        csrfBootstrap = null;
        throw error;
      });
    }

    return csrfBootstrap;
  }

  async function getNodeToken() {
    if (nodeTokenPromise && nodeTokenExpiresAt > Math.floor(Date.now() / 1000) + 15) {
      return nodeTokenPromise;
    }
    nodeTokenPromise = (async () => {
      const csrfToken = await getCsrfToken();
      if (!csrfToken) throw new Error('Sign in to use the reminder service.');
      const response = await nativeFetch('/IHC/ihc-system/php/api_node_token.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-IHC-CSRF': csrfToken }
      });
      const result = await response.json();
      if (!response.ok || !result.success || !result.token) {
        throw new Error(result.message || 'Could not authenticate with the reminder service.');
      }
      nodeTokenExpiresAt = Number(result.expiresAt) || 0;
      return result.token;
    })().catch(error => {
      nodeTokenPromise = null;
      nodeTokenExpiresAt = 0;
      throw error;
    });
    return nodeTokenPromise;
  }

  window.fetch = async function (input, init) {
    const requestInit = init || {};
    let url;
    try {
      url = new URL(input instanceof Request ? input.url : input, window.location.href);
    } catch {
      return nativeFetch(input, requestInit);
    }

    const method = String(requestInit.method || (input instanceof Request ? input.method : 'GET')).toUpperCase();
    if (url.port === '3000' && ['localhost', '127.0.0.1'].includes(url.hostname)) {
      const headers = new Headers(requestInit.headers || (input instanceof Request ? input.headers : undefined));
      headers.set('Authorization', 'Bearer ' + await getNodeToken());
      return nativeFetch(input, Object.assign({}, requestInit, { headers }));
    }

    if (url.origin === window.location.origin && !['GET', 'HEAD', 'OPTIONS'].includes(method)) {
      const csrfToken = await getCsrfToken();
      if (csrfToken) {
        const headers = new Headers(requestInit.headers || (input instanceof Request ? input.headers : undefined));
        headers.set('X-IHC-CSRF', csrfToken);
        return nativeFetch(input, Object.assign({}, requestInit, { headers }));
      }
    }

    return nativeFetch(input, requestInit);
  };

  window.ihcLogout = async function () {
    const response = await fetch('/IHC/ihc-system/php/api_auth.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify({ action: 'logout' })
    });
    const result = await response.json();
    if (!response.ok && response.status !== 401) {
      throw new Error(result.message || 'Could not end the server session.');
    }

    localStorage.removeItem('IHC_USER');
    sessionStorage.removeItem('IHC_CSRF_TOKEN');
    window.location.replace('/IHC/ihc-system/log%20in.html');
  };
})();

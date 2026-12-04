(() => {
    'use strict';

    const config = window.RSUAuthSessionConfig || {};
    if (!config.heartbeatUrl || !config.loginUrl) return;

    const heartbeatInterval = Number(config.heartbeatInterval) || 5 * 60 * 1000;
    const activityWindow = Number(config.activityWindow) || 10 * 60 * 1000;
    let lastActivityAt = Date.now();
    let heartbeatRunning = false;
    let redirecting = false;

    function isAdminRequest(url) {
        try {
            const target = new URL(url, window.location.href);
            return target.origin === window.location.origin
                && (/^\/admin(?:\/|$)/.test(target.pathname));
        } catch (error) {
            return false;
        }
    }

    function redirectToLogin() {
        if (redirecting) return;

        const login = new URL(config.loginUrl, window.location.origin);
        if (window.location.pathname === login.pathname) return;

        redirecting = true;
        login.searchParams.set('expired', '1');
        window.location.replace(login.toString());
    }

    // Fetch usa cookies de la misma procedencia y gestiona de forma uniforme el 401.
    if (typeof window.fetch === 'function') {
        const nativeFetch = window.fetch.bind(window);

        window.fetch = function (input, init) {
            const requestUrl = input instanceof Request ? input.url : String(input);
            const credentials = init && init.credentials
                ? init.credentials
                : (input instanceof Request ? input.credentials : 'same-origin');

            return nativeFetch(input, {
                ...(init || {}),
                credentials
            }).then((response) => {
                if (response.status === 401 && isAdminRequest(requestUrl)) {
                    redirectToLogin();
                }

                return response;
            });
        };
    }

    // Cubre peticiones realizadas mediante jQuery, Axios y XMLHttpRequest.
    const xhrPrototype = window.XMLHttpRequest && window.XMLHttpRequest.prototype;
    if (xhrPrototype) {
        const originalOpen = xhrPrototype.open;
        const originalSend = xhrPrototype.send;
        const requestUrls = new WeakMap();

        xhrPrototype.open = function (method, url) {
            requestUrls.set(this, url);
            return originalOpen.apply(this, arguments);
        };

        xhrPrototype.send = function () {
            this.addEventListener('loadend', () => {
                const url = this.responseURL || requestUrls.get(this);
                if (this.status === 401 && isAdminRequest(url)) {
                    redirectToLogin();
                }
            }, { once: true });

            return originalSend.apply(this, arguments);
        };
    }

    function markActivity() {
        lastActivityAt = Date.now();
    }

    ['pointerdown', 'keydown', 'input', 'touchstart', 'wheel'].forEach((eventName) => {
        document.addEventListener(eventName, markActivity, { passive: true });
    });

    async function refreshSession() {
        if (
            heartbeatRunning
            || document.visibilityState === 'hidden'
            || Date.now() - lastActivityAt > activityWindow
        ) {
            return;
        }

        heartbeatRunning = true;

        try {
            const response = await window.fetch(config.heartbeatUrl, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });

            if (response.status === 401) {
                redirectToLogin();
            }
        } catch (error) {
            // Un fallo de red temporal no debe cerrar la sesión del usuario.
        } finally {
            heartbeatRunning = false;
        }
    }

    window.setInterval(refreshSession, heartbeatInterval);
})();

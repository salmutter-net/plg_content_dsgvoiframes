/**
 * DSGVO iFrames: consent placeholders, consent withdrawal and the consent list.
 *
 * Placeholder markup (rendered by the plugin):
 * <div class="dsgvo-iframe" data-dsgvo-host="example.com" [data-dsgvo-revoke]>
 *   ... <input class="dsgvo-iframe-remember"> <button class="dsgvo-iframe-load">
 *   <template><iframe ...original attributes...></iframe></template>
 * </div>
 *
 * Consent list ({dsgvoiframe=consents}): <div data-dsgvo-consents></div>
 *
 * Remembered consents are stored per host in the cookie "dsgvoIframe-<host>", the value is
 * the consent time (unix seconds). Cookies from versions before 0.8 have the value "true".
 *
 * Public API for cookie banners and other scripts:
 *   window.DsgvoIframes.list()       -> [{ host: 'youtube.com', since: Date|null }]
 *   window.DsgvoIframes.grant(host)  remember consent and load the host's iframes on the page
 *   window.DsgvoIframes.revoke(host) withdraw consent and put the placeholders back
 *   window.DsgvoIframes.revokeAll()
 * Every change fires a "dsgvoiframes:change" event on document, detail: { host, consent }.
 */
(() => {
    'use strict';

    const COOKIE_PREFIX = 'dsgvoIframe-';
    const COOKIE_MAX_AGE = 31536000; // one year

    // Fallbacks in case the language strings are missing (e.g. outdated template overrides).
    const FALLBACK = {
        REVOKE_NOTICE: 'Inhalte von %s werden immer geladen.',
        REVOKE: 'Widerrufen',
        CONSENTS_LIST_LABEL: 'Gespeicherte Einwilligungen',
        CONSENTS_EMPTY: 'Sie haben keine Einwilligungen zum Laden externer Inhalte gespeichert.',
        CONSENTS_SINCE: 'seit %s',
        CONSENTS_DATE_UNKNOWN: 'Datum unbekannt',
        CONSENTS_REVOKE_HOST: 'Einwilligung für %s widerrufen',
        CONSENTS_REVOKE_ALL: 'Alle widerrufen',
        CONSENTS_REVOKED: 'Ihre Einwilligung für %s wurde widerrufen.',
        CONSENTS_REVOKED_ALL: 'Alle Einwilligungen wurden widerrufen.',
        CONSENTS_NOTE: 'Cookies, die externe Anbieter beim Laden ihrer Inhalte bereits gesetzt haben, können wir nicht löschen. Sie können diese in den Einstellungen Ihres Browsers entfernen.',
    };

    const t = (key, ...args) => {
        const fullKey = `PLG_CONTENT_DSGVOIFRAMES_${key}`;
        let text = window.Joomla?.Text?._(fullKey, FALLBACK[key]) ?? FALLBACK[key];
        if (text === fullKey) {
            text = FALLBACK[key];
        }
        args.forEach((arg) => {
            text = text.replace('%s', arg);
        });
        return text;
    };

    /* ---------------------------------------------------------------- cookies */

    const readConsents = () => {
        const consents = new Map();
        document.cookie.split(/;\s*/).forEach((cookie) => {
            if (!cookie.startsWith(COOKIE_PREFIX)) {
                return;
            }
            const separator = cookie.indexOf('=');
            const host = cookie.slice(COOKIE_PREFIX.length, separator);
            const value = cookie.slice(separator + 1);
            if (separator > 0 && host && value) {
                consents.set(host, value);
            }
        });
        return consents;
    };

    const hasConsent = (host) => readConsents().has(host);

    const consentDate = (value) => (/^\d+$/.test(value) ? new Date(Number(value) * 1000) : null);

    const writeCookie = (host, value, maxAge) => {
        const secure = window.location.protocol === 'https:' ? '; Secure' : '';
        document.cookie = `${COOKIE_PREFIX}${host}=${value}; path=/; max-age=${maxAge}; SameSite=Lax${secure}`;
    };

    const emitChange = (host, consent) => {
        document.dispatchEvent(new CustomEvent('dsgvoiframes:change', { detail: { host, consent } }));
    };

    /* ----------------------------------------------------------- placeholders */

    // Loaded iframes, so a withdrawal can put their placeholders back: { host, wrapper, nodes }
    const loaded = [];

    const placeholdersFor = (host) => [...document.querySelectorAll('.dsgvo-iframe')]
        .filter((wrapper) => wrapper.dataset.dsgvoHost === host);

    const toCssLength = (value) => {
        const trimmed = (value || '').trim();
        return /^\d+(\.\d+)?$/.test(trimmed) ? `${trimmed}px` : trimmed;
    };

    // Give the placeholder the size the iframe will have, so the page doesn't jump on load.
    const sizePlaceholder = (wrapper) => {
        const iframe = wrapper.querySelector('template')?.content.querySelector('iframe');
        if (!iframe) {
            return;
        }
        const width = (iframe.getAttribute('width') || '').trim();
        const height = (iframe.getAttribute('height') || '').trim();

        wrapper.style.width = toCssLength(width) || '100%';

        if (/^\d+$/.test(width) && /^\d+$/.test(height) && Number(height) > 0) {
            wrapper.style.aspectRatio = `${width} / ${height}`;
        } else if (height && !height.includes('%')) {
            wrapper.style.aspectRatio = 'auto';
            wrapper.style.minHeight = toCssLength(height);
        }
    };

    const buildRevokeNotice = (host) => {
        const notice = document.createElement('p');
        notice.className = 'dsgvo-iframe-revoke';
        notice.append(`${t('REVOKE_NOTICE', host)} `);

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'dsgvo-iframe-revoke-button';
        button.textContent = t('REVOKE');
        button.setAttribute('aria-label', t('CONSENTS_REVOKE_HOST', host));
        button.addEventListener('click', () => revoke(host, { focus: true }));
        notice.append(button);

        return notice;
    };

    // Templates often wrap iframes in a box of exactly the iframe's size (fixed-height map
    // containers, Bootstrap .ratio, "responsive embed" wrappers), which would clip or overlay
    // a line placed right after the iframe. Place it after wrappers that contain only the iframe.
    const placeNotice = (iframe, notice) => {
        let anchor = iframe;
        for (let level = 0; level < 3; level += 1) {
            const parent = anchor.parentElement;
            if (!parent || parent.children.length !== 1
                || parent.matches('body, main, article, section, li, td, [itemprop="articleBody"]')) {
                break;
            }
            anchor = parent;
        }
        anchor.after(notice);

        // Follow a block centred with auto margins (e.g. a map box narrower than the column).
        const style = window.getComputedStyle(anchor);
        const left = parseFloat(style.marginLeft);
        const right = parseFloat(style.marginRight);
        if (style.display !== 'inline' && left > 0 && Math.abs(left - right) < 2) {
            notice.classList.add('dsgvo-iframe-revoke--center');
        }
    };

    const load = (wrapper, { focus = false, remembered = false } = {}) => {
        const template = wrapper.querySelector('template');
        if (!template || !wrapper.isConnected) {
            return;
        }
        const host = wrapper.dataset.dsgvoHost;
        const content = template.content.cloneNode(true);
        const iframe = content.querySelector('iframe');
        const nodes = [...content.childNodes];

        wrapper.replaceWith(content);

        if (iframe && remembered && wrapper.hasAttribute('data-dsgvo-revoke')) {
            const notice = buildRevokeNotice(host);
            placeNotice(iframe, notice);
            nodes.push(notice);
        }

        loaded.push({ host, wrapper, nodes });

        if (focus && iframe) {
            iframe.focus();
        }
    };

    // Put the placeholders of a host back in place of its loaded iframes.
    const restore = (host, focus) => {
        let firstWrapper = null;
        for (let i = loaded.length - 1; i >= 0; i -= 1) {
            const entry = loaded[i];
            if (entry.host !== host) {
                continue;
            }
            loaded.splice(i, 1);
            const anchor = entry.nodes.find((node) => node.isConnected);
            if (!anchor) {
                continue;
            }
            anchor.before(entry.wrapper);
            entry.nodes.forEach((node) => node.remove());
            const checkbox = entry.wrapper.querySelector('.dsgvo-iframe-remember');
            if (checkbox) {
                checkbox.checked = false;
            }
            firstWrapper = entry.wrapper;
        }
        if (focus && firstWrapper) {
            firstWrapper.querySelector('.dsgvo-iframe-load')?.focus();
        }
    };

    /* ------------------------------------------------------------ consent API */

    const grant = (host) => {
        if (!host) {
            return;
        }
        writeCookie(host, Math.floor(Date.now() / 1000), COOKIE_MAX_AGE);
        placeholdersFor(host).forEach((wrapper) => load(wrapper, { remembered: true }));
        emitChange(host, true);
    };

    function revoke(host, { focus = false } = {}) {
        if (!host) {
            return;
        }
        writeCookie(host, '', 0);
        restore(host, focus);
        emitChange(host, false);
    }

    const revokeAll = () => {
        readConsents().forEach((value, host) => revoke(host));
    };

    const list = () => [...readConsents()].map(([host, value]) => ({ host, since: consentDate(value) }));

    window.DsgvoIframes = Object.freeze({ list, grant, revoke, revokeAll });

    /* ------------------------------------------------------------ consent list */

    const formatDate = (date) => date.toLocaleDateString(document.documentElement.lang || undefined, {
        year: 'numeric', month: '2-digit', day: '2-digit',
    });

    const renderConsentList = (manager) => {
        const container = manager.querySelector('.dsgvo-iframe-consents-content');
        const consents = list().sort((a, b) => a.host.localeCompare(b.host));
        container.replaceChildren();

        if (!consents.length) {
            const empty = document.createElement('p');
            empty.className = 'dsgvo-iframe-consents-empty';
            empty.textContent = t('CONSENTS_EMPTY');
            container.append(empty);
            return;
        }

        const ul = document.createElement('ul');
        ul.className = 'dsgvo-iframe-consents-list';
        ul.setAttribute('aria-label', t('CONSENTS_LIST_LABEL'));

        consents.forEach(({ host, since }) => {
            const li = document.createElement('li');

            const hostEl = document.createElement('span');
            hostEl.className = 'dsgvo-iframe-consents-host';
            hostEl.textContent = host;

            const dateEl = document.createElement('span');
            dateEl.className = 'dsgvo-iframe-consents-date';
            dateEl.textContent = since ? t('CONSENTS_SINCE', formatDate(since)) : t('CONSENTS_DATE_UNKNOWN');

            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'dsgvo-iframe-button';
            button.textContent = t('REVOKE');
            button.setAttribute('aria-label', t('CONSENTS_REVOKE_HOST', host));
            button.addEventListener('click', () => {
                revoke(host);
                manager.querySelector('.dsgvo-iframe-consents-status').textContent = t('CONSENTS_REVOKED', host);
                manager.focus();
            });

            li.append(hostEl, dateEl, button);
            ul.append(li);
        });
        container.append(ul);

        if (consents.length > 1) {
            const all = document.createElement('button');
            all.type = 'button';
            all.className = 'dsgvo-iframe-button dsgvo-iframe-consents-revoke-all';
            all.textContent = t('CONSENTS_REVOKE_ALL');
            all.addEventListener('click', () => {
                revokeAll();
                manager.querySelector('.dsgvo-iframe-consents-status').textContent = t('CONSENTS_REVOKED_ALL');
                manager.focus();
            });
            container.append(all);
        }
    };

    const initConsentList = (manager) => {
        manager.querySelector('noscript')?.remove();
        manager.tabIndex = -1;

        const content = document.createElement('div');
        content.className = 'dsgvo-iframe-consents-content';

        const status = document.createElement('p');
        status.className = 'dsgvo-iframe-consents-status';
        status.setAttribute('role', 'status');

        manager.append(content, status);

        const note = document.createElement('p');
        note.className = 'dsgvo-iframe-consents-note';
        note.textContent = t('CONSENTS_NOTE');
        manager.append(note);

        renderConsentList(manager);
    };

    /* ------------------------------------------------------------------- init */

    const init = () => {
        document.querySelectorAll('.dsgvo-iframe').forEach((wrapper) => {
            const host = wrapper.dataset.dsgvoHost;

            // Set up every placeholder, also those loaded right away: a withdrawal puts them back.
            sizePlaceholder(wrapper);

            wrapper.querySelector('.dsgvo-iframe-load')?.addEventListener('click', () => {
                if (wrapper.querySelector('.dsgvo-iframe-remember')?.checked) {
                    // Load this one first so it receives focus, grant() loads the host's other iframes.
                    load(wrapper, { focus: true, remembered: true });
                    grant(host);
                } else {
                    load(wrapper, { focus: true });
                }
            });

            if (hasConsent(host)) {
                load(wrapper, { remembered: true });
            }
        });

        const managers = document.querySelectorAll('[data-dsgvo-consents]');
        managers.forEach(initConsentList);
        document.addEventListener('dsgvoiframes:change', () => managers.forEach(renderConsentList));
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

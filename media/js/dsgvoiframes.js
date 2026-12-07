/**
 * DSGVO iFrames: swaps consent placeholders for the original iframes.
 *
 * Markup (rendered by the plugin):
 * <div class="dsgvo-iframe" data-dsgvo-host="example.com">
 *   ... <input class="dsgvo-iframe-remember"> <button class="dsgvo-iframe-load">
 *   <template><iframe ...original attributes...></iframe></template>
 * </div>
 */
(() => {
    'use strict';

    const COOKIE_PREFIX = 'dsgvoIframe-';
    const COOKIE_MAX_AGE = 31536000; // one year

    const hasConsent = (host) => document.cookie.split(/;\s*/).includes(`${COOKIE_PREFIX}${host}=true`);

    const rememberConsent = (host) => {
        const secure = window.location.protocol === 'https:' ? '; Secure' : '';
        document.cookie = `${COOKIE_PREFIX}${host}=true; path=/; max-age=${COOKIE_MAX_AGE}; SameSite=Lax${secure}`;
    };

    const toCssLength = (value) => {
        const trimmed = (value || '').trim();
        return /^\d+(\.\d+)?$/.test(trimmed) ? `${trimmed}px` : trimmed;
    };

    // Give the placeholder the size the iframe will have, so the page doesn't jump on load.
    const sizePlaceholder = (wrapper, iframe) => {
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

    const load = (wrapper, focus) => {
        const template = wrapper.querySelector('template');
        if (!template) {
            return;
        }
        const content = template.content.cloneNode(true);
        const iframe = content.querySelector('iframe');
        wrapper.replaceWith(content);
        if (focus && iframe) {
            iframe.focus();
        }
    };

    const init = () => {
        document.querySelectorAll('.dsgvo-iframe').forEach((wrapper) => {
            const host = wrapper.dataset.dsgvoHost;

            if (hasConsent(host)) {
                load(wrapper, false);
                return;
            }

            const iframe = wrapper.querySelector('template')?.content.querySelector('iframe');
            if (iframe) {
                sizePlaceholder(wrapper, iframe);
            }

            wrapper.querySelector('.dsgvo-iframe-load')?.addEventListener('click', () => {
                if (wrapper.querySelector('.dsgvo-iframe-remember')?.checked) {
                    rememberConsent(host);
                    // Consent covers the host, so load its other iframes on this page as well.
                    document.querySelectorAll('.dsgvo-iframe').forEach((other) => {
                        if (other !== wrapper && other.dataset.dsgvoHost === host) {
                            load(other, false);
                        }
                    });
                }
                load(wrapper, true);
            });
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

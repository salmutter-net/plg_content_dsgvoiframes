# DSGVO iFrames

DSGVO iFrames is a Joomla! content plugin that makes embedded iframes GDPR (DSGVO) compliant: iframes from external domains (YouTube, Google Maps, Vimeo, …) are replaced with a placeholder and only loaded after the visitor's consent. Compatible with Joomla! 4.4+, 5.x and 6.x (PHP 8.1+).

The same documentation is available in the Joomla! backend: **System → Plugins → Content - DSGVO iFrames → tab "Documentation"**.

## How it works

- Every iframe from an **external domain** in articles (and all other content processed by content plugins) is replaced with a placeholder. Only when visitors click "Inhalte von … laden" is the original iframe loaded and a connection to the external provider made.
- If visitors also tick "immer laden?", the consent for that domain is stored in a cookie for one year, and all iframes of that domain load immediately from then on. Without the tick, consent only applies to the current page view.
- Iframes from your own domain and relative URLs are left unchanged.
- Width, height and all attributes of the original iframe are kept.

## Settings

| Setting | Description |
|---|---|
| **Privacy Policy** | Menu item of the privacy policy. Every placeholder then links to it ("Mehr dazu in unserer Datenschutzerklärung."). |
| **Withdrawal Link Below Iframes** | Default: off. Shows "Inhalte von … werden immer geladen. Widerrufen" below iframes loaded because of a saved consent. Clicking it withdraws the consent and restores the placeholder. |

## For editors: shortcodes

Iframes are inserted as usual, e.g. by pasting YouTube's embed code into the editor. Two shortcodes can be typed directly into the article text:

| Shortcode | Effect |
|---|---|
| `{dsgvoiframe=consents}` | Shows the list of saved consents with their date and "Widerrufen" buttons. Belongs in the privacy policy. |
| `{dsgvoiframe=off}` | Disables the plugin for this one article: all iframes load immediately without consent. Only use it if there is another legal basis. |

## Setting up consent withdrawal (GDPR Art. 7(3))

Withdrawing a saved consent must be as easy as giving it. Recommended setup:

1. Add a section about external content to the privacy policy and put `{dsgvoiframe=consents}` there. Visitors see all saved consents and can withdraw them one by one or all at once.
2. In the plugin settings, select the privacy policy's menu item under **Privacy Policy**. Every placeholder then links to it.
3. Optionally enable **Withdrawal Link Below Iframes**.

Withdrawing deletes the consent cookie and immediately restores the placeholder on the current page. Cookies set by the external provider itself cannot be deleted by the plugin (browser security rules); the consent list tells visitors so.

## Customising the design

Placeholder and consent list use the template's font and text colour and adapt to light and dark templates. Colours, borders and buttons can be adjusted with CSS custom properties, set anywhere up the tree, e.g. in the template's `user.css`:

```css
:root {
    --dsgvo-iframe-bg: #f5f5f5;
    --dsgvo-iframe-radius: 0;
    --dsgvo-iframe-button-bg: var(--cassiopeia-color-primary);
    --dsgvo-iframe-button-bg-hover: var(--cassiopeia-color-hover);
    --dsgvo-iframe-button-color: #fff;
    --dsgvo-iframe-button-border: var(--cassiopeia-color-primary);
}
```

Available variables (all prefixed with `--dsgvo-iframe-`): `color`, `bg`, `border`, `radius`, `padding`, `gap`, `font-size`, `text-max-width`, `icon-size`, `icon-filter`, `button-bg`, `button-bg-hover`, `button-color`, `button-border`, `button-radius`, `focus`.

On dark templates, `--dsgvo-iframe-icon-filter: invert(1);` makes the monochrome icons (X, default icon) visible.

## For developers: connecting a cookie banner

On pages with a placeholder or the consent list, the plugin provides `window.DsgvoIframes`:

```js
DsgvoIframes.list();               // [{ host: 'youtube.com', since: Date | null }]
DsgvoIframes.grant('youtube.com'); // save consent and load that domain's iframes
DsgvoIframes.revoke('youtube.com');
DsgvoIframes.revokeAll();

document.addEventListener('dsgvoiframes:change', (event) => {
    console.log(event.detail); // { host: 'youtube.com', consent: true | false }
});
```

Consents are stored per domain in the cookie `dsgvoIframe-<domain>` (value: time of consent as Unix timestamp, `true` for consents given before 0.8; lifetime one year; `SameSite=Lax`, `Secure` on https).

## Languages

German (de-DE) and English (en-GB). Language overrides work as usual (**System → Language Overrides**, prefix `PLG_CONTENT_DSGVOIFRAMES_`).

## Updates

The plugin supports Joomla!'s extension update system through `update.xml`. Create a GitHub release using the tag matching the manifest version, for example `v0.8.0`, to publish an update.

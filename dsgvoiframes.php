<?php
/**
 * @package     Joomla.Plugin
 * @subpackage  Content.dsgvoiframes
 *
 * @copyright   (C) 2022 salmutter.net
 * @license      Commercial Plugin
 */
defined( '_JEXEC' ) or die;

use Joomla\CMS\Event\Content\ContentPrepareEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Associations;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;

class PlgContentDsgvoiframes extends CMSPlugin implements SubscriberInterface {

    /**
     * Matches a complete <iframe ...>...</iframe> element. Quoted attribute values may contain ">".
     */
    private const IFRAME_PATTERN = '#<iframe\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>.*?</iframe\s*>#is';

    private const DISABLE_TAG = '{dsgvoiframe=off}';

    private const CONSENTS_TAG = '{dsgvoiframe=consents}';

    /**
     * The consents tag, including a paragraph the editor wrapped around it (a <div> must not end up inside a <p>).
     */
    private const CONSENTS_PATTERN = '#<p\b[^>]*>\s*\{dsgvoiframe=consents\}\s*</p>|\{dsgvoiframe=consents\}#i';

    /**
     * Language strings used by media/js/dsgvoiframes.js (without the PLG_CONTENT_DSGVOIFRAMES_ prefix).
     */
    private const JS_STRINGS = [
        'REVOKE_NOTICE',
        'REVOKE',
        'CONSENTS_LIST_LABEL',
        'CONSENTS_EMPTY',
        'CONSENTS_SINCE',
        'CONSENTS_DATE_UNKNOWN',
        'CONSENTS_REVOKE_HOST',
        'CONSENTS_REVOKE_ALL',
        'CONSENTS_REVOKED',
        'CONSENTS_REVOKED_ALL',
        'CONSENTS_NOTE',
    ];

    /**
     * Host labels with a dedicated icon, mapped to the icon name.
     */
    private const ICONS = [
        'facebook'         => 'facebook',
        'google'           => 'google',
        'instagram'        => 'instagram',
        'twitter'          => 'twitter',
        'x'                => 'x',
        'youtube'          => 'youtube',
        'youtube-nocookie' => 'youtube',
        'youtu'            => 'youtube',
    ];

    /**
     * @var boolean
     */
    protected $autoloadLanguage = true;

    private int $counter = 0;

    private ?string $privacyUrl = null;

    public static function getSubscribedEvents(): array
    {
        return [
            'onContentPrepare' => 'onContentPrepare',
        ];
    }

    /**
     * Not type-hinted to ContentPrepareEvent: that class only exists from Joomla 5.0,
     * Joomla 4 passes a generic event with positional arguments.
     */
    public function onContentPrepare( EventInterface $event ): void
    {
        if ( $event instanceof ContentPrepareEvent ) {
            $context = $event->getContext();
            $row     = $event->getItem();
        } else {
            [ $context, $row ] = array_values( $event->getArguments() ) + [ '', null ];
        }

        if ( !is_object( $row ) || !isset( $row->text ) || !is_string( $row->text ) ) {
            return;
        }

        // Keep the shortcodes out of the search index.
        if ( $context === 'com_finder.indexer' ) {
            $row->text = str_ireplace( [ self::DISABLE_TAG, self::CONSENTS_TAG ], '', $row->text );
            return;
        }

        $app = Factory::getApplication();
        if ( !$app->isClient( 'site' ) || $app->getDocument()?->getType() !== 'html' ) {
            return;
        }

        $useAssets = false;

        if ( stripos( $row->text, self::CONSENTS_TAG ) !== false ) {
            $row->text = preg_replace_callback( self::CONSENTS_PATTERN, fn () => $this->buildConsentManager(), $row->text ) ?? $row->text;
            $useAssets = true;
        }

        if ( stripos( $row->text, self::DISABLE_TAG ) !== false ) {
            $row->text = str_ireplace( self::DISABLE_TAG, '', $row->text );
        } elseif ( stripos( $row->text, '<iframe' ) !== false ) {
            $useAssets = $this->replaceIframes( $row ) || $useAssets;
        }

        if ( $useAssets ) {
            $this->useAssets();
        }
    }

    /**
     * @return boolean  Whether at least one iframe was replaced.
     */
    private function replaceIframes( object $row ): bool
    {
        $currentHost = self::normalizeHost( Uri::getInstance()->getHost() );
        $iconBase    = Uri::root( true ) . '/media/plg_content_dsgvoiframes/images/icons/';
        $replaced    = false;

        $text = preg_replace_callback(
            self::IFRAME_PATTERN,
            function ( array $match ) use ( $currentHost, $iconBase, &$replaced ) {
                $placeholder = $this->buildPlaceholder( $match[0], $currentHost, $iconBase );
                if ( $placeholder === null ) {
                    return $match[0];
                }
                $replaced = true;
                return $placeholder;
            },
            $row->text
        );

        // preg_replace_callback returns null on backtracking errors: leave the content untouched then.
        if ( $text === null || !$replaced ) {
            return false;
        }

        $row->text = $text;
        return true;
    }

    private function useAssets(): void
    {
        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->getRegistry()->addExtensionRegistryFile( 'plg_content_dsgvoiframes' );
        $wa->useStyle( 'plg_content_dsgvoiframes' )->useScript( 'plg_content_dsgvoiframes' );

        foreach ( self::JS_STRINGS as $key ) {
            Text::script( 'PLG_CONTENT_DSGVOIFRAMES_' . $key );
        }
    }

    /**
     * Wraps an external iframe in a consent placeholder. The original iframe markup is kept
     * unchanged inside a <template> (which browsers don't load) and is swapped in by the JS.
     *
     * @return string|null  Null if the iframe needs no consent (same host, relative or non-http src).
     */
    private function buildPlaceholder( string $iframeHtml, string $currentHost, string $iconBase ): ?string
    {
        $src = self::getSrc( $iframeHtml );
        if ( $src === '' ) {
            return null;
        }

        if ( str_starts_with( $src, '//' ) ) {
            $src = 'https:' . $src;
        }

        $scheme = strtolower( (string) parse_url( $src, PHP_URL_SCHEME ) );
        $host   = self::normalizeHost( (string) parse_url( $src, PHP_URL_HOST ) );

        if ( !in_array( $scheme, [ 'http', 'https' ], true ) || $host === '' || $host === $currentHost ) {
            return null;
        }

        $icon = 'other';
        foreach ( explode( '.', $host ) as $label ) {
            if ( isset( self::ICONS[ $label ] ) ) {
                $icon = self::ICONS[ $label ];
                break;
            }
        }

        $id       = 'dsgvo-iframe-' . ++$this->counter;
        $hostEsc  = self::escape( $host );
        $iconEsc  = self::escape( $iconBase . $icon . '.svg' );
        $revoke   = $this->params->get( 'show_revoke_link', 0 ) ? ' data-dsgvo-revoke' : '';
        $text     = Text::sprintf( 'PLG_CONTENT_DSGVOIFRAMES_PLACEHOLDER_TEXT', $hostEsc );
        $remember = Text::sprintf( 'PLG_CONTENT_DSGVOIFRAMES_REMEMBER', $hostEsc );
        $load     = Text::sprintf( 'PLG_CONTENT_DSGVOIFRAMES_LOAD', $hostEsc );

        $privacyUrl = $this->getPrivacyUrl();
        $privacy    = $privacyUrl === ''
            ? ''
            : '<p class="dsgvo-iframe-privacy">' . Text::sprintf( 'PLG_CONTENT_DSGVOIFRAMES_PRIVACY', self::escape( $privacyUrl ) ) . '</p>';

        return <<<HTML
            <div class="dsgvo-iframe" data-dsgvo-host="$hostEsc"$revoke>
                <img class="dsgvo-iframe-icon" src="$iconEsc" width="60" height="60" alt="">
                <p>$text</p>
                <p>
                    <input type="checkbox" class="dsgvo-iframe-remember" id="$id-remember">
                    <label for="$id-remember">$remember</label>
                </p>
                <button type="button" class="dsgvo-iframe-button dsgvo-iframe-load">$load</button>
                $privacy
                <template>$iframeHtml</template>
            </div>
            HTML;
    }

    /**
     * Container for the consent list, rendered client-side by the JS: consents live in the
     * visitor's cookies, a server-side rendering would be wrong behind page caches.
     */
    private function buildConsentManager(): string
    {
        $noscript = Text::_( 'PLG_CONTENT_DSGVOIFRAMES_CONSENTS_NOSCRIPT' );

        return <<<HTML
            <div class="dsgvo-iframe-consents" data-dsgvo-consents>
                <noscript><p>$noscript</p></noscript>
            </div>
            HTML;
    }

    /**
     * URL of the privacy policy menu item from the plugin settings, '' if none is set.
     */
    private function getPrivacyUrl(): string
    {
        if ( $this->privacyUrl === null ) {
            $itemId = (int) $this->params->get( 'privacy_menuitem', 0 );
            // multilingual site: the menu item associated with the current language, if there is one
            if ( $itemId > 0 && Multilanguage::isEnabled() && Associations::isEnabled() ) {
                $associations = \Joomla\Component\Menus\Administrator\Helper\MenusHelper::getAssociations( $itemId );
                $language     = Factory::getApplication()->getLanguage()->getTag();
                $itemId       = (int) ( $associations[ $language ] ?? $itemId );
            }
            $this->privacyUrl = $itemId > 0 ? Route::_( 'index.php?Itemid=' . $itemId ) : '';
        }

        return $this->privacyUrl;
    }

    /**
     * Returns the decoded src attribute of the first iframe in the given markup.
     */
    private static function getSrc( string $iframeHtml ): string
    {
        $dom = new DOMDocument();
        $dom->loadHTML(
            '<?xml encoding="UTF-8"?><html><body>' . $iframeHtml . '</body></html>',
            LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET
        );
        $iframe = $dom->getElementsByTagName( 'iframe' )->item( 0 );

        return $iframe instanceof DOMElement ? trim( $iframe->getAttribute( 'src' ) ) : '';
    }

    /**
     * Lowercases the host and strips a leading "www.". Also used as the consent cookie key,
     * so this must stay compatible with cookies set by earlier versions.
     */
    private static function normalizeHost( string $host ): string
    {
        $host = strtolower( $host );
        return str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
    }

    private static function escape( string $value ): string
    {
        return htmlspecialchars( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    }
}

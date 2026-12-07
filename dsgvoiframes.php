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
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;

class PlgContentDsgvoiframes extends CMSPlugin implements SubscriberInterface {

    /**
     * Matches a complete <iframe ...>...</iframe> element. Quoted attribute values may contain ">".
     */
    private const IFRAME_PATTERN = '#<iframe\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>.*?</iframe\s*>#is';

    private const DISABLE_TAG = '{dsgvoiframe=off}';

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

    private int $counter = 0;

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

        if ( $context === 'com_finder.indexer' || !is_object( $row ) || !isset( $row->text ) || !is_string( $row->text ) ) {
            return;
        }

        $app = Factory::getApplication();
        if ( !$app->isClient( 'site' ) || $app->getDocument()?->getType() !== 'html' ) {
            return;
        }

        if ( stripos( $row->text, self::DISABLE_TAG ) !== false ) {
            $row->text = str_ireplace( self::DISABLE_TAG, '', $row->text );
            return;
        }

        if ( stripos( $row->text, '<iframe' ) === false ) {
            return;
        }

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
            return;
        }

        $row->text = $text;

        $wa = $app->getDocument()->getWebAssetManager();
        $wa->getRegistry()->addExtensionRegistryFile( 'plg_content_dsgvoiframes' );
        $wa->useStyle( 'plg_content_dsgvoiframes' )->useScript( 'plg_content_dsgvoiframes' );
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

        $id      = 'dsgvo-iframe-' . ++$this->counter;
        $hostEsc = htmlspecialchars( $host, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $iconEsc = htmlspecialchars( $iconBase . $icon . '.svg', ENT_QUOTES | ENT_HTML5, 'UTF-8' );

        return <<<HTML
            <div class="dsgvo-iframe" data-dsgvo-host="$hostEsc">
                <img class="dsgvo-iframe-icon" src="$iconEsc" width="60" height="60" alt="">
                <p>Mit dem Klick auf den folgenden Button lade ich bewusst Inhalte von der externen Website: $hostEsc.</p>
                <p>
                    <input type="checkbox" class="dsgvo-iframe-remember" id="$id-remember">
                    <label for="$id-remember">Inhalte von $hostEsc immer laden?</label>
                </p>
                <button type="button" class="button dsgvo-iframe-load">Inhalte von $hostEsc laden</button>
                <template>$iframeHtml</template>
            </div>
            HTML;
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
}

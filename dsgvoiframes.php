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
use Joomla\Event\SubscriberInterface;
use Joomla\String\StringHelper;

require __DIR__ . '/tmpl/simple_html_dom.php';


class PlgContentDsgvoiframes extends CMSPlugin implements SubscriberInterface {

    public static function getSubscribedEvents(): array
    {
        return [
            'onContentPrepare' => 'onContentPrepare',
        ];
    }

    public function onContentPrepare( ContentPrepareEvent $event ) {
        // Don't run this plugin when the content is being indexed
        if ( $event->getArgument('context') === 'com_finder.indexer' ) {
            return true;
        }

        $row = $event->getArgument('subject');
        $params = $event->getArgument('params');

        if ( is_object( $row ) ) {
            return $this->_parseHtml( $row->text, $params );
        }
        return $this->_parseHtml( $row, $params );
    }

    protected function _parseHtml( &$htmlString, &$params ) {
        /*
         * Check for presence of {dsgvoiframe=off} which is explicits disables this
         * bot for the item.
         */
        if ( StringHelper::strpos( $htmlString, '{dsgvoiframe=off}' ) !== false ) {
            $htmlString = StringHelper::str_ireplace( '{dsgvoiframe=off}', '', $htmlString );
            return true;
        }

        // Simple performance check to determine whether bot should process further.
        if ( StringHelper::strpos( $htmlString, '<iframe' ) === false ) {
            return true;
        }

        /** @var Joomla\CMS\WebAsset\WebAssetManager $wa */
        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->addInlineStyle(file_get_contents( __DIR__ . '/dsgvoiframes.css' ), ['name' => 'dsgvoiframes']);

        /**
         * @var $html       simple_html_dom
         * @var $element    simple_html_dom_node
         */
        $availableIcons = [
            'facebook',
            'google',
            'instagram',
            'twitter',
            'youtube',
            'x',
        ];
        $iconFolder = Uri::base(false) . '/plugins/content/dsgvoiframes/tmpl/icons/';
        $html = str_get_html( $htmlString );
        foreach ( $html->find( 'iframe' ) as $element ) {
            $iconFile = 'other.svg';
            $random = uniqid('', 0);

            $iframeSrc = $element->src;
            $iframeTitle = $element->title;
            $iframeWidth = $element->width . ( strpos($element->width, '%') ? '' : 'px');
            $iframeHeight = $element->height . ( strpos($element->height, '%') ? '' : 'px');
            $iframeSrcUrl = str_replace( 'www.', '', parse_url( $iframeSrc, PHP_URL_HOST ) );
            $urlCommonParts =  array_intersect( $availableIcons, explode( '.', $iframeSrcUrl ) );
            if ( !empty($urlCommonParts) ) {
                $urlCommonPart = array_shift($urlCommonParts);
                $iconFile = $urlCommonPart . '.svg';
            }
            $iconPath = $iconFolder . $iconFile;

            $replacement = <<<HTML
                <div id="dsgvo-iframe-container-$random" class="dsgvo-iframe-container fake-iframe">
                    <img width="60" height="auto" src="$iconPath" alt="">
                    <p>Mit dem Klick auf den folgenden Button lade ich bewusst Inhalte von der externen Website: $iframeSrcUrl.</p>
                    <p>
                        <input type="checkbox" id="dsgvo-iframe-checkbox-$random" name="loadAlways">
                        <label for="dsgvo-iframe-checkbox-$random">Inhalte von $iframeSrcUrl immer laden?</label>
                    </p>
                    <button class="button">
                        Inhalte von $iframeSrcUrl laden
                    </button>
                </div>
                <script>
                    (function() {
                        const container = document.getElementById('dsgvo-iframe-container-$random');
                        const loadIframe = function() {
                            const iframe = document.createElement('iframe');
                            iframe.setAttribute('src', '$iframeSrc');
                            iframe.style.width = '$iframeWidth';
                            iframe.title = '$iframeTitle';
                            container.after(iframe);
                            container.nextElementSibling.style.height = container.offsetWidth / 16 * 9 + 'px';
                            container.remove();
                        };
                        const init = function() {
                            container.style.height = container.offsetWidth / 16 * 9 + 'px';
                            const cookieValue = `; \${document.cookie}`.split(`; dsgvoIframe-$iframeSrcUrl=`);
                            if ( cookieValue.length === 2 && cookieValue.pop().split(';').shift() === 'true' ) {
                                loadIframe();
                                return;
                            }
                            const checkBox = document.getElementById('dsgvo-iframe-checkbox-$random');
                            const loadWithConsent = function() {
                                if ( checkBox.checked ) {
                                    document.cookie = 'dsgvoIframe-$iframeSrcUrl=true;path=/;max-age=31536000;';
                                }
                                loadIframe();
                            };
                            checkBox.addEventListener('change', loadWithConsent);
                            container.querySelector('button').addEventListener('click', function(event) {
                                event.preventDefault();
                                loadWithConsent();
                            });
                        };
                        if ( document.readyState === 'loading' ) {
                            document.addEventListener('DOMContentLoaded', init);
                        } else {
                            init();
                        }
                    })();
                </script>
                <style>
                    #dsgvo-iframe-container-$random {
                        width: $iframeWidth;
                    }
                </style>
            HTML;

            $element->outertext = $replacement;

        }
        $htmlString = $html;
        return true;
    }
}

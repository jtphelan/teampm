<?php

namespace App\Actions;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Reduces editor HTML to the small set of formatting elements TeamPM renders. Every attribute is removed except a
 * link's href, which must be an absolute http, https or mailto URL; links always open in a new tab without an opener.
 */
class SanitizeHtml
{
    /**
     * The elements kept, without attributes (except a link's href).
     *
     * @var list<string>
     */
    public const array ALLOWED_ELEMENTS = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'a', 'ul', 'ol', 'li', 'blockquote',
        'code', 'pre', 'h1', 'h2', 'h3', 'mark', 'sub', 'sup', 'hr',
    ];

    /**
     * Harmless wrapper elements that are removed while their text is kept, so pasted content survives.
     * Every element in neither list (script, style, svg, img, iframe, form controls, …) is removed with its content.
     *
     * @var list<string>
     */
    public const array UNWRAPPED_ELEMENTS = [
        'div', 'span', 'font', 'section', 'article', 'header', 'footer', 'main', 'aside', 'nav', 'address',
        'h4', 'h5', 'h6', 'small', 'big', 'center', 'del', 'ins', 'strike', 'tt', 'abbr', 'cite', 'q', 'kbd',
        'samp', 'var', 'time', 'label', 'dl', 'dt', 'dd', 'figure', 'figcaption', 'details', 'summary',
        'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th',
    ];

    /**
     * The largest input, in bytes, that is parsed; anything longer is cut before sanitizing.
     */
    private const int MAX_INPUT_BYTES = 1_000_000;

    private HtmlSanitizer $sanitizer;

    public function __construct()
    {
        $config = (new HtmlSanitizerConfig)
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks(false)
            ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')
            ->forceAttribute('a', 'target', '_blank')
            ->withMaxInputLength(self::MAX_INPUT_BYTES);

        foreach (self::ALLOWED_ELEMENTS as $element) {
            $config = $config->allowElement($element, $element === 'a' ? ['href'] : []);
        }

        foreach (self::UNWRAPPED_ELEMENTS as $element) {
            $config = $config->blockElement($element);
        }

        $this->sanitizer = new HtmlSanitizer($config);
    }

    /**
     * Sanitize editor HTML for storage and rendering.
     */
    public function handle(string $html): string
    {
        return $this->sanitizer->sanitize($html);
    }

    /**
     * The plain-text form of the HTML, with each block on its own line, for previews, search and plain-text mail.
     */
    public function toPlainText(string $html): string
    {
        $html = $this->handle($html);

        $html = (string) preg_replace('#<br\s*/?>|<hr\s*/?>#i', "\n", $html);
        $html = (string) preg_replace('#<li>#i', '- ', $html);
        $html = (string) preg_replace('#</(p|li|h1|h2|h3|blockquote|pre|ul|ol)>#i', "\n", $html);

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $lines = array_map(
            fn (string $line): string => trim((string) preg_replace('/[^\S\n]+/u', ' ', $line)),
            explode("\n", $text),
        );

        return trim((string) preg_replace("/\n{2,}/", "\n", implode("\n", $lines)));
    }
}

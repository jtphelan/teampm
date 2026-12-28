<?php

namespace App\Actions\Import\Teamwork;

use App\Actions\SanitizeHtml;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Str;

/**
 * Turns Teamwork rich text into the HTML TeamPM stores. SanitizeHtml would drop images and run Teamwork's <div> lines
 * together, so those are first rewritten into elements it keeps.
 */
class ConvertTeamworkContent
{
    /**
     * What an image becomes: a link with this label. ImportTeamworkFiles finds these again once the images are staged.
     */
    public const string IMAGE_LABEL = 'Image: ';

    private const string BLOCKS = 'p, div, ul, ol, li, blockquote, pre, h1, h2, h3, h4, h5, h6, table, hr';

    public function __construct(private SanitizeHtml $sanitizeHtml) {}

    /**
     * Convert Teamwork HTML, which it also renders for comments that were written in Markdown.
     */
    public function html(?string $html): string
    {
        if (blank($html)) {
            return '';
        }

        $document = HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR, 'UTF-8');
        $body = $document->body;

        if ($body === null) {
            return '';
        }

        foreach ($body->querySelectorAll('img, iframe') as $element) {
            $this->replaceMedia($document, $element);
        }

        foreach ($body->querySelectorAll('tr') as $row) {
            $cells = array_filter(array_map(fn (Element $cell): string => Str::squish((string) $cell->textContent), iterator_to_array($row->querySelectorAll('td, th'))));
            $this->replaceWith($document, $row, 'p')->textContent = implode(' | ', $cells);
        }

        foreach (['h4' => 'h3', 'h5' => 'h3', 'h6' => 'h3', 'del' => 's', 'strike' => 's'] as $from => $to) {
            foreach ($body->querySelectorAll($from) as $element) {
                $this->replaceWith($document, $element, $to);
            }
        }

        foreach ($body->querySelectorAll('div') as $div) {
            if ($div->querySelector(self::BLOCKS) === null) {
                $this->replaceWith($document, $div, 'p');
            }
        }

        foreach ($body->querySelectorAll('p') as $paragraph) {
            if (trim((string) $paragraph->textContent, " \n\r\t\u{A0}\u{200B}") === '') {
                $paragraph->remove();
            }
        }

        return trim($this->sanitizeHtml->handle($body->innerHTML));
    }

    /**
     * Convert a task description, which Teamwork returns as Markdown. Line breaks are kept, as Teamwork shows them, and
     * HTML that people typed is shown rather than interpreted.
     */
    public function markdown(?string $markdown): string
    {
        return blank($markdown) ? '' : $this->html(Str::markdown($markdown, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'renderer' => ['soft_break' => "<br>\n"],
        ]));
    }

    /**
     * The addresses of the images in converted text, as ImportTeamworkFiles will look for them.
     *
     * @return list<string>
     */
    public static function imageUrls(string $html): array
    {
        preg_match_all('~<a href="([^"]+)"[^>]*>'.self::IMAGE_LABEL.'~', $html, $matches);

        return array_values(array_unique(array_map(html_entity_decode(...), $matches[1])));
    }

    /**
     * Replace an image or embed with a link to it. One without a usable address leaves only its alternative text.
     */
    private function replaceMedia(HTMLDocument $document, Element $element): void
    {
        $url = trim((string) $element->getAttribute('src'));
        $alternative = Str::squish((string) $element->getAttribute('alt'));
        $isEmoji = $alternative !== '' && preg_match('/[\p{L}\p{N}]/u', $alternative) !== 1;

        if ($isEmoji || preg_match('#^https?://#i', $url) !== 1) {
            $element->replaceWith($document->createTextNode($alternative));

            return;
        }

        $link = $document->createElement('a');
        $link->setAttribute('href', $url);
        $link->textContent = $element->localName === 'img'
            ? self::IMAGE_LABEL.($alternative !== '' ? $alternative : basename((string) parse_url($url, PHP_URL_PATH)))
            : $url;

        $outerLink = $element->closest('a');

        if ($outerLink === null) {
            $element->replaceWith($link);

            return;
        }

        // A link can't hold a link: put the image's own link after the one it sat in.
        $element->remove();
        $outerLink->after($document->createTextNode(' '), $link);

        if (trim((string) $outerLink->textContent) === '') {
            $target = (string) $outerLink->getAttribute('href');
            $target === $url ? $outerLink->remove() : $outerLink->textContent = $target;
        }
    }

    /**
     * Swap an element for another kind, keeping what is inside it.
     */
    private function replaceWith(HTMLDocument $document, Element $element, string $name): Element
    {
        $replacement = $document->createElement($name);
        $replacement->append(...iterator_to_array($element->childNodes, false));
        $element->replaceWith($replacement);

        return $replacement;
    }
}

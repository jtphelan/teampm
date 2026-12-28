<?php

namespace App\Actions\Comments;

use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * Removes @mentions from comment HTML before it crosses to the other side, so nobody's name goes with it.
 *
 * "@Full Name" is removed whole for everyone with an account; any other "@word" is removed on its own. Email addresses
 * are kept.
 */
class StripMentions
{
    /**
     * An "@" that starts a word, so not one inside an email address.
     */
    private const string AT = '(?<![\p{L}\p{N}._%+\-])@';

    /**
     * One word of a name: letters and digits, with inner dots, hyphens, underscores and apostrophes.
     */
    private const string WORD = '\p{L}[\p{L}\p{N}_]*(?:[.\-\'’][\p{L}\p{N}_]+)*';

    public function handle(string $html): string
    {
        if (! str_contains(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'), '@')) {
            return $html;
        }

        $body = HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html.'</body>', LIBXML_NOERROR, 'UTF-8')->body;

        if ($body === null) {
            return '';
        }

        $this->stripFrom($body, self::AT.'(?:'.implode('|', [...$this->names(), self::WORD]).')(?![\p{L}\p{N}_])(?:[\'’]s(?![\p{L}\p{N}_]))?');

        return $body->innerHTML;
    }

    /**
     * Strip every text inside the node, then drop the elements that this left empty.
     */
    private function stripFrom(Node $node, string $mention): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof Text) {
                $this->stripText($child, $mention);
            } elseif ($child instanceof Element) {
                $wasEmpty = trim($child->textContent ?? '') === '';

                $this->stripFrom($child, $mention);

                if (! $wasEmpty && trim($child->textContent ?? '') === '') {
                    $child->remove();
                }
            }
        }
    }

    private function stripText(Text $text, string $mention): void
    {
        $value = $text->data;

        if ($this->startsLine($text)) {
            $value = (string) preg_replace('/^\s*(?:'.$mention.'[\s,:;]*)+/iu', '', $value);
        }

        $value = (string) preg_replace('/\s+'.$mention.'(?=[\s.,:;!?)]|$)/iu', '', $value);
        $text->data = (string) preg_replace('/'.$mention.'/iu', '', $value);
    }

    /**
     * Whether nothing comes before the text on its line, so the space and comma after a leading mention go too.
     */
    private function startsLine(Text $text): bool
    {
        $previous = $text->previousSibling;

        return $previous === null || ($previous instanceof Element && strtolower($previous->tagName) === 'br');
    }

    /**
     * Patterns for everyone's full name, longest first so "Ann Lee-Smith" wins over "Ann Lee".
     *
     * @return list<string>
     */
    private function names(): array
    {
        $names = User::query()->pluck('name')->map(fn (string $name): string => trim($name))->filter()->unique()->all();

        usort($names, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return array_map(
            fn (string $name): string => (string) preg_replace('/\s+/u', '\s+', preg_quote($name, '/')),
            $names,
        );
    }
}

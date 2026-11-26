<?php

namespace App\Actions\Email;

use Illuminate\Support\Str;

/**
 * Pulls the new text out of an inbound reply and turns it into escaped HTML. The HTML body is never used.
 */
class ExtractReplyText
{
    /**
     * The words outbound mail puts at the top of the message, and everything from there down is dropped.
     */
    public const string MARKER = 'Reply above this line to comment';

    /**
     * The full marker line as it appears in outbound mail.
     */
    public const string MARKER_LINE = '— '.self::MARKER.' —';

    /**
     * The reply's new text: Postmark's StrippedTextReply when present, otherwise the text body. Either is cut at the
     * reply marker, with the quote attribution ("On … wrote:") and quoted lines above it removed.
     *
     * @param  array<string, mixed>  $payload  a Postmark inbound payload
     */
    public function handle(array $payload): string
    {
        $stripped = $this->normalize($payload['StrippedTextReply'] ?? null);
        $text = $stripped !== '' ? $stripped : $this->normalize($payload['TextBody'] ?? null);

        return $this->cutAtMarker($text);
    }

    /**
     * Escaped text as comment HTML: one paragraph per blank-line-separated block, with line breaks kept.
     */
    public function toHtml(string $text): string
    {
        $paragraphs = preg_split("/\n{2,}/", $this->normalize($text)) ?: [];

        return collect($paragraphs)
            ->map(fn (string $paragraph): string => trim($paragraph))
            ->filter(fn (string $paragraph): bool => $paragraph !== '')
            ->map(fn (string $paragraph): string => '<p>'.nl2br(e($paragraph), false).'</p>')
            ->implode('');
    }

    private function cutAtMarker(string $text): string
    {
        $position = mb_stripos($text, self::MARKER);

        if ($position === false) {
            return trim($text);
        }

        $lines = explode("\n", mb_substr($text, 0, $position));

        // The rest of the marker's own line, such as "> — ".
        array_pop($lines);

        while ($lines !== [] && $this->isQuoteOrBlank((string) end($lines))) {
            array_pop($lines);
        }

        $this->dropAttribution($lines);

        return trim(implode("\n", $lines));
    }

    private function isQuoteOrBlank(string $line): bool
    {
        $line = trim($line);

        return $line === '' || Str::startsWith($line, '>');
    }

    /**
     * Remove a trailing "On <date>, <name> wrote:" line, which some clients wrap onto two lines.
     *
     * @param  list<string>  $lines
     */
    private function dropAttribution(array &$lines): void
    {
        $last = trim((string) end($lines));

        if ($last === '' || ! Str::endsWith($last, ':')) {
            return;
        }

        if (preg_match('/^On\b.*\bwrote:$/i', $last) === 1) {
            array_pop($lines);
        } elseif (count($lines) >= 2 && preg_match('/\bwrote:$/i', $last) === 1 && preg_match('/^On\b/i', trim($lines[count($lines) - 2])) === 1) {
            array_pop($lines);
            array_pop($lines);
        }

        while ($lines !== [] && trim((string) end($lines)) === '') {
            array_pop($lines);
        }
    }

    private function normalize(mixed $text): string
    {
        if (! is_string($text)) {
            return '';
        }

        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($text, 'UTF-8'));

        return trim((string) preg_replace('/[^\S\n]+$/mu', '', $text));
    }
}

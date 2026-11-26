<?php

namespace Tests\Feature\Email;

use App\Actions\Email\ExtractReplyText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExtractReplyTextTest extends TestCase
{
    public function test_uses_the_stripped_text_reply_when_postmark_provides_one(): void
    {
        $text = app(ExtractReplyText::class)->handle([
            'StrippedTextReply' => "  Thanks!\r\nSee you Friday.  ",
            'TextBody' => "Thanks!\r\nSee you Friday.\r\n\r\n> quoted text",
        ]);

        $this->assertSame("Thanks!\nSee you Friday.", $text);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function quotedReplies(): array
    {
        return [
            'one-line attribution' => ["Works for me.\n\nOn Wed, Nov 25, 2026 at 4:02 PM TeamPM <x@reply.teampm.test> wrote:\n> — Reply above this line to comment —\n> Earlier message"],
            'wrapped attribution' => ["Works for me.\n\nOn Wed, Nov 25, 2026 at 4:02 PM TeamPM <\nx@reply.teampm.test> wrote:\n\n> — Reply above this line to comment —\n> Earlier message"],
            'quoted lines above the marker' => ["Works for me.\n\n> On Wednesday someone wrote:\n>\n> — Reply above this line to comment —"],
            'unquoted marker' => ["Works for me.\n— Reply above this line to comment —\nEarlier message"],
        ];
    }

    #[DataProvider('quotedReplies')]
    public function test_falls_back_to_the_text_body_cut_at_the_reply_marker(string $textBody): void
    {
        $text = app(ExtractReplyText::class)->handle(['StrippedTextReply' => '', 'TextBody' => $textBody]);

        $this->assertSame('Works for me.', $text);
    }

    public function test_keeps_the_whole_text_body_when_there_is_no_marker(): void
    {
        $text = app(ExtractReplyText::class)->handle(['TextBody' => "\nFirst line\n\nSecond paragraph\n"]);

        $this->assertSame("First line\n\nSecond paragraph", $text);
    }

    public function test_converts_text_to_escaped_paragraphs_with_line_breaks(): void
    {
        $html = app(ExtractReplyText::class)->toHtml("<b>Bold</b> & <script>x</script>\nnext line\n\n\nNew paragraph");

        $this->assertSame('<p>&lt;b&gt;Bold&lt;/b&gt; &amp; &lt;script&gt;x&lt;/script&gt;<br>'."\n".'next line</p><p>New paragraph</p>', $html);
    }
}

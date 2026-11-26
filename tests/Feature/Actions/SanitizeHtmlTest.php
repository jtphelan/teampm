<?php

namespace Tests\Feature\Actions;

use App\Actions\SanitizeHtml;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SanitizeHtmlTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function allowedFormatting(): array
    {
        return [
            'paragraph and line break' => ['<p>one<br>two</p>', '<p>one<br />two</p>'],
            'inline emphasis' => [
                '<p><strong>a</strong><b>b</b><em>c</em><i>d</i><u>e</u><s>f</s><mark>g</mark><sub>h</sub><sup>i</sup></p>',
                '<p><strong>a</strong><b>b</b><em>c</em><i>d</i><u>e</u><s>f</s><mark>g</mark><sub>h</sub><sup>i</sup></p>',
            ],
            'lists' => ['<ul><li>a</li></ul><ol><li>b</li></ol>', '<ul><li>a</li></ul><ol><li>b</li></ol>'],
            'quote and code' => ['<blockquote>q</blockquote><pre><code>x = 1</code></pre>', '<blockquote>q</blockquote><pre><code>x &#61; 1</code></pre>'],
            'headings and rule' => ['<h1>a</h1><h2>b</h2><h3>c</h3><hr>', '<h1>a</h1><h2>b</h2><h3>c</h3><hr />'],
        ];
    }

    #[DataProvider('allowedFormatting')]
    public function test_keeps_allowed_formatting(string $html, string $expected): void
    {
        $this->assertSame($expected, app(SanitizeHtml::class)->handle($html));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function safeLinks(): array
    {
        return [
            'https' => ['https://example.com/page'],
            'http' => ['http://example.com/page'],
        ];
    }

    #[DataProvider('safeLinks')]
    public function test_keeps_web_links_and_forces_them_into_a_new_tab_without_an_opener(string $href): void
    {
        $html = app(SanitizeHtml::class)->handle('<a href="'.$href.'" target="_self" rel="opener" class="x">link</a>');

        $this->assertSame('<a href="'.$href.'" rel="noopener noreferrer nofollow" target="_blank">link</a>', $html);
    }

    public function test_keeps_mailto_links(): void
    {
        $html = app(SanitizeHtml::class)->handle('<a href="mailto:pat@example.com">mail</a>');

        $this->assertSame('<a href="mailto:pat&#64;example.com" rel="noopener noreferrer nofollow" target="_blank">mail</a>', $html);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function xssVectors(): array
    {
        return [
            'script element' => ['<script>alert(1)</script><p>ok</p>', '<p>ok</p>'],
            'image with onerror' => ['<p>a<img src="x" onerror="alert(1)">b</p>', '<p>ab</p>'],
            'event handler attribute' => ['<p onclick="alert(1)" onmouseover="alert(2)">a</p>', '<p>a</p>'],
            'javascript href' => ['<a href="javascript:alert(1)">x</a>', '<a rel="noopener noreferrer nofollow" target="_blank">x</a>'],
            'mixed-case javascript href' => ['<a href=" JaVaScRiPt:alert(1)">x</a>', '<a rel="noopener noreferrer nofollow" target="_blank">x</a>'],
            'entity-encoded javascript href' => ['<a href="&#106;avascript:alert(1)">x</a>', '<a rel="noopener noreferrer nofollow" target="_blank">x</a>'],
            'data href' => ['<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>', '<a rel="noopener noreferrer nofollow" target="_blank">x</a>'],
            'relative href' => ['<a href="/logout">x</a>', '<a rel="noopener noreferrer nofollow" target="_blank">x</a>'],
            'style attribute' => ['<p style="background:url(javascript:alert(1))">a</p>', '<p>a</p>'],
            'class and id attributes' => ['<p class="hidden" id="main">a</p>', '<p>a</p>'],
            'style element' => ['<style>body{display:none}</style><p>a</p>', '<p>a</p>'],
            'nested svg script' => ['<svg><script>alert(1)</script><foreignObject><p>x</p></foreignObject></svg><p>after</p>', '<p>after</p>'],
            'svg onload' => ['<svg onload="alert(1)"><circle r="1"/></svg>', ''],
            'math with javascript link' => ['<math><mi xlink:href="javascript:alert(1)">x</mi></math>', ''],
            'iframe' => ['<iframe src="https://example.com"></iframe><p>a</p>', '<p>a</p>'],
            'form controls' => ['<form action="https://example.com"><input name="q"><button>go</button></form>', ''],
            'noscript breakout' => ['<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>', ''],
            'html comment' => ['<!--<script>alert(1)</script>--><p>a</p>', '<p>a</p>'],
        ];
    }

    #[DataProvider('xssVectors')]
    public function test_removes_dangerous_markup(string $html, string $expected): void
    {
        $this->assertSame($expected, app(SanitizeHtml::class)->handle($html));
    }

    public function test_unwraps_harmless_wrappers_and_keeps_their_text(): void
    {
        $html = app(SanitizeHtml::class)->handle('<div class="x"><span style="color:red">kept</span> <font color="red">text</font></div>');

        $this->assertSame('kept text', $html);
    }

    public function test_escapes_text_that_looks_like_markup(): void
    {
        $html = app(SanitizeHtml::class)->handle('<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>');

        $this->assertSame('<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>', $html);
    }

    public function test_plain_text_puts_each_block_on_its_own_line_and_decodes_entities(): void
    {
        $text = app(SanitizeHtml::class)->toPlainText(
            '<h1>Title</h1><p>Fish &amp; chips  &lt;3</p><ul><li><p>one</p></li><li>two</li></ul><p>a<br>b</p>',
        );

        $this->assertSame("Title\nFish & chips <3\n- one\n- two\na\nb", $text);
    }

    public function test_plain_text_drops_the_content_of_removed_elements(): void
    {
        $text = app(SanitizeHtml::class)->toPlainText('<script>alert(1)</script><style>p{}</style><p>safe</p>');

        $this->assertSame('safe', $text);
    }
}

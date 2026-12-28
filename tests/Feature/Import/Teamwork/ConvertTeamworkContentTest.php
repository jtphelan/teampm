<?php

namespace Tests\Feature\Import\Teamwork;

use App\Actions\Import\Teamwork\ConvertTeamworkContent;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ConvertTeamworkContentTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function html(): array
    {
        return [
            'div lines stay separate lines' => ['<div>One</div><div><br></div><div>Two</div>', '<p>One</p><p>Two</p>'],
            'nested divs' => ['<div>One<div>Two</div></div>', 'One<p>Two</p>'],
            'mentions keep their text' => ['<div><span class="atwho-inserted">@sam</span> done</div>', '<p>&#64;sam done</p>'],
            'table rows' => ['<table><tr><th>Host</th><th>Port</th></tr><tr><td>db</td><td>3306</td></tr></table>', '<p>Host | Port</p><p>db | 3306</p>'],
            'small headings' => ['<h5>Notes</h5>', '<h3>Notes</h3>'],
            'scripts are dropped' => ['<p>Hi<script>alert(1)</script></p>', '<p>Hi</p>'],
            'emoji images become their text' => ['<p>Nice <img alt="👍" src="https://cdn.example.test/up.png"></p>', '<p>Nice 👍</p>'],
            'images without an address' => ['<p>Logo <img src="{{media url=logo.png}}"></p>', '<p>Logo </p>'],
            'nothing' => ['<div><br></div>', ''],
        ];
    }

    #[DataProvider('html')]
    public function test_teamwork_html_becomes_tidy_safe_html(string $html, string $expected): void
    {
        $this->assertSame($expected, app(ConvertTeamworkContent::class)->html($html));
    }

    public function test_images_become_links_to_them(): void
    {
        $html = app(ConvertTeamworkContent::class)->html('<div>See <img src="https://files.example.test/a/shot.png?x=1&amp;y=2"></div>');

        $this->assertStringStartsWith('<p>See <a href="https://files.example.test/a/shot.png?x&#61;1&amp;y&#61;2"', $html);
        $this->assertStringEndsWith('>Image: shot.png</a></p>', $html);
    }

    public function test_an_image_inside_a_link_keeps_both_addresses(): void
    {
        $html = app(ConvertTeamworkContent::class)->html('<a href="https://example.test/page"><img src="https://files.example.test/shot.png" alt="Home"></a>');

        $this->assertSame(2, substr_count($html, '<a '));
        $this->assertStringContainsString('>https://example.test/page</a>', $html);
        $this->assertStringContainsString('>Image: Home</a>', $html);
    }

    public function test_markdown_keeps_line_breaks_links_and_typed_html(): void
    {
        $html = app(ConvertTeamworkContent::class)->markdown("First\nSecond\n\n* [Docs](https://example.test)\n* Use <div> here\n\n![shot](https://files.example.test/shot.png)");

        $this->assertStringContainsString('<p>First<br', $html);
        $this->assertStringContainsString('>Docs</a>', $html);
        $this->assertStringContainsString('Use &lt;div&gt; here', $html);
        $this->assertStringContainsString('>Image: shot</a>', $html);
    }
}

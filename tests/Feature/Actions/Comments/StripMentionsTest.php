<?php

namespace Tests\Feature\Actions\Comments;

use App\Actions\Comments\StripMentions;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StripMentionsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function comments(): array
    {
        return [
            'full name at the start' => ['<p>@Casey Client, can you check this?</p>', '<p>can you check this?</p>'],
            'several at the start' => ['<p>@Casey Client @Ann O&#039;Neil: please look</p>', '<p>please look</p>'],
            'middle' => ['<p>I asked @Casey Client about it</p>', '<p>I asked about it</p>'],
            'before punctuation' => ['<p>Thanks @casey client!</p>', '<p>Thanks!</p>'],
            'possessive' => ['<p>See @Casey Client&#039;s notes</p>', '<p>See notes</p>'],
            'longest name wins' => ['<p>Ask @Casey Client-Jones today</p>', '<p>Ask today</p>'],
            'non-breaking space in the name' => ['<p>Ask @Casey&nbsp;Client today</p>', '<p>Ask today</p>'],
            'first name or unknown handle' => ['<p>Ask @Casey or @some.one now</p>', '<p>Ask or now</p>'],
            'inside formatting' => ['<p>Hi <strong>@Casey Client</strong> there</p>', '<p>Hi  there</p>'],
            'after a line break' => ['<p>Hello<br>@Casey Client this one</p>', '<p>Hello<br>this one</p>'],
            'a paragraph of only a mention goes' => ['<p>@Casey Client</p><p>Text</p>', '<p>Text</p>'],
            'nothing but a mention' => ['<p>@Casey Client</p>', ''],
            'email addresses stay' => [
                '<p>Mail <a href="mailto:casey@acme.test">casey@acme.test</a> &amp; wait</p>',
                '<p>Mail <a href="mailto:casey@acme.test">casey@acme.test</a> &amp; wait</p>',
            ],
        ];
    }

    #[DataProvider('comments')]
    public function test_removes_mentions_and_keeps_the_rest(string $html, string $expected): void
    {
        User::factory()->client()->create(['name' => 'Casey Client']);
        User::factory()->client()->create(['name' => 'Casey Client-Jones']);
        User::factory()->subcontractor()->create(['name' => "Ann O'Neil"]);

        $this->assertSame($expected, app(StripMentions::class)->handle($html));
    }
}

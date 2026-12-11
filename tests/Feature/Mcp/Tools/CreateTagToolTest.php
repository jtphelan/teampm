<?php

namespace Tests\Feature\Mcp\Tools;

use App\Mcp\Tools\CreateTagTool;
use App\Models\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class CreateTagToolTest extends TestCase
{
    use InteractsWithMcp, RefreshDatabase;

    public function test_creates_a_zinc_tag_by_default(): void
    {
        $response = $this->callTool($this->admin(), CreateTagTool::class, ['name' => '  Launch  ']);

        $tag = Tag::query()->sole();
        $response->assertOk();
        $response->assertStructuredContentPath('tag', ['id' => $tag->id, 'name' => 'Launch', 'color' => 'zinc']);
        $this->assertSame('Launch', $tag->name);
        $this->assertSame('zinc', $tag->color);
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function invalidTags(): array
    {
        return [
            'an existing name' => [['name' => 'Existing'], 'A tag with this name already exists.'],
            'an off-palette color' => [['name' => 'New', 'color' => 'chartreuse'], 'Choose one of the palette colors.'],
        ];
    }

    /**
     * @param  array<string, string>  $arguments
     */
    #[DataProvider('invalidTags')]
    public function test_rejects_an_invalid_tag(array $arguments, string $message): void
    {
        Tag::factory()->create(['name' => 'Existing']);

        $response = $this->callTool($this->admin(), CreateTagTool::class, $arguments);

        $response->assertHasErrors([$message]);
        $this->assertDatabaseCount('tags', 1);
    }
}

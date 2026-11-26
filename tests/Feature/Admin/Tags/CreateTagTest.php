<?php

namespace Tests\Feature\Admin\Tags;

use App\Actions\Admin\Tags\CreateTag;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CreateTagTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_creates_a_tag_with_a_palette_color(): void
    {
        $tag = app(CreateTag::class)->handle(User::factory()->admin()->create(), ['name' => 'Design', 'color' => 'violet']);

        $this->assertDatabaseHas('tags', ['id' => $tag->id, 'name' => 'Design', 'color' => 'violet']);
    }

    public function test_rejects_a_name_another_tag_has(): void
    {
        Tag::factory()->create(['name' => 'Design']);

        $errors = $this->validationErrors(['name' => 'Design', 'color' => 'blue']);

        $this->assertSame([__('A tag with this name already exists.')], $errors['name'] ?? null);
        $this->assertDatabaseCount('tags', 1);
    }

    public function test_rejects_a_color_outside_the_palette(): void
    {
        $errors = $this->validationErrors(['name' => 'Design', 'color' => 'bg-red-500']);

        $this->assertSame([__('Choose one of the palette colors.')], $errors['color'] ?? null);
        $this->assertDatabaseCount('tags', 0);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, array<int, string>>
     */
    private function validationErrors(array $input): array
    {
        try {
            app(CreateTag::class)->handle(User::factory()->admin()->create(), $input);
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        $this->fail('Expected a validation error.');
    }
}

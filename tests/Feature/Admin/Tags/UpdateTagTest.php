<?php

namespace Tests\Feature\Admin\Tags;

use App\Actions\Admin\Tags\UpdateTag;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class UpdateTagTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_recolors_a_tag_while_keeping_its_name(): void
    {
        $tag = Tag::factory()->create(['name' => 'Design', 'color' => 'violet']);

        app(UpdateTag::class)->handle(User::factory()->admin()->create(), $tag, ['name' => 'Design', 'color' => 'teal']);

        $this->assertDatabaseHas('tags', ['id' => $tag->id, 'name' => 'Design', 'color' => 'teal']);
    }

    public function test_rejects_renaming_a_tag_to_another_tags_name(): void
    {
        Tag::factory()->create(['name' => 'Copy']);
        $tag = Tag::factory()->create(['name' => 'Design']);

        try {
            app(UpdateTag::class)->handle(User::factory()->admin()->create(), $tag, ['name' => 'Copy', 'color' => 'zinc']);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('name', $exception->errors());
        }

        $this->assertSame('Design', $tag->fresh()?->name);
    }
}

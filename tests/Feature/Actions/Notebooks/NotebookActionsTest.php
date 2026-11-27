<?php

namespace Tests\Feature\Actions\Notebooks;

use App\Actions\Notebooks\CreateNotebook;
use App\Actions\Notebooks\DeleteNotebook;
use App\Actions\Notebooks\UpdateNotebook;
use App\Enums\AttachmentAudience;
use App\Enums\UserType;
use App\Models\Notebook;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class NotebookActionsTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_an_admin_creates_a_notebook_with_a_sanitized_body(): void
    {
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create();

        $notebook = app(CreateNotebook::class)->handle($admin, $project, [
            'title' => '  Server access  ',
            'body' => '<p onclick="steal()">Host: <strong>staging</strong><script>alert(1)</script></p><img src="x">',
            'audience' => AttachmentAudience::AdminsOnly->value,
            'project_id' => Project::factory()->create()->id,
        ]);

        $notebook->refresh();
        $this->assertSame($project->id, $notebook->project_id);
        $this->assertSame('Server access', $notebook->title);
        $this->assertSame('<p>Host: <strong>staging</strong></p>', $notebook->body);
        $this->assertSame('Host: staging', $notebook->body_text);
        $this->assertSame(AttachmentAudience::AdminsOnly, $notebook->audience);
        $this->assertSame($admin->id, $notebook->author_id);
        $this->assertNull($notebook->updated_by_id);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidInput(): array
    {
        return [
            'missing title' => [['title' => ' ', 'audience' => 'both'], 'title'],
            'title over 255 characters' => [['title' => str_repeat('a', 256), 'audience' => 'both'], 'title'],
            'missing audience' => [['title' => 'Notes'], 'audience'],
            'unknown audience' => [['title' => 'Notes', 'audience' => 'everyone'], 'audience'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('invalidInput')]
    public function test_invalid_input_is_rejected(array $input, string $field): void
    {
        try {
            app(CreateNotebook::class)->handle(User::factory()->admin()->create(), Project::factory()->create(), $input);
            $this->fail('Expected the input to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }

        $this->assertSame(0, Notebook::query()->count());
    }

    /**
     * @return array<string, array{UserType}>
     */
    public static function nonAdmins(): array
    {
        return [
            'client' => [UserType::Client],
            'subcontractor' => [UserType::Subcontractor],
        ];
    }

    #[DataProvider('nonAdmins')]
    public function test_members_who_are_not_admins_can_not_write_notebooks(UserType $type): void
    {
        $project = Project::factory()->create();
        $member = $this->userOfType($type, $project);
        $notebook = Notebook::factory()->for($project)->forAudience(AttachmentAudience::Both)->create(['title' => 'Kickoff']);

        $this->assertDeniedAsForbidden(fn () => app(CreateNotebook::class)->handle($member, $project, ['title' => 'Mine', 'audience' => 'both']));
        $this->assertDeniedAsForbidden(fn () => app(UpdateNotebook::class)->handle($member, $notebook, ['title' => 'Changed', 'audience' => 'both']));
        $this->assertDeniedAsForbidden(fn () => app(DeleteNotebook::class)->handle($member, $notebook));

        $this->assertSame('Kickoff', $notebook->fresh()?->title);
        $this->assertSame(1, Notebook::query()->count());
    }

    public function test_an_admin_updates_a_notebook_and_is_recorded_as_its_editor(): void
    {
        $notebook = Notebook::factory()->forAudience(AttachmentAudience::Client)->create();
        $editor = User::factory()->admin()->create();

        app(UpdateNotebook::class)->handle($editor, $notebook, [
            'title' => 'Launch checklist',
            'body' => '<ul><li>DNS</li></ul>',
            'audience' => AttachmentAudience::Both->value,
        ]);

        $notebook->refresh();
        $this->assertSame('Launch checklist', $notebook->title);
        $this->assertSame('<ul><li>DNS</li></ul>', $notebook->body);
        $this->assertSame(AttachmentAudience::Both, $notebook->audience);
        $this->assertSame($editor->id, $notebook->updated_by_id);
    }

    public function test_deleting_a_notebook_moves_it_to_the_trash(): void
    {
        $notebook = Notebook::factory()->create();

        app(DeleteNotebook::class)->handle(User::factory()->admin()->create(), $notebook);

        $this->assertSoftDeleted($notebook);
    }
}

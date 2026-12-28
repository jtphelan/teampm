<?php

namespace Tests\Feature\Comments;

use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Enums\UserType;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class CommentTransferTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('attachments');
    }

    /**
     * @return array<string, array{UserType, Side}>
     */
    public static function nonAdmins(): array
    {
        return [
            'client' => [UserType::Client, Side::Client],
            'subcontractor' => [UserType::Subcontractor, Side::Subcontractor],
        ];
    }

    #[DataProvider('nonAdmins')]
    public function test_non_admins_starting_a_transfer_get_404_and_nothing_is_loaded(UserType $type, Side $side): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $viewer = $this->userOfType($type, $project);
        $comment = $this->sourceComment($task, $side, $viewer);

        $thread = Livewire::actingAs($viewer)->test('comments.thread', ['task' => $task])->call('startTransfer', $comment->id);

        $thread->assertNotFound();
        Livewire::actingAs($viewer)->test('comments.thread', ['task' => $task])
            ->assertSet('transferFromId', null)
            ->assertSet('body', '')
            ->assertDontSee('Send to');
    }

    public function test_starting_a_transfer_loads_the_body_into_the_other_sides_composer_with_files_unticked(): void
    {
        $owner = User::factory()->admin()->create();
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $task = $this->taskIn($project);
        $subAssignee = $this->userOfType(UserType::Subcontractor, $project);
        $task->assignees()->attach($subAssignee);
        $source = $this->sourceComment($task, Side::Client, $this->clientAuthor($project));
        $this->fileOn($source, 'brief.pdf');
        $this->fileOn($source, 'logo.png');

        $thread = Livewire::actingAs(User::factory()->admin()->create())->test('comments.thread', ['task' => $task])
            ->assertSee('Send to subs')
            ->call('startTransfer', $source->id);

        $thread->assertSet('mode', 'subcontractor')
            ->assertSet('transferFromId', $source->id)
            ->assertSet('body', '<p>Please make the logo bigger</p>')
            ->assertSet('copyAttachmentIds', [])
            ->assertSee('Transferring from a client comment — edit before sending')
            ->assertSee('Visible to subcontractors')
            ->assertSeeInOrder(['Files from the original comment', 'brief.pdf', 'logo.png'])
            ->assertDontSee('Casey Clientname');
        $this->assertEqualsCanonicalizing([(string) $subAssignee->id, (string) $owner->id], $thread->get('notify'));
    }

    public function test_starting_a_transfer_in_the_unified_feed_sets_the_composer_side(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $source = $this->sourceComment($task, Side::Subcontractor, $this->userOfType(UserType::Subcontractor, $project));

        Livewire::actingAs(User::factory()->admin()->create())->test('comments.thread', ['task' => $task])
            ->set('mode', 'all')
            ->assertSee('Send to client')
            ->call('startTransfer', $source->id)
            ->assertSet('mode', 'all')
            ->assertSet('composerSide', 'client')
            ->assertSee('Transferring from a subcontractor comment — edit before sending')
            ->assertDontSeeHtml('data-test="comment-side-picker"');
    }

    public function test_posting_a_transfer_creates_the_comment_on_the_other_side_with_only_the_ticked_files(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $admin = User::factory()->admin()->create();
        $source = $this->sourceComment($task, Side::Client, $this->clientAuthor($project));
        $ticked = $this->fileOn($source, 'brief.pdf');
        $this->fileOn($source, 'invoice.pdf');

        Livewire::actingAs($admin)->test('comments.thread', ['task' => $task])
            ->call('startTransfer', $source->id)
            ->set('body', '<p>Edited for the subs</p>')
            ->set('copyAttachmentIds', [(string) $ticked->id])
            ->call('post')
            ->assertHasNoErrors()
            ->assertSet('transferFromId', null)
            ->assertSet('copyAttachmentIds', [])
            ->assertDontSee('Transferring from a client comment');

        $transfer = Comment::query()->where('side', Side::Subcontractor)->sole();
        $this->assertSame($admin->id, $transfer->author_id);
        $this->assertSame($source->id, $transfer->transferred_from_id);
        $this->assertSame('<p>Edited for the subs</p>', $transfer->body);
        $copy = $transfer->attachments()->sole();
        $this->assertSame('brief.pdf', $copy->original_name);
        $this->assertSame(AttachmentAudience::Subcontractor, $copy->audience);
        $this->assertNotSame($ticked->path, $copy->path);
        Storage::disk('attachments')->assertExists([$ticked->path, $copy->path]);
        $this->assertSame(AttachmentAudience::Client, $ticked->fresh()?->audience);
    }

    public function test_subcontractors_see_the_transferred_text_but_never_the_source_author_its_other_files_or_the_link(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $source = $this->sourceComment($task, Side::Client, $this->clientAuthor($project));
        $ticked = $this->fileOn($source, 'brief.pdf');
        $this->fileOn($source, 'CLIENT-ONLY-invoice.pdf');

        Livewire::actingAs(User::factory()->admin()->create())->test('comments.thread', ['task' => $task])
            ->call('startTransfer', $source->id)
            ->set('body', '<p>Edited for the subs</p>')
            ->set('copyAttachmentIds', [(string) $ticked->id])
            ->call('post');

        $thread = Livewire::actingAs($subcontractor)->test('comments.thread', ['task' => $task]);

        $thread->assertSee('Edited for the subs')->assertSee('brief.pdf');

        foreach (['Casey Clientname', 'Please make the logo bigger', 'CLIENT-ONLY-invoice', 'Transferred'] as $text) {
            $thread->assertDontSee($text);
            $this->assertStringNotContainsString($text, (string) json_encode($thread->snapshot));
        }
    }

    public function test_admins_see_the_transfer_link_on_both_comments(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $source = $this->sourceComment($task, Side::Client, $this->clientAuthor($project));
        $transfer = Comment::factory()->transferredFrom($source)->create(['body' => '<p>Edited</p>', 'body_text' => 'Edited']);

        $thread = Livewire::actingAs(User::factory()->admin()->create())->test('comments.thread', ['task' => $task]);

        $thread->assertSee('Transferred to a subcontractor comment');
        $thread->set('mode', 'subcontractor')->assertSee('Transferred from a client comment');

        $thread->call('showComment', $source->id)->assertSet('mode', 'client');
        $this->assertContains($source->id, $thread->instance()->comments->modelKeys());
        $this->assertNotContains($transfer->id, $thread->instance()->comments->modelKeys());
    }

    public function test_cancelling_a_transfer_clears_the_composer_and_resets_the_notify_picker(): void
    {
        $owner = User::factory()->admin()->create();
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $task = $this->taskIn($project);
        $source = $this->sourceComment($task, Side::Client, $this->clientAuthor($project));
        $this->fileOn($source, 'brief.pdf');

        $thread = Livewire::actingAs(User::factory()->admin()->create())->test('comments.thread', ['task' => $task])
            ->call('startTransfer', $source->id)
            ->set('copyAttachmentIds', [(string) $source->attachments()->value('id')])
            ->set('notify', [])
            ->call('cancelTransfer');

        $thread->assertSet('transferFromId', null)
            ->assertSet('body', '')
            ->assertSet('copyAttachmentIds', [])
            ->assertSet('notify', [(string) $owner->id])
            ->assertDontSee('Transferring from a client comment')
            ->assertDontSee('Files from the original comment');
    }

    public function test_starting_a_transfer_drops_mentions_of_people_on_the_source_side(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $author = $this->clientAuthor($project);
        $source = $this->sourceComment($task, Side::Client, $author);
        $source->update(['body' => '<p>@Casey Clientname, please make the logo bigger</p>']);

        Livewire::actingAs(User::factory()->admin()->create())->test('comments.thread', ['task' => $task])
            ->call('startTransfer', $source->id)
            ->assertSet('body', '<p>please make the logo bigger</p>');

        $this->assertStringContainsString('@Casey Clientname', $source->fresh()->body);
    }

    public function test_switching_back_to_the_source_sides_tab_cancels_the_transfer(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $source = $this->sourceComment($task, Side::Client, $this->clientAuthor($project));

        Livewire::actingAs(User::factory()->admin()->create())->test('comments.thread', ['task' => $task])
            ->call('startTransfer', $source->id)
            ->set('mode', 'client')
            ->assertSet('transferFromId', null)
            ->assertSet('body', '');
    }

    private function clientAuthor(Project $project): User
    {
        $author = User::factory()->client($project->company)->create(['name' => 'Casey Clientname']);
        $project->members()->attach($author);

        return $author;
    }

    private function sourceComment(Task $task, Side $side, User $author): Comment
    {
        return Comment::factory()->for($task)->create([
            'side' => $side,
            'author_id' => $author->id,
            'body' => '<p>Please make the logo bigger</p>',
            'body_text' => 'Please make the logo bigger',
        ]);
    }

    private function fileOn(Comment $comment, string $name): Attachment
    {
        $path = 'tasks/'.$comment->task_id.'/'.Str::ulid();
        Storage::disk('attachments')->put($path, 'contents of '.$name);

        return Attachment::factory()->forComment($comment)->create(['original_name' => $name, 'path' => $path]);
    }
}

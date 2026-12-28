<?php

namespace Tests\Feature\Comments;

use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Enums\UserType;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Company;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class CommentThreadTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_admin_switches_between_the_client_subcontractor_and_unified_feeds(): void
    {
        $this->freezeTime();
        $task = $this->taskIn(Project::factory()->create());
        $this->comment($task, Side::Client, 'First client note', now()->subHours(3));
        $this->comment($task, Side::Subcontractor, 'Second sub note', now()->subHours(2));
        $this->comment($task, Side::Client, 'Third client note', now()->subHour());

        $thread = Livewire::actingAs(User::factory()->admin()->create())->test('comments.thread', ['task' => $task]);

        $thread->assertSet('mode', 'client')
            ->assertSeeHtml('data-test="comment-tabs"')
            ->assertSeeInOrder(['Third client note', 'First client note'])
            ->assertDontSee('Second sub note');

        $thread->set('mode', 'subcontractor')
            ->assertSee('Second sub note')
            ->assertDontSee('First client note');

        $thread->set('mode', 'all')
            ->assertSeeInOrder(['Third client note', 'Second sub note', 'First client note'])
            ->assertSeeHtml('data-side="subcontractor"');
    }

    public function test_comments_sort_newest_first_until_the_viewer_picks_oldest_first_which_is_remembered(): void
    {
        $this->freezeTime();
        $task = $this->taskIn(Project::factory()->create());
        $this->comment($task, Side::Client, 'Older note', now()->subHours(3));
        $this->comment($task, Side::Client, 'Newer note', now()->subHour());
        $admin = User::factory()->admin()->create();

        Livewire::actingAs($admin)->test('comments.thread', ['task' => $task])
            ->assertSeeInOrder(['Newer note', 'Older note'])
            ->set('sort', 'oldest')
            ->assertSeeInOrder(['Older note', 'Newer note']);

        Livewire::actingAs($admin)->test('comments.thread', ['task' => $task])
            ->assertSet('sort', 'oldest')
            ->assertSeeInOrder(['Older note', 'Newer note']);
    }

    public function test_admin_sees_how_many_comments_each_tab_holds_and_nobody_else_does(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $this->comment($task, Side::Client, 'Client note');
        $this->comment($task, Side::Subcontractor, 'Sub note one');
        $this->comment($task, Side::Subcontractor, 'Sub note two');
        $this->comment($task, Side::Subcontractor, 'Deleted sub note')->delete();

        $thread = Livewire::actingAs(User::factory()->admin()->create())->test('comments.thread', ['task' => $task]);

        $this->assertSame(['client' => 1, 'subcontractor' => 2, 'all' => 3], $thread->get('tabCounts'));
        $thread->assertSeeHtml('data-test="comment-tab-count"');

        $clientThread = Livewire::actingAs($this->userOfType(UserType::Client, $project))->test('comments.thread', ['task' => $task]);

        $this->assertSame([], $clientThread->get('tabCounts'));
        $clientThread->assertDontSeeHtml('data-test="comment-tab-count"');
    }

    /**
     * @return array<string, array{UserType, Side}>
     */
    public static function singleSideViewers(): array
    {
        return [
            'client' => [UserType::Client, Side::Client],
            'subcontractor' => [UserType::Subcontractor, Side::Subcontractor],
        ];
    }

    #[DataProvider('singleSideViewers')]
    public function test_clients_and_subcontractors_get_one_feed_of_their_side_without_tabs(UserType $type, Side $side): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $this->comment($task, $side, 'OWN-SIDE-NOTE');
        $this->comment($task, $side->opposite(), 'OTHER-SIDE-NOTE');

        $thread = Livewire::actingAs($this->userOfType($type, $project))->test('comments.thread', ['task' => $task]);

        $thread->assertSet('mode', '')
            ->assertSee('OWN-SIDE-NOTE')
            ->assertDontSee('OTHER-SIDE-NOTE')
            ->assertDontSeeHtml('data-test="comment-tabs"')
            ->assertDontSeeHtml('data-test="comment-side-picker"');
    }

    /**
     * @return array<string, array{UserType, Side, string}>
     */
    public static function forcedFeeds(): array
    {
        return [
            'client forcing the subcontractor feed' => [UserType::Client, Side::Client, 'subcontractor'],
            'client forcing the unified feed' => [UserType::Client, Side::Client, 'all'],
            'subcontractor forcing the client feed' => [UserType::Subcontractor, Side::Subcontractor, 'client'],
            'subcontractor forcing the unified feed' => [UserType::Subcontractor, Side::Subcontractor, 'all'],
        ];
    }

    #[DataProvider('forcedFeeds')]
    public function test_viewers_forcing_another_feed_get_nothing_from_the_other_side(UserType $type, Side $side, string $mode): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $this->comment($task, $side->opposite(), 'OTHER-SIDE-NOTE');

        $thread = Livewire::actingAs($this->userOfType($type, $project))->test('comments.thread', ['task' => $task])
            ->set('mode', $mode);

        $thread->assertSet('mode', '')->assertDontSee('OTHER-SIDE-NOTE');
        $this->assertSame([], $thread->instance()->comments->modelKeys());
    }

    public function test_client_thread_html_and_snapshot_never_contain_subcontractor_content(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $subMember = User::factory()->subcontractor()->create(['name' => 'SUB-SECRET-NAME']);
        $project->members()->attach($subMember);
        $task->assignees()->attach($subMember);
        $subComment = $this->comment($task, Side::Subcontractor, 'SUB-SECRET-COMMENT', author: $subMember);
        Attachment::factory()->forComment($subComment)->create(['original_name' => 'SUB-SECRET-FILE.pdf']);
        $this->comment($task, Side::Client, 'Client-visible note');

        $thread = Livewire::actingAs($client)->test('comments.thread', ['task' => $task])->set('mode', 'subcontractor');

        $thread->assertSee('Client-visible note');

        foreach (['SUB-SECRET-COMMENT', 'SUB-SECRET-NAME', 'SUB-SECRET-FILE'] as $canary) {
            $thread->assertDontSee($canary);
            $this->assertStringNotContainsString($canary, (string) json_encode($thread->snapshot));
        }
    }

    public function test_subcontractor_thread_html_and_snapshot_never_contain_client_content(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $clientMember = User::factory()->client($project->company)->create(['name' => 'CLIENT-SECRET-NAME']);
        $project->members()->attach($clientMember);
        $task->assignees()->attach($clientMember);
        $clientComment = $this->comment($task, Side::Client, 'CLIENT-SECRET-COMMENT', author: $clientMember);
        Attachment::factory()->forComment($clientComment)->create(['original_name' => 'CLIENT-SECRET-FILE.pdf']);
        $this->comment($task, Side::Subcontractor, 'Sub-visible note');

        $thread = Livewire::actingAs($subcontractor)->test('comments.thread', ['task' => $task])->set('mode', 'client');

        $thread->assertSee('Sub-visible note');

        foreach (['CLIENT-SECRET-COMMENT', 'CLIENT-SECRET-NAME', 'CLIENT-SECRET-FILE'] as $canary) {
            $thread->assertDontSee($canary);
            $this->assertStringNotContainsString($canary, (string) json_encode($thread->snapshot));
        }
    }

    public function test_comment_authors_open_a_profile_card_with_their_contact_details(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $admin = User::factory()->admin()->create(['name' => 'Avery Admin', 'mobile_phone' => '+13125550147']);
        $this->comment($task, Side::Client, 'Draft is ready', author: $admin);

        $thread = Livewire::actingAs($this->userOfType(UserType::Client, $project))->test('comments.thread', ['task' => $task]);

        $thread->assertSeeHtml('data-test="user-card"')
            ->assertSeeHtml('href="tel:+13125550147"')
            ->assertSee('(312) 555-0147');
        $this->assertStringNotContainsString('5550147', (string) json_encode($thread->snapshot));
    }

    public function test_client_posts_on_the_client_side_even_after_forcing_the_subcontractor_tab(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);

        $thread = Livewire::actingAs($client)->test('comments.thread', ['task' => $task])
            ->set('mode', 'subcontractor')
            ->set('composerSide', 'subcontractor')
            ->set('body', '<p>Hello from the client</p>')
            ->call('post');

        $thread->assertHasNoErrors()->assertDispatched('comment-posted', taskId: $task->id)->assertSet('body', '');
        $comment = Comment::query()->sole();
        $this->assertSame(Side::Client, $comment->side);
        $this->assertSame($client->id, $comment->author_id);
        $this->assertSame('<p>Hello from the client</p>', $comment->body);
    }

    public function test_admin_posts_on_the_side_of_the_selected_tab(): void
    {
        $task = $this->taskIn(Project::factory()->create());

        Livewire::actingAs(User::factory()->admin()->create())->test('comments.thread', ['task' => $task])
            ->set('mode', 'subcontractor')
            ->set('body', '<p>For the subs</p>')
            ->call('post')
            ->assertHasNoErrors()
            ->assertSee('For the subs');

        $this->assertSame(Side::Subcontractor, Comment::query()->sole()->side);
    }

    public function test_admin_must_pick_a_side_before_posting_in_the_unified_feed(): void
    {
        $task = $this->taskIn(Project::factory()->create());

        $thread = Livewire::actingAs(User::factory()->admin()->create())->test('comments.thread', ['task' => $task])
            ->set('mode', 'all')
            ->set('body', '<p>Which side?</p>')
            ->call('post');

        $thread->assertHasErrors(['composerSide' => 'Choose who can see this comment.']);
        $this->assertSame(0, Comment::query()->count());

        $thread->set('composerSide', 'client')->call('post')->assertHasNoErrors();

        $this->assertSame(Side::Client, Comment::query()->sole()->side);
    }

    public function test_banner_names_who_can_see_the_composer_side(): void
    {
        $company = Company::factory()->create(['name' => 'Corwin and Sons']);
        $task = $this->taskIn(Project::factory()->for($company)->create());

        $thread = Livewire::actingAs(User::factory()->admin()->create())->test('comments.thread', ['task' => $task]);

        $thread->assertSee('Visible to Corwin and Sons (client)');
        $thread->set('mode', 'subcontractor')->assertSee('Visible to subcontractors');
        $thread->set('mode', 'all')->assertSee('Choose who can see this comment');
    }

    public function test_notify_defaults_to_the_sides_assignees_and_project_owner_and_resets_when_the_side_changes(): void
    {
        $owner = User::factory()->admin()->create();
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task->assignees()->attach([$client->id, $subcontractor->id]);
        $admin = User::factory()->admin()->create();

        $thread = Livewire::actingAs($admin)->test('comments.thread', ['task' => $task]);

        $this->assertEqualsCanonicalizing([(string) $client->id, (string) $owner->id], $thread->get('notify'));

        $thread->set('notify', [])->set('mode', 'subcontractor');
        $this->assertEqualsCanonicalizing([(string) $subcontractor->id, (string) $owner->id], $thread->get('notify'));

        $thread->set('mode', 'all')->assertSet('notify', []);

        $thread->set('composerSide', 'client');
        $this->assertEqualsCanonicalizing([(string) $client->id, (string) $owner->id], $thread->get('notify'));
    }

    public function test_notify_options_leave_out_people_who_cannot_see_the_side(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $clientColleague = User::factory()->client($project->company)->create(['name' => 'Colleague Clientname']);
        $project->members()->attach($clientColleague);
        $subcontractor = User::factory()->subcontractor()->create(['name' => 'Sam Subname']);
        $project->members()->attach($subcontractor);

        $thread = Livewire::actingAs($client)->test('comments.thread', ['task' => $task]);

        $thread->assertSee('Colleague Clientname')->assertDontSee('Sam Subname');
        $this->assertContains($clientColleague->id, $thread->instance()->notifyOptions->modelKeys());
        $this->assertNotContains($subcontractor->id, $thread->instance()->notifyOptions->modelKeys());
    }

    public function test_the_composer_offers_to_mention_only_other_people_who_can_see_its_side(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $colleague = User::factory()->subcontractor()->create(['name' => 'Riley Subname']);
        $client = User::factory()->client($project->company)->create(['name' => 'Casey Clientname']);
        $project->members()->attach([$colleague->id, $client->id]);

        $thread = Livewire::actingAs($subcontractor)->test('comments.thread', ['task' => $task]);

        $thread->assertSeeHtml('data-test="mention-picker"')->assertDontSee('Casey Clientname');
        $mentionable = array_column($thread->instance()->mentionOptions[Side::Subcontractor->value], 'id');
        $this->assertContains($colleague->id, $mentionable);
        $this->assertNotContains($client->id, $mentionable);
        $this->assertNotContains($subcontractor->id, $mentionable);
    }

    public function test_notifying_someone_who_cannot_see_the_side_is_rejected(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);

        Livewire::actingAs($client)->test('comments.thread', ['task' => $task])
            ->set('body', '<p>Hello</p>')
            ->set('notify', [(string) $subcontractor->id])
            ->call('post')
            ->assertHasErrors(['notify' => 'Only people who can see this side of the task can be notified.']);

        $this->assertSame(0, Comment::query()->count());
    }

    public function test_posting_with_files_stores_them_for_the_comments_side(): void
    {
        Storage::fake('attachments');
        $task = $this->taskIn(Project::factory()->create());

        Livewire::actingAs(User::factory()->admin()->create())->test('comments.thread', ['task' => $task])
            ->set('mode', 'subcontractor')
            ->set('files', [UploadedFile::fake()->create('spec.pdf', 120, 'application/pdf')])
            ->call('post')
            ->assertHasNoErrors()
            ->assertSet('files', [])
            ->assertSee('spec.pdf');

        $comment = Comment::query()->sole();
        $attachment = Attachment::query()->sole();
        $this->assertSame($comment->id, $attachment->comment_id);
        $this->assertSame(AttachmentAudience::Subcontractor, $attachment->audience);
        $this->assertSame('spec.pdf', $attachment->original_name);
        Storage::disk('attachments')->assertExists($attachment->path);
    }

    public function test_more_than_ten_files_on_one_comment_are_rejected(): void
    {
        Storage::fake('attachments');
        $task = $this->taskIn(Project::factory()->create());
        $files = array_map(fn (int $number): UploadedFile => UploadedFile::fake()->create("file-{$number}.txt", 1), range(1, 11));

        Livewire::actingAs(User::factory()->admin()->create())->test('comments.thread', ['task' => $task])
            ->set('files', $files)
            ->call('post')
            ->assertHasErrors(['files' => 'Attach at most 10 files.']);

        $this->assertSame(0, Comment::query()->count());
    }

    public function test_authors_edit_their_own_comment(): void
    {
        $this->freezeTime();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $comment = $this->comment($task, Side::Client, 'Original words', author: $client);

        Livewire::actingAs($client)->test('comments.thread', ['task' => $task])
            ->call('edit', $comment->id)
            ->assertSet('editingId', $comment->id)
            ->assertSet('editBody', '<p>Original words</p>')
            ->set('editBody', '<p>Better words</p>')
            ->call('saveEdit')
            ->assertHasNoErrors()
            ->assertSet('editingId', null)
            ->assertSee('Better words')
            ->assertSee('edited');

        $comment->refresh();
        $this->assertSame('<p>Better words</p>', $comment->body);
        $this->assertSame(now()->toDateTimeString(), $comment->edited_at?->toDateTimeString());
    }

    public function test_editing_someone_elses_comment_on_the_same_side_is_forbidden(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $comment = $this->comment($task, Side::Client, 'Admin words');

        Livewire::actingAs($this->userOfType(UserType::Client, $project))->test('comments.thread', ['task' => $task])
            ->call('edit', $comment->id)
            ->assertForbidden();
    }

    public function test_editing_or_deleting_a_comment_on_the_other_side_returns_404(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $subComment = $this->comment($task, Side::Subcontractor, 'Sub words');

        Livewire::actingAs($client)->test('comments.thread', ['task' => $task])->call('edit', $subComment->id)->assertNotFound();
        Livewire::actingAs($client)->test('comments.thread', ['task' => $task])->call('confirmDelete', $subComment->id)->assertNotFound();

        $this->assertNotSoftDeleted($subComment);
    }

    public function test_the_menu_offers_edit_on_own_comments_delete_to_authors_and_admins_and_transfer_to_admins(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $admin = User::factory()->admin()->create();
        $own = $this->comment($task, Side::Client, 'Own words', author: $client);
        $colleagues = $this->comment($task, Side::Client, 'Colleague words');

        $clientPermissions = Livewire::actingAs($client)->test('comments.thread', ['task' => $task])->instance()->permissions;
        $adminPermissions = Livewire::actingAs($admin)->test('comments.thread', ['task' => $task])->instance()->permissions;

        $this->assertSame(['edit' => true, 'delete' => true, 'transfer' => false], $clientPermissions[$own->id]);
        $this->assertSame(['edit' => false, 'delete' => false, 'transfer' => false], $clientPermissions[$colleagues->id]);
        $this->assertSame(['edit' => false, 'delete' => true, 'transfer' => true], $adminPermissions[$own->id]);
    }

    public function test_authors_delete_their_own_comment_after_confirming(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $comment = $this->comment($task, Side::Subcontractor, 'Delete me', author: $subcontractor);

        Livewire::actingAs($subcontractor)->test('comments.thread', ['task' => $task])
            ->call('confirmDelete', $comment->id)
            ->assertSet('deletingId', $comment->id)
            ->call('deleteComment')
            ->assertSet('deletingId', null)
            ->assertDontSee('Delete me');

        $this->assertSoftDeleted($comment);
    }

    public function test_admin_deletes_anyones_comment(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $comment = $this->comment($task, Side::Client, 'Client words', author: $this->userOfType(UserType::Client, $project));

        Livewire::actingAs(User::factory()->admin()->create())->test('comments.thread', ['task' => $task])
            ->call('confirmDelete', $comment->id)
            ->call('deleteComment');

        $this->assertSoftDeleted($comment);
    }

    public function test_deleting_someone_elses_comment_is_forbidden_for_non_admins(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $comment = $this->comment($task, Side::Client, 'Admin words');

        Livewire::actingAs($this->userOfType(UserType::Client, $project))->test('comments.thread', ['task' => $task])
            ->call('confirmDelete', $comment->id)
            ->assertForbidden();

        $this->assertNotSoftDeleted($comment);
    }

    public function test_opening_the_thread_marks_the_viewers_notifications_for_visible_comments_read(): void
    {
        $this->freezeTime();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $colleague = $this->userOfType(UserType::Client, $project);
        $thisTask = $this->comment($task, Side::Client, 'Notified here');
        $otherTask = $this->comment($this->taskIn($project), Side::Client, 'Notified elsewhere');
        $thisTask->recipients()->attach([$client->id, $colleague->id]);
        $otherTask->recipients()->attach($client->id);

        Livewire::actingAs($client)->test('comments.thread', ['task' => $task])->assertDispatched('notifications-read');

        $this->assertSame(now()->toDateTimeString(), (string) $this->readAt($thisTask, $client));
        $this->assertNull($this->readAt($thisTask, $colleague));
        $this->assertNull($this->readAt($otherTask, $client));
    }

    public function test_the_bell_refreshes_its_count_when_the_thread_marks_notifications_read(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $this->comment($task, Side::Client, 'Notified here')->recipients()->attach($client->id);
        $bell = Livewire::actingAs($client)->test('notifications.bell')->assertSeeHtml('data-test="notifications-unread-count"');

        Livewire::actingAs($client)->test('comments.thread', ['task' => $task])->assertDispatched('notifications-read');
        $bell->dispatch('notifications-read');

        $bell->assertDontSeeHtml('data-test="notifications-unread-count"');
    }

    public function test_opening_a_thread_with_nothing_unread_dispatches_nothing(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $this->comment($task, Side::Client, 'Not notified');

        Livewire::actingAs($this->userOfType(UserType::Client, $project))->test('comments.thread', ['task' => $task])
            ->assertNotDispatched('notifications-read');
    }

    public function test_actions_on_a_task_hidden_since_the_thread_opened_return_404(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $thread = Livewire::actingAs($this->userOfType(UserType::Client, $project))->test('comments.thread', ['task' => $task]);

        $task->forceFill(['hidden_from_clients' => true])->save();

        $thread->set('body', '<p>Too late</p>')->call('post')->assertNotFound();
        $this->assertSame(0, Comment::query()->count());
    }

    private function comment(Task $task, Side $side, string $text, mixed $createdAt = null, ?User $author = null): Comment
    {
        $comment = Comment::factory()->for($task)->create([
            'side' => $side,
            'body' => '<p>'.$text.'</p>',
            'body_text' => $text,
            'author_id' => $author?->id ?? User::factory()->admin(),
        ]);

        if ($createdAt !== null) {
            $comment->forceFill(['created_at' => $createdAt])->save();
        }

        return $comment;
    }

    private function readAt(Comment $comment, User $user): ?string
    {
        $readAt = DB::table('comment_recipients')->where('comment_id', $comment->id)->where('user_id', $user->id)->value('read_at');

        return $readAt === null ? null : (string) $readAt;
    }
}

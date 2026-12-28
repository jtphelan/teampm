<?php

namespace Tests\Feature\Import\Teamwork;

use App\Actions\Import\Teamwork\BuildTeamworkMap;
use App\Actions\Import\Teamwork\ImportLedger;
use App\Actions\Import\Teamwork\ImportReport;
use App\Actions\Import\Teamwork\ImportTeamworkFiles;
use App\Actions\Import\Teamwork\StagedSite;
use App\Actions\Import\Teamwork\TeamworkStaging;
use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Activity;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Notebook;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Imports a small agency: a client project (10) and a subcontractor project (20) merged into one, and a project that
 * is skipped (30). Avery is the admin, Casey the client, Sam the subcontractor; Olga and Kim have left, and Avery has an
 * old account too.
 */
class ImportTeamworkTest extends TestCase
{
    use RefreshDatabase;

    private const int AVERY = 1;

    private const int CASEY = 2;

    private const int SAM = 3;

    private const int OLD_AVERY = 4;

    private const int OLGA = 5;

    private const int KIM = 6;

    private const string IMAGE = 'https://files.example.test/pasted/shot.png';

    private string $path;

    /**
     * @var array<string, mixed>
     */
    private array $map;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().'/teamwork-'.Str::random(12);
        config(['services.teamwork' => ['site' => 'example.teamwork.com', 'token' => 'test-token', 'path' => $this->path]]);
        Storage::fake('attachments');
        Notification::fake();
        Mail::fake();
        Http::preventStrayRequests();
        $this->stageSite();
        $this->map = [
            'projects' => [['name' => 'Acme', 'company' => 'Acme Inc', 'archived' => false, 'sources' => [
                ['teamwork_id' => 10, 'side' => 'client'],
                ['teamwork_id' => 20, 'side' => 'subcontractor'],
            ]]],
            'skip_projects' => [['teamwork_id' => 30]],
            'task_pairs' => [],
            'people' => [
                $this->person(self::AVERY, 'Avery Admin', 'admin', 'create'),
                $this->person(self::CASEY, 'Casey Client', 'client', 'create', 'Acme Inc'),
                $this->person(self::SAM, 'Sam Sub', 'subcontractor', 'create'),
                [...$this->person(self::OLD_AVERY, 'Avery Admin', 'subcontractor', 'merge'), 'merge_into' => self::AVERY],
                $this->person(self::OLGA, 'Olga Former', 'subcontractor', 'placeholder'),
                $this->person(self::KIM, 'Kim Formerclient', 'client', 'placeholder'),
            ],
            'tags' => [['teamwork_id' => 7, 'name' => 'Ready for Testing', 'color' => 'green', 'import' => true], ['teamwork_id' => 8, 'name' => 'Junk', 'color' => 'zinc', 'import' => false]],
            'status_rules' => ['Ready for testing' => 'qa'],
        ];
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->path);

        parent::tearDown();
    }

    public function test_merged_projects_keep_each_sources_work_from_the_other_side(): void
    {
        $this->import();

        $project = Project::query()->sole();
        $client = $this->userNamed('Casey Client');
        $subcontractor = $this->userNamed('Sam Sub');
        $this->assertSame('Acme Inc', $project->company->name);
        $this->assertEqualsCanonicalizing([$client->id, $subcontractor->id], $project->members()->pluck('users.id')->all());
        $this->assertSame(['Website', 'Build', 'Teamwork time'], TaskList::query()->orderBy('position')->pluck('name')->all());
        $this->assertEqualsCanonicalizing(['Homepage copy', 'Old launch'], Task::query()->visibleTo($client)->pluck('title')->all());
        $this->assertNotContains('Homepage copy', Task::query()->visibleTo($subcontractor)->pluck('title')->all());
        $this->assertContains('Build the header', Task::query()->visibleTo($subcontractor)->pluck('title')->all());

        $task = $this->task('Build the header');
        $this->assertNull($task->client_description);
        $this->assertStringContainsString('Use the <strong>new</strong> logo', (string) $task->subcontractor_description);

        foreach ([[$client, 'Build the header'], [$subcontractor, 'Homepage copy']] as [$viewer, $hidden]) {
            $this->actingAs($viewer)->get(route('projects.show', [$project, 'incomplete' => 'false']))->assertOk()->assertDontSee($hidden);
        }
    }

    public function test_task_fields_survive_with_their_original_dates(): void
    {
        $this->import();

        $task = $this->task('Build the header');
        $this->assertSame(TaskStatus::QualityAssurance, $task->status);
        $this->assertSame(TaskPriority::High, $task->priority);
        $this->assertSame('2024-05-01', $task->due_on?->toDateString());
        $this->assertSame(90, $task->estimated_minutes);
        $this->assertSame('2024-04-01 10:00:00', $task->created_at?->toDateTimeString());
        $this->assertSame('2024-04-02 10:00:00', $task->updated_at?->toDateTimeString());
        $this->assertSame(['Ready for Testing'], $task->tags->pluck('name')->all());
        $this->assertSame(['Sam Sub'], $task->assignees->pluck('name')->all());

        $done = $this->task('Old launch');
        $this->assertSame(TaskStatus::Completed, $done->status);
        $this->assertSame('2023-01-05 09:00:00', $done->completed_at?->toDateTimeString());
    }

    public function test_subtasks_follow_their_parent_and_link_to_it(): void
    {
        $this->import();

        $titles = Task::query()->whereRelation('taskList', 'name', 'Build')->orderBy('position')->pluck('title')->all();
        $this->assertSame(['Build the header', 'Header on phones', 'Build the footer'], $titles);
        $this->assertStringContainsString(
            route('projects.tasks.show', [Project::query()->sole(), $this->task('Build the header')]),
            (string) $this->task('Header on phones')->subcontractor_description,
        );
    }

    public function test_comments_go_to_their_authors_side_with_their_dates_and_real_authors(): void
    {
        $this->import();

        $byText = Comment::query()->with('author')->get()->keyBy('body_text');
        $this->assertSame([Side::Client, 'Casey Client'], [$byText['Looks good']->side, $byText['Looks good']->author->name]);
        $this->assertSame([Side::Client, 'Avery Admin'], [$byText['Thanks Casey']->side, $byText['Thanks Casey']->author->name]);
        $this->assertSame([Side::Subcontractor, 'Avery Admin'], [$byText['From my old account']->side, $byText['From my old account']->author->name]);
        $this->assertSame('2024-04-03 08:00:00', $byText['Looks good']->created_at?->toDateTimeString());
        $this->assertNull($byText['Looks good']->edited_at);
        $this->assertSame('2024-04-04 09:30:00', $byText['Thanks Casey']->edited_at?->toDateTimeString());

        $former = $byText["Originally posted by Olga Former\nPushed it"];
        $this->assertSame([Side::Subcontractor, 'Former subcontractor (Teamwork)'], [$former->side, $former->author->name]);
        $this->assertFalse($former->author->isActive());
    }

    public function test_comments_on_files_follow_the_file_or_get_a_notebook(): void
    {
        $this->import();

        $onTask = Comment::query()->whereLike('body', '%Page two is wrong%')->sole();
        $this->assertSame('Build the header', $onTask->task->title);
        $this->assertStringContainsString('On the file task.pdf', $onTask->body_text);
        $notebook = Notebook::query()->where('title', 'Comments on files (Teamwork)')->sole();
        $this->assertSame(AttachmentAudience::Client, $notebook->audience);
        $this->assertStringContainsString('File: project.pdf', $notebook->body_text);
        $this->assertStringContainsString('Signed copy', $notebook->body_text);
    }

    public function test_a_source_for_both_sides_splits_each_conversation_by_who_was_in_it(): void
    {
        $this->map['projects'][0]['sources'][1]['side'] = 'both';
        $at = fn (int $minute): string => sprintf('2024-05-02T10:%02d:00Z', $minute);
        $this->stage('comments', [
            $this->comment(50, 20, 201, self::AVERY, 'Opening note', $at(0)),
            $this->comment(51, 20, 201, self::CASEY, 'Client question', $at(1)),
            $this->comment(52, 20, 201, self::AVERY, 'Answer to client', $at(2)),
            $this->comment(53, 20, 201, self::SAM, 'Sub question', $at(3)),
            $this->comment(54, 20, 201, self::AVERY, 'Answer to sub', $at(4)),
            $this->comment(55, 20, 202, self::AVERY, 'Talking to myself', $at(5)),
        ]);

        $this->import();

        $footer = $this->task('Build the footer');
        $this->assertFalse($footer->hidden_from_clients || $footer->hidden_from_subcontractors);
        $header = $this->task('Build the header');
        $this->assertNotNull($header->client_description);
        $this->assertSame($header->client_description, $header->subcontractor_description);
        $on = fn (Side $side): array => Comment::query()->where('side', $side)->orderBy('created_at')->pluck('body_text')->all();
        $this->assertSame(['Opening note', 'Client question', 'Answer to client'], $on(Side::Client));
        $this->assertSame(['Sub question', 'Answer to sub', 'Talking to myself'], $on(Side::Subcontractor));
        $this->assertSame(AttachmentAudience::Both, Notebook::query()->where('title', 'Links')->sole()->audience);
        $this->assertSame('Avery Admin', Notebook::query()->with('author')->where('title', 'Deploy steps')->sole()->author->name, 'Clients would learn the subcontractor’s name.');
        $this->assertSame(AttachmentAudience::AdminsOnly, Notebook::query()->where('title', 'Server access')->sole()->audience);
        $this->artisan('teamwork:verify')->assertSuccessful();
    }

    public function test_lists_finished_in_teamwork_come_last(): void
    {
        $this->stage('tasklists', array_map(fn (array $list): array => [...$list, 'status' => $list['id'] === 11 ? 'completed' : 'new'], app(TeamworkStaging::class)->rows('tasklists')));

        $this->import();

        $this->assertSame(['Build', 'Website'], TaskList::query()->whereIn('name', ['Build', 'Website'])->orderBy('position')->pluck('name')->all());
    }

    public function test_private_things_are_for_admins_only(): void
    {
        $this->import();

        $this->assertSame(0, Comment::query()->whereLike('body', '%hunter2%')->count());
        $private = Notebook::query()->where('title', 'Private comments (Teamwork)')->sole();
        $this->assertSame(AttachmentAudience::AdminsOnly, $private->audience);
        $this->assertStringContainsString('hunter2', $private->body);
        $this->assertStringContainsString('Build the header', $private->body);
        $this->assertSame(AttachmentAudience::AdminsOnly, Notebook::query()->where('title', 'Server access')->sole()->audience);
    }

    public function test_notebooks_messages_and_links_become_notebooks_for_the_sources_side(): void
    {
        $this->import();

        $message = Notebook::query()->where('title', 'Kickoff')->sole();
        $this->assertSame(AttachmentAudience::Client, $message->audience);
        $this->assertStringContainsString('Welcome aboard', $message->body);
        $this->assertStringContainsString('<h2>Discussion</h2><p><strong>Casey Client</strong>, Mar 2, 2024</p><p>Great</p>', $message->body);
        $this->assertStringContainsString('<strong>Team</strong>', $message->body, 'Clients never learn a subcontractor’s name.');
        $this->assertStringNotContainsString('Sam Sub', $message->body);

        $this->assertSame('Sam Sub', Notebook::query()->with('author')->where('title', 'Deploy steps')->sole()->author->name);

        $links = Notebook::query()->where('title', 'Links')->sole();
        $this->assertSame(AttachmentAudience::Subcontractor, $links->audience);
        $this->assertStringContainsString('href="https://docs.example.test/brief"', $links->body);
    }

    public function test_time_keeps_its_hours_and_finds_a_task(): void
    {
        $this->import();

        $entry = TimeEntry::query()->where('minutes', 45)->sole();
        $this->assertSame(['Sam Sub', 'Build the header', '2024-04-30'], [$entry->user->name, $entry->task->title, $entry->spent_on->toDateString()], 'A late evening in Chicago is the next day in UTC.');
        $this->assertSame('2024-05-01 04:15:00', $entry->ended_at?->toDateTimeString());
        $this->assertTrue($entry->billable);

        $general = TimeEntry::query()->with('task')->whereIn('minutes', [30, 60])->orderBy('minutes')->get();
        $this->assertSame(['General time (Teamwork: Acme Build)'], $general->pluck('task.title')->unique()->values()->all());
        $this->assertTrue($general->firstOrFail()->task->hidden_from_clients);
        $this->assertSame('Olga Former: Research', $general->last()?->description);
        $this->assertSame(135, (int) TimeEntry::query()->sum('minutes'));
    }

    public function test_importing_again_only_adds_what_is_new(): void
    {
        $this->import();
        $before = $this->counts();

        $this->import();
        $this->assertSame($before, $this->counts());

        $this->stage('comments', [...app(TeamworkStaging::class)->rows('comments'), $this->comment(99, 10, 100, self::CASEY, 'One more thing', '2024-06-01T08:00:00Z')]);
        $this->import();
        $this->assertSame($before['comments'] + 1, Comment::query()->count());
        $this->assertSame($before['tasks'], Task::query()->count());
    }

    public function test_former_people_can_have_their_own_account_that_cannot_sign_in(): void
    {
        $this->map['people'][4]['action'] = 'deactivated';

        $this->import();

        $olga = $this->userNamed('Olga Former');
        $this->assertFalse($olga->isActive());
        $this->assertSame('Research', $olga->timeEntries()->sole()->description, 'Their name is on the entry already.');
        $this->assertSame(['Pushed it'], Comment::query()->where('author_id', $olga->id)->pluck('body_text')->all());
        $this->assertFalse(Project::query()->sole()->members()->whereKey($olga->id)->exists());
        $this->assertFalse($this->task('Build the header')->assignees()->whereKey($olga->id)->exists());
    }

    public function test_nobody_is_told_and_nobody_can_sign_in_with_a_known_password(): void
    {
        $this->import();

        Notification::assertNothingSent();
        Mail::assertNothingOutgoing();
        $this->assertSame(0, DB::table('comment_recipients')->count());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_old_work_never_shows_up_as_new_activity(): void
    {
        $this->import(expectedOutput: 'Files not downloaded yet');

        foreach ([1, 2, 3, 4, 5] as $fileId) {
            $this->download(ImportTeamworkFiles::filePath($fileId), "file {$fileId}");
        }

        $this->import();

        $this->assertSame(5, Attachment::query()->count());
        $this->assertSame(0, Activity::query()->count());
    }

    public function test_an_existing_account_with_the_same_address_is_used(): void
    {
        $admin = User::factory()->admin()->create(['email' => '1@example.test', 'name' => 'Already Here']);

        $this->import();

        $this->assertTrue(Project::query()->sole()->owner?->is($admin));
        $this->assertSame('Already Here', $admin->refresh()->name);
        $this->assertSame(1, User::query()->where('type', 'admin')->count());
    }

    public function test_a_dry_run_reports_everything_and_keeps_nothing(): void
    {
        $this->writeMap();

        $this->artisan('teamwork:import --dry-run')->expectsOutputToContain('nothing was kept')->assertSuccessful();

        $this->assertSame(0, User::query()->count() + Project::query()->count() + Task::query()->count() + DB::table('teamwork_imports')->count());
    }

    public function test_an_unsafe_map_imports_nothing(): void
    {
        $this->map['skip_projects'] = [];
        $this->map['people'][1]['company'] = 'Someone Else';
        $this->map['task_pairs'] = [[100, 101]];
        $this->writeMap();

        $this->assertSame(Command::FAILURE, Artisan::call('teamwork:import'));
        $output = Artisan::output();
        $this->assertStringContainsString('Teamwork project Skipped (30) is in the map 0 times', $output);
        $this->assertStringContainsString('Casey Client is a client of Someone Else', $output);
        $this->assertStringContainsString('Task pair [100, 101]', $output);

        $this->assertSame(0, User::query()->count() + Project::query()->count());
    }

    public function test_a_confirmed_pair_becomes_one_task_with_both_sides(): void
    {
        $this->map['task_pairs'] = [[100, 200]];

        $this->import();

        $task = $this->task('Homepage copy');
        $this->assertSame('Shared tasks', TaskList::query()->orderBy('position')->firstOrFail()->name);
        $this->assertSame('Shared tasks', $task->taskList->name);
        $this->assertSame(0, Task::query()->where('title', 'Build the header')->count());
        $this->assertStringContainsString('Client words', (string) $task->client_description);
        $this->assertStringContainsString('new', (string) $task->subcontractor_description);
        $this->assertSame(['Casey Client', 'Avery Admin'], $task->comments()->where('side', Side::Client)->with('author')->oldest()->get()->pluck('author.name')->all());
        $this->assertTrue($task->comments()->where('side', Side::Subcontractor)->exists());
        $this->assertSame(1, Task::query()->visibleTo($this->userNamed('Casey Client'))->whereKey($task->id)->count());
        $this->assertSame(1, Task::query()->visibleTo($this->userNamed('Sam Sub'))->whereKey($task->id)->count());
        $this->assertStringNotContainsString('hunter2', Comment::query()->pluck('body')->implode(''));
        $this->artisan('teamwork:verify')->assertSuccessful();
    }

    public function test_files_can_follow_later_and_land_where_teamwork_showed_them(): void
    {
        $this->import(expectedOutput: 'Files not downloaded yet');
        $this->assertSame(0, Attachment::query()->count());

        foreach ([1, 2, 3, 4, 5] as $fileId) {
            $this->download(ImportTeamworkFiles::filePath($fileId), "file {$fileId}");
        }

        $this->import();

        $files = Attachment::query()->with(['task', 'comment'])->get()->keyBy('original_name');
        $this->assertSame(['Build the header', AttachmentAudience::Subcontractor], [$files['task.pdf']->task?->title, $files['task.pdf']->audience]);
        $this->assertSame(['Looks good', AttachmentAudience::Client], [$files['comment.pdf']->comment?->body_text, $files['comment.pdf']->audience]);
        $this->assertSame([null, 'Contracts', AttachmentAudience::Client], [$files['project.pdf']->task_id, $files['project.pdf']->folder, $files['project.pdf']->audience]);
        $this->assertSame([null, AttachmentAudience::AdminsOnly], [$files['private.pdf']->task_id, $files['private.pdf']->audience]);
        $this->assertSame([null, AttachmentAudience::AdminsOnly], [$files['on-private-comment.pdf']->task_id, $files['on-private-comment.pdf']->audience]);
        $this->assertSame('file 1', Storage::disk('attachments')->get($files['task.pdf']->path));

        $this->import();
        $this->assertSame(5, Attachment::query()->count());
    }

    public function test_pasted_images_are_attached_and_their_links_repointed_once_downloaded(): void
    {
        $this->import();
        $comment = Comment::query()->whereLike('body', '%shot.png%')->sole();
        $this->assertStringContainsString(self::IMAGE, $comment->body);

        $this->download(ImportTeamworkFiles::imagePath(self::IMAGE), 'png');
        $this->import();
        $this->import();

        $attachment = Attachment::query()->sole();
        $this->assertSame([$comment->id, Side::Client], [$attachment->comment_id, $comment->side]);
        $this->assertSame(AttachmentAudience::Client, $attachment->audience);
        $this->assertStringContainsString(route('attachments.show', $attachment), $comment->refresh()->body);
        $this->assertStringNotContainsString(self::IMAGE, $comment->body);
    }

    public function test_verify_passes_a_good_import_and_catches_a_leak_or_a_loss(): void
    {
        $this->import();
        $this->artisan('teamwork:verify')->expectsOutputToContain('Everything is accounted for')->assertSuccessful();

        $this->task('Build the header')->update(['hidden_from_clients' => false]);
        $this->artisan('teamwork:verify')->expectsOutputToContain("1 tasks aren't hidden from the client side")->assertFailed();

        $this->task('Build the header')->update(['hidden_from_clients' => true]);
        Notebook::query()->where('title', 'Server access')->sole()->forceFill(['audience' => AttachmentAudience::Both])->save();
        TimeEntry::query()->where('minutes', 45)->delete();
        $this->assertSame(Command::FAILURE, Artisan::call('teamwork:verify'));
        $output = Artisan::output();
        $this->assertStringContainsString("1 private notebooks aren't Admins only", $output);
        $this->assertStringContainsString('135 minutes were logged, but 90 were imported', $output);
    }

    private function import(?string $expectedOutput = null): void
    {
        $this->writeMap();

        // Each run of the command is its own process, so nothing may be remembered between them.
        foreach ([ImportLedger::class, ImportReport::class, StagedSite::class] as $singleton) {
            $this->app->forgetInstance($singleton);
        }

        $command = $this->artisan('teamwork:import');

        if ($expectedOutput !== null) {
            $command->expectsOutputToContain($expectedOutput);
        }

        $command->assertSuccessful()->run();
        $this->app->forgetInstance(ImportLedger::class);
    }

    private function writeMap(): void
    {
        File::ensureDirectoryExists($this->path);
        File::put($this->path.'/'.BuildTeamworkMap::FILE, (string) json_encode($this->map));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function stage(string $resource, array $rows): void
    {
        app(TeamworkStaging::class)->put($resource, $rows);
    }

    private function download(string $path, string $contents): void
    {
        File::ensureDirectoryExists(dirname("{$this->path}/{$path}"));
        File::put("{$this->path}/{$path}", $contents);
    }

    private function task(string $title): Task
    {
        return Task::query()->where('title', $title)->sole();
    }

    private function userNamed(string $name): User
    {
        return User::query()->where('name', $name)->sole();
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        return [
            'users' => User::query()->count(), 'projects' => Project::query()->count(), 'lists' => TaskList::query()->count(),
            'tasks' => Task::query()->count(), 'comments' => Comment::query()->count(), 'time' => TimeEntry::query()->count(),
            'notebooks' => Notebook::query()->count(), 'ledger' => DB::table('teamwork_imports')->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function person(int $id, string $name, string $type, string $action, ?string $company = null): array
    {
        return ['teamwork_id' => $id, 'name' => $name, 'email' => "{$id}@example.test", 'type' => $type, 'company' => $company, 'action' => $action, 'merge_into' => null];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function comment(int $id, int $projectId, int $taskId, int $personId, string $html, string $at, array $extra = []): array
    {
        return [
            'id' => $id, 'projectId' => $projectId, 'objectId' => $taskId, 'objectType' => 'task', 'postedByUserId' => $personId,
            'htmlBody' => "<div>{$html}</div>", 'body' => $html, 'postedDateTime' => $at, 'dateLastEdited' => $at,
            'deleted' => false, 'isPrivate' => false, 'fileIds' => [], ...$extra,
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function teamworkTask(int $id, int $listId, string $name, array $extra = []): array
    {
        return [
            'id' => $id, 'name' => $name, 'tasklistId' => $listId, 'description' => null, 'descriptionContentType' => 'TEXT', 'status' => 'new',
            'priority' => null, 'dueDate' => null, 'estimateMinutes' => 0, 'displayOrder' => $id, 'parentTaskId' => 0, 'tagIds' => null, 'attachments' => [],
            'assigneeUserIds' => [], 'createdByUserId' => self::AVERY, 'createdAt' => '2024-04-01T10:00:00Z', 'updatedAt' => '2024-04-02T10:00:00Z', 'completedAt' => null, ...$extra,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function file(int $id, int $projectId, string $name, bool $isPrivate = false, ?int $categoryId = null): array
    {
        return ['id' => $id, 'projectId' => $projectId, 'originalName' => $name, 'displayName' => $name, 'isPrivate' => $isPrivate, 'categoryId' => $categoryId, 'uploadedByUserID' => self::SAM, 'uploadedAt' => '2024-04-05T10:00:00Z', 'size' => 6];
    }

    /**
     * @return array<string, mixed>
     */
    private function timelog(int $id, ?int $taskId, int $personId, int $minutes, string $description = ''): array
    {
        return ['id' => $id, 'projectId' => 20, 'taskId' => $taskId, 'userId' => $personId, 'minutes' => $minutes, 'description' => $description, 'timeLogged' => '2024-05-01T03:30:00Z', 'hasStartTime' => true, 'isBillable' => true, 'deleted' => false, 'createdAt' => '2024-05-01T12:00:00Z', 'updatedAt' => null];
    }

    private function stageSite(): void
    {
        $project = fn (int $id, string $name): array => ['id' => $id, 'name' => $name, 'description' => '', 'createdAt' => '2024-03-01T10:00:00Z', 'updatedAt' => '2024-06-01T10:00:00Z'];
        $list = fn (int $id, int $projectId, string $name): array => ['id' => $id, 'projectId' => $projectId, 'name' => $name, 'description' => '', 'displayOrder' => 1, 'isPrivate' => false, 'createdAt' => '2024-03-01T10:00:00Z', 'updatedAt' => null];
        $notebook = fn (int $id, string $name, bool $isPrivate): array => ['id' => $id, 'projectId' => 20, 'name' => $name, 'contents' => "<p>{$name} text</p>", 'isPrivate' => $isPrivate, 'secureContent' => false, 'deleted' => false, 'createdBy' => self::SAM, 'createdByUserID' => self::SAM, 'createdAt' => '2024-03-01T10:00:00Z', 'updatedAt' => '2024-03-01T10:00:00Z'];

        foreach ([
            'people' => array_map(fn (int $id): array => ['id' => $id, 'siteOwner' => $id === self::AVERY, 'timezone' => 'America/Chicago', 'createdAt' => '2024-03-01T10:00:00Z'], range(1, 6)),
            'projects' => [$project(10, 'Acme Website'), $project(20, 'Acme Build'), $project(30, 'Skipped')],
            'members' => array_map(fn (array $pair): array => ['projectId' => $pair[0], 'personId' => $pair[1]], [[10, self::AVERY], [10, self::CASEY], [20, self::SAM], [20, self::OLGA]]),
            'tasklists' => [$list(11, 10, 'Website'), $list(21, 20, 'Build'), $list(31, 30, 'Hidden')],
            'tasks' => [
                $this->teamworkTask(100, 11, 'Homepage copy', ['description' => 'Client words']),
                $this->teamworkTask(101, 11, 'Old launch', ['status' => 'completed', 'completedAt' => '2023-01-05T09:00:00Z']),
                $this->teamworkTask(200, 21, 'Build the header', [
                    'description' => 'Use the **new** logo', 'priority' => 'high', 'dueDate' => '2024-05-01T00:00:00Z', 'estimateMinutes' => 90, 'tagIds' => [7, 8],
                    'assigneeUserIds' => [self::SAM, self::OLGA], 'attachments' => [['id' => 1, 'type' => 'files']],
                ]),
                $this->teamworkTask(201, 21, 'Build the footer'),
                $this->teamworkTask(202, 21, 'Header on phones', ['parentTaskId' => 200]),
                $this->teamworkTask(300, 31, 'Skipped task'),
            ],
            'comments' => [
                $this->comment(1, 10, 100, self::CASEY, 'Looks good', '2024-04-03T08:00:00Z', ['fileIds' => [2]]),
                $this->comment(2, 10, 100, self::AVERY, 'Thanks Casey', '2024-04-04T09:00:00Z', ['dateLastEdited' => '2024-04-04T09:30:00Z']),
                $this->comment(3, 20, 200, self::OLD_AVERY, 'From my old account', '2024-04-04T10:00:00Z'),
                $this->comment(4, 20, 200, self::OLGA, 'Pushed it', '2024-04-04T11:00:00Z'),
                $this->comment(5, 20, 200, self::SAM, 'Login: root / hunter2', '2024-04-04T12:00:00Z', ['isPrivate' => true, 'fileIds' => [5]]),
                $this->comment(6, 10, 101, self::KIM, 'See <img src="'.self::IMAGE.'">', '2023-01-04T10:00:00Z'),
                $this->comment(7, 30, 300, self::SAM, 'Skipped', '2024-04-04T12:00:00Z'),
                $this->comment(8, 20, 1, self::SAM, 'Page two is wrong', '2024-04-05T12:00:00Z', ['objectType' => 'file']),
                $this->comment(9, 10, 3, self::CASEY, 'Signed copy', '2024-04-05T12:00:00Z', ['objectType' => 'file']),
            ],
            'files' => [$this->file(1, 20, 'task.pdf'), $this->file(2, 10, 'comment.pdf'), $this->file(3, 10, 'project.pdf', categoryId: 70), $this->file(4, 10, 'private.pdf', isPrivate: true), $this->file(5, 20, 'on-private-comment.pdf'), $this->file(6, 99, 'deleted-project.pdf')],
            'file-categories' => [['id' => 70, 'name' => 'Contracts']],
            'timelogs' => [$this->timelog(1, 200, self::SAM, 45), $this->timelog(2, null, self::SAM, 30), $this->timelog(3, 999, self::OLGA, 60, 'Research')],
            'notebooks' => [$notebook(1, 'Deploy steps', false), $notebook(2, 'Server access', true)],
            'messages' => [['id' => 1, 'projectId' => 10, 'title' => 'Kickoff', 'body' => '<p>Welcome aboard</p>', 'lockdown' => null, 'author' => ['id' => self::AVERY], 'createdAt' => '2024-03-01T10:00:00Z', 'updatedAt' => null]],
            'message-replies' => [
                ['id' => 1, 'message' => ['id' => 1], 'status' => 'active', 'author' => ['id' => self::CASEY], 'body' => '<p>Great</p>', 'createdAt' => '2024-03-02T10:00:00Z'],
                ['id' => 2, 'message' => ['id' => 1], 'status' => 'active', 'author' => ['id' => self::SAM], 'body' => '<p>Ready</p>', 'createdAt' => '2024-03-03T10:00:00Z'],
            ],
            'links' => [['id' => '1', 'project-id' => '20', 'name' => 'Brief', 'code' => 'https://docs.example.test/brief', 'description' => '', 'private' => '0', 'created-by-userId' => (string) self::SAM, 'created-date' => '2024-03-01T10:00:00Z', 'updated-date' => '']],
            'tags' => [['id' => 7, 'name' => 'Ready for Testing'], ['id' => 8, 'name' => 'Junk']],
        ] as $resource => $rows) {
            $this->stage($resource, $rows);
        }
    }
}

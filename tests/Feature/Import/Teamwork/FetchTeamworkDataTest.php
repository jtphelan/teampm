<?php

namespace Tests\Feature\Import\Teamwork;

use App\Actions\Import\Teamwork\TeamworkClient;
use App\Actions\Import\Teamwork\TeamworkStaging;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

class FetchTeamworkDataTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().'/teamwork-'.Str::random(12);
        config(['services.teamwork' => ['site' => 'example.teamwork.com', 'token' => 'test-token', 'path' => $this->path]]);
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->path);

        parent::tearDown();
    }

    public function test_it_stages_every_page_of_every_resource_with_get_requests_only(): void
    {
        $this->fakeSite();

        $this->artisan('teamwork:fetch')->assertSuccessful();

        $staging = app(TeamworkStaging::class);
        $this->assertSame([1, 2, 3], array_column($staging->rows('tasks'), 'id'));
        $this->assertSame([['projectId' => 7, 'personId' => 70]], $staging->rows('members'));
        $this->assertSame([5], array_column($staging->rows('links'), 'id'));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($staging->path('raw/tasks.json'))), -4));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET');
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/tasks.json')
            && $request['includeCompletedTasks'] === 'true' && $request['includeArchivedProjects'] === 'true'
            && $request['showCompletedLists'] === 'true');
    }

    public function test_it_warns_when_comments_or_time_belong_to_tasks_that_were_not_returned(): void
    {
        $this->fakeSite();
        $this->artisan('teamwork:fetch')->doesntExpectOutputToContain('returned')->assertSuccessful();

        app(TeamworkStaging::class)->put('comments', [
            ['id' => 1, 'objectType' => 'task', 'objectId' => 1],
            ['id' => 2, 'objectType' => 'task', 'objectId' => 99],
            ['id' => 3, 'objectType' => 'notebook', 'objectId' => 98],
        ]);
        app(TeamworkStaging::class)->put('timelogs', [['id' => 1, 'taskId' => 99], ['id' => 2, 'taskId' => null]]);

        $this->artisan('teamwork:fetch')->expectsOutputToContain('1 comments and 1 time entries belong to 1 tasks')->assertSuccessful();
    }

    public function test_a_second_run_asks_teamwork_for_nothing_unless_fresh(): void
    {
        $this->fakeSite();
        $this->artisan('teamwork:fetch')->assertSuccessful();
        $afterFirstRun = app(TeamworkClient::class)->requestCount();

        $this->artisan('teamwork:fetch')->assertSuccessful();
        $this->assertSame($afterFirstRun, app(TeamworkClient::class)->requestCount());

        $this->artisan('teamwork:fetch --fresh')->assertSuccessful();
        $this->assertGreaterThan($afterFirstRun, app(TeamworkClient::class)->requestCount());
    }

    public function test_it_warns_when_teamwork_counts_more_rows_than_it_returned(): void
    {
        $this->fakeSite(taskCount: 9);

        $this->artisan('teamwork:fetch')->expectsOutputToContain('Teamwork counts 9')->assertSuccessful();
    }

    public function test_a_stopped_run_fails_and_keeps_what_it_already_staged(): void
    {
        Http::fake([
            '*/companies.json*' => Http::response(['companies' => [['id' => 1]], 'meta' => ['page' => ['hasMore' => false, 'count' => 1]]]),
            '*' => Http::response([], 429),
        ]);

        $this->artisan('teamwork:fetch')->assertFailed();

        $this->assertTrue(app(TeamworkStaging::class)->has('companies'));
        $this->assertFalse(app(TeamworkStaging::class)->has('people'));
    }

    /**
     * A site with one project (7), three tasks over two pages (one repeated), one member and one link.
     */
    private function fakeSite(int $taskCount = 3): void
    {
        $page = fn (string $key, array $rows, int $count, bool $hasMore = false): array => [
            $key => $rows,
            'meta' => ['page' => ['hasMore' => $hasMore, 'count' => $count]],
        ];

        Http::fake([
            '*/projects/7/people.json*' => Http::response($page('people', [['id' => 70]], 1)),
            '*/v3/projects.json*' => Http::response($page('projects', [['id' => 7]], 1)),
            '*/v3/tasks.json*' => fn (Request $request) => Http::response((int) $request['page'] === 1
                ? $page('tasks', [['id' => 1], ['id' => 2]], $taskCount, hasMore: true)
                : $page('tasks', [['id' => 2], ['id' => 3]], $taskCount)),
            '*/links.json*' => Http::response(['projects' => [['links' => [['id' => 5]]]]], 200, ['X-Pages' => '1']),
            '*' => Http::response(['meta' => ['page' => ['hasMore' => false, 'count' => 0]]]),
        ]);
    }
}

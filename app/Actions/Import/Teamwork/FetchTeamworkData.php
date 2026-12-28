<?php

namespace App\Actions\Import\Teamwork;

use Closure;
use Illuminate\Http\Client\RequestException;

/**
 * Copies every record of the Teamwork site into the staging area, except the files' contents.
 */
class FetchTeamworkData
{
    /**
     * The v3 listings to copy, by resource: the listing's path and key, and its filters. Teamwork leaves archived
     * projects, completed tasks and (separately) every task in a completed list out of its listings, and out of their
     * totals, unless asked for.
     *
     * @var array<string, array{path: string, key: string, query: array<string, string>}>
     */
    private const array LISTINGS = [
        'companies' => ['path' => 'companies', 'key' => 'companies', 'query' => []],
        'people' => ['path' => 'people', 'key' => 'people', 'query' => ['showDeleted' => 'true']],
        'projects' => ['path' => 'projects', 'key' => 'projects', 'query' => [
            'includeArchivedProjects' => 'true',
            'projectStatuses' => 'active,current,late,upcoming,completed,archived',
        ]],
        'tags' => ['path' => 'tags', 'key' => 'tags', 'query' => []],
        'tasklists' => ['path' => 'tasklists', 'key' => 'tasklists', 'query' => ['includeArchivedProjects' => 'true', 'showCompleted' => 'true']],
        'tasks' => ['path' => 'tasks', 'key' => 'tasks', 'query' => [
            'includeArchivedProjects' => 'true',
            'includeCompletedTasks' => 'true',
            'showCompletedLists' => 'true',
            'include' => 'attachments',
        ]],
        'comments' => ['path' => 'comments', 'key' => 'comments', 'query' => ['includeArchivedProjects' => 'true']],
        'files' => ['path' => 'files', 'key' => 'files', 'query' => ['includeArchivedProjects' => 'true']],
        'timelogs' => ['path' => 'time', 'key' => 'timelogs', 'query' => ['includeArchivedProjects' => 'true']],
        'notebooks' => ['path' => 'notebooks', 'key' => 'notebooks', 'query' => ['includeArchivedProjects' => 'true', 'includeContents' => 'true']],
        'messages' => ['path' => 'messages', 'key' => 'messages', 'query' => ['includeArchivedProjects' => 'true']],
        'message-replies' => ['path' => 'messagereplies', 'key' => 'messageReplies', 'query' => []],
    ];

    public function __construct(private TeamworkClient $client, private TeamworkStaging $staging) {}

    /**
     * Copy each resource that isn't staged yet, or all of them again when fresh. Reports each one as it lands, with a
     * warning when Teamwork's own total disagrees with what came back.
     *
     * @param  Closure(string $resource, int $count, string|null $warning): void  $report
     *
     * @throws TeamworkFetchStopped when the run must not continue
     * @throws RequestException when Teamwork answers with an unexpected error
     */
    public function handle(bool $fresh, Closure $report): void
    {
        foreach (self::LISTINGS as $resource => $listing) {
            $this->stage($resource, $fresh, $report, fn (): array => $this->listing($listing['path'], $listing['key'], $listing['query']));
        }

        $this->stage('members', $fresh, $report, fn (): array => [$this->members(), null]);
        $this->stage('links', $fresh, $report, fn (): array => [$this->links(), null]);
        $this->stage('file-categories', $fresh, $report, fn (): array => [$this->fileCategories(), null]);
    }

    /**
     * How many staged comments and time entries belong to a task that isn't staged. Teamwork's totals can't show this:
     * they leave out whatever the listing does.
     *
     * @return array{comments: int, timelogs: int, tasks: int}
     */
    public function orphans(): array
    {
        $known = array_flip(array_column($this->staging->rows('tasks'), 'id'));
        $missing = fn (array $taskIds): array => array_filter($taskIds, fn (int $taskId): bool => $taskId !== 0 && ! isset($known[$taskId]));

        $comments = $missing(array_map(
            fn (array $comment): int => $comment['objectType'] === 'task' ? (int) $comment['objectId'] : 0,
            $this->staging->rows('comments'),
        ));
        $timelogs = $missing(array_map(fn (array $timelog): int => (int) ($timelog['taskId'] ?? 0), $this->staging->rows('timelogs')));

        return ['comments' => count($comments), 'timelogs' => count($timelogs), 'tasks' => count(array_unique([...$comments, ...$timelogs]))];
    }

    /**
     * @param  Closure(string $resource, int $count, string|null $warning): void  $report
     * @param  Closure(): array{list<array<string, mixed>>, int|null}  $fetch
     */
    private function stage(string $resource, bool $fresh, Closure $report, Closure $fetch): void
    {
        if (! $fresh && $this->staging->has($resource)) {
            $report($resource, count($this->staging->rows($resource)), null);

            return;
        }

        [$rows, $expected] = $fetch();
        $this->staging->put($resource, $rows);

        $count = count($rows);
        $report($resource, $count, $expected === null || $expected === $count ? null : "Teamwork counts {$expected}");
    }

    /**
     * Every row of a listing, once each: rows can shift between pages when someone is working in Teamwork meanwhile.
     *
     * @param  array<string, string>  $query
     * @return array{list<array<string, mixed>>, int|null}
     */
    private function listing(string $path, string $key, array $query): array
    {
        $rows = [];
        $expected = null;

        foreach ($this->client->pages("projects/api/v3/{$path}.json", [...$query, 'skipCounts' => 'false']) as $page) {
            $expected ??= data_get($page, 'meta.page.count');

            foreach ($page[$key] ?? [] as $row) {
                $rows[$row['id']] = $row;
            }
        }

        return [array_values($rows), is_int($expected) ? $expected : null];
    }

    /**
     * Who belongs to each project, as project and person ids.
     *
     * @return list<array{projectId: int, personId: int}>
     */
    private function members(): array
    {
        $members = [];

        foreach ($this->staging->rows('projects') as $project) {
            foreach ($this->client->pages("projects/api/v3/projects/{$project['id']}/people.json") as $page) {
                foreach ($page['people'] ?? [] as $person) {
                    $members[] = ['projectId' => $project['id'], 'personId' => $person['id']];
                }
            }
        }

        return $members;
    }

    /**
     * The projects' links, which only the v1 API lists (nested in their projects).
     *
     * @return list<array<string, mixed>>
     */
    private function links(): array
    {
        $links = [];
        $page = 1;

        do {
            $response = $this->client->request('links.json', ['page' => $page, 'pageSize' => 250]);

            foreach ($response->json('projects') ?? [] as $project) {
                foreach ($project['links'] ?? [] as $link) {
                    $links[] = $link;
                }
            }
        } while ($page++ < (int) $response->header('X-Pages'));

        return $links;
    }

    /**
     * The folders of each project's files, which only the v1 API lists.
     *
     * @return list<array{id: int, name: string}>
     */
    private function fileCategories(): array
    {
        $categories = [];

        foreach ($this->staging->rows('projects') as $project) {
            foreach ($this->client->get("projects/{$project['id']}/fileCategories.json")['categories'] ?? [] as $category) {
                $categories[] = ['id' => (int) $category['id'], 'name' => (string) $category['name']];
            }
        }

        return $categories;
    }
}

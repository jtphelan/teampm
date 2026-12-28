<?php

namespace App\Actions\Import\Teamwork;

use App\Actions\Admin\Tags\TagPalette;
use App\Enums\Side;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Proposes how the staged Teamwork site becomes TeamPM records: which Teamwork projects make up each project and on
 * which side, who each person becomes, and how tags and statuses translate. The result is a file the user edits before
 * importing; anything already in it is kept, so running this again only adds what is new.
 */
class BuildTeamworkMap
{
    public const string FILE = 'mapping.json';

    /**
     * The section of ideas. Its name says so because editing it does nothing: a merge is made by moving sources into one
     * project.
     */
    public const string SUGGESTIONS = 'suggestions_only__edit_projects_to_merge';

    /**
     * What an open task's tag says about its status. Teamwork itself only knows open and completed.
     *
     * @var array<string, TaskStatus>
     */
    private const array STATUS_RULES = [
        'In progress' => TaskStatus::InProgress,
        'Ready for Testing' => TaskStatus::QualityAssurance,
        'Needs review' => TaskStatus::QualityAssurance,
    ];

    /**
     * Each palette color's hex value, to find the nearest one to a Teamwork color.
     *
     * @var array<string, string>
     */
    private const array PALETTE_HEX = [
        'zinc' => '71717a', 'red' => 'ef4444', 'orange' => 'f97316', 'amber' => 'f59e0b', 'yellow' => 'eab308', 'lime' => '84cc16',
        'green' => '22c55e', 'emerald' => '10b981', 'teal' => '14b8a6', 'cyan' => '06b6d4', 'sky' => '0ea5e9', 'blue' => '3b82f6',
        'indigo' => '6366f1', 'violet' => '8b5cf6', 'purple' => 'a855f7', 'fuchsia' => 'd946ef', 'pink' => 'ec4899', 'rose' => 'f43f5e',
    ];

    public function __construct(private TeamworkStaging $staging) {}

    /**
     * Build the map on top of an existing one.
     *
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    public function handle(array $existing = []): array
    {
        $people = $this->people($existing['people'] ?? []);
        $projects = $this->projects($existing['projects'] ?? [], $existing['skip_projects'] ?? [], $people);

        return [
            'projects' => $projects,
            'skip_projects' => $existing['skip_projects'] ?? [],
            'task_pairs' => $existing['task_pairs'] ?? [],
            'people' => $people,
            'tags' => $this->tags($existing['tags'] ?? []),
            'status_rules' => $existing['status_rules'] ?? array_map(fn (TaskStatus $status): string => $status->value, self::STATUS_RULES),
            self::SUGGESTIONS => [
                'merges' => $this->suggestedMerges($projects),
                'task_pairs' => $this->suggestedTaskPairs($projects, $existing['task_pairs'] ?? []),
            ],
        ];
    }

    /**
     * One entry per Teamwork person. Active people get an account, former ones are left to a placeholder, and a second
     * account of someone who is still active is merged into the one they use.
     *
     * @param  list<array<string, mixed>>  $existing
     * @return list<array<string, mixed>>
     */
    private function people(array $existing): array
    {
        $companies = $this->keyed('companies');
        $people = $this->keyed('people');
        $clientCompanyIds = $this->clientCompanyIds();
        $activeByName = $people->reject(fn (array $person): bool => $person['deleted'])->keyBy(fn (array $person): string => $this->name($person));
        $kept = collect($existing)->keyBy('teamwork_id');

        return array_values($people->map(function (array $person) use ($companies, $clientCompanyIds, $activeByName, $kept): array {
            if ($kept->has($person['id'])) {
                return $kept[$person['id']];
            }

            $company = $companies[$person['companyId'] ?? 0] ?? null;
            $current = $activeByName[$this->name($person)] ?? null;
            $type = match (true) {
                ($company['isOwner'] ?? false) => UserType::Admin,
                ($person['isClientUser'] ?? false), in_array($person['companyId'] ?? 0, $clientCompanyIds, true) => UserType::Client,
                default => UserType::Subcontractor,
            };

            return [
                'teamwork_id' => $person['id'],
                'name' => $this->name($person),
                'email' => Str::lower((string) $person['email']),
                'teamwork_company' => $company['name'] ?? null,
                'type' => $type->value,
                'company' => $type === UserType::Client ? ($company['name'] ?? null) : null,
                'action' => match (true) {
                    ! $person['deleted'] => 'create',
                    $current !== null => 'merge',
                    default => 'placeholder',
                },
                'merge_into' => $person['deleted'] && $current !== null ? $current['id'] : null,
            ];
        })->sortBy(fn (array $person): string => array_search($person['action'], ['create', 'merge', 'placeholder'], true).$person['name'])->all());
    }

    /**
     * Each person's type by Teamwork id. Someone's old account counts as the account it merges into: an admin's comments
     * from years ago are still an admin's.
     *
     * @param  list<array<string, mixed>>  $people
     * @return Collection<int, string>
     */
    private function effectiveTypes(array $people): Collection
    {
        $byId = collect($people)->keyBy('teamwork_id');

        return $byId->map(fn (array $person): string => $byId[$person['merge_into'] ?? 0]['type'] ?? $person['type']);
    }

    /**
     * Companies that own a project and whose people never logged time: clients don't, subcontractors do.
     *
     * @return list<int>
     */
    private function clientCompanyIds(): array
    {
        $people = $this->keyed('people');
        $companies = $this->keyed('companies');
        $worked = collect($this->staging->rows('timelogs'))->pluck('userId')->unique()
            ->map(fn (int $personId): int => $people[$personId]['companyId'] ?? 0);

        return array_values($this->keyed('projects')->map(fn (array $project): int => (int) $project['companyId'])->unique()
            ->reject(fn (int $companyId): bool => ($companies[$companyId]['isOwner'] ?? false) || $worked->contains($companyId))
            ->all());
    }

    /**
     * One target per Teamwork project that isn't in the map yet.
     *
     * @param  list<array<string, mixed>>  $existing
     * @param  list<array<string, mixed>>  $skipped
     * @param  list<array<string, mixed>>  $people
     * @return list<array<string, mixed>>
     */
    private function projects(array $existing, array $skipped, array $people): array
    {
        $mapped = collect($existing)->flatMap(fn (array $target): array => $target['sources'])->concat($skipped)->pluck('teamwork_id');
        $types = $this->effectiveTypes($people);
        $companies = $this->keyed('companies');
        $peopleById = $this->keyed('people');
        $listProjects = collect($this->staging->rows('tasklists'))->pluck('projectId', 'id');
        $taskCounts = collect($this->staging->rows('tasks'))->countBy(fn (array $task): int => $listProjects[$task['tasklistId']] ?? 0);
        $files = collect($this->staging->rows('files'))->countBy('projectId');
        $comments = collect($this->staging->rows('comments'))->where('deleted', false)->groupBy('projectId');
        $members = collect($this->staging->rows('members'))->groupBy('projectId');
        $clientCompanyIds = $this->clientCompanyIds();

        $added = $this->keyed('projects')->except($mapped->all())->map(function (array $project) use ($types, $companies, $peopleById, $taskCounts, $files, $comments, $members, $clientCompanyIds): array {
            $id = $project['id'];
            $authors = ($comments[$id] ?? collect())->countBy(fn (array $comment): string => $types[$comment['postedByUserId']] ?? 'unknown');
            $memberIds = ($members[$id] ?? collect())->pluck('personId');
            $memberTypes = $memberIds->countBy(fn (int $personId): string => $types[$personId] ?? 'unknown');
            $clients = $authors->get('client', 0) + $memberTypes->get('client', 0);
            $subcontractors = $authors->get('subcontractor', 0) + $memberTypes->get('subcontractor', 0);
            $company = $companies[$project['companyId']] ?? null;

            if (! in_array($project['companyId'], $clientCompanyIds, true)) {
                $clientCompanyId = $memberIds->filter(fn (int $personId): bool => $types[$personId] === 'client')
                    ->map(fn (int $personId): int => $peopleById[$personId]['companyId'])->countBy()->sortDesc()->keys()->first();
                $company = $companies[$clientCompanyId] ?? null;
            }

            return [
                'name' => $project['name'],
                'company' => $company['name'] ?? $project['name'],
                'archived' => $project['status'] !== 'active',
                'sources' => [[
                    'teamwork_id' => $id,
                    'teamwork_name' => $project['name'],
                    'side' => ($clients > $subcontractors ? Side::Client : Side::Subcontractor)->value,
                    'why' => match (true) {
                        $clients > 0 && $subcontractors > 0 => "CHECK: both sides took part ({$clients} client, {$subcontractors} subcontractor)",
                        $clients > 0 => 'only clients took part',
                        $subcontractors > 0 => 'only subcontractors took part',
                        default => 'CHECK: only admins took part, so clients are kept out',
                    },
                    'tasks' => $taskCounts->get($id, 0),
                    'comments' => ($comments[$id] ?? collect())->count(),
                    'files' => $files->get($id, 0),
                ]],
            ];
        })->values()->all();

        return array_values(collect($existing)->concat($added)->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->all());
    }

    /**
     * Pairs of targets that look like the client and the subcontractor half of the same work: names that start with the
     * same word, on opposite sides.
     *
     * @param  list<array<string, mixed>>  $projects
     * @return list<string>
     */
    private function suggestedMerges(array $projects): array
    {
        $single = collect($projects)->filter(fn (array $target): bool => count($target['sources']) === 1);
        $suggestions = [];

        foreach ($single as $client) {
            foreach ($single as $subcontractor) {
                if ($client['sources'][0]['side'] === Side::Client->value
                    && $subcontractor['sources'][0]['side'] === Side::Subcontractor->value
                    && Str::lower(Str::before($client['name'], ' ')) === Str::lower(Str::before($subcontractor['name'], ' '))) {
                    $suggestions[] = "{$client['name']} (client) + {$subcontractor['name']} (subcontractor)";
                }
            }
        }

        return $suggestions;
    }

    /**
     * Tasks with the same title on opposite sides of a merged target.
     *
     * @param  list<array<string, mixed>>  $projects
     * @param  list<array{int, int}>  $confirmed
     * @return list<array{title: string, pair: array{int, int}}>
     */
    private function suggestedTaskPairs(array $projects, array $confirmed): array
    {
        $listProjects = collect($this->staging->rows('tasklists'))->pluck('projectId', 'id');
        $tasks = collect($this->staging->rows('tasks'))->groupBy(fn (array $task): int => $listProjects[$task['tasklistId']] ?? 0);
        $suggestions = [];

        foreach ($projects as $target) {
            $bySide = [Side::Client->value => [], Side::Subcontractor->value => []];

            foreach ($target['sources'] as $source) {
                foreach ($tasks->get($source['teamwork_id'], new Collection) as $task) {
                    $bySide[$source['side']][Str::slug($task['name'])] = $task;
                }
            }

            foreach ($bySide[Side::Client->value] as $title => $task) {
                $pair = [$task['id'], $bySide[Side::Subcontractor->value][$title]['id'] ?? 0];

                if ($title !== '' && $pair[1] !== 0 && ! in_array($pair, $confirmed, true)) {
                    $suggestions[] = ['title' => $task['name'], 'pair' => $pair];
                }
            }
        }

        return $suggestions;
    }

    /**
     * One entry per tag, in the nearest palette color. Tags no task uses are left out unless the user turns them on.
     *
     * @param  list<array<string, mixed>>  $existing
     * @return list<array<string, mixed>>
     */
    private function tags(array $existing): array
    {
        $kept = collect($existing)->keyBy('teamwork_id');
        $uses = collect($this->staging->rows('tasks'))->flatMap(fn (array $task): array => $task['tagIds'] ?? [])->countBy();

        return array_values($this->keyed('tags')->map(fn (array $tag): array => $kept[$tag['id']] ?? [
            'teamwork_id' => $tag['id'],
            'name' => $tag['name'],
            'color' => $this->nearestColor((string) ($tag['color'] ?? '')),
            'tasks' => $uses->get($tag['id'], 0),
            'import' => $uses->get($tag['id'], 0) > 0,
        ])->sortByDesc('tasks')->all());
    }

    /**
     * The palette color closest to a hex color, or the default for anything else.
     */
    private function nearestColor(string $hex): string
    {
        $hex = ltrim($hex, '#');

        if (preg_match('/^[0-9a-f]{6}$/i', $hex) !== 1) {
            return TagPalette::COLORS[0];
        }

        $channels = fn (string $color): array => array_map(hexdec(...), str_split($color, 2));
        [$red, $green, $blue] = $channels($hex);

        return (string) collect(self::PALETTE_HEX)->map(function (string $color) use ($channels, $red, $green, $blue): int|float {
            [$paletteRed, $paletteGreen, $paletteBlue] = $channels($color);

            return ($red - $paletteRed) ** 2 + ($green - $paletteGreen) ** 2 + ($blue - $paletteBlue) ** 2;
        })->sort()->keys()->first();
    }

    /**
     * @param  array<string, mixed>  $person
     */
    private function name(array $person): string
    {
        return Str::squish($person['firstName'].' '.$person['lastName']);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function keyed(string $resource): Collection
    {
        return collect($this->staging->rows($resource))->keyBy('id');
    }
}

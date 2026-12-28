<?php

namespace App\Actions\Import\Teamwork;

use App\Actions\Admin\Tags\TagPalette;
use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\User;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The migration map as the user left it, and the checks it must pass before anything is imported.
 */
class MigrationMap
{
    /**
     * What may become of a person: their own account, their other account, a shared placeholder, or their own
     * account that can't sign in.
     */
    public const array ACTIONS = ['create', 'merge', 'placeholder', 'deactivated'];

    /**
     * @param  array<string, mixed>  $map
     */
    public function __construct(private array $map) {}

    /**
     * @throws RuntimeException when there is no map yet
     */
    public static function load(TeamworkStaging $staging, Filesystem $files): self
    {
        $path = $staging->path(BuildTeamworkMap::FILE);

        if (! $files->exists($path)) {
            throw new RuntimeException('There is no migration map yet. Run teamwork:map first.');
        }

        return new self($files->json($path, JSON_THROW_ON_ERROR));
    }

    /**
     * The projects to create, each with its Teamwork sources in the order the user gave them. A source is for clients,
     * for subcontractors, or for both.
     *
     * @return Collection<int, array{name: string, company: string, archived: bool, sources: list<array{teamwork_id: int, audience: AttachmentAudience}>}>
     */
    public function projects(): Collection
    {
        return $this->section('projects')->map(fn (array $target): array => [
            'name' => (string) $target['name'],
            'company' => (string) $target['company'],
            'archived' => (bool) $target['archived'],
            'sources' => array_values($this->sources($target)
                ->map(fn (array $source): array => ['teamwork_id' => (int) $source['teamwork_id'], 'audience' => AttachmentAudience::from($source['side'])])->all()),
        ])->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function people(): Collection
    {
        return $this->section('people')->keyBy('teamwork_id');
    }

    /**
     * The tags to import, by Teamwork id.
     *
     * @return array<int, array<string, mixed>>
     */
    public function tags(): array
    {
        return $this->section('tags')
            ->filter(fn (array $tag): bool => (bool) ($tag['import'] ?? false))
            ->keyBy(fn (array $tag): int => (int) $tag['teamwork_id'])->all();
    }

    /**
     * The status an open task gets from its tags, by lowercase tag name.
     *
     * @return array<string, TaskStatus>
     */
    public function statusRules(): array
    {
        return collect($this->statusRuleValues())
            ->mapWithKeys(fn (string $status, string $tag): array => [Str::lower($tag) => TaskStatus::from($status)])->all();
    }

    /**
     * Client task ids by the subcontractor task they are combined with.
     *
     * @return array<int, int>
     */
    public function taskPairs(): array
    {
        return array_column($this->pairs(), 0, 1);
    }

    /**
     * Everything wrong with the map, in words. An empty list means it is safe to import.
     *
     * @return list<string>
     */
    public function problems(StagedSite $site): array
    {
        return [...$this->projectProblems($site), ...$this->peopleProblems($site), ...$this->otherProblems($site)];
    }

    /**
     * @return list<string>
     */
    private function projectProblems(StagedSite $site): array
    {
        $problems = [];
        $sources = $this->section('projects')->flatMap(fn (array $target): Collection => $this->sources($target));
        $placed = $sources->concat($this->section('skip_projects'))->map(fn (array $source): int => (int) $source['teamwork_id'])->countBy();

        foreach ($site->all('projects') as $id => $project) {
            $times = $placed->get($id, 0);

            if ($times !== 1) {
                $problems[] = "Teamwork project {$project['name']} ({$id}) is in the map {$times} times. List it once, in projects or in skip_projects.";
            }
        }

        foreach ($placed->keys()->diff($site->all('projects')->keys()) as $unknown) {
            $problems[] = "Teamwork project {$unknown} isn't in the fetched data.";
        }

        foreach ($this->section('projects') as $target) {
            $name = $target['name'] ?? '';

            if (blank($name) || blank($target['company'] ?? null)) {
                $problems[] = "Project \"{$name}\" needs a name and a company.";
            }

            foreach ($this->sources($target) as $source) {
                if (! in_array(AttachmentAudience::tryFrom((string) ($source['side'] ?? '')), AttachmentAudience::forImportSources(), true)) {
                    $problems[] = "Project \"{$name}\": the side of {$source['teamwork_id']} must be client, subcontractor or both.";
                }
            }

            foreach ($this->sources($target)->flatMap(fn (array $source): array => $site->memberIds((int) $source['teamwork_id']))->unique() as $personId) {
                $person = $this->resolve($personId);

                if ($person !== null && $person['type'] === UserType::Client->value && in_array($person['action'], ['create', 'deactivated'], true) && $person['company'] !== $target['company']) {
                    $problems[] = "Project \"{$name}\" belongs to {$target['company']}, but its member {$person['name']} is a client of ".($person['company'] ?? 'no company').'.';
                }
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function peopleProblems(StagedSite $site): array
    {
        $problems = [];
        $people = $this->people();

        foreach ($site->all('people')->keys()->diff($people->keys()) as $missing) {
            $problems[] = "Teamwork person {$missing} is missing from the map. Run teamwork:map again.";
        }

        foreach ($people as $person) {
            $who = "{$person['name']} ({$person['teamwork_id']})";

            if (! in_array($person['action'], self::ACTIONS, true)) {
                $problems[] = "{$who}: action must be one of ".implode(', ', self::ACTIONS).'.';
            } elseif ($person['action'] === 'merge' && ! in_array($people[$person['merge_into'] ?? 0]['action'] ?? null, ['create', 'deactivated'], true)) {
                $problems[] = "{$who}: merge_into must be someone who gets their own account.";
            }

            if (UserType::tryFrom((string) $person['type']) === null) {
                $problems[] = "{$who}: type must be admin, client or subcontractor.";
            } elseif ($person['type'] === UserType::Client->value && in_array($person['action'], ['create', 'deactivated'], true) && blank($person['company'])) {
                $problems[] = "{$who}: a client needs a company.";
            }
        }

        $accounts = $people->filter(fn (array $person): bool => in_array($person['action'], ['create', 'deactivated'], true));

        foreach ($accounts->countBy(fn (array $person): string => Str::lower((string) $person['email'])) as $email => $count) {
            if ($email === '' || $count > 1) {
                $problems[] = $email === '' ? 'Someone who gets an account has no email address.' : "{$email} is used by {$count} accounts. Merge one into the other.";
            }
        }

        foreach (User::query()->whereIn('email', $accounts->pluck('email'))->get() as $user) {
            $person = $accounts->first(fn (array $person): bool => Str::lower((string) $person['email']) === Str::lower($user->email));

            if ($person !== null && $person['type'] !== $user->type->value) {
                $problems[] = "{$user->email} already has a {$user->type->value} account here, but the map says {$person['type']}.";
            }
        }

        if ($accounts->where('type', UserType::Admin->value)->where('action', 'create')->isEmpty()) {
            $problems[] = 'At least one person must become an admin; projects need an owner.';
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function otherProblems(StagedSite $site): array
    {
        $problems = [];

        foreach ($this->tags() as $tag) {
            if (! in_array($tag['color'], TagPalette::COLORS, true) || Str::length((string) $tag['name']) > 50) {
                $problems[] = "Tag \"{$tag['name']}\" needs a palette color and a name of at most 50 characters.";
            }
        }

        foreach ($this->statusRuleValues() as $tag => $status) {
            if (in_array(TaskStatus::tryFrom($status), [null, TaskStatus::Completed], true)) {
                $problems[] = "Status rule \"{$tag}\" must be not_started, in_progress or qa.";
            }
        }

        $places = [];

        foreach ($this->section('projects') as $index => $target) {
            foreach ($this->sources($target) as $source) {
                foreach ($site->where('tasklists', 'projectId', (int) $source['teamwork_id']) as $list) {
                    $places[$list['id']] = [$index, $source['side'] ?? null];
                }
            }
        }

        foreach ($this->pairs() as $pair) {
            [$client, $subcontractor] = array_map(fn (int $id): ?array => $places[$site->all('tasks')[$id]['tasklistId'] ?? 0] ?? null, $pair);

            if ($client === null || $subcontractor === null || $client[0] !== $subcontractor[0] || $client[1] !== Side::Client->value || $subcontractor[1] !== Side::Subcontractor->value) {
                $problems[] = 'Task pair ['.implode(', ', $pair).'] must be a client task and a subcontractor task of the same project.';
            }
        }

        return $problems;
    }

    /**
     * One of the map's lists.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function section(string $name): Collection
    {
        return $this->rows($this->map[$name] ?? []);
    }

    /**
     * The Teamwork projects a target is made of.
     *
     * @param  array<string, mixed>  $target
     * @return Collection<int, array<string, mixed>>
     */
    private function sources(array $target): Collection
    {
        return $this->rows($target['sources'] ?? []);
    }

    /**
     * Whatever rows a hand-edited value holds.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(mixed $value): Collection
    {
        $rows = [];

        foreach (is_array($value) ? $value : [] as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $rows[] = $row;
            }
        }

        return new Collection($rows);
    }

    /**
     * @return array<string, string>
     */
    private function statusRuleValues(): array
    {
        $rules = [];

        foreach ((array) ($this->map['status_rules'] ?? []) as $tag => $status) {
            $rules[(string) $tag] = is_string($status) ? $status : '';
        }

        return $rules;
    }

    /**
     * The confirmed task pairs: a client task id and a subcontractor task id.
     *
     * @return list<array{int, int}>
     */
    private function pairs(): array
    {
        return array_values(array_map(fn (array $pair): array => [(int) ($pair[0] ?? 0), (int) ($pair[1] ?? 0)], array_filter((array) ($this->map['task_pairs'] ?? []), is_array(...))));
    }

    /**
     * The entry whose account a person uses: their own, or the one they are merged into.
     *
     * @return array<string, mixed>|null
     */
    private function resolve(int $personId): ?array
    {
        $person = $this->people()[$personId] ?? null;

        return $person !== null && $person['action'] === 'merge' ? $this->people()[$person['merge_into'] ?? 0] ?? null : $person;
    }
}

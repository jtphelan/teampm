<?php

namespace App\Actions\Import\Teamwork;

use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;

/**
 * The staged Teamwork records, each listing read once and indexed the ways the import looks things up.
 */
#[Singleton]
class StagedSite
{
    /**
     * @var array<string, Collection<int, array<string, mixed>>>
     */
    private array $keyed = [];

    /**
     * @var array<string, Collection<array-key, Collection<int, array<string, mixed>>>>
     */
    private array $grouped = [];

    public function __construct(private TeamworkStaging $staging) {}

    /**
     * A listing's rows by id.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function all(string $resource): Collection
    {
        return $this->keyed[$resource] ??= collect($this->staging->rows($resource))->keyBy('id');
    }

    /**
     * A listing's rows whose field has the value.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function where(string $resource, string $field, int $value): Collection
    {
        $this->grouped["{$resource}.{$field}"] ??= $this->all($resource)->values()->groupBy($field);

        return $this->grouped["{$resource}.{$field}"]->get($value, new Collection);
    }

    /**
     * The comments on one Teamwork record, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function commentsOn(string $objectType, int $objectId): array
    {
        return array_values($this->where('comments', 'objectId', $objectId)
            ->filter(fn (array $comment): bool => $comment['objectType'] === $objectType && ! $comment['deleted'])
            ->sortBy([['postedDateTime', 'asc'], ['id', 'asc']])->all());
    }

    /**
     * The people who belong to a project.
     *
     * @return list<int>
     */
    public function memberIds(int $projectId): array
    {
        return array_values(collect($this->staging->rows('members'))->where('projectId', $projectId)
            ->map(fn (array $member): int => (int) $member['personId'])->unique()->all());
    }
}

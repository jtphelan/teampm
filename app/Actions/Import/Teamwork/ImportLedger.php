<?php

namespace App\Actions\Import\Teamwork;

use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Remembers which TeamPM record each Teamwork record became (the teamwork_imports table). An import asks it before
 * creating anything, so repeating one only adds what is missing.
 */
#[Singleton]
class ImportLedger
{
    /**
     * TeamPM ids by Teamwork type and id.
     *
     * @var array<string, array<int, int>>|null
     */
    private ?array $entries = null;

    /**
     * Entries made since the last flush.
     *
     * @var list<array<string, mixed>>
     */
    private array $pending = [];

    /**
     * The id of the record a Teamwork record became, or null when it hasn't been imported.
     */
    public function find(string $type, int $sourceId): ?int
    {
        return $this->entries()[$type][$sourceId] ?? null;
    }

    /**
     * Every imported record of a type: TeamPM ids by Teamwork id.
     *
     * @return array<int, int>
     */
    public function all(string $type): array
    {
        return $this->entries()[$type] ?? [];
    }

    /**
     * Save a new record with exactly the given attributes, its original timestamps included, and remember its source.
     *
     * @template TModel of Model
     *
     * @param  TModel  $model
     * @param  array<string, mixed>  $attributes
     * @return TModel
     */
    public function create(string $type, int $sourceId, Model $model, array $attributes): Model
    {
        $model->timestamps = false;
        $model->forceFill($attributes)->save();
        $this->remember($type, $sourceId, $model);

        return $model;
    }

    public function remember(string $type, int $sourceId, Model $model): void
    {
        $this->entries();
        $this->entries[$type][$sourceId] = (int) $model->getKey();
        $this->pending[] = [
            'source_type' => $type,
            'source_id' => $sourceId,
            'importable_type' => $model->getMorphClass(),
            'importable_id' => $model->getKey(),
            'created_at' => now(),
        ];
    }

    /**
     * Write the entries made since the last flush. Call it inside the transaction that created the records.
     */
    public function flush(): void
    {
        foreach (array_chunk($this->pending, 500) as $chunk) {
            DB::table('teamwork_imports')->insert($chunk);
        }

        $this->pending = [];
    }

    /**
     * Forget everything not in the database, after a rollback.
     */
    public function reset(): void
    {
        $this->entries = null;
        $this->pending = [];
    }

    /**
     * @return array<string, array<int, int>>
     */
    private function entries(): array
    {
        if ($this->entries === null) {
            $this->entries = [];

            foreach (DB::table('teamwork_imports')->orderBy('id')->get(['source_type', 'source_id', 'importable_id']) as $row) {
                $this->entries[$row->source_type][(int) $row->source_id] = (int) $row->importable_id;
            }
        }

        return $this->entries;
    }
}

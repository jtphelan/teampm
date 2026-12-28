<?php

namespace App\Actions\Import\Teamwork;

use Illuminate\Container\Attributes\Singleton;

/**
 * What an import did: how many records of each kind it added per project, and everything it left out or changed, by
 * reason. Nothing is ever skipped without a note here.
 */
#[Singleton]
class ImportReport
{
    /**
     * @var array<string, array<string, int>>
     */
    private array $added = [];

    /**
     * @var array<string, list<string>>
     */
    private array $notes = [];

    public function added(string $project, string $kind, int $count = 1): void
    {
        $this->added[$project][$kind] = ($this->added[$project][$kind] ?? 0) + $count;
    }

    public function note(string $reason, string $what): void
    {
        $this->notes[$reason][] = $what;
    }

    /**
     * @return array<string, array<string, int>>
     */
    public function totals(): array
    {
        return $this->added;
    }

    /**
     * @return array<string, list<string>>
     */
    public function notes(): array
    {
        return $this->notes;
    }

    public function toText(): string
    {
        $lines = [];

        foreach ($this->added as $project => $kinds) {
            $lines[] = $project.': '.implode(', ', array_map(fn (string $kind, int $count): string => "{$count} {$kind}", array_keys($kinds), $kinds));
        }

        foreach ($this->notes as $reason => $items) {
            $lines[] = '';
            $lines[] = "{$reason} (".count($items).')';
            array_push($lines, ...array_map(fn (string $item): string => "  - {$item}", $items));
        }

        return implode("\n", $lines)."\n";
    }
}

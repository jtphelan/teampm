<?php

namespace App\Actions\Import\Teamwork;

use App\Models\Tag;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Imports the staged Teamwork site as the migration map describes. Everything already imported is skipped, so it can be
 * run again to add what is new, such as files that were downloaded later.
 */
class ImportTeamwork
{
    public function __construct(
        private ImportLedger $ledger,
        private ImportReport $report,
        private StagedSite $site,
        private ImportTeamworkPeople $importPeople,
        private ImportTeamworkProject $importProject,
        private ImportTeamworkNotebooks $importNotebooks,
        private ImportTeamworkFiles $importFiles,
        private RewriteTeamworkLinks $rewriteLinks,
    ) {}

    /**
     * Import each project in its own transaction. A dry run does all of the work except the files, then undoes it.
     *
     * @param  list<string>  $only  names of the projects to import, or none for all
     * @param  Closure(string $project): void  $progress
     *
     * @throws InvalidArgumentException when the map isn't safe to import; nothing has been written
     */
    public function handle(MigrationMap $map, bool $dryRun, array $only, Closure $progress): ImportReport
    {
        $problems = $map->problems($this->site);

        if ($problems !== []) {
            throw new InvalidArgumentException(implode("\n", $problems));
        }

        if ($dryRun) {
            DB::beginTransaction();
        }

        try {
            [$people, $tagIds] = $this->transaction(fn (): array => [$this->importPeople->handle($map), $this->tags($map)]);
            $audiences = [];

            foreach ($map->projects() as $target) {
                if ($only !== [] && ! in_array($target['name'], $only, true)) {
                    continue;
                }

                $progress($target['name']);
                $audiences += array_column($target['sources'], 'audience', 'teamwork_id');

                $this->transaction(function () use ($target, $map, $people, $tagIds): void {
                    $project = $this->importProject->handle($target, $map, $people, $tagIds);
                    $this->importNotebooks->handle($project, $target['sources'], $people);
                });
            }

            $links = DB::transaction(fn (): int => $this->rewriteLinks->handle());

            if ($links > 0) {
                $this->report->added('Everywhere', 'Teamwork links pointed at TeamPM', $links);
            }

            if (! $dryRun) {
                $this->importFiles->handle($audiences, $people);
            }
        } finally {
            if ($dryRun) {
                DB::rollBack();
                $this->ledger->reset();
            }
        }

        return $this->report;
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    private function transaction(Closure $work): mixed
    {
        try {
            return DB::transaction(function () use ($work): mixed {
                $result = $work();
                $this->ledger->flush();

                return $result;
            });
        } catch (Throwable $exception) {
            $this->ledger->reset();

            throw $exception;
        }
    }

    /**
     * TeamPM's tags by Teamwork tag id. Tags are shared by every project, so an existing one of that name is used.
     *
     * @return array<int, int>
     */
    private function tags(MigrationMap $map): array
    {
        $existing = Tag::query()->get()->keyBy(fn (Tag $tag): string => Str::lower($tag->name));
        $ids = [];

        foreach ($map->tags() as $id => $tag) {
            $name = trim((string) $tag['name']);

            if (! $existing->has(Str::lower($name))) {
                $existing[Str::lower($name)] = Tag::query()->create(['name' => $name, 'color' => $tag['color']]);
                $this->report->added('People', 'tags');
            }

            $ids[$id] = $existing[Str::lower($name)]->id;
        }

        return $ids;
    }
}

<?php

namespace App\Console\Commands;

use App\Actions\Import\Teamwork\ImportTeamwork;
use App\Actions\Import\Teamwork\MigrationMap;
use App\Actions\Import\Teamwork\TeamworkStaging;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;

#[Signature('teamwork:import
    {--dry-run : Do everything except files, report it, and undo it}
    {--project=* : Import only the projects with these names in the map}')]
#[Description('Import the fetched Teamwork site as the migration map describes; run it again to add what is new')]
class TeamworkImport extends Command
{
    public function handle(ImportTeamwork $import, TeamworkStaging $staging, Filesystem $files): int
    {
        // The whole site is held in memory; PHP's usual 128 MB isn't enough for years of comments and time.
        ini_set('memory_limit', '2G');

        $dryRun = (bool) $this->option('dry-run');

        try {
            $report = $import->handle(
                MigrationMap::load($staging, $files),
                $dryRun,
                array_values(array_filter((array) $this->option('project'), is_string(...))),
                fn (string $project) => $this->components->info("Importing {$project}"),
            );
        } catch (InvalidArgumentException $exception) {
            $this->components->error('The migration map needs fixing first. Nothing was imported.');
            $this->components->bulletList(explode("\n", $exception->getMessage()));

            return self::FAILURE;
        }

        foreach ($report->totals() as $project => $kinds) {
            $this->components->twoColumnDetail($project, implode(', ', array_map(fn (string $kind, int $count): string => number_format($count)." {$kind}", array_keys($kinds), $kinds)));
        }

        foreach ($report->notes() as $reason => $items) {
            $this->components->warn("{$reason}: ".(count($items) === 1 ? $items[0] : count($items)));
        }

        $path = $staging->path('reports/'.now()->format('Y-m-d-His').($dryRun ? '-dry-run' : '').'.txt');
        $files->ensureDirectoryExists(dirname($path), 0700);
        $files->put($path, $report->toText());
        $files->chmod($path, 0600);

        $this->components->info(($dryRun ? 'Dry run: nothing was kept.' : 'Done.')." Details in {$path}");

        return self::SUCCESS;
    }
}

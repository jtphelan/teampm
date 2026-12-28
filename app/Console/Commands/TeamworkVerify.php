<?php

namespace App\Console\Commands;

use App\Actions\Import\Teamwork\MigrationMap;
use App\Actions\Import\Teamwork\TeamworkStaging;
use App\Actions\Import\Teamwork\VerifyTeamworkImport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

#[Signature('teamwork:verify')]
#[Description('Check an import against the fetched Teamwork data: nothing missing, nothing readable by the wrong people')]
class TeamworkVerify extends Command
{
    public function handle(VerifyTeamworkImport $verify, TeamworkStaging $staging, Filesystem $files): int
    {
        // The whole site is held in memory; PHP's usual 128 MB isn't enough for years of comments and time.
        ini_set('memory_limit', '2G');

        ['rows' => $rows, 'problems' => $problems] = $verify->handle(MigrationMap::load($staging, $files));

        $this->table(['Project', 'Tasks', 'Comments', 'Hours', 'Notebooks', 'Files waiting'], array_map(
            fn (array $row): array => [$row['project'], $row['tasks'], $row['comments'], round((int) $row['minutes'] / 60, 1), $row['notebooks'], $row['files waiting']],
            $rows,
        ));

        if ($problems === []) {
            $this->components->info('Everything is accounted for.');

            return self::SUCCESS;
        }

        $this->components->error(count($problems).' problems found.');
        $this->components->bulletList($problems);

        return self::FAILURE;
    }
}

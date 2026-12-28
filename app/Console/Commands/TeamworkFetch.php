<?php

namespace App\Console\Commands;

use App\Actions\Import\Teamwork\FetchTeamworkData;
use App\Actions\Import\Teamwork\TeamworkClient;
use App\Actions\Import\Teamwork\TeamworkFetchStopped;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('teamwork:fetch
    {--fresh : Fetch everything again instead of only what is missing}')]
#[Description('Copy the Teamwork site into the local staging area (read-only, throttled, resumable)')]
class TeamworkFetch extends Command
{
    public function handle(FetchTeamworkData $fetchData, TeamworkClient $client): int
    {
        // The whole site is held in memory; PHP's usual 128 MB isn't enough for years of comments and time.
        ini_set('memory_limit', '1G');

        try {
            $fetchData->handle((bool) $this->option('fresh'), function (string $resource, int $count, ?string $warning): void {
                $this->components->twoColumnDetail($resource, number_format($count).($warning === null ? '' : " <fg=yellow>({$warning})</>"));
            });
        } catch (TeamworkFetchStopped $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $orphans = $fetchData->orphans();

        if ($orphans['tasks'] > 0) {
            $this->components->warn("{$orphans['comments']} comments and {$orphans['timelogs']} time entries belong to {$orphans['tasks']} tasks that weren't returned.");
        }

        $this->components->info("Done with {$client->requestCount()} requests.");

        return self::SUCCESS;
    }
}

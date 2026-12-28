<?php

namespace App\Console\Commands;

use App\Actions\Import\Teamwork\BuildTeamworkMap;
use App\Actions\Import\Teamwork\TeamworkStaging;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

#[Signature('teamwork:map')]
#[Description('Propose how Teamwork projects, people and tags become TeamPM records, keeping edits already made')]
class TeamworkMap extends Command
{
    public function handle(BuildTeamworkMap $buildMap, TeamworkStaging $staging, Filesystem $files): int
    {
        // The whole site is held in memory; PHP's usual 128 MB isn't enough for years of comments and time.
        ini_set('memory_limit', '1G');

        $path = $staging->path(BuildTeamworkMap::FILE);
        $map = $buildMap->handle($files->exists($path) ? $files->json($path, JSON_THROW_ON_ERROR) : []);

        $files->replace($path, json_encode($map, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0600);

        $rows = [];

        foreach ($map['projects'] as $target) {
            foreach ($target['sources'] as $source) {
                $rows[] = [$target['name'].($target['archived'] ? ' (archived)' : ''), $target['company'], $source['teamwork_name'], $source['side'], $source['tasks'], $source['comments'], $source['files'], $source['why']];
            }
        }

        $this->table(['Project', 'Company', 'From Teamwork project', 'Side', 'Tasks', 'Comments', 'Files', 'Why'], $rows);

        foreach ($map['suggestions']['merges'] as $merge) {
            $this->components->bulletList(["Could be merged: {$merge}"]);
        }

        $this->components->info("Review and edit {$path}, then run teamwork:import --dry-run.");

        return self::SUCCESS;
    }
}

<?php

namespace App\Actions\Import\Teamwork;

use Illuminate\Container\Attributes\Config;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;

/**
 * The local copy of the Teamwork site: one JSON file of rows per resource. Fetching fills it and importing reads it, so
 * the import can be rehearsed any number of times without asking Teamwork for anything again.
 */
class TeamworkStaging
{
    public function __construct(
        private Filesystem $files,
        #[Config('services.teamwork.path')] private string $path,
    ) {}

    /**
     * The absolute path of a file in the staging area.
     */
    public function path(string $relative = ''): string
    {
        return rtrim($this->path.'/'.$relative, '/');
    }

    public function has(string $resource): bool
    {
        return $this->files->exists($this->rawPath($resource));
    }

    /**
     * A resource's rows.
     *
     * @return list<array<string, mixed>>
     *
     * @throws RuntimeException when the resource hasn't been fetched
     */
    public function rows(string $resource): array
    {
        if (! $this->has($resource)) {
            throw new RuntimeException("Teamwork {$resource} haven't been fetched. Run teamwork:fetch first.");
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->files->json($this->rawPath($resource), JSON_THROW_ON_ERROR);

        return $rows;
    }

    /**
     * Store a resource's rows in one step, readable by this user only. A stopped run never leaves half a file.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function put(string $resource, array $rows): void
    {
        $this->files->ensureDirectoryExists($this->path('raw'), 0700);
        $this->files->replace(
            $this->rawPath($resource),
            json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            0600,
        );
    }

    private function rawPath(string $resource): string
    {
        return $this->path("raw/{$resource}.json");
    }
}

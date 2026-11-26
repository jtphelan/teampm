<?php

namespace App\Policies\Concerns;

use Illuminate\Container\Attributes\Scoped;

/**
 * Remembers project memberships for the rest of one web request, so a page that checks many tasks of a project runs
 * one membership query instead of one per check.
 *
 * It only remembers while a request has switched it on (the MemoizeProjectAccess middleware), and that request forgets
 * everything when it ends. Queued jobs, console commands and code running between requests always query, so a
 * membership change is seen at once there. Actions that change memberships call forget().
 */
#[Scoped]
class ProjectMembershipCache
{
    private bool $enabled = false;

    /**
     * @var array<string, bool>
     */
    private array $memberships = [];

    /**
     * Remember memberships until stop() is called.
     */
    public function start(): void
    {
        $this->enabled = true;
    }

    /**
     * Forget every membership and stop remembering.
     */
    public function stop(): void
    {
        $this->enabled = false;
        $this->forget();
    }

    /**
     * Forget every remembered membership.
     */
    public function forget(): void
    {
        $this->memberships = [];
    }

    /**
     * Whether the user is a member of the project, resolved by the callback unless remembered.
     *
     * @param  callable(): bool  $resolve
     */
    public function remember(int $userId, int $projectId, callable $resolve): bool
    {
        if (! $this->enabled) {
            return $resolve();
        }

        return $this->memberships[$userId.':'.$projectId] ??= $resolve();
    }
}

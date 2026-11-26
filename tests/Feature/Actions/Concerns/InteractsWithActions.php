<?php

namespace Tests\Feature\Actions\Concerns;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;

trait InteractsWithActions
{
    /**
     * Assert that the callback is refused as if the record did not exist (an authorization denial with status 404).
     */
    protected function assertDeniedAsNotFound(Closure $callback): void
    {
        $this->assertSame(404, $this->denialStatus($callback), 'Expected a 404 authorization denial.');
    }

    /**
     * Assert that the callback is refused as forbidden (an authorization denial with status 403).
     */
    protected function assertDeniedAsForbidden(Closure $callback): void
    {
        $this->assertSame(403, $this->denialStatus($callback), 'Expected a 403 authorization denial.');
    }

    protected function taskIn(Project $project): Task
    {
        return Task::factory()->for(TaskList::factory()->for($project))->create();
    }

    /**
     * The HTTP status of the authorization denial the callback raised, or null when it was not denied.
     */
    private function denialStatus(Closure $callback): ?int
    {
        try {
            $callback();
        } catch (AuthorizationException $exception) {
            return $exception->status() ?? 403;
        }

        return null;
    }
}

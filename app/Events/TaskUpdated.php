<?php

namespace App\Events;

use App\Models\Task;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Task fields were changed. Dispatched once the updating transaction commits.
 */
class TaskUpdated implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    /**
     * @param  array<string, array{from: mixed, to: mixed}>  $changes  each changed field's previous and new value
     */
    public function __construct(
        public Task $task,
        public User $actor,
        public array $changes,
    ) {}
}

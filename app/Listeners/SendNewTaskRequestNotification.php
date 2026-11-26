<?php

namespace App\Listeners;

use App\Enums\Side;
use App\Events\TaskCreated;
use App\Notifications\NewTaskRequestNotification;

class SendNewTaskRequestNotification
{
    /**
     * Email the project owner when a client or subcontractor creates a task. The mail is about the creator's side.
     */
    public function handle(TaskCreated $event): void
    {
        $side = match (true) {
            $event->actor->isClient() => Side::Client,
            $event->actor->isSubcontractor() => Side::Subcontractor,
            default => null,
        };

        if ($side === null) {
            return;
        }

        $owner = $event->task->loadMissing('project.owner')->project->owner;

        if ($owner === null || ! $owner->isActive() || $owner->is($event->actor)) {
            return;
        }

        $owner->notify(new NewTaskRequestNotification($event->task, $side, $event->actor));
    }
}

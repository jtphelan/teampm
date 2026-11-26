<?php

namespace App\Listeners;

use App\Enums\Side;
use App\Enums\UserType;
use App\Events\TaskAssigned;
use App\Notifications\TaskAssignedNotification;

class SendTaskAssignedNotification
{
    /**
     * Email the new assignee, unless they assigned themselves. The mail is about the assignee's side; admins get the
     * client side.
     */
    public function handle(TaskAssigned $event): void
    {
        if ($event->assignee->is($event->actor) || ! $event->assignee->isActive()) {
            return;
        }

        $side = match ($event->assignee->type) {
            UserType::Admin, UserType::Client => Side::Client,
            UserType::Subcontractor => Side::Subcontractor,
        };

        $event->assignee->notify(new TaskAssignedNotification($event->task, $side, $event->actor));
    }
}

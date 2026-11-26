<?php

namespace App\Actions\Dashboard;

/**
 * When a task is due, relative to the viewer's own calendar (see DueDateWindow). Cases are in display order.
 */
enum DueBucket: string
{
    case Overdue = 'overdue';
    case Today = 'today';
    case ThisWeek = 'this_week';
    case Later = 'later';
    case NoDueDate = 'no_due_date';

    /**
     * Completed tasks that were due before today: done, so never overdue.
     */
    case Earlier = 'earlier';

    public function label(): string
    {
        return match ($this) {
            self::Overdue => 'Overdue',
            self::Today => 'Today',
            self::ThisWeek => 'This week',
            self::Later => 'Later',
            self::NoDueDate => 'No due date',
            self::Earlier => 'Earlier',
        };
    }
}

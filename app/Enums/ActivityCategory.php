<?php

namespace App\Enums;

/**
 * The filters of an activity feed. Each activity type belongs to exactly one (ActivityType::category()).
 */
enum ActivityCategory: string
{
    case Tasks = 'tasks';
    case Comments = 'comments';
    case Files = 'files';
    case Time = 'time';
    case Notebooks = 'notebooks';
    case Lists = 'lists';

    public function label(): string
    {
        return match ($this) {
            self::Tasks => 'Tasks',
            self::Comments => 'Comments',
            self::Files => 'Files',
            self::Time => 'Time',
            self::Notebooks => 'Notebooks',
            self::Lists => 'Lists',
        };
    }

    /**
     * The activity types in this category.
     *
     * @return list<ActivityType>
     */
    public function types(): array
    {
        return array_values(array_filter(
            ActivityType::cases(),
            fn (ActivityType $type): bool => $type->category() === $this,
        ));
    }
}

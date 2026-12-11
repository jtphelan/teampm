<?php

namespace App\Mcp\Presenters;

use App\Actions\Time\UserTime;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * People and moments for MCP tool output. A person the viewer may not see unmasked (User::canSee) appears as "Client"
 * or "Team" without an id, like <x-user-chip>; moments are ISO 8601 in the viewer's timezone.
 */
class PersonPresenter
{
    /**
     * @return array{id: int|null, name: string, type: string|null}
     */
    public function present(User $user, User $viewer): array
    {
        if (! $viewer->canSee($user)) {
            return ['id' => null, 'name' => $user->isClient() ? __('Client') : __('Team'), 'type' => null];
        }

        return ['id' => $user->id, 'name' => $user->name, 'type' => $user->type->value];
    }

    /**
     * The person's name as the viewer may see it.
     */
    public function name(?User $user, User $viewer): ?string
    {
        return $user === null ? null : $this->present($user, $viewer)['name'];
    }

    /**
     * A moment as ISO 8601 in the viewer's timezone.
     */
    public function moment(?CarbonInterface $moment, User $viewer): ?string
    {
        return $moment === null ? null : CarbonImmutable::instance($moment)->setTimezone(UserTime::timezone($viewer))->toIso8601String();
    }
}

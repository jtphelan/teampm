<?php

namespace App\Actions\Admin\Tags;

use App\Actions\Admin\Tags\Concerns\ValidatesTags;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CreateTag
{
    use ValidatesTags;

    /**
     * Add a tag to the global tag list.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws AuthorizationException when the actor may not manage tags
     * @throws ValidationException when the name is taken or the color is not in the palette
     */
    public function handle(User $actor, array $input): Tag
    {
        Gate::forUser($actor)->authorize('create', Tag::class);

        return Tag::query()->create($this->validateTag($input));
    }
}

<?php

namespace App\Actions\Admin\Tags;

use App\Actions\Admin\Tags\Concerns\ValidatesTags;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class UpdateTag
{
    use ValidatesTags;

    /**
     * Rename or recolor a tag.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws AuthorizationException when the actor may not manage tags
     * @throws ValidationException when the name is taken or the color is not in the palette
     */
    public function handle(User $actor, Tag $tag, array $input): Tag
    {
        Gate::forUser($actor)->authorize('update', $tag);

        $tag->update($this->validateTag($input, $tag));

        return $tag;
    }
}

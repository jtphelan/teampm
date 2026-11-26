<?php

namespace App\Actions\Admin\Tags\Concerns;

use App\Actions\Admin\Tags\TagPalette;
use App\Models\Tag;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

trait ValidatesTags
{
    /**
     * Validate a tag's name (unique across the global list) and color (one of the palette colors).
     *
     * @param  array<string, mixed>  $input
     * @return array{name: string, color: string}
     *
     * @throws ValidationException
     */
    protected function validateTag(array $input, ?Tag $tag = null): array
    {
        $unique = Rule::unique(Tag::class, 'name');

        if ($tag !== null) {
            $unique->ignore($tag);
        }

        /** @var array{name: string, color: string} */
        return Validator::make($input, [
            'name' => ['required', 'string', 'max:50', $unique],
            'color' => ['required', 'string', Rule::in(TagPalette::COLORS)],
        ], [
            'name.unique' => __('A tag with this name already exists.'),
            'color.in' => __('Choose one of the palette colors.'),
        ])->validate();
    }
}

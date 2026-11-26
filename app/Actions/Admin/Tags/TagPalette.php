<?php

namespace App\Actions\Admin\Tags;

/**
 * The fixed set of colors a tag may use. Each is a Flux badge color, so `<flux:badge :color="$tag->color">` renders it.
 */
final class TagPalette
{
    /**
     * @var list<string>
     */
    public const array COLORS = [
        'zinc',
        'red',
        'orange',
        'amber',
        'yellow',
        'lime',
        'green',
        'emerald',
        'teal',
        'cyan',
        'sky',
        'blue',
        'indigo',
        'violet',
        'purple',
        'fuchsia',
        'pink',
        'rose',
    ];
}

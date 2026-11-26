<?php

namespace Tests\Feature\Pages\Components;

use Tests\TestCase;

class RichEditorTest extends TestCase
{
    public function test_the_toolbar_is_fixed_to_the_formatting_the_sanitizer_keeps(): void
    {
        $this->blade('<x-rich-editor wire:model="body" toolbar="align highlight" />')
            ->assertSee('wire:model="body"', false)
            ->assertSee('data-editor="bold"', false)
            ->assertSee('data-editor="code"', false)
            ->assertDontSee('data-editor="align"', false)
            ->assertDontSee('data-editor="highlight"', false);
    }

    public function test_sanitized_html_renders_unescaped_inside_the_prose_wrapper(): void
    {
        $this->blade('<x-rich-text :html="$html" />', ['html' => '<p><strong>Ready</strong> for review</p>'])
            ->assertSee('<div class="rich-text"><p><strong>Ready</strong> for review</p></div>', false);
    }
}

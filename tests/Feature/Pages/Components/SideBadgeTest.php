<?php

namespace Tests\Feature\Pages\Components;

use App\Enums\Side;
use Tests\TestCase;

class SideBadgeTest extends TestCase
{
    public function test_client_and_subcontractor_sides_get_distinct_labelled_badges(): void
    {
        $this->blade('<x-side-badge :side="$side" />', ['side' => Side::Client])
            ->assertSee('Client')
            ->assertSee('data-side="client"', false)
            ->assertSee('data-flux-badge', false);

        $this->blade('<x-side-badge side="subcontractor" />')
            ->assertSee('Subcontractor')
            ->assertSee('data-side="subcontractor"', false);
    }
}

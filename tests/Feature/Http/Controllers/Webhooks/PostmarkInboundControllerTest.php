<?php

namespace Tests\Feature\Http\Controllers\Webhooks;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PostmarkInboundControllerTest extends TestCase
{
    public function test_a_post_without_a_csrf_token_or_session_returns_204(): void
    {
        $this->post(route('webhooks.postmark.inbound'), ['MessageID' => 'abc-123'])
            ->assertNoContent()
            ->assertCookieMissing(config('session.cookie'));
    }

    public function test_the_route_is_outside_the_web_group_and_rate_limited(): void
    {
        $middleware = Route::getRoutes()->getByName('webhooks.postmark.inbound')?->gatherMiddleware() ?? [];

        $this->assertNotContains('web', $middleware);
        $this->assertContains('throttle:60,1', $middleware);
    }
}

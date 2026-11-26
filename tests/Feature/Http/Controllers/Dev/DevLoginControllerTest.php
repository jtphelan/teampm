<?php

namespace Tests\Feature\Http\Controllers\Dev;

use App\Http\Controllers\Dev\DevLoginController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class DevLoginControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_dev_login_route_is_not_registered_outside_the_local_environment(): void
    {
        User::factory()->admin()->create(['email' => 'admin@teampm.test']);

        $this->assertFalse(Route::has('dev.login'));

        $this->get('/dev/login/admin')->assertNotFound();
        $this->assertGuest();
    }

    public function test_the_controller_refuses_to_sign_in_outside_the_local_environment(): void
    {
        User::factory()->admin()->create(['email' => 'admin@teampm.test']);
        Route::get('dev-test/login/{role}', DevLoginController::class)->middleware('web');

        $this->get('/dev-test/login/admin')->assertNotFound();
        $this->assertGuest();
    }

    public function test_in_local_it_signs_in_the_preferred_active_seeded_user_of_the_role(): void
    {
        $this->app['env'] = 'local';
        Route::get('dev-test/login/{role}', DevLoginController::class)->middleware('web');

        User::factory()->subcontractor()->create();
        User::factory()->subcontractor()->deactivated()->create(['email' => 'sub2@teampm.test']);
        $seededSub = User::factory()->subcontractor()->create(['email' => 'sub@teampm.test']);

        $this->get('/dev-test/login/sub')->assertRedirect(route('projects.index'));

        $this->assertAuthenticatedAs($seededSub);
    }

    public function test_in_local_it_never_signs_in_a_deactivated_user(): void
    {
        $this->app['env'] = 'local';
        Route::get('dev-test/login/{role}', DevLoginController::class)->middleware('web');

        User::factory()->admin()->deactivated()->create(['email' => 'admin@teampm.test']);
        $activeAdmin = User::factory()->admin()->create();

        $this->get('/dev-test/login/admin')->assertRedirect(route('projects.index'));

        $this->assertAuthenticatedAs($activeAdmin);
    }
}

<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\UserType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class TimeReportExportControllerTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('reports.time.export'))->assertRedirect(route('login'));
    }

    public function test_admins_pass_authorization(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('reports.time.export'))
            ->assertOk()
            ->assertDownload();
    }

    /**
     * @return array<string, array{UserType}>
     */
    public static function nonAdminTypes(): array
    {
        return [
            'client' => [UserType::Client],
            'subcontractor' => [UserType::Subcontractor],
        ];
    }

    #[DataProvider('nonAdminTypes')]
    public function test_the_export_does_not_exist_for_non_admins(UserType $type): void
    {
        $this->actingAs($this->userOfType($type))
            ->get(route('reports.time.export'))
            ->assertNotFound();
    }
}

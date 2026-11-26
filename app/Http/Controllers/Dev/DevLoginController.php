<?php

namespace App\Http\Controllers\Dev;

use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Signs in as a seeded user of the given role, for switching roles quickly in local development.
 *
 * The route is only registered when isEnabled() (the local environment with DEV_LOGIN_ENABLED=true); the controller
 * refuses to run otherwise as well.
 */
class DevLoginController extends Controller
{
    /**
     * The user type and preferred seeded email for each role in the URL.
     *
     * @var array<string, array{UserType, string}>
     */
    private const array ROLES = [
        'admin' => [UserType::Admin, 'admin@teampm.test'],
        'client' => [UserType::Client, 'client@teampm.test'],
        'sub' => [UserType::Subcontractor, 'sub@teampm.test'],
    ];

    /**
     * Whether development sign-in is available: only in the local environment, and only when explicitly turned on.
     */
    public static function isEnabled(): bool
    {
        return app()->environment('local') && config('app.dev_login') === true;
    }

    public function __invoke(Request $request, string $role): RedirectResponse
    {
        abort_unless(self::isEnabled() && array_key_exists($role, self::ROLES), 404);

        [$type, $preferredEmail] = self::ROLES[$role];

        $user = User::query()->where('email', $preferredEmail)->where('type', $type)->whereNull('deactivated_at')->first()
            ?? User::query()->where('type', $type)->whereNull('deactivated_at')->oldest('id')->first();

        abort_if($user === null, 404, "No active {$role} user has been seeded.");

        Auth::guard('web')->login($user);

        $request->session()->regenerate();

        return redirect()->route('projects.index');
    }
}

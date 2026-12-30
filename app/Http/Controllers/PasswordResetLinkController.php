<?php

namespace App\Http\Controllers;

use App\Actions\Admin\Invitations\EmailInvitationLink;
use App\Actions\Admin\Invitations\RequestNewInvitation;
use App\Http\Responses\PasswordResetLinkRequestedResponse;
use Illuminate\Contracts\Support\Responsable;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController as FortifyPasswordResetLinkController;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;

use function Illuminate\Support\defer;

/**
 * Fortify's "Forgot password" endpoint, which also helps people who were invited but have no account yet. A working
 * invitation is emailed again after the response, so neither the answer nor its timing reveals it. When the invitation
 * no longer works, the answer says so on purpose and an admin is asked to resend it.
 *
 * defer() must be imported from Illuminate\Support: PHP's Swoole extension, which Forge servers load, has its own global
 * defer() that kills the PHP process outside a coroutine (a 502 for the visitor).
 */
class PasswordResetLinkController extends FortifyPasswordResetLinkController
{
    public function store(SendPasswordResetLinkRequest $request): Responsable
    {
        $response = parent::store($request);
        $email = $request->string(Fortify::email())->toString();
        $newInvitationMessage = app(RequestNewInvitation::class)->handle($email);

        if ($newInvitationMessage !== null) {
            return new PasswordResetLinkRequestedResponse($newInvitationMessage);
        }

        defer(fn () => app(EmailInvitationLink::class)->handle($email));

        return $response;
    }
}

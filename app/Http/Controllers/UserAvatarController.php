<?php

namespace App\Http\Controllers;

use App\Actions\Users\UpdateAvatar;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UserAvatarController extends Controller
{
    /**
     * Serve a user's profile photo to someone who may see them.
     *
     * The link must carry the signature User::avatarUrl() adds, so photos can't be fetched by walking user ids, and the
     * viewer must still be allowed to see the person. A bad signature, a person the viewer can't see and a person without
     * a photo all get the same 404. The photo is streamed rather than redirected to storage so the browser can cache it:
     * each upload gets a new versioned link.
     */
    public function show(Request $request, User $user): StreamedResponse
    {
        abort_unless($request->hasValidRelativeSignature(), 404);

        Gate::authorize('viewProfile', $user);

        $disk = Storage::disk(UpdateAvatar::DISK);

        abort_if($user->avatar_path === null || ! $disk->exists($user->avatar_path), 404);

        return $disk->response($user->avatar_path, null, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

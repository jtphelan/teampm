<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class AttachmentController extends Controller
{
    /**
     * Download an attachment the user may view. Files on the other side, or on hidden tasks, do not exist (404).
     *
     * Stream D replaces the stub response with a redirect to a short-lived temporary URL that forces a download.
     */
    public function show(Attachment $attachment): Response
    {
        Gate::authorize('view', $attachment);

        return response('Attachment downloads are not available yet.', Response::HTTP_NOT_IMPLEMENTED);
    }
}

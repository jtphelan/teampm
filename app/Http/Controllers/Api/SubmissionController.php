<?php

namespace App\Http\Controllers\Api;

use App\Actions\Submissions\SubmitTask;
use App\Enums\SubmissionOutcome;
use App\Enums\SubmissionSource;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateSubmissionApiKey;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use LogicException;

/**
 * POST /api/v1/submissions: a task sent from a client's own app, on behalf of one of its users. The project comes from
 * the API key. A verified user's task is created at once (201); a new address is emailed a confirmation link first
 * (202). An address that may not submit, or invalid input, is a 422.
 */
class SubmissionController extends Controller
{
    public function __invoke(Request $request, SubmitTask $submitTask): JsonResponse
    {
        $project = $request->attributes->get(AuthenticateSubmissionApiKey::PROJECT_ATTRIBUTE);

        if (! $project instanceof Project) {
            throw new LogicException('The submissions API must run behind AuthenticateSubmissionApiKey.');
        }

        $attachments = array_values(Arr::wrap($request->file('attachments', [])));

        $outcome = $submitTask->handle(
            $project,
            SubmissionSource::Api,
            $request->only(['email', 'name', 'title', 'description']),
            $attachments,
            $request->ip(),
        );

        return response()->json(
            ['status' => $outcome->value],
            $outcome === SubmissionOutcome::Submitted ? JsonResponse::HTTP_CREATED : JsonResponse::HTTP_ACCEPTED,
        );
    }
}

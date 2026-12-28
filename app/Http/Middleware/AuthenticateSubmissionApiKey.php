<?php

namespace App\Http\Middleware;

use App\Actions\Submissions\GenerateSubmissionApiKey;
use App\Models\Project;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates the submissions API by a project's key, sent as a bearer token. The key identifies the project, which
 * is passed on as a request attribute. Only the key's SHA-256 hash is stored, so the lookup is by hash.
 */
class AuthenticateSubmissionApiKey
{
    /**
     * The request attribute that holds the authenticated project.
     */
    public const string PROJECT_ATTRIBUTE = 'submission_project';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->bearerToken();
        $hash = hash('sha256', $key);

        $project = Str::startsWith($key, GenerateSubmissionApiKey::PREFIX)
            ? Project::query()->with('intakeList')->where('submission_api_key_hash', $hash)->first()
            : null;

        if (! $project instanceof Project || ! hash_equals((string) $project->submission_api_key_hash, $hash)) {
            return response()->json(['message' => __('Invalid API key.')], Response::HTTP_UNAUTHORIZED);
        }

        if (! $project->acceptsSubmissions()) {
            return response()->json(['message' => __('This project isn’t taking requests right now.')], Response::HTTP_FORBIDDEN);
        }

        $request->attributes->set(self::PROJECT_ATTRIBUTE, $project);

        return $next($request);
    }
}

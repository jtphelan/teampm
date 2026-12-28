<?php

namespace App\Http\Controllers;

use App\Actions\Time\ExportOwnTime;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MyTimeExportController extends Controller
{
    /**
     * Download the signed-in user's own time entries as CSV, for the dates in the query string (from and to, both
     * included). Time does not exist for clients (404).
     */
    public function __invoke(Request $request, ExportOwnTime $exportOwnTime): StreamedResponse
    {
        $viewer = $request->user();

        abort_unless($viewer instanceof User, 403);
        abort_if($viewer->isClient(), 404);

        $dates = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return $exportOwnTime->handle($viewer, CarbonImmutable::parse($dates['from']), CarbonImmutable::parse($dates['to']));
    }
}

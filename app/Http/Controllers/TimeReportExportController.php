<?php

namespace App\Http\Controllers;

use App\Models\TimeEntry;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class TimeReportExportController extends Controller
{
    /**
     * Export the filtered time report as CSV. Reports do not exist for anyone but admins (404).
     *
     * Stream F replaces the stub response with the CSV download.
     */
    public function __invoke(): Response
    {
        Gate::authorize('viewReports', TimeEntry::class);

        return response('Time report exports are not available yet.', Response::HTTP_NOT_IMPLEMENTED);
    }
}

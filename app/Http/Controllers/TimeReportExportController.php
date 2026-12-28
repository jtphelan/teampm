<?php

namespace App\Http\Controllers;

use App\Actions\Time\BuildTimeReport;
use App\Actions\Time\TimeEntryCsv;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TimeReportExportController extends Controller
{
    /**
     * Export the filtered time report as CSV, with the report page's query string (month, company, project, person,
     * billable). Reports do not exist for anyone but admins (404).
     */
    public function __invoke(Request $request, BuildTimeReport $buildTimeReport, TimeEntryCsv $csv): StreamedResponse
    {
        $viewer = $request->user();

        abort_unless($viewer instanceof User, 403);

        $report = $buildTimeReport->handle($viewer, [
            'month' => $request->query('month'),
            'company_id' => $request->query('company'),
            'project_id' => $request->query('project'),
            'user_id' => $request->query('person'),
            'billable' => $request->query('billable'),
        ]);

        return $csv->download($report->lazyEntries(), 'time-report-'.$report->month->format('Y-m').'.csv');
    }
}

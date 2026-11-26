<?php

namespace App\Http\Controllers;

use App\Actions\Time\BuildTimeReport;
use App\Actions\Time\Duration;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TimeReportExportController extends Controller
{
    /**
     * The CSV columns, in order.
     *
     * @var list<string>
     */
    private const array COLUMNS = [
        'Date', 'Company', 'Project', 'Task list', 'Task ID', 'Task', 'Person', 'Description', 'Minutes', 'Hours', 'Billable',
    ];

    /**
     * Export the filtered time report as CSV, with the report page's query string (month, company, project, person,
     * billable). Reports do not exist for anyone but admins (404).
     *
     * Text cells that a spreadsheet would read as a formula are prefixed with an apostrophe.
     */
    public function __invoke(Request $request, BuildTimeReport $buildTimeReport): StreamedResponse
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

        return response()->streamDownload(function () use ($report): void {
            $output = fopen('php://output', 'w');

            if ($output === false) {
                return;
            }

            fwrite($output, "\u{FEFF}");
            fputcsv($output, self::COLUMNS, escape: '');

            foreach ($report->lazyEntries() as $entry) {
                fputcsv($output, $this->row($entry), escape: '');
            }

            fclose($output);
        }, 'time-report-'.$report->month->format('Y-m').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return list<string|int>
     */
    private function row(TimeEntry $entry): array
    {
        return [
            $entry->spent_on->toDateString(),
            $this->text($entry->project->company->name),
            $this->text($entry->project->name),
            $this->text($entry->task->taskList->name),
            $entry->task_id,
            $this->text($entry->task->title),
            $this->text($entry->user->name),
            $this->text($entry->description ?? ''),
            $entry->minutes,
            Duration::hours($entry->minutes),
            $entry->billable ? 'Yes' : 'No',
        ];
    }

    /**
     * Neutralise spreadsheet formula injection: a cell starting with =, +, -, @, a tab or a carriage return is read as
     * text once it starts with an apostrophe.
     */
    private function text(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}

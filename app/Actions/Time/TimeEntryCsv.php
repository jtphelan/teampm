<?php

namespace App\Actions\Time;

use App\Models\TimeEntry;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams time entries as a CSV download. The caller decides which entries the viewer may export.
 *
 * Text cells that a spreadsheet would read as a formula are prefixed with an apostrophe.
 */
class TimeEntryCsv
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
     * @param  iterable<TimeEntry>  $entries  with user, task.taskList and project.company loaded; an entry whose
     *                                        `task_is_visible` attribute is false keeps its time but not its task's details
     */
    public function download(iterable $entries, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($entries): void {
            $output = fopen('php://output', 'w');

            if ($output === false) {
                return;
            }

            fwrite($output, "\u{FEFF}");
            fputcsv($output, self::COLUMNS, escape: '');

            foreach ($entries as $entry) {
                fputcsv($output, $this->row($entry), escape: '');
            }

            fclose($output);
        }, $filename, [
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
            ...$this->taskCells($entry),
            $this->text($entry->user->name),
            $this->text($entry->description ?? ''),
            $entry->minutes,
            Duration::hours($entry->minutes),
            $entry->billable ? 'Yes' : 'No',
        ];
    }

    /**
     * The company, project, task list, task id and task title.
     *
     * @return list<string|int>
     */
    private function taskCells(TimeEntry $entry): array
    {
        if (! ($entry->getAttributes()['task_is_visible'] ?? true)) {
            return ['', '', '', '', __('Task no longer available')];
        }

        return [
            $this->text($entry->project->company->name),
            $this->text($entry->project->name),
            $this->text($entry->task->taskList->name),
            $entry->task_id,
            $this->text($entry->task->title),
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

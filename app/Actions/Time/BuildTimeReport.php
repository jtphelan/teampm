<?php

namespace App\Actions\Time;

use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class BuildTimeReport
{
    /**
     * The billable filter values.
     *
     * @var list<string>
     */
    public const array BILLABLE_FILTERS = ['all', 'billable', 'non_billable'];

    /**
     * Build the admin time report for one month. Filters that are missing or malformed fall back to their defaults:
     * the viewer's current month, every company, project and person, and both billable and non-billable time.
     *
     * @param  array{month?: mixed, company_id?: mixed, project_id?: mixed, user_id?: mixed, billable?: mixed}  $filters
     *
     * @throws AuthorizationException when the viewer may not see reports (everyone but admins; 404)
     */
    public function handle(User $viewer, array $filters = []): TimeReport
    {
        Gate::forUser($viewer)->authorize('viewReports', TimeEntry::class);

        $month = UserTime::parseMonth(is_string($filters['month'] ?? null) ? $filters['month'] : null)
            ?? UserTime::parseMonth(UserTime::currentMonth($viewer));

        $billable = $filters['billable'] ?? 'all';

        return new TimeReport(
            viewer: $viewer,
            month: $month ?? now()->startOfMonth()->startOfDay(),
            companyId: $this->id($filters['company_id'] ?? null),
            projectId: $this->id($filters['project_id'] ?? null),
            userId: $this->id($filters['user_id'] ?? null),
            billable: in_array($billable, self::BILLABLE_FILTERS, true) ? $billable : 'all',
        );
    }

    private function id(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        return is_string($value) && ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
    }
}

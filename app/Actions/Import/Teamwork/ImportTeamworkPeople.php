<?php

namespace App\Actions\Import\Teamwork;

use App\Enums\UserType;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Creates the accounts the migration map asks for. Nobody is emailed and nobody is given a password: accounts get a
 * random one, so people sign in through a password reset once the user invites them to.
 */
class ImportTeamworkPeople
{
    public const string FORMER_CLIENT = 'former-client@teamwork.invalid';

    public const string FORMER_SUBCONTRACTOR = 'former-subcontractor@teamwork.invalid';

    public function __construct(private ImportLedger $ledger, private ImportReport $report, private StagedSite $site) {}

    public function handle(MigrationMap $map): ImportedPeople
    {
        $entries = $map->people();
        $users = [];
        $formerNames = [];
        $timezones = [];

        foreach ($entries->whereIn('action', ['create', 'deactivated']) as $id => $person) {
            $users[$id] = $this->account($id, $person);
        }

        foreach ($entries as $id => $person) {
            $timezone = $this->site->all('people')[$id]['timezone'] ?? null;

            if (is_string($timezone) && in_array($timezone, timezone_identifiers_list(), true)) {
                $timezones[$id] = $timezone;
            }

            if ($person['action'] === 'merge') {
                $users[$id] = $users[$person['merge_into']];
            } elseif ($person['action'] === 'placeholder') {
                $users[$id] = $this->placeholder($person['type'] === UserType::Client->value);
                $formerNames[$id] = $person['name'];
            }
        }

        $admins = $entries->where('type', UserType::Admin->value)->where('action', 'create');
        $ownerId = $admins->keys()->first(fn (int $id): bool => $this->site->all('people')[$id]['siteOwner'] ?? false) ?? $admins->keys()->firstOrFail();

        return new ImportedPeople($users, $formerNames, $timezones, $users[$ownerId]);
    }

    /**
     * Someone's own account: the one already imported, the one that uses their address here, or a new one.
     *
     * @param  array<string, mixed>  $person
     */
    private function account(int $id, array $person): User
    {
        $importedId = $this->ledger->find('person', $id);

        if ($importedId !== null) {
            return User::query()->findOrFail($importedId);
        }

        $email = Str::lower((string) $person['email']);
        $user = User::query()->where('email', $email)->first();

        if ($user !== null) {
            $this->ledger->remember('person', $id, $user);
            $this->report->note('Existing accounts used as they are', "{$person['name']} ({$email})");

            return $user;
        }

        $createdAt = Carbon::parse($this->site->all('people')[$id]['createdAt'] ?? 'now');
        $timezone = $this->site->all('people')[$id]['timezone'] ?? null;
        $this->report->added('People', $person['action'] === 'deactivated' ? 'deactivated accounts' : 'accounts');

        return $this->ledger->create('person', $id, new User, [
            'name' => $person['name'],
            'email' => $email,
            'password' => Str::password(48),
            'type' => UserType::from($person['type']),
            'company_id' => $person['type'] === UserType::Client->value ? $this->company((string) $person['company'])->id : null,
            'timezone' => in_array($timezone, timezone_identifiers_list(), true) ? $timezone : 'America/Chicago',
            'email_verified_at' => now(),
            'deactivated_at' => $person['action'] === 'deactivated' ? now() : null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    /**
     * The deactivated account that stands in for every former client, or every former subcontractor.
     */
    private function placeholder(bool $isClient): User
    {
        $email = $isClient ? self::FORMER_CLIENT : self::FORMER_SUBCONTRACTOR;
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $user = new User;
            $user->forceFill([
                'name' => $isClient ? 'Former client (Teamwork)' : 'Former subcontractor (Teamwork)',
                'email' => $email,
                'password' => Str::password(48),
                'type' => $isClient ? UserType::Client : UserType::Subcontractor,
                'email_verified_at' => now(),
                'deactivated_at' => now(),
            ])->save();
            $this->report->added('People', 'placeholders');
        }

        return $user;
    }

    /**
     * The company of that name, created when there is none.
     */
    public function company(string $name): Company
    {
        $company = Company::query()->where('name', $name)->first();

        if ($company === null) {
            $company = Company::query()->create(['name' => $name]);
            $this->report->added('People', 'companies');
        }

        return $company;
    }
}

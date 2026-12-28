<?php

namespace App\Actions\Submissions;

use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AddSubmissionDomain
{
    /**
     * Public email providers. Approving one would let anyone with a free mailbox send tasks, so they are refused.
     *
     * @var list<string>
     */
    public const array FREE_MAIL_DOMAINS = [
        'aol.com', 'fastmail.com', 'gmail.com', 'gmx.com', 'gmx.net', 'googlemail.com', 'hey.com', 'hotmail.com',
        'icloud.com', 'live.com', 'mac.com', 'mail.com', 'me.com', 'msn.com', 'outlook.com', 'pm.me', 'proton.me',
        'protonmail.com', 'yahoo.com', 'yandex.com', 'ymail.com', 'zoho.com',
    ];

    /**
     * Approve an email domain for the project's public submissions: any address ending in exactly "@domain" may send
     * tasks (subdomains are not included). Adding a domain that's already approved changes nothing.
     *
     * @throws AuthorizationException when the actor may not view (404) or update (403) the project
     * @throws ValidationException when the domain is invalid or a public email provider
     */
    public function handle(Project $project, string $domain, User $actor): Project
    {
        Gate::forUser($actor)->authorize('update', $project);

        $domain = self::normalize($domain);

        Validator::make(['domain' => $domain], [
            'domain' => [
                'required',
                'string',
                'max:253',
                'regex:/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/',
                Rule::notIn([...self::FREE_MAIL_DOMAINS, ...$this->ownDomains()]),
            ],
        ], [
            'domain.regex' => __('Enter a domain like examplecompany.com.'),
            'domain.not_in' => __('This domain can’t be approved: anyone could use an address on it.'),
        ])->validate();

        $domains = $project->submissionDomains();

        if (! in_array($domain, $domains, true)) {
            $domains[] = $domain;
            sort($domains);

            $project->forceFill(['submission_domains' => $domains])->save();
        }

        return $project;
    }

    /**
     * A domain as typed, trimmed, lowercased and without a leading "@".
     */
    public static function normalize(string $domain): string
    {
        return Str::lower(ltrim(trim($domain), '@'));
    }

    /**
     * The app's own domains: its host and the reply domain.
     *
     * @return list<string>
     */
    private function ownDomains(): array
    {
        return array_values(array_filter([
            Str::lower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
            Str::lower((string) config('services.postmark.reply.domain')),
        ]));
    }
}

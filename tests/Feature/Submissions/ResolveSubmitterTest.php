<?php

namespace Tests\Feature\Submissions;

use App\Actions\Submissions\ResolveSubmitter;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Submissions\Concerns\InteractsWithSubmissions;
use Tests\TestCase;

class ResolveSubmitterTest extends TestCase
{
    use InteractsWithSubmissions, RefreshDatabase;

    public function test_a_client_member_may_submit_from_any_domain(): void
    {
        $project = $this->acceptingProject();
        $member = $this->clientMember($project, ['email' => 'casey@personal.test']);

        $submitter = app(ResolveSubmitter::class)->handle($project, 'Casey@Personal.test');

        $this->assertNotNull($submitter);
        $this->assertTrue($member->is($submitter->user));
        $this->assertFalse($submitter->needsMembership);
        $this->assertTrue($submitter->isVerified());
    }

    public function test_a_new_address_on_an_approved_domain_may_submit_and_needs_an_account(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);

        $submitter = app(ResolveSubmitter::class)->handle($project, ' New.Person@ExampleCompany.com ');

        $this->assertNotNull($submitter);
        $this->assertSame('new.person@examplecompany.com', $submitter->email);
        $this->assertNull($submitter->user);
        $this->assertTrue($submitter->needsMembership);
        $this->assertFalse($submitter->isVerified());
    }

    public function test_a_client_of_the_company_on_an_approved_domain_may_submit_and_joins_the_project(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        $client = User::factory()->client($project->company)->create(['email' => 'pat@examplecompany.com']);

        $submitter = app(ResolveSubmitter::class)->handle($project, 'pat@examplecompany.com');

        $this->assertNotNull($submitter);
        $this->assertTrue($client->is($submitter->user));
        $this->assertTrue($submitter->needsMembership);
    }

    public function test_an_unverified_member_must_confirm_first(): void
    {
        $project = $this->acceptingProject();
        $member = User::factory()->client($project->company)->unverified()->create();
        $project->members()->attach($member);

        $submitter = app(ResolveSubmitter::class)->handle($project, $member->email);

        $this->assertNotNull($submitter);
        $this->assertFalse($submitter->isVerified());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedSenders(): array
    {
        return [
            'unknown address on another domain' => ['stranger'],
            'subdomain of an approved domain' => ['subdomain'],
            'admin on an approved domain' => ['admin'],
            'subcontractor member' => ['subcontractor'],
            'client of another company on an approved domain' => ['other-company'],
            'client of the company who is not a member, on another domain' => ['non-member'],
            'deactivated member' => ['deactivated'],
        ];
    }

    #[DataProvider('refusedSenders')]
    public function test_refused_senders(string $sender): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);

        $email = match ($sender) {
            'stranger' => 'someone@elsewhere.test',
            'subdomain' => 'someone@mail.examplecompany.com',
            'admin' => User::factory()->admin()->create(['email' => 'admin@examplecompany.com'])->email,
            'subcontractor' => tap(User::factory()->subcontractor()->create(['email' => 'sub@examplecompany.com']), fn (User $sub) => $project->members()->attach($sub))->email,
            'other-company' => User::factory()->client(Company::factory()->create())->create(['email' => 'other@examplecompany.com'])->email,
            'non-member' => User::factory()->client($project->company)->create(['email' => 'pat@personal.test'])->email,
            'deactivated' => $this->clientMember($project, ['email' => 'gone@examplecompany.com', 'deactivated_at' => now()])->email,
        };

        $this->assertNull(app(ResolveSubmitter::class)->handle($project, $email));
    }
}

<?php

namespace Tests\Feature\Pages\Components;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserCardTest extends TestCase
{
    use RefreshDatabase;

    private const string CHIP_WITH_CARD = '<x-user-chip :user="$user" :viewer="$viewer" :card="true" />';

    public function test_a_visible_person_gets_a_card_with_their_company_photo_and_contact_details(): void
    {
        $company = Company::factory()->create(['name' => 'Northwind Traders']);
        $client = User::factory()->client($company)->create([
            'name' => 'Zelda Quokka',
            'email' => 'zelda@example.test',
            'work_phone' => '+13125550147',
            'mobile_phone' => '+442071838750',
            'avatar_path' => 'avatars/1/01ZELDAPHOTO.jpg',
        ]);

        $view = $this->blade(self::CHIP_WITH_CARD, ['user' => $client, 'viewer' => User::factory()->admin()->create()]);

        $view->assertSeeHtml('data-test="user-card"')
            ->assertSee('Northwind Traders')
            ->assertSeeHtml('href="mailto:zelda@example.test"')
            ->assertSeeHtml('href="tel:+13125550147"')
            ->assertSee('(312) 555-0147')
            ->assertSeeHtml('href="tel:+442071838750"')
            ->assertSee('+442071838750')
            ->assertSee('v=01ZELDAPHOTO', false);
    }

    public function test_people_who_are_not_clients_show_their_role(): void
    {
        $sub = User::factory()->subcontractor()->create();

        $view = $this->blade(self::CHIP_WITH_CARD, ['user' => $sub, 'viewer' => User::factory()->admin()->create()]);

        $view->assertSeeHtml('data-test="user-card"')->assertSee('Subcontractor');
    }

    public function test_only_admins_see_the_company_a_subcontractor_works_through(): void
    {
        $sub = User::factory()->subcontractor(Company::factory()->create(['name' => 'Overseer Partners']))->create();

        $this->blade(self::CHIP_WITH_CARD, ['user' => $sub, 'viewer' => User::factory()->admin()->create()])
            ->assertSee('Subcontractor · Overseer Partners');

        $this->blade(self::CHIP_WITH_CARD, ['user' => $sub, 'viewer' => User::factory()->subcontractor()->create()])
            ->assertSeeHtml('data-test="user-card"')
            ->assertDontSee('Overseer Partners');
    }

    public function test_a_masked_person_gets_no_card_photo_or_contact_details(): void
    {
        $client = User::factory()->client()->create([
            'name' => 'Zelda Quokka',
            'email' => 'zelda@example.test',
            'work_phone' => '+13125550147',
            'avatar_path' => 'avatars/1/01ZELDAPHOTO.jpg',
        ]);

        $view = $this->blade(self::CHIP_WITH_CARD, ['user' => $client, 'viewer' => User::factory()->subcontractor()->create()]);

        $view->assertSee('Client')
            ->assertDontSeeHtml('data-test="user-card"')
            ->assertDontSee('Zelda')
            ->assertDontSee('zelda@example.test')
            ->assertDontSee('5550147')
            ->assertDontSee('ZELDAPHOTO')
            ->assertDontSee('/avatar', false);
    }

    public function test_a_chip_without_the_card_option_has_no_card(): void
    {
        $admin = User::factory()->admin()->create(['work_phone' => '+13125550147']);

        $view = $this->blade('<x-user-chip :user="$user" :viewer="$user" />', ['user' => $admin]);

        $view->assertSee($admin->name)->assertDontSeeHtml('data-test="user-card"')->assertDontSee('5550147');
    }

    public function test_a_deactivated_persons_card_leaves_out_their_contact_details(): void
    {
        $admin = User::factory()->admin()->deactivated()->create([
            'email' => 'former@example.test',
            'mobile_phone' => '+13125550147',
        ]);

        $view = $this->blade(self::CHIP_WITH_CARD, ['user' => $admin, 'viewer' => User::factory()->client()->create()]);

        $view->assertSee('Deactivated')
            ->assertDontSee('former@example.test')
            ->assertDontSee('5550147');
    }

    public function test_card_text_is_escaped(): void
    {
        $company = Company::factory()->create(['name' => '<script>alert(1)</script> Traders']);
        $client = User::factory()->client($company)->create();

        $view = $this->blade(self::CHIP_WITH_CARD, ['user' => $client, 'viewer' => $client]);

        $view->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
    }
}

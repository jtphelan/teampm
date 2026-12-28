<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class UserAvatarControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('attachments');
    }

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $person = $this->personWithPhoto(User::factory()->admin());

        $this->get($person->avatarUrl())->assertRedirect(route('login'));
    }

    public function test_the_photo_of_a_visible_person_is_served_as_a_cacheable_inline_jpeg(): void
    {
        $person = $this->personWithPhoto(User::factory()->admin());

        $response = $this->actingAs(User::factory()->client()->create())->get($person->avatarUrl());

        $response->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Content-Disposition', 'inline')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('max-age=31536000', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('JPEG-BYTES', $response->streamedContent());
    }

    public function test_an_unsigned_link_is_not_found(): void
    {
        $person = $this->personWithPhoto(User::factory()->admin());

        $response = $this->actingAs(User::factory()->client()->create())->get(route('users.avatar', $person));

        $response->assertNotFound();
    }

    public function test_a_link_signed_for_another_person_is_not_found(): void
    {
        $person = $this->personWithPhoto(User::factory()->admin());
        $other = $this->personWithPhoto(User::factory()->admin());
        $tampered = str_replace("/users/{$person->id}/", "/users/{$other->id}/", (string) $person->avatarUrl());

        $response = $this->actingAs(User::factory()->client()->create())->get($tampered);

        $response->assertNotFound();
    }

    public function test_a_signed_link_to_someone_the_viewer_may_not_see_is_not_found(): void
    {
        $client = $this->personWithPhoto(User::factory()->client());

        $response = $this->actingAs(User::factory()->subcontractor()->create())->get($client->avatarUrl());

        $response->assertNotFound();
    }

    public function test_a_person_without_a_photo_is_not_found(): void
    {
        $person = User::factory()->admin()->create();
        $link = URL::signedRoute('users.avatar', ['user' => $person, 'v' => 'none'], absolute: false);

        $response = $this->actingAs(User::factory()->client()->create())->get($link);

        $response->assertNotFound();
    }

    public function test_the_link_changes_when_the_photo_does(): void
    {
        $person = $this->personWithPhoto(User::factory()->admin());
        $before = $person->avatarUrl();

        $person->forceFill(['avatar_path' => "avatars/{$person->id}/01NEWPHOTO.jpg"])->save();

        $this->assertNotSame($before, $person->avatarUrl());
        $this->assertStringContainsString('v=01NEWPHOTO', (string) $person->avatarUrl());
    }

    private function personWithPhoto(UserFactory $factory): User
    {
        $person = $factory->create();
        $path = "avatars/{$person->id}/01PHOTO{$person->id}.jpg";
        Storage::disk('attachments')->put($path, 'JPEG-BYTES');
        $person->forceFill(['avatar_path' => $path])->save();

        return $person;
    }
}

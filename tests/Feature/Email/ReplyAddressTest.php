<?php

namespace Tests\Feature\Email;

use App\Actions\Email\ReplyAddress;
use App\Enums\Side;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReplyAddressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.postmark.reply.domain' => 'reply.teampm.test',
            'services.postmark.reply.current_key_version' => 1,
            'services.postmark.reply.keys' => [1 => 'first-reply-key'],
        ]);
    }

    public function test_an_address_round_trips_and_verifies_for_its_recipient(): void
    {
        $task = Task::factory()->create();
        $user = User::factory()->subcontractor()->create();

        $address = app(ReplyAddress::class)->for($user, $task, Side::Subcontractor);
        $parsed = app(ReplyAddress::class)->parse($address);

        $this->assertMatchesRegularExpression(
            "/^{$task->project_id}_{$task->id}_s_{$user->id}_1[0-9a-f]{20}@reply\\.teampm\\.test$/",
            $address,
        );
        $this->assertLessThanOrEqual(64, strlen(strstr($address, '@', true)));
        $this->assertNotNull($parsed);
        $this->assertSame($task->project_id, $parsed->projectId);
        $this->assertSame($task->id, $parsed->taskId);
        $this->assertSame(Side::Subcontractor, $parsed->side);
        $this->assertSame($user->id, $parsed->userId);
        $this->assertSame(1, $parsed->version);
        $this->assertTrue(app(ReplyAddress::class)->verify($parsed, $user));
    }

    public function test_addresses_differ_per_recipient_and_do_not_verify_for_anyone_else(): void
    {
        $task = Task::factory()->create();
        $client = User::factory()->client()->create();
        $otherClient = User::factory()->client()->create();

        $address = app(ReplyAddress::class)->for($client, $task, Side::Client);

        $this->assertNotSame($address, app(ReplyAddress::class)->for($otherClient, $task, Side::Client));
        $this->assertFalse(app(ReplyAddress::class)->verify(app(ReplyAddress::class)->parse($address), $otherClient));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function equivalentForms(): array
    {
        return [
            'upper case' => ['upper'],
            'display name' => ['display'],
            'plus tag' => ['plus'],
        ];
    }

    #[DataProvider('equivalentForms')]
    public function test_parse_tolerates_case_display_names_and_plus_tags(string $form): void
    {
        $task = Task::factory()->create();
        $user = User::factory()->client()->create();
        $address = app(ReplyAddress::class)->for($user, $task, Side::Client);
        [$localPart, $domain] = explode('@', $address);

        $variant = match ($form) {
            'upper' => strtoupper($address),
            'display' => '"TeamPM via Postmark" <'.$address.'>',
            'plus' => $localPart.'+thread@'.$domain,
        };
        $parsed = app(ReplyAddress::class)->parse($variant);

        $this->assertNotNull($parsed);
        $this->assertTrue(app(ReplyAddress::class)->verify($parsed, $user));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedAddresses(): array
    {
        return [
            'another domain' => ['1_2_c_3_1abcdef0123456789abcd@reply.example.com'],
            'subdomain of the reply domain' => ['1_2_c_3_1abcdef0123456789abcd@evil.reply.teampm.test'],
            'unknown side code' => ['1_2_x_3_1abcdef0123456789abcd@reply.teampm.test'],
            'short mac' => ['1_2_c_3_1abcdef0123456789abc@reply.teampm.test'],
            'non-hex mac' => ['1_2_c_3_1abcdef0123456789abcz@reply.teampm.test'],
            'missing part' => ['1_c_3_1abcdef0123456789abcd@reply.teampm.test'],
            'extra part' => ['9_1_2_c_3_1abcdef0123456789abcd@reply.teampm.test'],
            'leading zero id' => ['01_2_c_3_1abcdef0123456789abcd@reply.teampm.test'],
            'two at signs' => ['1_2_c_3_1abcdef0123456789abcd@reply.teampm.test@reply.teampm.test'],
            'no domain' => ['1_2_c_3_1abcdef0123456789abcd'],
            'id longer than ten digits' => ['12345678901_2_c_3_1abcdef0123456789abcd@reply.teampm.test'],
        ];
    }

    #[DataProvider('malformedAddresses')]
    public function test_parse_returns_null_for_anything_but_a_reply_address(string $address): void
    {
        $this->assertNull(app(ReplyAddress::class)->parse($address));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tamperedParts(): array
    {
        return [
            'mac' => ['mac'],
            'project' => ['project'],
            'task' => ['task'],
            'side' => ['side'],
            'user' => ['user'],
        ];
    }

    #[DataProvider('tamperedParts')]
    public function test_a_tampered_address_does_not_verify(string $part): void
    {
        $task = Task::factory()->create();
        $user = User::factory()->admin()->create();
        $address = app(ReplyAddress::class)->for($user, $task, Side::Client);
        $original = app(ReplyAddress::class)->parse($address);

        $local = sprintf(
            '%d_%d_%s_%d_%d%s',
            $part === 'project' ? $original->projectId + 1 : $original->projectId,
            $part === 'task' ? $original->taskId + 1 : $original->taskId,
            $part === 'side' ? 's' : 'c',
            $part === 'user' ? $original->userId + 1 : $original->userId,
            $original->version,
            $part === 'mac' ? strrev($original->mac) : $original->mac,
        );
        $tampered = app(ReplyAddress::class)->parse($local.'@reply.teampm.test');

        $this->assertNotNull($tampered);
        $this->assertFalse(app(ReplyAddress::class)->verify($tampered, $user));
    }

    public function test_an_old_key_version_still_verifies_while_it_is_configured(): void
    {
        $task = Task::factory()->create();
        $user = User::factory()->client()->create();
        $oldAddress = app(ReplyAddress::class)->for($user, $task, Side::Client);
        config([
            'services.postmark.reply.current_key_version' => 2,
            'services.postmark.reply.keys' => [1 => 'first-reply-key', 2 => 'second-reply-key'],
        ]);

        $newAddress = app(ReplyAddress::class)->for($user, $task, Side::Client);

        $this->assertTrue(app(ReplyAddress::class)->verify(app(ReplyAddress::class)->parse($oldAddress), $user));
        $this->assertSame(2, app(ReplyAddress::class)->parse($newAddress)->version);
        $this->assertTrue(app(ReplyAddress::class)->verify(app(ReplyAddress::class)->parse($newAddress), $user));
    }

    public function test_a_removed_key_version_no_longer_verifies(): void
    {
        $task = Task::factory()->create();
        $user = User::factory()->client()->create();
        $address = app(ReplyAddress::class)->for($user, $task, Side::Client);
        config([
            'services.postmark.reply.current_key_version' => 2,
            'services.postmark.reply.keys' => [2 => 'second-reply-key'],
        ]);

        $this->assertFalse(app(ReplyAddress::class)->verify(app(ReplyAddress::class)->parse($address), $user));
    }

    public function test_bumping_the_reply_token_version_invalidates_issued_addresses(): void
    {
        $task = Task::factory()->create();
        $user = User::factory()->client()->create();
        $address = app(ReplyAddress::class)->for($user, $task, Side::Client);

        $user->forceFill(['reply_token_version' => $user->reply_token_version + 1])->save();

        $this->assertFalse(app(ReplyAddress::class)->verify(app(ReplyAddress::class)->parse($address), $user->refresh()));
    }
}

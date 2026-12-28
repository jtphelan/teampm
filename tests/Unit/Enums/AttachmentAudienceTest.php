<?php

namespace Tests\Unit\Enums;

use App\Enums\AttachmentAudience;
use App\Enums\UserType;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AttachmentAudienceTest extends TestCase
{
    /**
     * @return array<string, array{UserType, list<AttachmentAudience>}>
     */
    public static function visibleAudiences(): array
    {
        return [
            'admin' => [UserType::Admin, [AttachmentAudience::Client, AttachmentAudience::Subcontractor, AttachmentAudience::Both, AttachmentAudience::AdminsOnly]],
            'client' => [UserType::Client, [AttachmentAudience::Client, AttachmentAudience::Both]],
            'subcontractor' => [UserType::Subcontractor, [AttachmentAudience::Subcontractor, AttachmentAudience::Both]],
        ];
    }

    /**
     * @param  list<AttachmentAudience>  $expected
     */
    #[DataProvider('visibleAudiences')]
    public function test_visible_to_returns_the_audiences_for_the_users_sides(UserType $type, array $expected): void
    {
        $user = (new User)->forceFill(['type' => $type]);

        $this->assertSame($expected, AttachmentAudience::visibleTo($user));
    }

    public function test_import_sources_are_for_a_side_or_both_never_admins_only(): void
    {
        $this->assertSame([AttachmentAudience::Client, AttachmentAudience::Subcontractor, AttachmentAudience::Both], AttachmentAudience::forImportSources());
    }
}

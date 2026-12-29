<?php

namespace App\Models;

use App\Enums\UserType;
use Database\Factories\InvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $email
 * @property UserType $type
 * @property int|null $company_id
 * @property list<int> $project_ids
 * @property string $token_hash
 * @property int $invited_by_id
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read User $invitedBy
 */
#[Fillable(['email', 'type', 'company_id', 'project_ids', 'expires_at'])]
#[Hidden(['token_hash'])]
class Invitation extends Model
{
    /** @use HasFactory<InvitationFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => UserType::class,
            'project_ids' => 'array',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_id');
    }

    public function isAccepted(): bool
    {
        return $this->accepted_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /**
     * Whether the link still works: not accepted, not expired, and the inviter's account is active.
     */
    public function isUsable(): bool
    {
        return ! $this->isAccepted() && ! $this->isExpired() && $this->invitedBy->isActive();
    }

    /**
     * The invitations still waiting for this address, unless it already has an account.
     *
     * @param  Builder<Invitation>  $query
     */
    #[Scope]
    protected function openFor(Builder $query, string $email): void
    {
        $email = Str::lower(trim($email));

        $query->where('email', $email)
            ->whereNull('accepted_at')
            ->whereNotExists(User::query()->select('id')->where('email', $email))
            ->latest('id');
    }
}

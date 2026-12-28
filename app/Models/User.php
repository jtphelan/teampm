<?php

namespace App\Models;

use App\Enums\Side;
use App\Enums\UserType;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property UserType $type
 * @property int|null $company_id
 * @property string $timezone
 * @property string|null $work_phone
 * @property string|null $mobile_phone
 * @property string|null $avatar_path
 * @property Carbon|null $deactivated_at
 * @property int $reply_token_version
 * @property Carbon|null $email_verified_at
 * @property string|null $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Collection<int, Project> $projects
 * @property-read Collection<int, Task> $assignedTasks
 * @property-read Timer|null $timer
 * @property-read Collection<int, TimeEntry> $timeEntries
 */
#[Fillable(['name', 'email', 'password', 'timezone', 'work_phone', 'mobile_phone'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'avatar_path'])]
class User extends Authenticatable implements MustVerifyEmail, OAuthenticatable, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * The model's default values for attributes, mirroring the database defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => 'client',
        'timezone' => 'America/Chicago',
        'reply_token_version' => 1,
        'work_phone' => null,
        'mobile_phone' => null,
        'avatar_path' => null,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'type' => UserType::class,
            'deactivated_at' => 'datetime',
            'reply_token_version' => 'integer',
        ];
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }

    /**
     * A link to the user's profile photo, or null when they have none. Only render it for viewers who may see the
     * user (canSee): the link is signed, so nobody can guess another person's photo URL, and the version (the stored
     * file's name) changes with every upload so browsers can cache each photo for good.
     */
    public function avatarUrl(): ?string
    {
        if ($this->avatar_path === null) {
            return null;
        }

        return URL::signedRoute('users.avatar', [
            'user' => $this->getKey(),
            'v' => pathinfo($this->avatar_path, PATHINFO_FILENAME),
        ], absolute: false);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * The projects this user is a member of (admins only have rows for starred projects).
     *
     * @return BelongsToMany<Project, $this>
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class)
            ->withPivot('starred_at')
            ->withTimestamps();
    }

    /**
     * @return BelongsToMany<Task, $this>
     */
    public function assignedTasks(): BelongsToMany
    {
        return $this->belongsToMany(Task::class)->withTimestamps();
    }

    /**
     * @return HasOne<Timer, $this>
     */
    public function timer(): HasOne
    {
        return $this->hasOne(Timer::class);
    }

    /**
     * @return HasMany<TimeEntry, $this>
     */
    public function timeEntries(): HasMany
    {
        return $this->hasMany(TimeEntry::class);
    }

    public function isAdmin(): bool
    {
        return $this->type === UserType::Admin;
    }

    public function isClient(): bool
    {
        return $this->type === UserType::Client;
    }

    public function isSubcontractor(): bool
    {
        return $this->type === UserType::Subcontractor;
    }

    public function isActive(): bool
    {
        return $this->deactivated_at === null;
    }

    /**
     * Whether the user can sign in with a password. Accounts created from a public task submission have none until
     * the person sets one through "Forgot password".
     */
    public function hasPassword(): bool
    {
        return $this->password !== null && $this->password !== '';
    }

    /**
     * The task sides this user may see.
     *
     * @return list<Side>
     */
    public function visibleSides(): array
    {
        return $this->type->sides();
    }

    public function canSeeSide(Side $side): bool
    {
        return in_array($side, $this->visibleSides(), true);
    }

    /**
     * Determine whether this user may see the other user's identity unmasked.
     */
    public function canSee(User $other): bool
    {
        return $this->is($other) || in_array($other->type, $this->type->visibleUserTypes(), true);
    }
}

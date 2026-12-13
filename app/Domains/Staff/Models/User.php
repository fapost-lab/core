<?php

declare(strict_types=1);

namespace App\Domains\Staff\Models;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Staff\Enums\BuilderMode;
use App\Domains\Staff\Enums\RoleEnum;
use App\Domains\Staff\Enums\UserStatus;
use Database\Factories\UserFactory;
use Fapost\Support\Concerns\HasUlidPrimaryKey;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

/**
 * Tenant-scoped staff user; table lives in the active tenant schema (not landlord/public).
 *
 * @property UserStatus
 *                   $status
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Assistant>
 *                        $assistants
 * @property-read int|null
 *                        $assistants_count
 * @property-read \Illuminate\Notifications\DatabaseNotificationCollection<int,
 *                \Illuminate\Notifications\DatabaseNotification> $notifications
 * @property-read int|null
 *                        $notifications_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Permission>
 *                        $permissions
 * @property-read int|null
 *                        $permissions_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Role>
 *                        $roles
 * @property-read int|null
 *                        $roles_count
 * @method static \Database\Factories\UserFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User countedForLimit()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User permission($permissions, $without = false)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User role($roles, $guard = null, $without = false)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User withoutPermission($permissions)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User withoutRole($roles, $guard = null)
 * @property string
 *                   $id
 * @property string
 *                   $name
 * @property string
 *                   $email
 * @property \Illuminate\Support\Carbon|null
 *                   $email_verified_at
 * @property string|null
 *                   $password
 * @property string|null
 *                   $remember_token
 * @property \Illuminate\Support\Carbon|null
 *                   $created_at
 * @property \Illuminate\Support\Carbon|null
 *                   $updated_at
 * @property string|null
 *                   $phone
 * @property string|null
 *                   $locale
 * @property list<string>|null
 *                   $pinned_applications
 * @property list<string>|null
 *                   $onboarding_checklist_hidden
 * @property BuilderMode|null
 *                   $builder_mode
 * @property bool
 *                   $is_active
 * @property bool
 *                   $is_platform_support
 * @property-read bool|null
 *                        $assistants_exists
 * @property-read bool|null
 *                        $notifications_exists
 * @property-read bool|null
 *                        $permissions_exists
 * @property-read bool|null
 *                        $roles_exists
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereEmail($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereEmailVerifiedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User wherePassword($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User wherePhone($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereRememberToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereUpdatedAt($value)
 * @mixin \Eloquent
 */
final class User extends Authenticatable implements HasLocalePreference
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;
    use HasRoles;
    use HasUlidPrimaryKey;
    use Notifiable;

    /**
     * Limit key under which a tenant's staff count is capped.
     */
    public const string LIMIT_KEY = 'staff';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'locale',
        'status',
        'is_active',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * How many staff places the tenant uses.
     */
    public static function countForLimit(): int
    {
        return self::query()->countedForLimit()->count();
    }

    /**
     * How many of the staff places {@see countForLimit()} counts are on each builder mode, in one aggregate query.
     * A user who never chose a mode (`null`) is on the tree.
     *
     * @return array{tree: int, graph: int}
     */
    public static function countByBuilderMode(): array
    {
        $row = self::query()->countedForLimit()->toBase()
            ->selectRaw(
                'COUNT(*) AS total, COALESCE(SUM(CASE WHEN builder_mode = ? THEN 1 ELSE 0 END), 0) AS graph',
                [BuilderMode::Graph->value],
            )
            ->first();

        $total = (int) ($row->total ?? 0);
        $graph = (int) ($row->graph ?? 0);

        return ['tree' => $total - $graph, 'graph' => $graph];
    }

    /**
     * Whether the person may use the console at all: active status AND not deactivated by an admin.
     */
    public function canAccessConsole(): bool
    {
        return UserStatus::Active === $this->status && $this->is_active;
    }

    /**
     * Users that take a staff place: every account that is not deactivated (`is_active`), pending
     * (invited) and suspended ones included, because an invitation is a reserved place. A deactivated account frees its place.
     *
     * This is the one seam for accounts that must not count: the platform's support user is
     * excluded here, so every count, hint and check follows.
     *
     * @param  Builder<User>  $query
     *
     * @return Builder<User>
     */
    public function scopeCountedForLimit(Builder $query): Builder
    {
        return $query->where('is_active', true)->withoutPlatformSupport();
    }

    /**
     * The language of this person's notifications and mail, which a worker cannot read from a session.
     * Set when they pick a language or sign in; until then `$fallback` when given (the language of the page that caused
     * the mail), else the platform default.
     */
    public function preferredLocale(?string $fallback = null): string
    {
        if (is_string($this->locale) && '' !== $this->locale) {
            return $this->locale;
        }

        return null !== $fallback && '' !== $fallback ? $fallback : (string) config('app.locale');
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(RoleEnum::Admin->value);
    }

    /**
     * The tenant's one service account an operator enters through (see the support access ADR).
     * It has no password and the tenant's administrators cannot change or remove it.
     */
    public function isPlatformSupport(): bool
    {
        return true === $this->is_platform_support;
    }

    /**
     * Whether the person may choose a new password through a reset link: one who may use the console and is not the
     * platform support account, which never has a password of its own. The request for a link and the job that mails
     * it ask the same question, so they never disagree.
     */
    public function mayResetPassword(): bool
    {
        return $this->canAccessConsole() && ! $this->isPlatformSupport();
    }

    /**
     * People of the tenant: everything except its platform support user.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeWithoutPlatformSupport(Builder $query): Builder
    {
        return $query->where('is_platform_support', false);
    }

    /**
     * Task 06.2: assignment to assistants; pivot DDL is owned by task 06b
     * ({@code database/migrations/tenant/2026_03_27_210002_create_user_assistants_table.php}).
     *
     * @return BelongsToMany<Assistant, $this>
     */
    public function assistants(): BelongsToMany
    {
        return $this->belongsToMany(Assistant::class, 'user_assistants');
    }

    /**
     * Whether the user may work with the given assistant: admins reach every assistant,
     * everyone else only the ones assigned through {@see assistants()}.
     */
    public function hasAssistantAccess(Assistant $assistant): bool
    {
        return $this->isAdmin() || $this->assistants()->whereKey($assistant->getKey())->exists();
    }

    protected static function booted(): void
    {
        // Row deletes only: dropping a tenant's schema removes the account with everything else.
        static::deleting(static fn (User $user): bool => ! $user->isPlatformSupport());
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at'   => 'datetime',
            'password'            => 'hashed',
            'status'              => UserStatus::class,
            'is_active'           => 'boolean',
            'is_platform_support' => 'boolean',
            // The shell's rail: application keys in the user's order; `null` until the user changes it.
            'pinned_applications' => 'array',
            // The setup checklist the user hid: the step keys registered at that moment; `null` until they hide it.
            'onboarding_checklist_hidden' => 'array',
            // The flow builder layout the user chose; `null` until the user switches.
            'builder_mode' => BuilderMode::class,
        ];
    }
}

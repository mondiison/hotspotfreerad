<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\StaffPermissions;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements HasLocalePreference, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, PasskeyAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'shop_id',
        'name',
        'email',
        'avatar_path',
        'role',
        'permissions',
        'is_active',
        'notify_by_email',
        'must_change_password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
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
            'permissions' => 'array',
            'is_active' => 'boolean',
            'notify_by_email' => 'boolean',
            'notification_preferences' => 'array',
            'must_change_password' => 'boolean',
            'new_ui' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * 2026-12-06: a staff member's optional restriction to one shop within
     * their tenant -- null for tenant_admin/super_admin and for a staff
     * member meant to roam across every shop in the tenant. See
     * App\Support\TenantAccess, the single place this is enforced.
     */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function securityActivities(): HasMany
    {
        return $this->hasMany(SecurityActivity::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    public function isTenantAdmin(): bool
    {
        return $this->role === 'tenant_admin';
    }

    public function isTenantStaff(): bool
    {
        return $this->role === 'tenant_staff';
    }

    public function isClient(): bool
    {
        return $this->role === 'client';
    }

    public function hasStaffPermission(string $permission): bool
    {
        return $this->isTenantStaff() && in_array($permission, $this->permissions ?? [], true);
    }

    /**
     * Whether this user may reach the given named route. Super admins and
     * tenant admins always can; tenant staff are gated by StaffPermissions'
     * route map (deny by default -- a route missing from that map is
     * unreachable for staff, not implicitly allowed). A 'client'-role user
     * is denied every admin.* route outright, including the ones the map
     * marks `true` for "any authenticated tenant user" (admin.dashboard,
     * admin.profile, etc.) -- that shorthand was written before the client
     * role existed and means "any tenant_staff," not "any role at all." A
     * Client reaches its own, completely separate client.* route group,
     * gated by AuthorizeClient instead.
     */
    /**
     * Pages that only exist for a plan feature (2026-12-27): a tenant whose
     * plan doesn't include PPPoE or POS doesn't see those pages anywhere.
     */
    private const PLAN_FEATURE_ROUTES = [
        'pppoe' => ['admin.pppoe-subscribers', 'api.pppoe-subscribers'],
        'pos' => ['admin.pos-devices', 'api.pos-devices'],
    ];

    /** @var array<string, bool>|null */
    private ?array $planFeatureCache = null;

    /**
     * Whether this user's tenant's plan includes a feature (supports_pppoe,
     * supports_pos, ...). Looks at the plan itself, not whether it's paid
     * up (lapsing is handled elsewhere). No plan assigned means nothing is
     * hidden. Super admins always see everything.
     */
    public function planIncludes(string $feature): bool
    {
        if ($this->isSuperAdmin() || ! $this->tenant_id) {
            return true;
        }

        if ($this->planFeatureCache === null) {
            $plan = Tenant::query()->with('currentBillingSubscription.billingPlan')->find($this->tenant_id)
                ?->currentBillingSubscription?->billingPlan;
            $this->planFeatureCache = [];
            foreach (array_keys(self::PLAN_FEATURE_ROUTES) as $key) {
                $this->planFeatureCache[$key] = $plan ? (bool) ($plan->{"supports_{$key}"} ?? true) : true;
            }
        }

        return $this->planFeatureCache[$feature] ?? true;
    }

    public function canAccessRoute(?string $routeName): bool
    {
        foreach (self::PLAN_FEATURE_ROUTES as $feature => $prefixes) {
            foreach ($prefixes as $prefix) {
                if ($routeName !== null && ($routeName === $prefix || str_starts_with($routeName, $prefix.'.')) && ! $this->planIncludes($feature)) {
                    return false;
                }
            }
        }

        if ($this->isSuperAdmin() || $this->isTenantAdmin()) {
            return true;
        }

        if ($this->isClient()) {
            return false;
        }

        $required = StaffPermissions::forRoute($routeName);

        if ($required === true) {
            return true;
        }

        if ($required === null) {
            return false;
        }

        return $this->hasStaffPermission($required);
    }

    public function hasTwoFactorEnabled(): bool
    {
        return filled($this->two_factor_secret) && filled($this->two_factor_confirmed_at);
    }

    public function avatarUrl(): ?string
    {
        return $this->avatar_path ? Storage::disk('public')->url($this->avatar_path) : null;
    }

    public function initials(): string
    {
        return str($this->name)
            ->trim()
            ->explode(' ')
            ->filter()
            ->take(2)
            ->map(fn (string $part) => str($part)->substr(0, 1)->upper()->toString())
            ->implode('') ?: 'U';
    }

    /**
     * Emails and notifications go out in the user's own language (their
     * profile setting). Null means automatic: the current language.
     */
    public function preferredLocale(): ?string
    {
        return $this->locale;
    }
}

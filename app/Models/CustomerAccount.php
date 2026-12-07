<?php

namespace App\Models;

use App\Rules\NigerianPhoneNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Sanctum\HasApiTokens;

/**
 * The customer mobile app's real login principal -- distinct from the
 * existing per-shop `Customer` row (created anonymously at hotspot
 * checkout, no password/token ability at all), which stays completely
 * unchanged. `phone` is unique and is what every token/ability check below
 * is ultimately keyed on.
 */
class CustomerAccount extends Model
{
    use HasApiTokens;

    protected $fillable = [
        'phone',
        'name',
        'email',
    ];

    protected $hidden = [
        'pin_hash',
        'otp_hash',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'otp_expires_at' => 'datetime',
        ];
    }

    public function isVerified(): bool
    {
        return $this->email_verified_at !== null && $this->pin_hash !== null;
    }

    public function fcmTokens(): HasMany
    {
        return $this->hasMany(FcmToken::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(CustomerNotification::class);
    }

    /**
     * Resolves a real, verified account for a phone number collected
     * elsewhere in the app (a hotspot Customer, a PppoeSubscriber) -- used
     * by every push-notification trigger point to find who to notify,
     * without requiring the customer to have ever "linked" anything. A
     * blank or unregistered phone, or one that registered but never
     * completed verification, both correctly resolve to null -- there's
     * no account to push to either way.
     */
    public static function verifiedForPhone(?string $phone): ?self
    {
        if (blank($phone)) {
            return null;
        }

        return self::where('phone', NigerianPhoneNumber::normalize($phone))
            ->whereNotNull('email_verified_at')
            ->whereNotNull('pin_hash')
            ->first();
    }
}

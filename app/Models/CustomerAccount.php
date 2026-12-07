<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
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
}

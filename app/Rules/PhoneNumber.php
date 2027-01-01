<?php

namespace App\Rules;

use App\Support\Countries;
use App\Support\PhoneNumbers;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A phone number from any country (2027-01-01, replaces the Nigeria-only
 * rule). $region is the tenant's country: a local number ("0801...") is
 * read as that country's, a "+" number works from anywhere. Normalize the
 * saved value with PhoneNumbers::normalize($value, $region) (E.164).
 */
class PhoneNumber implements ValidationRule
{
    public function __construct(private readonly ?string $region = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! PhoneNumbers::isValid((string) $value, $this->region)) {
            $country = Countries::name($this->region ?: PhoneNumbers::FALLBACK_REGION);
            $fail('Enter a valid phone number (e.g. '.PhoneNumbers::example($this->region).'). For a number outside '.$country.', start with + and the country code.');
        }
    }
}

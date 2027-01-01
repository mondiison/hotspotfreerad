<?php

namespace Tests\Unit;

use App\Rules\PhoneNumber;
use App\Support\PhoneNumbers;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** International step 2b (2027-01-01): phone numbers for any country. */
class PhoneNumbersTest extends TestCase
{
    public static function numbers(): array
    {
        return [
            'nigerian local' => ['08012345678', 'NG', '+2348012345678'],
            'nigerian with spaces' => ['0801 234 5678', 'NG', '+2348012345678'],
            'nigerian country code, no plus' => ['2348012345678', 'NG', '+2348012345678'],
            'plus format from another country' => ['+234 801 234 5678', 'KE', '+2348012345678'],
            'kenyan local' => ['0712345678', 'KE', '+254712345678'],
            'us local' => ['(202) 555-0143', 'US', '+12025550143'],
            '00 prefix' => ['0091 98765 43210', 'NG', '+919876543210'],
            'no region falls back to Nigeria' => ['08012345678', null, '+2348012345678'],
        ];
    }

    #[DataProvider('numbers')]
    public function test_numbers_are_stored_in_international_format(string $input, ?string $region, string $expected): void
    {
        $this->assertSame($expected, PhoneNumbers::normalize($input, $region));
        $this->assertTrue(Validator::make(['phone' => $input], ['phone' => [new PhoneNumber($region)]])->passes());
    }

    public function test_junk_is_rejected(): void
    {
        foreach (['12345', 'not a phone', '0801'] as $input) {
            $this->assertNull(PhoneNumbers::normalize($input, 'NG'), $input);
            $this->assertTrue(Validator::make(['phone' => $input], ['phone' => [new PhoneNumber('NG')]])->fails(), $input);
        }
    }

    public function test_display_and_whatsapp(): void
    {
        // A number from the tenant's own country shows the local way.
        $this->assertSame('0801 234 5678', PhoneNumbers::display('+2348012345678', 'NG'));
        // One from elsewhere shows with its country code.
        $this->assertSame('+234 801 234 5678', PhoneNumbers::display('+2348012345678', 'KE'));
        // WhatsApp links use the real country code, old local values included.
        $this->assertSame('https://wa.me/254712345678', PhoneNumbers::whatsappUrl('+254712345678', 'NG'));
        $this->assertSame('https://wa.me/2348012345678?text=Hi', PhoneNumbers::whatsappUrl('08012345678', null, 'Hi'));
        $this->assertNull(PhoneNumbers::whatsappUrl('12345'));
    }
}

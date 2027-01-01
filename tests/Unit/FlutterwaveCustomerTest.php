<?php

namespace Tests\Unit;

use App\Support\FlutterwaveCustomer;
use PHPUnit\Framework\TestCase;

class FlutterwaveCustomerTest extends TestCase
{
    public function test_a_nigerian_local_number_keeps_the_old_shape(): void
    {
        $this->assertSame(['country_code' => '234', 'number' => '8012345678'], FlutterwaveCustomer::phone('0801 234 5678', 'NG'));
        $this->assertSame(['country_code' => '234', 'number' => '8012345678'], FlutterwaveCustomer::phone('+2348012345678', null));
    }

    public function test_a_kenyan_tenant_sends_kenyan_numbers(): void
    {
        $this->assertSame(['country_code' => '254', 'number' => '712345678'], FlutterwaveCustomer::phone('0712 345678', 'KE'));
    }

    public function test_an_international_number_wins_over_the_tenant_country(): void
    {
        $this->assertSame(['country_code' => '233', 'number' => '241234567'], FlutterwaveCustomer::phone('+233 24 123 4567', 'NG'));
    }

    public function test_a_blank_number_falls_back_to_the_tenants_country_code(): void
    {
        $phone = FlutterwaveCustomer::phone('', 'KE');

        $this->assertSame('254', $phone['country_code']);
        $this->assertNotSame('', $phone['number']);
    }

    public function test_the_address_follows_the_tenants_country(): void
    {
        $this->assertSame(
            ['country' => 'NG', 'city' => 'Lagos', 'state' => 'Lagos', 'postal_code' => '100001', 'line1' => 'Shop'],
            FlutterwaveCustomer::address(null, null, null, 'Shop'),
        );

        $this->assertSame(
            ['country' => 'KE', 'city' => 'Nairobi', 'state' => 'Nairobi', 'line1' => 'Shop'],
            FlutterwaveCustomer::address('ke', 'Nairobi', null, 'Shop'),
        );

        $this->assertSame('Ghana', FlutterwaveCustomer::address('GH', '', '', 'Shop')['city']);
    }
}

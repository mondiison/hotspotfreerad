<?php

namespace Tests\Unit;

use App\Services\RouterOsConnectionService;
use PHPUnit\Framework\TestCase;

class FetchBlockedByDeviceModeTest extends TestCase
{
    public function test_a_device_mode_fetch_failure_explains_the_fix(): void
    {
        $result = RouterOsConnectionService::explainFetchBlockedByDeviceMode([
            'success' => false,
            'steps' => [
                ['label' => 'Restore hotspot page set', 'success' => true, 'error' => null],
                ['label' => 'Push hotspot login page', 'success' => false, 'error' => 'failure: not allowed by device-mode'],
            ],
        ]);

        $this->assertNull($result['steps'][0]['error']);
        $this->assertStringContainsString('/system device-mode update mode=advanced', $result['steps'][1]['error']);
    }

    public function test_other_failures_are_left_alone(): void
    {
        $result = RouterOsConnectionService::explainFetchBlockedByDeviceMode([
            'success' => false,
            'steps' => [['label' => 'Push hotspot login page', 'success' => false, 'error' => 'failure: connection timed out']],
        ]);

        $this->assertSame('failure: connection timed out', $result['steps'][0]['error']);
    }
}

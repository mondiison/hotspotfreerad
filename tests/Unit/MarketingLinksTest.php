<?php

namespace Tests\Unit;

use App\Support\MarketingLinks;
use Tests\TestCase;

/** The app download link carries the app version past Cloudflare's cache (2027-01-02). */
class MarketingLinksTest extends TestCase
{
    public function test_an_apk_link_gets_the_configured_version(): void
    {
        config([
            'marketing.app_download_url' => 'https://example.com/downloads/app.apk',
            'marketing.app_version' => '1.2.3',
        ]);

        $this->assertSame('https://example.com/downloads/app.apk?v=1.2.3', MarketingLinks::appDownloadUrl());
    }

    public function test_the_version_falls_back_to_the_pubspec(): void
    {
        config([
            'marketing.app_download_url' => 'https://example.com/downloads/app.apk',
            'marketing.app_version' => null,
        ]);

        preg_match('/^version:\s*([0-9][0-9A-Za-z.\-]*)/m', file_get_contents(base_path('mobile/pubspec.yaml')), $match);

        $this->assertSame('https://example.com/downloads/app.apk?v='.$match[1], MarketingLinks::appDownloadUrl());
        $this->assertStringNotContainsString('+', $match[1]);
    }

    public function test_store_links_and_links_that_already_have_a_version_are_left_alone(): void
    {
        config(['marketing.app_version' => '1.2.3']);

        config(['marketing.app_download_url' => 'https://play.google.com/store/apps/details?id=com.example']);
        $this->assertSame('https://play.google.com/store/apps/details?id=com.example', MarketingLinks::appDownloadUrl());

        config(['marketing.app_download_url' => 'https://example.com/downloads/app.apk?v=9']);
        $this->assertSame('https://example.com/downloads/app.apk?v=9', MarketingLinks::appDownloadUrl());

        config(['marketing.app_download_url' => null]);
        $this->assertNull(MarketingLinks::appDownloadUrl());
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\BillingPlan;
use App\Models\SupportedRouterModel;
use App\Models\Testimonial;
use App\Support\MarketingLinks;
use App\Support\PricingRegions;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

class MarketingController extends Controller
{
    public function __invoke(Request $request): View|RedirectResponse
    {
        if ($request->user()) {
            return redirect()->route('admin.dashboard');
        }

        $plans = BillingPlan::where('is_active', true)
            ->orderBy('monthly_price')
            ->get();

        // Regional pricing (2027-01-01): a chosen currency is remembered for a year.
        $pricingCurrency = PricingRegions::fromRequest($request);
        if (PricingRegions::isSupported($request->query('currency'))) {
            Cookie::queue(PricingRegions::COOKIE, $pricingCurrency, 60 * 24 * 365);
        }

        return view('marketing.home', [
            'plans' => $plans,
            'pricingCurrency' => $pricingCurrency,
            'pricingCurrencies' => PricingRegions::CURRENCIES,
            'routerModels' => SupportedRouterModel::query()->published()->get(),
            'testimonials' => Testimonial::query()->public()->get(),
            'showcase' => $this->showcaseImages(),
            'videoEmbedUrl' => $this->videoEmbedUrl(config('marketing.video_url')),
            'appDownloadUrl' => MarketingLinks::appDownloadUrl(),
            'whatsappNumber' => MarketingLinks::whatsappNumber(),
            'whatsappUrl' => MarketingLinks::whatsappUrl(),
            'mailtoUrl' => MarketingLinks::mailtoUrl(),
        ]);
    }

    /**
     * App screenshots dropped into public/images/showcase -- real product
     * screens, swappable without a code change.
     *
     * @return list<array{url: string, caption: string}>
     */
    private function showcaseImages(): array
    {
        $files = glob(public_path('images/showcase/*.{png,jpg,jpeg,webp}'), GLOB_BRACE) ?: [];
        sort($files);

        return array_map(fn (string $path): array => [
            'url' => asset('images/showcase/'.basename($path)),
            'caption' => Str::of(pathinfo($path, PATHINFO_FILENAME))
                ->replaceMatches('/^\d+[-_ ]*/', '')
                ->replace(['-', '_'], ' ')
                ->ucfirst()
                ->toString(),
        ], $files);
    }

    /** A YouTube link becomes an embeddable URL; anything else is used as-is. */
    private function videoEmbedUrl(?string $url): ?string
    {
        if (blank($url)) {
            return null;
        }

        if (preg_match('~(?:youtu\.be/|youtube\.com/(?:watch\?v=|shorts/|embed/))([A-Za-z0-9_-]{6,})~', $url, $m)) {
            return 'https://www.youtube-nocookie.com/embed/'.$m[1];
        }

        return $url;
    }
}

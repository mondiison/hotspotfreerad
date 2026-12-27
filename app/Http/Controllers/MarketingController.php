<?php

namespace App\Http\Controllers;

use App\Models\BillingPlan;
use App\Models\SupportedRouterModel;
use App\Models\Testimonial;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

        return view('marketing.home', [
            'plans' => $plans,
            'routerModels' => SupportedRouterModel::query()->published()->get(),
            'testimonials' => Testimonial::query()->public()->get(),
            'showcase' => $this->showcaseImages(),
            'videoEmbedUrl' => $this->videoEmbedUrl(config('marketing.video_url')),
            'appDownloadUrl' => config('marketing.app_download_url'),
            'whatsappNumber' => preg_replace('/\D/', '', (string) config('marketing.whatsapp_number')),
            'whatsappUrl' => $this->whatsappUrl(),
            'mailtoUrl' => $this->mailtoUrl(),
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

    /** WhatsApp chat link with a ready-made first message; null when no number is set. */
    private function whatsappUrl(): ?string
    {
        $number = preg_replace('/\D/', '', (string) config('marketing.whatsapp_number'));
        if ($number === '') {
            return null;
        }
        $message = trim((string) config('marketing.whatsapp_message'));

        return 'https://wa.me/'.$number.($message !== '' ? '?text='.rawurlencode($message) : '');
    }

    /** Email link with a subject and a short template body. */
    private function mailtoUrl(): string
    {
        $query = http_build_query(array_filter([
            'subject' => config('marketing.email_subject'),
            'body' => config('marketing.email_body'),
        ]), '', '&', PHP_QUERY_RFC3986);

        return 'mailto:'.config('mail.from.address').($query !== '' ? '?'.$query : '');
    }
}

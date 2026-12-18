<?php

namespace App\Support;

use App\Models\Shop;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Structured hotspot portal design (2026-12-18, Phase 3).
 *
 * Deliberately a fixed allow-list of options, never free-form HTML/CSS: the
 * portal carries the real payment, voucher and MikroTik login forms, so a
 * tenant can restyle it but never inject markup or script into it. Every
 * value is validated against a closed set (or a strict hex colour) and
 * rendered through Blade's escaping.
 *
 * The portal loads before the customer has internet, so nothing here pulls
 * from a third-party host: fonts are system font stacks, and a background
 * image is resized and re-encoded to WebP on our server (which also strips
 * camera metadata) and served from the portal's own host.
 */
class PortalDesign
{
    public const CARD_STYLES = ['solid', 'glass', 'outline'];

    public const FONTS = [
        'default' => 'Default',
        'rounded' => 'Rounded',
        'serif' => 'Classic serif',
        'system' => 'Phone system font',
    ];

    public const VOUCHER_POSITIONS = ['top', 'bottom'];

    private const BACKGROUND_MAX_WIDTH = 1600;

    private const BACKGROUND_QUALITY = 72;

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'background_path' => null,
            'overlay' => 55,
            'card_style' => 'solid',
            'accent_color' => null,
            'font' => 'default',
            'heading' => null,
            'voucher_position' => 'top',
            'show_voucher_box' => true,
            'show_banner' => true,
        ];
    }

    /** Validation rules for the editable fields (the background is uploaded separately). */
    public static function rules(): array
    {
        return [
            'overlay' => ['required', 'integer', 'min:0', 'max:90'],
            'card_style' => ['required', Rule::in(self::CARD_STYLES)],
            'accent_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'font' => ['required', Rule::in(array_keys(self::FONTS))],
            'heading' => ['nullable', 'string', 'max:80'],
            'voucher_position' => ['required', Rule::in(self::VOUCHER_POSITIONS)],
            'show_voucher_box' => ['boolean'],
            'show_banner' => ['boolean'],
        ];
    }

    /** A shop's saved design merged over the defaults (unknown keys dropped). */
    public static function for(Shop $shop): array
    {
        $saved = is_array($shop->portal_settings) ? $shop->portal_settings : [];

        return array_replace(self::defaults(), array_intersect_key($saved, self::defaults()));
    }

    /**
     * What the portal actually renders: the saved design when the tenant's
     * plan allows customization, otherwise the plain defaults -- a lapsed
     * or downgraded plan falls back cleanly, never to a broken page.
     */
    public static function resolve(Shop $shop, bool $entitled): array
    {
        $design = $entitled ? self::for($shop) : self::defaults();
        $design['background_url'] = $design['background_path']
            ? Storage::disk('public')->url($design['background_path'])
            : null;

        return $design;
    }

    /**
     * Resize to at most 1600px wide and re-encode as WebP, which keeps a
     * phone photo to roughly 100-250 KB and drops its metadata. Returns the
     * stored path on the public disk.
     */
    public static function storeBackground(UploadedFile $file, Shop $shop): string
    {
        $source = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        $path = 'portal-backgrounds/'.$shop->id.'-'.Str::random(12).'.webp';

        if ($source === false || ! function_exists('imagewebp')) {
            // Validation already restricted this to a real image; if GD
            // can't decode it, store it unchanged rather than fail.
            return $file->storeAs('portal-backgrounds', basename($path, '.webp').'.'.$file->extension(), 'public');
        }

        $width = imagesx($source);
        $height = imagesy($source);
        if ($width > self::BACKGROUND_MAX_WIDTH) {
            $newHeight = (int) round($height * self::BACKGROUND_MAX_WIDTH / $width);
            $resized = imagecreatetruecolor(self::BACKGROUND_MAX_WIDTH, $newHeight);
            imagecopyresampled($resized, $source, 0, 0, 0, 0, self::BACKGROUND_MAX_WIDTH, $newHeight, $width, $height);
            imagedestroy($source);
            $source = $resized;
        }

        ob_start();
        imagewebp($source, null, self::BACKGROUND_QUALITY);
        $bytes = (string) ob_get_clean();
        imagedestroy($source);

        Storage::disk('public')->put($path, $bytes);

        return $path;
    }

    /** CSS font-family stack for a font key (system fonts only). */
    public static function fontStack(string $font): ?string
    {
        return match ($font) {
            'rounded' => 'ui-rounded, "SF Pro Rounded", "Nunito", "Segoe UI", system-ui, sans-serif',
            'serif' => 'Georgia, "Times New Roman", serif',
            'system' => 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif',
            default => null,
        };
    }
}

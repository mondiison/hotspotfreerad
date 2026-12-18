<?php

namespace App\Support;

use App\Models\Shop;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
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

    /**
     * Encode not-yet-saved design choices for a preview link. Only fields
     * that pass the normal validation rules survive, so a preview can never
     * render a value the real save would reject. Returns null when there is
     * nothing valid to override.
     */
    public static function encodePreviewOverrides(array $input): ?string
    {
        $valid = [];
        foreach (self::rules() as $key => $rules) {
            if (! array_key_exists($key, $input)) {
                continue;
            }
            $rules = array_map(fn ($rule) => $rule === 'required' ? 'nullable' : $rule, $rules);
            if (Validator::make([$key => $input[$key]], [$key => $rules])->passes()) {
                $valid[$key] = $input[$key];
            }
        }

        return $valid === [] ? null : rtrim(strtr(base64_encode(json_encode($valid)), '+/', '-_'), '=');
    }

    /**
     * A shop's saved design with preview overrides applied on top. The
     * overrides are re-validated here too, so even a hand-built link can't
     * get anything unsafe into the page.
     */
    public static function withPreviewOverrides(array $design, ?string $encoded): array
    {
        if (blank($encoded)) {
            return $design;
        }

        $decoded = json_decode((string) base64_decode(strtr($encoded, '-_', '+/')), true);
        if (! is_array($decoded)) {
            return $design;
        }

        foreach (self::rules() as $key => $rules) {
            if (! array_key_exists($key, $decoded)) {
                continue;
            }
            $rules = array_map(fn ($rule) => $rule === 'required' ? 'nullable' : $rule, $rules);
            if (Validator::make([$key => $decoded[$key]], [$key => $rules])->passes()) {
                $design[$key] = $decoded[$key];
            }
        }

        $design['overlay'] = (int) $design['overlay'];
        $design['show_voucher_box'] = (bool) $design['show_voucher_box'];
        $design['show_banner'] = (bool) $design['show_banner'];
        $design['accent_color'] = filled($design['accent_color']) ? strtolower((string) $design['accent_color']) : null;
        $design['heading'] = filled($design['heading']) ? trim((string) $design['heading']) : null;

        return $design;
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
        $path = 'portal-backgrounds/'.$shop->id.'-'.Str::random(12).'.webp';

        // Without the GD extension (php-gd) calling imagecreatefromstring()
        // is a fatal error, not a false return -- check first so a server
        // missing it still stores the photo instead of failing the upload.
        $source = function_exists('imagecreatefromstring') && function_exists('imagewebp')
            ? @imagecreatefromstring((string) file_get_contents($file->getRealPath()))
            : false;

        if ($source === false) {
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

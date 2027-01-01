<?php

namespace App\Services;

use App\Mail\TestimonialRequestMail;
use App\Models\Tenant;
use App\Models\Testimonial;
use App\Models\TestimonialRequest;
use App\Models\User;
use App\Notifications\EventNotification;
use App\Support\NotificationRecipients;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Testimonial requests (2026-12-31): instead of a super admin typing every
 * testimonial in, they send a one-time link that the tenant (or anyone
 * they name) fills in. Submissions arrive unpublished; the super admin
 * reviews and publishes them from the Testimonials page.
 */
class TestimonialRequestService
{
    public const EVENT = 'testimonial_request';

    public function create(User $by, ?Tenant $tenant, ?string $name, ?string $email): TestimonialRequest
    {
        abort_unless($by->isSuperAdmin(), 403);

        $email = filled($email) ? trim($email) : ($tenant?->owner_email ?: null);
        $name = filled($name) ? trim($name) : ($tenant?->company_name ?: null);

        $request = TestimonialRequest::create([
            'tenant_id' => $tenant?->id,
            'recipient_name' => $name,
            'recipient_email' => $email,
            'sent_by_user_id' => $by->id,
        ]);

        if ($email) {
            try {
                Mail::to($email)->queue(new TestimonialRequestMail($request));
            } catch (\Throwable $e) {
                Log::warning('Testimonial request email could not be queued.', ['request_id' => $request->id, 'error' => $e->getMessage()]);
            }
        }

        if ($tenant) {
            foreach (NotificationRecipients::tenantAdmins($tenant) as $admin) {
                $admin->notify(new EventNotification(
                    self::EVENT,
                    'Share your experience',
                    'Would you write a short testimonial about :app? It takes a minute.',
                    $request->url(),
                    [],
                    ['app' => config('app.name')],
                ));
            }
        }

        return $request;
    }

    public function revoke(User $by, TestimonialRequest $request): void
    {
        abort_unless($by->isSuperAdmin(), 403);

        if ($request->submitted_at === null) {
            $request->forceFill(['revoked_at' => now()])->save();
        }
    }

    /**
     * @param  array{quote: string, author_name: string, business_name?: ?string, city?: ?string, rating?: ?int, has_consent?: bool}  $data
     */
    public function submit(TestimonialRequest $request, array $data, ?UploadedFile $photo = null): Testimonial
    {
        return DB::transaction(function () use ($request, $data, $photo): Testimonial {
            $request = TestimonialRequest::query()->lockForUpdate()->findOrFail($request->id);

            if (! $request->isUsable()) {
                throw ValidationException::withMessages(['quote' => 'This link has already been used or has expired.']);
            }

            $testimonial = Testimonial::create([
                'testimonial_request_id' => $request->id,
                'quote' => $data['quote'],
                'author_name' => $data['author_name'],
                'business_name' => $data['business_name'] ?? null ?: null,
                'city' => $data['city'] ?? null ?: null,
                'rating' => $data['rating'] ?? null,
                'has_consent' => (bool) ($data['has_consent'] ?? false),
                'is_published' => false,
                'sort_order' => 0,
                'photo_path' => $photo?->store('testimonials', 'public'),
            ]);

            $request->forceFill(['submitted_at' => now()])->save();

            return $testimonial;
        });
    }
}

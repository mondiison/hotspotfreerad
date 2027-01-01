<?php

namespace App\Http\Controllers;

use App\Models\TestimonialRequest;
use App\Models\User;
use App\Notifications\EventNotification;
use App\Services\TestimonialRequestService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * Public, one-time testimonial form reached from a TestimonialRequest link.
 * No sign-in needed: the random token is the only key, and it works once.
 */
class TestimonialSubmissionController extends Controller
{
    public function show(string $token): View
    {
        $testimonialRequest = TestimonialRequest::query()->where('token', $token)->firstOrFail();

        return view('marketing.testimonial-form', [
            'testimonialRequest' => $testimonialRequest,
            'submitted' => session('testimonial_submitted', false),
        ]);
    }

    public function store(Request $request, string $token, TestimonialRequestService $service): RedirectResponse
    {
        $testimonialRequest = TestimonialRequest::query()->where('token', $token)->firstOrFail();

        $data = $request->validate([
            'quote' => ['required', 'string', 'min:10', 'max:600'],
            'author_name' => ['required', 'string', 'max:120'],
            'business_name' => ['nullable', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:80'],
            'rating' => ['nullable', 'integer', 'between:1,5'],
            'has_consent' => ['nullable', 'boolean'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $service->submit($testimonialRequest, $data, $request->file('photo'));

        try {
            User::query()->where('role', 'super_admin')->where('is_active', true)->get()
                ->each(fn (User $admin) => $admin->notify(new EventNotification(
                    TestimonialRequestService::EVENT,
                    'New testimonial to review',
                    ':name sent a testimonial. Review it before it goes on the website.',
                    route('admin.testimonials.index'),
                    [],
                    ['name' => $data['author_name']],
                )));
        } catch (\Throwable $e) {
            Log::warning('Could not notify super admins about a new testimonial.', ['error' => $e->getMessage()]);
        }

        return redirect()->route('testimonial-request.show', $token)->with('testimonial_submitted', true);
    }
}

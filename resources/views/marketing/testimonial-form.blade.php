@if ($submitted)
    <x-layouts.auth title="Thank you" heading="Thank you!" subheading="Your testimonial has been sent. We'll only show it on our website if you said we may.">
        <p class="text-center text-sm text-zinc-600 dark:text-zinc-400">
            <a href="{{ route('home') }}" class="link hover:underline">Visit {{ config('app.name') }}</a>
        </p>
    </x-layouts.auth>
@elseif (! $testimonialRequest->isUsable())
    <x-layouts.auth title="Link no longer works" heading="This link no longer works" subheading="It has already been used or has expired. If you'd still like to share your experience, ask us for a new link.">
        <p class="text-center text-sm text-zinc-600 dark:text-zinc-400">
            <a href="{{ route('home') }}" class="link hover:underline">Visit {{ config('app.name') }}</a>
        </p>
    </x-layouts.auth>
@else
    <x-layouts.auth title="Share your experience" heading="Share your experience" subheading="A few words about how {{ config('app.name') }} works for your business. It takes about a minute.">
        <form method="POST" action="{{ route('testimonial-request.store', $testimonialRequest->token) }}" enctype="multipart/form-data" x-data="{ busy: false, rating: {{ (int) old('rating', 0) }} }" x-on:submit="busy = true" class="space-y-5">
            @csrf

            <div>
                <span class="mb-1.5 block text-sm font-medium">How would you rate it?</span>
                <div class="flex gap-1" role="radiogroup" aria-label="Rating">
                    @foreach (range(1, 5) as $star)
                        <button type="button" x-on:click="rating = {{ $star }}" role="radio" x-bind:aria-checked="rating === {{ $star }}" aria-label="{{ $star }} star{{ $star > 1 ? 's' : '' }}" class="text-3xl leading-none transition" x-bind:class="rating >= {{ $star }} ? 'text-amber-400' : 'text-zinc-300 dark:text-zinc-600'">&#9733;</button>
                    @endforeach
                </div>
                <input type="hidden" name="rating" x-bind:value="rating || ''">
            </div>

            <div>
                <label for="field-quote" class="mb-1.5 block text-sm font-medium">Your testimonial</label>
                <textarea id="field-quote" name="quote" rows="5" maxlength="600" required class="auth-input @error('quote') has-error @enderror" placeholder="What changed for your business since you started?">{{ old('quote') }}</textarea>
                @error('quote') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>

            <x-auth.field name="author_name" label="Your name" :value="old('author_name', $testimonialRequest->recipient_name)" required maxlength="120" />
            @error('author_name') <p class="-mt-3 text-sm text-red-600">{{ $message }}</p> @enderror

            <div class="grid gap-5 sm:grid-cols-2">
                <x-auth.field name="business_name" label="Business (optional)" :value="old('business_name', $testimonialRequest->tenant?->company_name)" maxlength="120" />
                <x-auth.field name="city" label="City (optional)" :value="old('city')" maxlength="80" />
            </div>

            <div>
                <label for="field-photo" class="mb-1.5 block text-sm font-medium">Photo or logo (optional)</label>
                <input id="field-photo" type="file" name="photo" accept="image/png,image/jpeg,image/webp" class="block w-full text-sm">
                @error('photo') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>

            <label class="flex items-start gap-3 text-sm">
                <input type="checkbox" name="has_consent" value="1" @checked(old('has_consent', true)) class="mt-0.5 size-4 rounded">
                <span>You may show this on the {{ config('app.name') }} website with my name and business.</span>
            </label>

            <x-auth.submit>Send testimonial</x-auth.submit>
        </form>
    </x-layouts.auth>
@endif

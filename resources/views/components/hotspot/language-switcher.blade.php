@props(['class' => ''])
{{-- International step 5: lets a customer switch the portal language (remembered in a cookie). --}}
<div {{ $attributes->merge(['class' => 'flex items-center gap-2 text-xs '.$class]) }}>
    <label for="portal-language" class="opacity-70">{{ __('Language') }}</label>
    <select id="portal-language" onchange="window.location.href = this.value"
        class="rounded-md border border-current/20 bg-transparent px-2 py-1 text-xs">
        @foreach (\App\Support\Locales::SUPPORTED as $code => $languageName)
            <option value="{{ request()->fullUrlWithQuery(['lang' => $code]) }}" class="text-zinc-900" @selected(app()->getLocale() === $code)>{{ $languageName }}</option>
        @endforeach
    </select>
</div>

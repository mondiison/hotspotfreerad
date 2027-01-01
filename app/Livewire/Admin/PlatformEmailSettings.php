<?php

namespace App\Livewire\Admin;

use App\Services\PlatformEmailSettingsService;
use Livewire\Component;

/** Super admin: switch whole kinds of platform email on or off (2026-12-28). */
class PlatformEmailSettings extends Component
{
    /** @var array<string, bool> */
    public array $emails = [];

    public ?string $savedMessage = null;

    public function mount(PlatformEmailSettingsService $settings): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $this->emails = $settings->settings();
    }

    public function save(PlatformEmailSettingsService $settings): void
    {
        $settings->update($this->emails, auth()->user());
        $this->emails = $settings->settings();
        $this->savedMessage = __('Saved.');
    }

    public function render()
    {
        return view('livewire.admin.platform-email-settings', [
            'catalog' => PlatformEmailSettingsService::catalog(),
        ]);
    }
}

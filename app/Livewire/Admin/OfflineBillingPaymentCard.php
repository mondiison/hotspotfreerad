<?php

namespace App\Livewire\Admin;

use App\Services\OfflineBillingPaymentService;
use Livewire\Component;

/**
 * Super admin: the bank account and WhatsApp number tenants use to pay
 * their subscription by transfer (2026-12-28). See
 * OfflineBillingPaymentService.
 */
class OfflineBillingPaymentCard extends Component
{
    public bool $enabled = true;

    public string $bank_name = '';

    public string $account_number = '';

    public string $account_name = '';

    public string $whatsapp_number = '';

    public string $note = '';

    public ?string $savedMessage = null;

    public function mount(OfflineBillingPaymentService $service): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        foreach ($service->settings() as $key => $value) {
            $this->{$key} = $value;
        }
    }

    public function save(OfflineBillingPaymentService $service): void
    {
        $data = $this->validate([
            'enabled' => ['boolean'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'account_number' => ['nullable', 'string', 'max:30'],
            'account_name' => ['nullable', 'string', 'max:120'],
            'whatsapp_number' => ['nullable', 'string', 'max:30'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $service->update($data, auth()->user());
        $this->savedMessage = __('Saved.');
    }

    public function render(OfflineBillingPaymentService $service)
    {
        return view('livewire.admin.offline-billing-payment-card', [
            'preview' => $service->detailsFor(null),
        ]);
    }
}

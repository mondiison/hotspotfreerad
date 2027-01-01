<?php

namespace App\Livewire\Admin;

use App\Models\BillingPlan;
use App\Models\Coupon;
use App\Services\CouponService;
use App\Services\RenewalCouponService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * 2026-12-11: super-admin coupon management for platform billing --
 * mirrors BillingPlansManager's exact shape, since the two are sibling
 * concepts living side by side on admin/billing. See CouponService's
 * own docblock for the full checkout/redemption mechanism this manages.
 */
class CouponsManager extends Component
{
    public bool $showFormModal = false;

    public bool $showDeleteModal = false;

    public ?int $editingCouponId = null;

    public ?int $deletingCouponId = null;

    public string $code = '';

    public string $discount_type = 'percentage';

    public string $discount_value = '';

    public string $currency = 'NGN';

    public string $max_uses = '';

    public string $expires_at = '';

    public bool $is_active = true;

    public string $notes = '';

    /** @var array<int> */
    public array $billing_plan_ids = [];

    public ?string $savedMessage = null;

    /** The coupon offered to every tenant on renewal (2026-12-28), see RenewalCouponService. */
    public string $renewal_coupon_id = '';

    public function mount(CouponService $coupons, RenewalCouponService $renewal): void
    {
        $coupons->assertSuperAdmin(auth()->user());
        $this->renewal_coupon_id = (string) ($renewal->globalCouponId() ?? '');
    }

    public function saveRenewalCoupon(RenewalCouponService $renewal): void
    {
        $this->validate(['renewal_coupon_id' => ['nullable', 'integer', 'exists:coupons,id']]);
        $renewal->setGlobal($this->renewal_coupon_id !== '' ? (int) $this->renewal_coupon_id : null, auth()->user());
        $this->savedMessage = $this->renewal_coupon_id !== '' ? 'Renewal coupon saved: tenants will see it in their reminders and on their Billing page.' : 'Renewal coupon removed.';
    }

    public function create(): void
    {
        $this->resetForm();
        $this->showFormModal = true;
    }

    public function edit(int $couponId, CouponService $coupons): void
    {
        $coupons->assertSuperAdmin(auth()->user());

        $coupon = Coupon::findOrFail($couponId);

        $this->editingCouponId = $coupon->id;
        $this->code = (string) $coupon->code;
        $this->discount_type = (string) $coupon->discount_type;
        $this->discount_value = (string) $coupon->discount_value;
        $this->currency = (string) ($coupon->currency ?: 'NGN');
        $this->max_uses = $coupon->max_uses !== null ? (string) $coupon->max_uses : '';
        $this->expires_at = $coupon->expires_at?->format('Y-m-d\TH:i') ?? '';
        $this->is_active = (bool) $coupon->is_active;
        $this->notes = (string) $coupon->notes;
        $this->billing_plan_ids = $coupon->billingPlans()->pluck('billing_plans.id')->all();
        $this->savedMessage = null;
        $this->showFormModal = true;
    }

    public function save(CouponService $coupons): void
    {
        $coupon = $this->editingCouponId ? Coupon::findOrFail($this->editingCouponId) : null;
        $data = Validator::make([
            'code' => $this->code,
            'discount_type' => $this->discount_type,
            'discount_value' => $this->discount_value,
            'currency' => $this->currency,
            'max_uses' => $this->max_uses,
            'expires_at' => $this->expires_at,
            'is_active' => $this->is_active,
            'notes' => $this->notes,
            'billing_plan_ids' => $this->billing_plan_ids,
        ], $coupons->rules($coupon))->validate();

        try {
            if ($coupon) {
                $coupons->update($coupon, $data, auth()->user());
                $this->savedMessage = __('Coupon updated.');
            } else {
                $coupons->create($data, auth()->user());
                $this->savedMessage = __('Coupon created.');
            }
        } catch (ValidationException $exception) {
            $this->addError('discount_value', $exception->errors()['discount_value'][0] ?? 'Unable to save this coupon.');

            return;
        }

        $this->showFormModal = false;
        $this->resetForm();
    }

    public function confirmDelete(int $couponId, CouponService $coupons): void
    {
        $coupons->assertSuperAdmin(auth()->user());

        $this->deletingCouponId = Coupon::findOrFail($couponId)->id;
        $this->showDeleteModal = true;
    }

    public function delete(CouponService $coupons): void
    {
        if (! $this->deletingCouponId) {
            return;
        }

        try {
            $coupons->delete(Coupon::findOrFail($this->deletingCouponId), auth()->user());
        } catch (ValidationException $exception) {
            $this->showDeleteModal = false;
            $this->addError('coupon', $exception->errors()['coupon'][0] ?? 'Unable to delete this coupon.');

            return;
        }

        $this->showDeleteModal = false;
        $this->deletingCouponId = null;
        $this->savedMessage = __('Coupon deleted.');
    }

    public function render()
    {
        return view('livewire.admin.coupons-manager', [
            'coupons' => Coupon::withCount('redemptions')->with('billingPlans')->latest()->get(),
            'billingPlans' => BillingPlan::orderBy('monthly_price')->get(),
            'deletingCoupon' => $this->deletingCouponId ? Coupon::find($this->deletingCouponId) : null,
        ]);
    }

    private function resetForm(): void
    {
        $this->reset([
            'editingCouponId',
            'code',
            'max_uses',
            'expires_at',
            'notes',
            'billing_plan_ids',
        ]);
        $this->discount_type = 'percentage';
        $this->discount_value = '';
        $this->currency = 'NGN';
        $this->is_active = true;
        $this->resetValidation();
    }
}

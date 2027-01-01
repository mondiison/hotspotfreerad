<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Support\BillingPlanLimits;
use App\Support\PaymentCommission;
use App\Support\TenantAccess;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VoucherManagementService
{
    private const ACCESS_PASSWORD = 'authenticated_device_pass';

    /**
     * Characters a voucher code can be made of (2026-12-31), picked under
     * "Advanced" when generating a batch. Uppercase only: redeem()
     * uppercases whatever the customer types. The "easy to read" sets leave
     * out 0/O and 1/I, which get mixed up on printed vouchers.
     */
    public const CHARACTER_SETS = [
        'alnum' => ['label' => 'Letters and numbers', 'chars' => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789'],
        'alnum_safe' => ['label' => 'Letters and numbers, easy to read', 'chars' => 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'],
        'numeric' => ['label' => 'Numbers only', 'chars' => '0123456789'],
        'alpha' => ['label' => 'Letters only', 'chars' => 'ABCDEFGHJKLMNPQRSTUVWXYZ'],
    ];

    public const DEFAULT_CHARACTER_SET = 'alnum';

    /** @return array<string, string> key => label */
    public static function characterSetOptions(): array
    {
        return array_map(fn (array $set) => $set['label'], self::CHARACTER_SETS);
    }

    /** The tenant's remembered choice, or the default. */
    public static function rememberedCharacterSet(?Tenant $tenant): string
    {
        $saved = $tenant?->voucher_character_set;

        return isset(self::CHARACTER_SETS[$saved]) ? $saved : self::DEFAULT_CHARACTER_SET;
    }

    public function __construct(private readonly RadiusProvisioningService $radius) {}

    public function rules(User $user): array
    {
        return [
            'shop_id' => ['required', TenantAccess::shopExistsRule($user)],
            'package_id' => [
                'required',
                Rule::exists('packages', 'id')
                    ->whereIn('service_type', ['hotspot', 'both'])
                    ->where('is_active', true),
            ],
            'name' => ['required', 'string', 'max:255'],
            'quantity' => ['required', 'integer', 'min:1', 'max:500'],
            'code_length' => ['required', 'integer', 'min:6', 'max:16'],
            'prefix' => ['nullable', 'string', 'max:16', 'regex:/^[A-Za-z0-9_-]+$/'],
            'character_set' => ['nullable', Rule::in(array_keys(self::CHARACTER_SETS))],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function createBatch(array $data, User $user): VoucherBatch
    {
        $shop = TenantAccess::scopeShops(Shop::query(), $user)->findOrFail($data['shop_id']);
        $package = TenantAccess::scopePackages(Package::query(), $user)
            ->where('shop_id', $shop->id)
            ->where('is_active', true)
            ->whereIn('service_type', ['hotspot', 'both'])
            ->findOrFail($data['package_id']);

        // 2026-12-11, direct follow-up: a fresh, still-sellable batch of
        // vouchers is exactly the kind of new inventory a lapsed tenant
        // shouldn't be able to keep creating -- see BillingPlanLimits::
        // assertCanManageVouchers()'s own docblock. Widened 2026-12-15 to
        // pass $shop (not $shop->tenant) so a lapsed reseller Client's OWN
        // subscription is checked too, not just the tenant's.
        BillingPlanLimits::assertCanManageVouchers($user, $shop, 'creating new voucher batches');

        $characterSet = $data['character_set'] ?? self::rememberedCharacterSet($shop->tenant);
        if (filled($data['character_set'] ?? null) && $shop->tenant && $shop->tenant->voucher_character_set !== $characterSet) {
            // Remembered per tenant for the next batch.
            $shop->tenant->forceFill(['voucher_character_set' => $characterSet])->save();
        }

        return DB::transaction(function () use ($data, $shop, $package, $characterSet): VoucherBatch {
            $batch = VoucherBatch::create([
                'shop_id' => $shop->id,
                'package_id' => $package->id,
                'name' => $data['name'],
                'quantity' => (int) $data['quantity'],
                'code_length' => (int) $data['code_length'],
                'character_set' => $characterSet,
                'prefix' => filled($data['prefix'] ?? null) ? Str::upper((string) $data['prefix']) : null,
                'status' => 'active',
                'notes' => $data['notes'] ?? null,
            ]);

            $this->generateCodes($batch)->each(fn (string $code) => Voucher::create([
                'voucher_batch_id' => $batch->id,
                'shop_id' => $shop->id,
                'package_id' => $package->id,
                'code' => $code,
                'status' => 'unused',
            ]));

            return $batch;
        });
    }

    /**
     * 2026-10-09, direct request after a live report: a customer's payment
     * shows successful and the Subscription looks "Provisioned" with a
     * future expires_at, but the device is still stuck on the login
     * screen -- almost always because the MAC that actually paid is no
     * longer the MAC the device is presenting (the same iOS/Android
     * randomization story as changeSubscriptionMacAddress() above), except
     * here nobody knows the device's new MAC to retarget it directly, since
     * this is a remote-support call, not an in-person fix. Rather than
     * create a second payment/sale record (which would double-count the
     * sale in every report), this generates a single-use voucher LINKED
     * BACK to the exact same Payment row (payments.voucher_id is unique, so
     * a payment can only ever get one of these -- enforced below, not just
     * by the DB constraint, so the failure is a clear validation message
     * instead of a raw SQL error) that the customer can redeem themselves
     * from the portal's own "Have a voucher?" box under whatever MAC their
     * device actually presents, via the exact same redeem() path below --
     * no new redemption mechanism. The stuck subscription's own MAC is
     * expired and its RADIUS rows revoked via the existing
     * macStillClaimedElsewhere()-guarded revokeMacAccess(), so that MAC is
     * never left half-provisioned and limbo, but a MAC still legitimately
     * shared with another active subscription/PosDevice/TrustedWifiDevice
     * is left alone rather than wiped as a side effect. Scoped to a
     * subscription that hasn't already expired on its own -- an already
     * naturally-expired subscription has nothing left to "recover", and
     * generating a fresh full-duration voucher for one would hand out a
     * second paid-for period for free.
     */
    public function generateRecoveryVoucher(Payment $payment, User $user): Voucher
    {
        $payment->loadMissing(['shop.tenant', 'subscription']);

        if ($payment->status !== 'successful') {
            throw ValidationException::withMessages([
                'recovery_voucher' => 'Only a successful payment can get a recovery voucher.',
            ]);
        }

        if ($payment->voucher_id) {
            throw ValidationException::withMessages([
                'recovery_voucher' => 'This payment is already linked to a voucher.',
            ]);
        }

        $subscription = $payment->subscription;

        if (! $subscription) {
            throw ValidationException::withMessages([
                'recovery_voucher' => 'This payment has no hotspot subscription to recover.',
            ]);
        }

        if ($subscription->expires_at->isPast()) {
            throw ValidationException::withMessages([
                'recovery_voucher' => 'This subscription has already expired naturally -- there is nothing to recover.',
            ]);
        }

        return DB::transaction(function () use ($payment, $subscription, $user): Voucher {
            // 2026-12-11, direct request ("reduce the length of recovery
            // voucher and BUY-voucher... or make configurable"): reuses the
            // exact same tenant-level buy_voucher_code_length setting the
            // checkout "buy a voucher" path already reads (not a second,
            // separate column) -- both are system-generated single
            // vouchers read out loud over the phone, so one setting
            // covering their shared "how long is too long to read out"
            // concern is simpler than two nearly-identical ones. The
            // prefix itself stays hardcoded 'RCV', distinct from 'BUY' --
            // a meaningful distinction (recovered vs. purchased), not
            // something this ask was about.
            $codeLength = $payment->shop->tenant?->buy_voucher_code_length ?: TenantBrandService::MIN_VOUCHER_CODE_LENGTH;

            $voucher = $this->createVoucherForPayment(
                $payment,
                'MAC recovery -- '.$payment->tx_ref,
                'RCV',
                "Generated by {$user->name} to salvage payment {$payment->tx_ref} after the customer's device could no longer be reached under the MAC that originally paid. Linked back to the original payment -- not a new sale.",
                $codeLength,
            );

            $subscription->forceFill(['expires_at' => now()->subMinute()])->save();
            $this->radius->revokeMacAccess($subscription->mac_address);

            return $voucher;
        });
    }

    /**
     * Shared by generateRecoveryVoucher() above (admin-triggered, revokes a
     * stuck subscription's MAC first) and
     * HotspotPaymentConfirmationService's own "buy a voucher instead of
     * granting this device" checkout branch (2026-11-09, direct request:
     * "pay for voucher for those that want to buy for another device or
     * another person for later use") -- both just need one fresh unused
     * voucher, linked back to this exact payment, for the payment's own
     * shop/package. Deliberately has no subscription/RADIUS awareness at
     * all -- recovery has an existing subscription to revoke, a brand-new
     * voucher purchase never had one to begin with, so that part stays in
     * each caller rather than here.
     */
    public function createVoucherForPayment(
        Payment $payment,
        string $batchName,
        string $codePrefix,
        ?string $notes = null,
        int $codeLength = TenantBrandService::MIN_VOUCHER_CODE_LENGTH,
    ): Voucher {
        return DB::transaction(function () use ($payment, $batchName, $codePrefix, $notes, $codeLength): Voucher {
            $batch = VoucherBatch::create([
                'shop_id' => $payment->shop_id,
                'package_id' => $payment->package_id,
                'name' => $batchName,
                'quantity' => 1,
                'code_length' => $codeLength,
                'prefix' => $codePrefix,
                'status' => 'active',
                'notes' => $notes,
            ]);

            $voucher = Voucher::create([
                'voucher_batch_id' => $batch->id,
                'shop_id' => $payment->shop_id,
                'package_id' => $payment->package_id,
                'code' => $this->generateCodes($batch)->first(),
                'status' => 'unused',
            ]);

            $payment->update(['voucher_id' => $voucher->id]);

            return $voucher;
        });
    }

    public function redeem(Router $router, string $macAddress, string $code): Subscription
    {
        return DB::transaction(function () use ($router, $macAddress, $code): Subscription {
            $voucher = Voucher::query()
                ->with(['batch', 'package', 'payment', 'shop.tenant', 'shop.client'])
                ->where('code', $this->normalizeCode($code))
                ->lockForUpdate()
                ->first();

            if (! $voucher || (int) $voucher->shop_id !== (int) $router->shop_id) {
                throw ValidationException::withMessages([
                    'voucher_code' => __('Voucher code was not found for this hotspot.'),
                ]);
            }

            if ($voucher->status === 'void') {
                throw ValidationException::withMessages([
                    'voucher_code' => __('This voucher has been voided. Please contact the hotspot operator.'),
                ]);
            }

            if (! in_array($voucher->status, ['unused', 'sold'], true)) {
                throw ValidationException::withMessages([
                    'voucher_code' => __('This voucher has already been used.'),
                ]);
            }

            if (! $voucher->package?->is_active || ! $voucher->package->supportsHotspot()) {
                throw ValidationException::withMessages([
                    'voucher_code' => __('This voucher package is no longer available.'),
                ]);
            }

            // 2026-12-11, direct request: restrict ACTIVATION of an
            // already-printed voucher while its tenant's own platform
            // subscription is lapsed, rather than voiding it (which would
            // permanently destroy the tenant's sunk printing cost) -- see
            // BillingPlanLimits::tenantHasUsableBillingAccess()'s own
            // docblock. A customer-safe message, matching the existing
            // void/already-used messages' tone -- never reveals the real
            // (internal, billing) reason to the end customer. Widened
            // 2026-12-15 to shopHasUsableBillingAccess() -- "for customers
            // vouchers should not redeem" (direct request) once a
            // reseller Client's OWN subscription lapses, independent of
            // whether the overarching tenant's own platform subscription
            // is still fine.
            if (! BillingPlanLimits::shopHasUsableBillingAccess($voucher->shop)) {
                throw ValidationException::withMessages([
                    'voucher_code' => __('This voucher cannot be activated right now. Please contact the hotspot operator.'),
                ]);
            }

            $customer = Customer::updateOrCreate(
                [
                    'shop_id' => $router->shop_id,
                    'mac_address' => $macAddress,
                ],
                []
            );

            // 2026-10-16, direct report ("used voucher are not marked as
            // sells transaction"): a printed/handed-out voucher is normally
            // redeemed directly, never explicitly run through markSold()
            // first (that's a separate, optional bookkeeping step) -- so
            // without this, the real-world cash sale it represents never
            // created a Payment row at all, and never showed up in Sales/
            // Payment reports. Reuses recordVoucherPayment() (the same
            // method markSold() already calls, keyed uniquely on
            // voucher_id) against the package's own listed price -- never
            // a freely-typed figure, since no separate sale_amount was ever
            // entered here, matching the same convention POS's own manual
            // accounting already established. A voucher that WAS already
            // marked sold (or linked to a recovery payment, see
            // generateRecoveryVoucher()) already has $voucher->payment set,
            // so this never creates a second, duplicate payment for it.
            if (! $voucher->payment) {
                $voucher->setRelation('payment', $this->recordVoucherPayment(
                    $voucher, $voucher->shop, (float) $voucher->package->price, null
                ));
            }

            $subscription = Subscription::updateOrCreate(
                [
                    'shop_id' => $router->shop_id,
                    'mac_address' => $macAddress,
                ],
                [
                    'package_id' => $voucher->package_id,
                    'payment_id' => $voucher->payment->id,
                    'starts_at' => now(),
                    'expires_at' => now()->addSeconds((int) $voucher->package->limit_uptime_seconds),
                    'is_throttled' => false,
                ]
            );

            $voucher->payment->update([
                'customer_id' => $customer->id,
                'payload' => array_merge($voucher->payment->payload ?? [], [
                    'mac' => $macAddress,
                    'voucher_code' => $voucher->code,
                    'subscription_id' => $subscription->id,
                ]),
            ]);

            $voucher->update([
                'status' => 'used',
                'used_mac_address' => $macAddress,
                'used_at' => now(),
                'subscription_id' => $subscription->id,
            ]);

            $this->radius->grantSubscriptionAccess($subscription, self::ACCESS_PASSWORD);

            // Phase 4 (2026-12-18): tell the shop, once the redemption commits.
            DB::afterCommit(fn () => app(ActivityNotifier::class)->voucherRedeemed($voucher->fresh()));

            return $subscription;
        });
    }

    public function markSold(Voucher $voucher, array $data, User $user): Voucher
    {
        TenantAccess::assertVoucher($voucher, $user);

        if ($voucher->status !== 'unused') {
            throw ValidationException::withMessages([
                'sale_voucher_id' => 'Only unused vouchers can be marked as sold.',
            ]);
        }

        // 2026-12-11, direct follow-up: recording a cash sale is the same
        // "putting more sellable inventory into play" moment createBatch()
        // above is now gated on -- see BillingPlanLimits::
        // assertCanManageVouchers()'s own docblock. Widened 2026-12-15 the
        // same way createBatch() was, to also check the owning Client's
        // own billing.
        $voucher->loadMissing('shop.tenant', 'shop.client');
        BillingPlanLimits::assertCanManageVouchers($user, $voucher->shop, 'marking vouchers as sold');

        return DB::transaction(function () use ($voucher, $data, $user): Voucher {
            $voucher->loadMissing(['package', 'shop.tenant']);
            $soldAt = now();
            $saleAmount = round((float) ($data['sale_amount'] ?? $voucher->package?->price ?? 0), 2);
            $saleReference = filled($data['sale_reference'] ?? null) ? (string) $data['sale_reference'] : null;

            $voucher->forceFill([
                'status' => 'sold',
                'sold_by_user_id' => $user->id,
                'sold_at' => $soldAt,
                'sale_amount' => $saleAmount,
                'sale_reference' => $saleReference,
                'sale_notes' => filled($data['sale_notes'] ?? null) ? (string) $data['sale_notes'] : null,
            ])->save();

            $this->recordVoucherPayment($voucher, $voucher->shop, $saleAmount, $saleReference, $user);

            return $voucher;
        });
    }

    public function reverseSale(Voucher $voucher, User $user): Voucher
    {
        TenantAccess::assertVoucher($voucher, $user);

        if ($voucher->status !== 'sold') {
            throw ValidationException::withMessages([
                'reverse_sale_voucher_id' => 'Only sold and unredeemed vouchers can have their sale reversed.',
            ]);
        }

        DB::transaction(function () use ($voucher): void {
            $voucher->loadMissing('payment');

            $voucher->forceFill([
                'status' => 'unused',
                'sold_by_user_id' => null,
                'sold_at' => null,
                'sale_amount' => null,
                'sale_reference' => null,
                'sale_notes' => null,
            ])->save();

            if ($voucher->payment) {
                $voucher->payment->update([
                    'status' => 'failed',
                    'payload' => array_merge($voucher->payment->payload ?? [], [
                        'voucher_sale_reversed_at' => now()->toDateTimeString(),
                    ]),
                ]);
            }

            $voucher->batch?->forceFill(['status' => 'active'])->save();
        });

        return $voucher;
    }

    public function voidUnusedBatchVouchers(VoucherBatch $batch, User $user): int
    {
        TenantAccess::assertVoucherBatch($batch, $user);

        return $this->voidUnusedVouchersInBatch($batch);
    }

    /**
     * 2026-11-12: the system-triggered equivalent of
     * voidUnusedBatchVouchers() above, used by hotspot:enforce-client-billing
     * -- that scheduled job has no acting admin to scope-check against, and
     * doesn't need one, since it already derives $batch from an
     * already-correctly-scoped Client -> Shop -> VoucherBatch chain of its
     * own. Both callers share the exact same voiding logic below.
     */
    public function voidUnusedVouchersInBatchAsSystem(VoucherBatch $batch): int
    {
        return $this->voidUnusedVouchersInBatch($batch);
    }

    private function voidUnusedVouchersInBatch(VoucherBatch $batch): int
    {
        return DB::transaction(function () use ($batch): int {
            $voided = $batch->vouchers()
                ->where('status', 'unused')
                ->update(['status' => 'void', 'updated_at' => now()]);

            $hasRedeemableVouchers = $batch->vouchers()
                ->whereIn('status', ['unused', 'sold'])
                ->exists();

            $batch->forceFill(['status' => $hasRedeemableVouchers ? 'active' : 'void'])->save();

            return $voided;
        });
    }

    /**
     * 2026-12-14, direct follow-up: re-typing the batch's own (potentially
     * long, multi-word) name was awkward and overflowed the confirmation
     * dialog on both web and mobile -- replaced with a short, fixed-length
     * "what you see" challenge instead, the same CAPTCHA-style pattern
     * used elsewhere for a deliberate speed-bump against a misclick (this
     * was never a security boundary -- TenantAccess already gates whether
     * this actor can archive this batch at all; re-typing something is
     * purely to make sure the admin looked at what they're about to do).
     * Deliberately stateless (no server-side cache/session to clean up):
     * the code and a Crypt-encrypted token (encoding the batch id, the
     * code, and a short expiry) are generated together and handed back to
     * the caller, which re-submits both to archiveBatch() below --
     * Laravel's encrypter already gives this tamper-evidence for free, so
     * there's nothing here a client could forge by editing the request.
     */
    public function generateArchiveChallenge(VoucherBatch $batch): array
    {
        $code = Str::upper(Str::random(6));

        return [
            'code' => $code,
            'token' => Crypt::encryptString(json_encode([
                'batch_id' => $batch->id,
                'code' => $code,
                'expires_at' => now()->addMinutes(10)->timestamp,
            ])),
        ];
    }

    /**
     * 2026-12-11, direct request ("how do we handle voucher batches that
     * have been used completely, it should be deleted with confirmation
     * and typing something on screen to confirm... archived for maximum of
     * set days by superadmin then it'll be deleted"): a soft archive, not
     * a real delete -- hotspot:prune-archived-voucher-batches permanently
     * deletes it later, once VoucherArchiveSettingsService's retention
     * window has passed. The typed-confirmation step this was directly
     * asked for is now the random challenge code from
     * generateArchiveChallenge() above, not the batch's own name (see that
     * method's docblock) -- verified here, not trusted to the caller,
     * since this is also reachable from a future API surface, not just
     * one Livewire form.
     */
    public function archiveBatch(VoucherBatch $batch, User $user, string $confirmationCode, string $confirmationToken): VoucherBatch
    {
        TenantAccess::assertVoucherBatch($batch, $user);

        if (! $batch->isExhausted()) {
            throw ValidationException::withMessages([
                'archive' => 'Only a fully-exhausted batch (every voucher used or void) can be archived.',
            ]);
        }

        if ($batch->archived_at !== null) {
            throw ValidationException::withMessages([
                'archive' => 'This batch is already archived.',
            ]);
        }

        $this->assertArchiveChallengeMatches($batch, $confirmationCode, $confirmationToken);

        $batch->forceFill(['archived_at' => now()])->save();

        app(SecurityActivityService::class)->log(
            $user,
            'voucher_batch_archived',
            "Voucher batch \"{$batch->name}\" archived (scheduled for permanent deletion after the retention window).",
            ['voucher_batch_id' => $batch->id, 'batch_name' => $batch->name]
        );

        return $batch;
    }

    /**
     * A tampered/garbled token, a token minted for a different batch, an
     * expired one, or a code that just doesn't match all collapse to the
     * same generic "confirmation" error key the old batch-name check used
     * -- neither the web form's <flux:error name="confirmation"> nor a
     * mobile API consumer's error handling needed to change when this
     * mechanism was swapped out underneath them.
     */
    private function assertArchiveChallengeMatches(VoucherBatch $batch, string $confirmationCode, string $confirmationToken): void
    {
        try {
            $payload = json_decode(Crypt::decryptString($confirmationToken), true);
        } catch (DecryptException) {
            throw ValidationException::withMessages([
                'confirmation' => 'This confirmation code has expired. Please try again.',
            ]);
        }

        $valid = is_array($payload)
            && ($payload['batch_id'] ?? null) === $batch->id
            && ($payload['expires_at'] ?? 0) >= now()->timestamp
            && Str::upper($confirmationCode) === ($payload['code'] ?? null);

        if (! $valid) {
            throw ValidationException::withMessages([
                'confirmation' => 'The code you typed does not match. Please try again.',
            ]);
        }
    }

    /**
     * Restores an archived batch back to the normal voucher list, clearing
     * the clock hotspot:prune-archived-voucher-batches was counting down --
     * see archiveBatch()'s own docblock for the full lifecycle.
     */
    public function restoreBatch(VoucherBatch $batch, User $user): VoucherBatch
    {
        TenantAccess::assertVoucherBatch($batch, $user);

        if ($batch->archived_at === null) {
            throw ValidationException::withMessages([
                'restore' => 'This batch is not archived.',
            ]);
        }

        $batch->forceFill(['archived_at' => null])->save();

        app(SecurityActivityService::class)->log(
            $user,
            'voucher_batch_restored',
            "Voucher batch \"{$batch->name}\" restored from the archive.",
            ['voucher_batch_id' => $batch->id, 'batch_name' => $batch->name]
        );

        return $batch;
    }

    public function normalizeCode(string $code): string
    {
        return Str::upper(preg_replace('/\s+/', '', trim($code)) ?: '');
    }

    private static function randomCode(int $length, ?string $characterSet): string
    {
        $chars = self::CHARACTER_SETS[$characterSet]['chars'] ?? null;
        if ($chars === null) {
            return Str::upper(Str::random($length));
        }

        $max = strlen($chars) - 1;

        return implode('', array_map(fn () => $chars[random_int(0, $max)], range(1, $length)));
    }

    private function generateCodes(VoucherBatch $batch): Collection
    {
        $codes = collect();
        $prefix = $batch->prefix ? $batch->prefix.'-' : '';

        while ($codes->count() < $batch->quantity) {
            $code = $prefix.self::randomCode((int) $batch->code_length, $batch->character_set);

            if ($codes->contains($code) || Voucher::where('code', $code)->exists()) {
                continue;
            }

            $codes->push($code);
        }

        return $codes;
    }

    /**
     * Shared by markSold() (an explicit, admin-recorded cash sale -- sold_at
     * is set, a custom sale_amount may differ from the package price) and
     * redeem() (a voucher used directly with no prior sale ever recorded --
     * neither sold_at nor used_at is set yet at call time, so "now" is the
     * only correct moment for the transaction). Always offline/manual,
     * provider=voucher_cash -- never a live gateway charge.
     */
    public function recordVoucherPayment(Voucher $voucher, Shop $shop, float $amount, ?string $saleReference, ?User $user = null): Payment
    {
        $paymentData = array_merge([
            'shop_id' => $voucher->shop_id,
            'package_id' => $voucher->package_id,
            'provider' => 'voucher_cash',
            'tx_ref' => 'VCH-'.str_pad((string) $voucher->id, 8, '0', STR_PAD_LEFT),
            'provider_reference' => $saleReference,
            'amount' => $amount,
            'currency' => $voucher->package?->currency ?? 'NGN',
            'status' => 'successful',
            'paid_at' => $voucher->sold_at ?? $voucher->used_at ?? now(),
            'payload' => [
                'voucher_id' => $voucher->id,
                'voucher_code' => $voucher->code,
                'voucher_batch_id' => $voucher->voucher_batch_id,
                'sold_by_user_id' => $user?->id ?? $voucher->sold_by_user_id,
                'sale_reference' => $saleReference,
                'sale_notes' => $voucher->sale_notes,
                'payment_channel' => 'voucher_cash',
            ],
        ], PaymentCommission::forShop($shop, $amount));

        return Payment::updateOrCreate(
            ['voucher_id' => $voucher->id],
            $paymentData
        );
    }
}

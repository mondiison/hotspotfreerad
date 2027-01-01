<?php

namespace Tests\Feature;

use App\Mail\PppoeExpiryReminderMail;
use App\Models\Package;
use App\Models\PppoeSubscriber;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\EventNotification;
use App\Support\NotificationEvents;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * Emails, notifications and form errors in the user's language
 * (international step 5, form errors and emails).
 */
class EmailLanguageTest extends TestCase
{
    use RefreshDatabase;

    private function admin(?string $locale): User
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner'.uniqid().'@example.com']);

        return User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true, 'locale' => $locale]);
    }

    public function test_a_notification_is_stored_in_the_recipients_language(): void
    {
        $french = $this->admin('fr');
        $english = $this->admin(null);

        Notification::send([$french, $english], new EventNotification(
            NotificationEvents::PAYMENT_RECEIVED,
            'Payment received: :amount',
            ':plan at :shop',
            null,
            [],
            ['amount' => 'NGN 500', 'plan' => 'Daily', 'shop' => 'Main'],
        ));

        $this->assertSame('Paiement reçu : NGN 500', $french->notifications()->first()->data['label']);
        $this->assertSame('Daily à Main', $french->notifications()->first()->data['message']);
        $this->assertSame('Payment received: NGN 500', $english->notifications()->first()->data['label']);
    }

    public function test_a_value_marked_for_translation_and_a_coupon_line_are_translated(): void
    {
        app()->setLocale('pt');

        $notification = new EventNotification(
            NotificationEvents::BILLING_EXPIRING,
            'Subscription ends tomorrow',
            ":thing ends tomorrow (:date). Renew today so nothing stops.\nUse code :code for :offer.",
            null,
            [],
            ['thing' => ['__' => 'Your free trial'], 'date' => 'Jan 5', 'code' => 'SAVE', 'offer' => '20%'],
        );

        $this->assertSame('Seu teste grátis termina amanhã (Jan 5). Renove hoje para nada parar. Use o código SAVE para 20%.', $notification->bodyText());
    }

    /** Laravel sends to a HasLocalePreference user in its preferred language. */
    public function test_users_report_their_language_for_emails(): void
    {
        Notification::fake();
        $user = $this->admin('sw');

        Password::sendResetLink(['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class);
        $this->assertSame('sw', $user->preferredLocale());
        $this->assertNull($this->admin(null)->preferredLocale());

        app()->setLocale('sw');
        $this->assertSame('Weka Upya Nenosiri', __('Reset Password'));
    }

    public function test_the_pppoe_reminder_follows_the_shops_portal_language(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop', 'portal_locale' => 'fr']);
        $package = Package::create(['shop_id' => $shop->id, 'name' => 'Home 10M', 'service_type' => 'pppoe', 'price' => 12000, 'currency' => 'NGN', 'limit_uptime_seconds' => 2592000, 'speed_limit_profile' => '10M/10M', 'is_active' => true]);
        $subscriber = PppoeSubscriber::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'username' => 'customer001', 'password' => 'secret-pass', 'starts_at' => now(), 'expires_at' => now()->addDays(3), 'is_active' => true]);

        $mail = new PppoeExpiryReminderMail($subscriber, PppoeExpiryReminderMail::STAGE_THREE_DAY, 'https://example.com/renew');

        $this->assertSame('fr', $mail->locale);
        $mail->assertSeeInHtml('Votre forfait expire dans 3 jours');
        $mail->assertSeeInHtml('Payer et renouveler maintenant');
    }

    public function test_form_errors_are_translated(): void
    {
        app()->setLocale('fr');

        $errors = validator(['email' => 'not-an-email'], ['email' => 'required|email'])->errors();

        $this->assertSame('Le champ e-mail doit être une adresse e-mail valide.', $errors->first('email'));
    }
}

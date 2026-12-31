<?php

namespace Tests\Feature;

use App\Livewire\Admin\TestimonialsManager;
use App\Mail\TestimonialRequestMail;
use App\Models\Tenant;
use App\Models\Testimonial;
use App\Models\TestimonialRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class TestimonialRequestTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'tenant_id' => null]);
    }

    public function test_super_admin_requests_a_testimonial_from_a_tenant(): void
    {
        Mail::fake();
        $tenant = Tenant::create(['company_name' => 'Lagos Wifi', 'owner_email' => 'owner@lagoswifi.test']);
        $tenantAdmin = User::factory()->create(['role' => 'tenant_admin', 'tenant_id' => $tenant->id]);

        Livewire::actingAs($this->superAdmin())
            ->test(TestimonialsManager::class)
            ->call('openRequest')
            ->set('request_tenant_id', (string) $tenant->id)
            ->assertSet('request_email', 'owner@lagoswifi.test')
            ->call('sendRequest')
            ->assertHasNoErrors()
            ->assertSet('lastRequestUrl', fn ($url) => str_contains((string) $url, '/testimonial/'));

        $request = TestimonialRequest::sole();
        $this->assertSame($tenant->id, $request->tenant_id);
        Mail::assertQueued(TestimonialRequestMail::class, fn ($mail) => $mail->hasTo('owner@lagoswifi.test'));
        $this->assertSame(1, $tenantAdmin->notifications()->count());
    }

    public function test_the_link_creates_an_unpublished_testimonial_once(): void
    {
        $request = TestimonialRequest::create(['recipient_name' => 'Ada']);

        $this->get(route('testimonial-request.show', $request->token))
            ->assertOk()
            ->assertSee('Share your experience');

        $this->post(route('testimonial-request.store', $request->token), [
            'quote' => 'Our hotspot sales doubled after we moved to this platform.',
            'author_name' => 'Ada Obi',
            'business_name' => 'Ada Cafe',
            'rating' => 5,
            'has_consent' => '1',
        ])->assertRedirect(route('testimonial-request.show', $request->token));

        $testimonial = Testimonial::sole();
        $this->assertSame($request->id, $testimonial->testimonial_request_id);
        $this->assertSame(5, $testimonial->rating);
        $this->assertTrue($testimonial->has_consent);
        $this->assertFalse($testimonial->is_published);
        $this->assertNotNull($request->fresh()->submitted_at);

        // Straight after sending they see a thank-you; afterwards the link is spent.
        $this->get(route('testimonial-request.show', $request->token))->assertSee('Thank you!');
        $this->get(route('testimonial-request.show', $request->token))->assertSee('This link no longer works');
        $this->post(route('testimonial-request.store', $request->token), [
            'quote' => 'A second try at the same link.',
            'author_name' => 'Ada Obi',
        ])->assertSessionHasErrors('quote');
        $this->assertSame(1, Testimonial::count());
    }

    public function test_cancelled_and_expired_links_do_not_accept_submissions(): void
    {
        $cancelled = TestimonialRequest::create(['revoked_at' => now()]);
        $expired = TestimonialRequest::create(['expires_at' => now()->subDay()]);

        foreach ([$cancelled, $expired] as $request) {
            $this->post(route('testimonial-request.store', $request->token), [
                'quote' => 'This should never be saved anywhere.',
                'author_name' => 'Nobody',
            ])->assertSessionHasErrors('quote');
        }

        $this->assertSame(0, Testimonial::count());
        $this->get('/testimonial/not-a-real-token')->assertNotFound();
    }

    public function test_rating_saves_from_the_admin_form_and_shows_on_the_landing_page(): void
    {
        Livewire::actingAs($this->superAdmin())
            ->test(TestimonialsManager::class)
            ->call('create')
            ->set('quote', 'Setting up our hotspot took one afternoon.')
            ->set('author_name', 'Tunde')
            ->set('rating', '4')
            ->set('has_consent', true)
            ->set('is_published', true)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(4, Testimonial::sole()->rating);
        auth()->logout();
        $this->get(route('home'))->assertOk()->assertSee('Rated 4 out of 5');
    }

    public function test_super_admin_can_cancel_a_pending_link(): void
    {
        $request = TestimonialRequest::create(['recipient_name' => 'Ada']);

        Livewire::actingAs($this->superAdmin())
            ->test(TestimonialsManager::class)
            ->call('revokeRequest', $request->id);

        $this->assertSame('revoked', $request->fresh()->status());
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Modules\Contact\Mail\ContactMessageMail;
use Modules\Settings\Models\SiteSetting;
use Tests\TestCase;

final class ContactAjaxSubmitTest extends TestCase
{
    use RefreshDatabase;

    private const VALID = [
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.test',
        'subject' => 'Projet Laravel',
        'message' => 'Bonjour, je souhaite discuter d’un projet Laravel.',
        'website' => '',
    ];

    public function test_js_submission_gets_json_and_queues_the_mail(): void
    {
        Mail::fake();
        $this->enableContact();

        $this->postJson('/fr/contact', self::VALID)
            ->assertOk()
            ->assertJson(['message' => __('portfolio.contact.success', [], 'fr')])
            ->assertSessionMissing('contact_success');

        Mail::assertQueued(ContactMessageMail::class);
    }

    public function test_js_submission_with_invalid_fields_gets_json_errors(): void
    {
        Mail::fake();
        $this->enableContact();

        $this->postJson('/fr/contact', ['name' => '', 'email' => 'nope', 'message' => 'court', 'website' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email', 'message']);

        Mail::assertNothingQueued();
    }

    public function test_submission_without_js_goes_back_to_the_form_not_the_top(): void
    {
        Mail::fake();
        $this->enableContact();

        $this->from('/fr')->post('/fr/contact', self::VALID)
            ->assertRedirect('/fr#contact')
            ->assertSessionHas('contact_success');
    }

    public function test_home_renders_the_sent_panel_hooks(): void
    {
        $this->enableContact();

        $this->get('/fr')
            ->assertOk()
            ->assertSee('data-contact-sent', false)
            ->assertSee(__('portfolio.contact.send_another', [], 'fr'));
    }

    private function enableContact(): void
    {
        $settings = SiteSetting::factory()->create([
            'key' => 'main',
            'site_name' => 'Alaa Khalil',
            'default_locale' => 'fr',
            'contact_email' => 'private-recipient@example.test',
            'show_email' => false,
            'show_phone' => false,
        ]);
        $settings->featureFlags()->updateOrCreate(['key' => 'contact'], ['enabled' => true]);
    }
}

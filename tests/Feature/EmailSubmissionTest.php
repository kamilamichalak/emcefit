<?php

namespace Tests\Feature;

use App\Domain\Clients\Models\EmailSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class EmailSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_form_is_public_and_shows_no_submissions(): void
    {
        EmailSubmission::create(['full_name' => 'Inna Osoba', 'email' => 'inna@example.com', 'consent_at' => now()]);

        $this->get('/dolacz')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Join')
                ->missing('submissions'))
            ->assertDontSee('inna@example.com');
    }

    public function test_guest_can_submit_name_and_email(): void
    {
        $this->post('/dolacz', ['full_name' => '  Anna Nowak ', 'email' => 'Anna.Nowak@Example.com', 'consent' => true])
            ->assertRedirect('/dolacz')
            ->assertSessionHas('join_result');

        $row = EmailSubmission::sole();
        $this->assertSame('Anna Nowak', $row->full_name);
        $this->assertSame('anna.nowak@example.com', $row->email);
        $this->assertNotNull($row->consent_at);
    }

    public function test_duplicate_email_is_accepted(): void
    {
        $data = ['full_name' => 'Anna Nowak', 'email' => 'anna@example.com', 'consent' => true];

        $this->post('/dolacz', $data)->assertSessionHasNoErrors();
        $this->post('/dolacz', $data)->assertSessionHasNoErrors();

        $this->assertSame(2, EmailSubmission::count());
    }

    public function test_requires_name_valid_email_and_consent(): void
    {
        $this->post('/dolacz', ['full_name' => '', 'email' => 'nie-email', 'consent' => false])
            ->assertSessionHasErrors(['full_name', 'email', 'consent']);

        $this->assertSame(0, EmailSubmission::count());
    }

    public function test_existing_account_is_sent_to_login_instead_of_thanks(): void
    {
        \App\Models\User::factory()->create(['email' => 'konto@przyklad.pl']);

        $this->post('/dolacz', ['full_name' => 'Anna Nowak', 'email' => 'Konto@Przyklad.pl', 'consent' => true])
            ->assertRedirect('/dolacz')
            ->assertSessionHas('join_result', 'existing');

        $this->followingRedirects()
            ->post('/dolacz', ['full_name' => 'Anna Nowak', 'email' => 'konto@przyklad.pl', 'consent' => true])
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Join')->where('result', 'existing'));
    }

    public function test_old_dane_link_and_breeze_register_lead_to_join_page(): void
    {
        $this->get('/dane')->assertRedirect('/dolacz');
        $this->get('/register')->assertRedirect('/dolacz');
        $this->post('/register', ['name' => 'X Y', 'email' => 'x@y.pl', 'password' => 'haslo1234', 'password_confirmation' => 'haslo1234'])
            ->assertRedirect('/dolacz');
        $this->assertFalse(\App\Models\User::where('email', 'x@y.pl')->exists());
    }

    public function test_bot_filling_hidden_field_is_ignored(): void
    {
        $this->post('/dolacz', ['full_name' => 'Bot Botowski', 'email' => 'bot@spam.pl', 'consent' => true, 'website' => 'http://spam'])
            ->assertRedirect('/dolacz');

        $this->assertSame(0, EmailSubmission::count());
    }

    public function test_requires_full_name_with_surname_and_sane_phone(): void
    {
        $this->post('/dolacz', ['full_name' => 'Anna', 'email' => 'a@przyklad.pl', 'phone' => 'abc', 'consent' => true])
            ->assertSessionHasErrors(['full_name', 'phone']);
    }
}

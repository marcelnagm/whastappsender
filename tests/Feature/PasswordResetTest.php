<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordLink;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use CreatesTestSchema;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Cache::flush();
        config(['demo.enabled' => false]);
        $this->user = User::create(['name' => 'Ana', 'email' => 'ana@t.dev', 'username' => 'ana', 'password' => 'old-password-1'])->fresh();
    }

    public function test_pages_are_public_and_login_links_to_them(): void
    {
        $this->get(route('password.request'))->assertOk()->assertSee(route('password.email'), false);
        $this->get(route('password.reset', ['token' => 'abc', 'email' => 'ana@t.dev']))->assertOk()->assertSee('value="abc"', false);
        $this->get(route('login'))->assertSee(route('password.request'), false);
    }

    public function test_link_is_sent_to_a_known_address_and_answer_is_identical_for_unknown_ones(): void
    {
        Notification::fake();

        $known = $this->post(route('password.email'), ['email' => 'ana@t.dev']);
        $unknown = $this->post(route('password.email'), ['email' => 'nobody@t.dev']);

        Notification::assertSentTo($this->user, ResetPasswordLink::class);
        Notification::assertCount(1);
        $this->assertSame($known->getSession()->get('success'), $unknown->getSession()->get('success'));
        $known->assertSessionHasNoErrors();
        $unknown->assertSessionHasNoErrors();
    }

    public function test_mail_carries_a_working_link(): void
    {
        $mail = (new ResetPasswordLink('tok123'))->toMail($this->user);
        $this->assertStringContainsString('/reset-password/tok123?email=ana%40t.dev', $mail->actionUrl);
    }

    public function test_password_can_be_reset_once_and_old_tokens_die(): void
    {
        $token = Password::createToken($this->user);
        $this->user->createToken('mcp');
        $this->assertSame(1, $this->user->tokens()->count());

        $this->post(route('password.store'), ['token' => $token, 'email' => 'ana@t.dev', 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'])
            ->assertRedirect(route('login'))->assertSessionHas('success');

        $fresh = $this->user->fresh();
        $this->assertTrue(Hash::check('brand-new-pass', $fresh->password));
        $this->assertSame(0, $fresh->tokens()->count(), 'API tokens issued before the reset are revoked');

        // the link works once
        $this->post(route('password.store'), ['token' => $token, 'email' => 'ana@t.dev', 'password' => 'another-pass-99', 'password_confirmation' => 'another-pass-99'])
            ->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('brand-new-pass', $this->user->fresh()->password));
    }

    public function test_wrong_token_short_or_unconfirmed_password_are_refused(): void
    {
        $token = Password::createToken($this->user);

        $this->post(route('password.store'), ['token' => 'wrong', 'email' => 'ana@t.dev', 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'])->assertSessionHasErrors('email');
        $this->post(route('password.store'), ['token' => $token, 'email' => 'ana@t.dev', 'password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->post(route('password.store'), ['token' => $token, 'email' => 'ana@t.dev', 'password' => 'brand-new-pass', 'password_confirmation' => 'different'])->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check('old-password-1', $this->user->fresh()->password));
    }

    public function test_requests_are_throttled_and_demo_mode_sends_nothing(): void
    {
        Notification::fake();
        config(['auth_limits.password_reset_per_hour' => 2]);
        for ($i = 0; $i < 2; $i++) {
            $this->post(route('password.email'), ['email' => 'x@t.dev'])->assertRedirect();
        }
        $this->post(route('password.email'), ['email' => 'x@t.dev'])->assertStatus(429);

        Cache::flush();
        config(['demo.enabled' => true]);
        $this->post(route('password.email'), ['email' => 'ana@t.dev'])->assertSessionHasErrors('email');
        Notification::assertNothingSent();
    }

    public function test_reset_submissions_are_throttled_too(): void
    {
        config(['auth_limits.password_reset_per_hour' => 2]);
        $bad = ['token' => 'nope', 'email' => 'ana@t.dev', 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'];
        $this->post(route('password.store'), $bad)->assertSessionHasErrors('email');
        $this->post(route('password.store'), $bad)->assertSessionHasErrors('email');
        $this->post(route('password.store'), $bad)->assertStatus(429); // guessing tokens is capped
    }

    public function test_presentation_mode_does_not_change_passwords_even_with_a_valid_token(): void
    {
        $token = Password::createToken($this->user);
        config(['demo.enabled' => true]);

        $this->post(route('password.store'), ['token' => $token, 'email' => 'ana@t.dev', 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'])
            ->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('old-password-1', $this->user->fresh()->password));
    }
}

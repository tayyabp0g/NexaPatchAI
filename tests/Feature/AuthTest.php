<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\VerificationEmailService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private const GOOD_PASSWORD = 'Str0ngPassw0rd!';

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/projects')->assertRedirect('/login');
    }

    public function test_login_and_register_pages_load(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('Welcome back')
            ->assertSee('Request a new link')
            ->assertSee('name="remember"', false)
            ->assertSee('autocomplete="username"', false)
            ->assertSee('autocomplete="current-password"', false);
        $this->get('/register')
            ->assertOk()
            ->assertSee('Create an account')
            ->assertSee('Verify your email before signing in')
            ->assertSee('autocomplete="name"', false)
            ->assertSee('autocomplete="username"', false)
            ->assertSee('autocomplete="new-password"', false);
    }

    public function test_login_page_session_is_persisted_to_the_database(): void
    {
        config([
            'session.driver' => 'database',
            'session.table' => 'sessions',
        ]);

        $this->get('/login')->assertOk();

        $this->assertDatabaseCount('sessions', 1);
    }

    public function test_production_app_url_is_used_for_https_assets_and_links(): void
    {
        $originalEnvironment = config('app.env');
        $originalUrl = config('app.url');
        $originalApplicationEnvironment = $this->app->environment();

        config([
            'app.env' => 'production',
            'app.url' => 'https://nexapatch.example.test',
        ]);
        $this->app['env'] = 'production';

        try {
            (new AppServiceProvider($this->app))->boot();

            $this->assertSame(
                'https://nexapatch.example.test/css/nexapatch.css',
                URL::asset('css/nexapatch.css'),
            );
            $this->assertSame('https://nexapatch.example.test/login', URL::to('/login'));
        } finally {
            URL::useOrigin(null);
            URL::forceScheme(null);
            $this->app['env'] = $originalApplicationEnvironment;
            config(['app.env' => $originalEnvironment, 'app.url' => $originalUrl]);
        }
    }

    public function test_user_can_register_and_becomes_developer(): void
    {
        Notification::fake();

        $response = $this->post('/register', [
            'name' => 'New Dev',
            'email' => 'newdev@example.com',
            'password' => self::GOOD_PASSWORD,
            'password_confirmation' => self::GOOD_PASSWORD,
        ]);

        $response->assertRedirect(route('verification.notice'));
        $this->assertGuest();
        $user = User::where('email', 'newdev@example.com')->firstOrFail();
        $this->assertDatabaseHas('users', [
            'email' => 'newdev@example.com',
            'role' => 'developer',
            'email_verified_at' => null,
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.registered']);
        $this->assertTrue(Hash::check(self::GOOD_PASSWORD, $user->password));
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_registration_survives_verification_email_transport_failure(): void
    {
        $this->mock(VerificationEmailService::class)
            ->shouldReceive('send')
            ->once()
            ->andReturnFalse();

        $response = $this->post('/register', [
            'name' => 'Email Failure',
            'email' => 'email-failure@example.com',
            'password' => self::GOOD_PASSWORD,
            'password_confirmation' => self::GOOD_PASSWORD,
        ]);

        $response->assertRedirect(route('verification.notice'))
            ->assertSessionHas(
                'status',
                'Account created, but the verification email could not be sent. Please try again from the verification page.',
            );
        $this->assertDatabaseHas('users', [
            'email' => 'email-failure@example.com',
            'role' => 'developer',
        ]);
    }

    public function test_verification_email_service_handles_transport_failure(): void
    {
        Notification::shouldReceive('send')
            ->once()
            ->andThrow(new TransportException('SMTP unavailable'));

        $user = User::factory()->unverified()->create();

        $this->assertFalse(app(VerificationEmailService::class)->send($user));
    }

    public function test_unverified_user_cannot_log_in(): void
    {
        User::factory()->unverified()->create([
            'email' => 'unverified@example.com',
            'password' => self::GOOD_PASSWORD,
        ]);

        $this->post('/login', [
            'email' => 'unverified@example.com',
            'password' => self::GOOD_PASSWORD,
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_valid_signed_link_verifies_email_before_login(): void
    {
        $user = User::factory()->unverified()->create();
        $url = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(30),
            ['id' => $user->id, 'hash' => sha1($user->getEmailForVerification())],
        );

        $this->get($url)
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Email verified. You can now sign in.');

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertGuest();
    }

    public function test_signed_verification_link_works_behind_https_proxy(): void
    {
        $user = User::factory()->unverified()->create();
        URL::forceRootUrl('https://nexa.example.test');
        URL::forceScheme('https');
        $url = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(30),
            ['id' => $user->id, 'hash' => sha1($user->getEmailForVerification())],
        );

        $response = $this->withServerVariables([
            'HTTP_HOST' => 'nexa.example.test',
            'HTTP_X_FORWARDED_HOST' => 'nexa.example.test',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTPS' => 'on',
            'SERVER_PORT' => '443',
            'REMOTE_ADDR' => '127.0.0.1',
        ])->get($url);
        $response->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Email verified. You can now sign in.');

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_signed_link_with_an_invalid_email_hash_is_rejected(): void
    {
        $user = User::factory()->unverified()->create();
        $url = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(30),
            ['id' => $user->id, 'hash' => sha1('different@example.com')],
        );

        $this->get($url)->assertForbidden();

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_verification_resend_message_does_not_disclose_unknown_emails(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();

        $this->post(route('verification.send'), ['email' => $user->email])
            ->assertSessionHas('status', 'If that account needs verification, a new link has been sent.');
        Notification::assertSentTo($user, VerifyEmail::class);

        Notification::fake();
        $this->post(route('verification.send'), ['email' => 'unknown@example.com'])
            ->assertSessionHas('status', 'If that account needs verification, a new link has been sent.');
        Notification::assertNothingSent();
    }

    public function test_registration_cannot_choose_admin_role(): void
    {
        $this->post('/register', [
            'name' => 'Sneaky',
            'email' => 'sneaky@example.com',
            'password' => self::GOOD_PASSWORD,
            'password_confirmation' => self::GOOD_PASSWORD,
            'role' => 'admin',
        ]);

        $this->assertDatabaseHas('users', ['email' => 'sneaky@example.com', 'role' => 'developer']);
    }

    public function test_weak_password_is_rejected(): void
    {
        $this->post('/register', [
            'name' => 'Weak',
            'email' => 'weak@example.com',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertSessionHasErrors('password');

        $this->assertDatabaseMissing('users', ['email' => 'weak@example.com']);
    }

    public function test_user_can_log_in_and_out(): void
    {
        $user = User::factory()->create(['email' => 'dev@example.com', 'password' => self::GOOD_PASSWORD]);

        $this->post('/login', ['email' => 'dev@example.com', 'password' => self::GOOD_PASSWORD])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('audit_logs', ['action' => 'login.success', 'user_id' => $user->id]);

        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_remember_me_uses_the_authentication_recaller_cookie(): void
    {
        $user = User::factory()->create(['email' => 'dev@example.com', 'password' => self::GOOD_PASSWORD]);

        $response = $this->post('/login', [
            'email' => 'dev@example.com',
            'password' => self::GOOD_PASSWORD,
            'remember' => '1',
        ]);

        $response->assertRedirect('/dashboard')
            ->assertCookie($this->app['auth']->guard()->getRecallerName());
        $this->assertAuthenticatedAs($user);
    }

    public function test_failed_login_is_rejected_and_audited(): void
    {
        User::factory()->create(['email' => 'dev@example.com', 'password' => self::GOOD_PASSWORD]);

        $this->post('/login', ['email' => 'dev@example.com', 'password' => 'wrong-password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertSame(1, AuditLog::where('action', 'login.failed')->count());
    }

    public function test_account_is_locked_after_repeated_failures(): void
    {
        User::factory()->create(['email' => 'dev@example.com', 'password' => self::GOOD_PASSWORD]);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'dev@example.com', 'password' => 'wrong-password']);
        }

        // Even the correct password is refused while locked out
        $this->post('/login', ['email' => 'dev@example.com', 'password' => self::GOOD_PASSWORD])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', ['action' => 'login.locked']);
    }

    public function test_password_reset_link_is_sent_to_registered_user(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'dev@example.com']);

        $this->post('/forgot-password', ['email' => 'dev@example.com'])->assertSessionHas('status');

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_unknown_email_gets_same_message_and_no_notification(): void
    {
        Notification::fake();

        $this->post('/forgot-password', ['email' => 'nobody@example.com'])->assertSessionHas('status');

        Notification::assertNothingSent();
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        $user = User::factory()->create(['email' => 'dev@example.com']);
        $token = Password::createToken($user);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => 'dev@example.com',
            'password' => self::GOOD_PASSWORD,
            'password_confirmation' => self::GOOD_PASSWORD,
        ])->assertRedirect('/login');

        $this->assertTrue(Hash::check(self::GOOD_PASSWORD, $user->fresh()->password));
    }
}

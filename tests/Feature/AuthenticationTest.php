<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TeacherAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_agreed_account_entry_points_are_public(): void
    {
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Login')->where('auth.user', null));
        $this->get('/account-help')->assertOk();
        foreach (['/register', '/forgot-password', '/user/passkeys', '/user/confirm-password', '/user/confirmed-password-status'] as $url) {
            $this->get($url)->assertNotFound();
        }
        $this->get('/classrooms')->assertRedirect('/login');
        $this->getJson('/api/groups/1?role=teacher')->assertUnauthorized();
    }

    public function test_login_normalizes_email_rotates_session_and_does_not_remember(): void
    {
        $user = User::factory()->create(['email' => 'teacher@example.test']);
        $this->withSession(['probe' => true]);
        $id = session()->getId();
        $this->post('/login', ['email' => ' TEACHER@example.test ', 'password' => 'FixtureSecret12345', 'remember' => true])->assertRedirect('/classrooms')->assertSessionHas('teacher_version', 1);
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($id, session()->getId());
        $this->assertNull($user->fresh()->remember_token);
        $this->get('/classrooms')->assertOk();
    }

    public function test_invalid_password_does_not_authenticate_and_is_throttled(): void
    {
        User::factory()->create(['email' => 'locked@example.test']);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/login', ['email' => 'LOCKED@example.test', 'password' => 'incorrect'])->assertUnprocessable()->assertJsonValidationErrors('email');
        }
        $this->postJson('/login', ['email' => 'locked@example.test', 'password' => 'FixtureSecret12345'])->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertGuest();
    }

    public function test_logout_invalidates_authentication_and_csrf(): void
    {
        $this->teacher();
        session()->regenerateToken();
        $token = session()->token();
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
        $this->assertNotSame($token, session()->token());
        $this->getJson('/api/groups/1')->assertUnauthorized();
    }

    public function test_login_clears_encrypted_browser_history_and_disables_request_recording(): void
    {
        $this->get('/login')->assertViewHas('page', fn ($page) => $page['encryptHistory'] && $page['clearHistory']);
        $this->assertFalse(config('inertia.devtools.enabled'));
        $this->get('/_inertia/devtools/entries')->assertNotFound();
    }

    public function test_inactivity_limit_is_enforced_at_120_minutes(): void
    {
        $this->teacher();
        $this->travel(119)->minutes();
        $this->get('/classrooms')->assertOk();
        $this->travel(120)->minutes();
        $this->get('/classrooms')->assertRedirect('/login')->assertSessionHas('status');
        $this->assertGuest();
    }

    public function test_absent_session_generation_cannot_access_the_cabinet(): void
    {
        $this->actingAs(User::factory()->create());
        $this->getJson('/api/groups/1')->assertUnauthorized();
    }

    public function test_password_reset_revokes_previous_generation_and_old_password(): void
    {
        $user = $this->teacher();
        app(TeacherAccounts::class)->reset($user, 'ChangedSecret12345', 'ChangedSecret12345');
        // A fresh user instance represents the next HTTP request / another browser.
        $this->actingAs($user->fresh());
        $this->getJson('/api/groups/1')->assertUnauthorized();
        $this->postJson('/login', ['email' => $user->email, 'password' => 'FixtureSecret12345'])->assertUnprocessable();
        $this->post('/login', ['email' => $user->email, 'password' => 'ChangedSecret12345'])->assertRedirect('/classrooms')->assertSessionHas('teacher_version', 2);
        $this->assertTrue(Hash::check('ChangedSecret12345', $user->fresh()->password));
        $this->get('/classrooms')->assertOk();
    }

    public function test_cli_creates_account_without_printing_password(): void
    {
        $this->artisan('teacher:create')->expectsQuestion('Имя', ' Преподаватель ')->expectsQuestion('Email', ' TEACHER@example.test ')->expectsQuestion('Пароль', 'FixtureSecret12345')->expectsQuestion('Повторите пароль', 'FixtureSecret12345')->expectsOutput('Аккаунт преподавателя создан.')->doesntExpectOutput('FixtureSecret12345')->assertSuccessful();
        $user = User::sole();
        $this->assertSame('teacher@example.test', $user->email);
        $this->assertSame('Преподаватель', $user->name);
        $this->assertTrue(Hash::check('FixtureSecret12345', $user->password));
        $this->assertArrayNotHasKey('password', $user->toArray());
    }

    public function test_weak_and_mismatched_cli_passwords_do_not_create_accounts(): void
    {
        foreach ([['weak', 'weak'], ['FixtureSecret12345', 'mismatch']] as [$password, $confirmation]) {
            $this->artisan('teacher:create')->expectsQuestion('Имя', 'Teacher')->expectsQuestion('Email', 'teacher@example.test')->expectsQuestion('Пароль', $password)->expectsQuestion('Повторите пароль', $confirmation)->assertFailed();
        }
        $this->assertDatabaseCount('users', 0);
    }

    public function test_cli_reset_is_hidden_and_missing_account_is_reported(): void
    {
        $user = User::factory()->create();
        $this->artisan('teacher:reset-password', ['email' => strtoupper($user->email)])->expectsQuestion('Новый пароль', 'ChangedSecret12345')->expectsQuestion('Повторите пароль', 'ChangedSecret12345')->doesntExpectOutput('ChangedSecret12345')->assertSuccessful();
        $this->assertSame(2, $user->fresh()->session_version);
        $this->artisan('teacher:reset-password', ['email' => 'missing@example.test'])->expectsOutput('Преподаватель с таким email не найден.')->assertFailed();
    }
}

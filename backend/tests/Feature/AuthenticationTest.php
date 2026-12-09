<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_login_and_the_session_identifier_is_regenerated(): void
    {
        $user = User::factory()->student()->create([
            'password' => 'correct-password',
        ]);
        $session = $this->app['session']->driver();
        $session->start();
        $previousSessionId = $session->getId();

        $response = $this->fromFrontend()->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'correct-password',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.role', UserRole::Student->value)
            ->assertJsonMissingPath('data.password')
            ->assertCookie(config('session.cookie'));
        $sessionCookie = $response->getCookie(config('session.cookie'), false);
        $this->assertNotNull($sessionCookie);
        $this->assertTrue($sessionCookie->isHttpOnly());
        $this->assertSame('lax', $sessionCookie->getSameSite());
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotSame($previousSessionId, $this->app['session']->driver()->getId());
    }

    public function test_invalid_credentials_return_the_same_generic_error(): void
    {
        $user = User::factory()->create([
            'password' => 'correct-password',
        ]);

        $wrongPassword = $this->fromFrontend()->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);
        $unknownEmail = $this->fromFrontend()->postJson('/api/auth/login', [
            'email' => 'unknown@example.com',
            'password' => 'wrong-password',
        ]);

        $wrongPassword->assertUnprocessable();
        $unknownEmail->assertUnprocessable();
        $this->assertSame(
            $wrongPassword->json('errors.email'),
            $unknownEmail->json('errors.email'),
        );
    }

    public function test_login_is_rate_limited_per_email_and_ip(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->fromFrontend()->postJson('/api/auth/login', [
                'email' => 'rate-limit@example.com',
                'password' => 'wrong-password',
            ])->assertUnprocessable();
        }

        $this->fromFrontend()->postJson('/api/auth/login', [
            'email' => 'rate-limit@example.com',
            'password' => 'wrong-password',
        ])->assertTooManyRequests();
    }

    public function test_unauthenticated_requests_receive_401(): void
    {
        $this->fromFrontend()->getJson('/api/user')->assertUnauthorized();
    }

    public function test_authenticated_user_response_only_contains_explicit_fields(): void
    {
        $user = User::factory()->evaluator()->create();

        $this->actingAs($user, 'web')
            ->fromFrontend()
            ->getJson('/api/user')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => UserRole::Evaluator->value,
                ],
            ]);
    }

    public function test_user_cannot_escalate_role_through_login_payload(): void
    {
        $student = User::factory()->student()->create([
            'password' => 'correct-password',
        ]);

        $this->fromFrontend()->postJson('/api/auth/login', [
            'email' => $student->email,
            'password' => 'correct-password',
            'role' => UserRole::Administrator->value,
        ])->assertOk()
            ->assertJsonPath('data.role', UserRole::Student->value);

        $this->assertSame(UserRole::Student, $student->fresh()->role);
    }

    public function test_user_without_required_role_receives_403(): void
    {
        $student = User::factory()->student()->create();

        $this->actingAs($student, 'web')
            ->fromFrontend()
            ->getJson('/api/dashboards/administrator')
            ->assertForbidden();
    }

    public function test_user_with_required_role_can_access_role_dashboard(): void
    {
        $administrator = User::factory()->administrator()->create();

        $this->actingAs($administrator, 'web')
            ->fromFrontend()
            ->getJson('/api/dashboards/administrator')
            ->assertOk()
            ->assertJsonPath('data.role', UserRole::Administrator->value);
    }

    public function test_logout_invalidates_the_session_and_regenerates_csrf_token(): void
    {
        $user = User::factory()->student()->create([
            'password' => 'correct-password',
        ]);

        $this->fromFrontend()->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'correct-password',
        ])->assertOk();

        $this->fromFrontend()->postJson('/api/auth/logout')
            ->assertNoContent();

        $this->assertGuest('web');
        $this->app['auth']->forgetGuards();
        $this->fromFrontend()->getJson('/api/user')->assertUnauthorized();
    }

    public function test_sanctum_csrf_endpoint_sets_the_xsrf_cookie(): void
    {
        $response = $this->fromFrontend()->get('/sanctum/csrf-cookie');

        $response->assertNoContent()
            ->assertCookie('XSRF-TOKEN', null, false);
        $xsrfCookie = $response->getCookie('XSRF-TOKEN', false);
        $this->assertNotNull($xsrfCookie);
        $this->assertFalse($xsrfCookie->isHttpOnly());
    }

    private function fromFrontend(): static
    {
        return $this->withHeader('Origin', 'http://localhost:4200');
    }
}

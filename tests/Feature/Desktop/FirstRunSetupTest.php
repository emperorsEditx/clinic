<?php

namespace Tests\Feature\Desktop;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FirstRunSetupTest extends TestCase
{
    use RefreshDatabase;

    private function desktop(): void
    {
        config(['clinic.desktop' => true]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'clinic_name' => 'Hillside Clinic',
            'timezone' => 'Asia/Karachi',
            'name' => 'Dr Admin',
            'email' => 'Admin@Example.test',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ], $overrides);
    }

    public function test_setup_is_not_available_on_the_web_deployment(): void
    {
        $this->get('/setup')->assertNotFound();
        $this->post('/setup', $this->payload())->assertNotFound();
        $this->assertSame(0, User::withTrashed()->count());
    }

    public function test_web_login_is_unaffected_when_no_users_exist(): void
    {
        $this->get('/login')->assertOk();
    }

    public function test_desktop_redirects_everything_to_setup_until_a_user_exists(): void
    {
        $this->desktop();

        $this->get('/login')->assertRedirect(route('setup'));
        $this->get('/')->assertRedirect(route('setup'));
        $this->get('/setup')->assertOk()->assertSee('Finish setup');
    }

    public function test_setup_creates_an_active_administrator_and_signs_in(): void
    {
        $this->desktop();

        $this->post('/setup', $this->payload())->assertRedirect(route('dashboard'));

        $user = User::query()->sole();
        $this->assertSame('admin@example.test', $user->email);
        $this->assertTrue((bool) $user->is_active);
        $this->assertTrue($user->hasRole(User::ROLE_ADMIN));
        $this->assertNotNull($user->last_login_at);
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Hillside Clinic', settings('clinic_name'));
        $this->assertSame('Asia/Karachi', settings('timezone'));
        $this->assertDatabaseHas('activity_logs', ['action' => 'created', 'user_id' => $user->id]);

        $this->get('/')->assertOk();
    }

    public function test_setup_is_locked_once_a_user_exists(): void
    {
        $this->desktop();
        $this->seedRoles();
        $this->admin();

        $this->get('/setup')->assertNotFound();
        $this->post('/setup', $this->payload(['email' => 'other@example.test']))->assertNotFound();
        $this->get('/login')->assertOk();
        $this->assertSame(1, User::query()->count());
    }

    public function test_setup_stays_locked_when_the_only_user_is_soft_deleted(): void
    {
        $this->desktop();
        $this->seedRoles();
        $this->admin()->delete();

        $this->get('/setup')->assertNotFound();
        $this->post('/setup', $this->payload())->assertNotFound();
        $this->assertSame(0, User::query()->count());
    }

    public function test_setup_validates_input(): void
    {
        $this->desktop();

        $this->from('/setup')->post('/setup', $this->payload([
            'clinic_name' => '',
            'timezone' => 'Mars/Olympus',
            'email' => 'not-an-email',
            'password' => 'short',
            'password_confirmation' => 'different',
        ]))->assertRedirect('/setup')->assertSessionHasErrors(['clinic_name', 'timezone', 'email', 'password']);

        $this->assertSame(0, User::withTrashed()->count());
    }
}

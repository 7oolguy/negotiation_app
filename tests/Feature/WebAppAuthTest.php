<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Custom web app foundation: Fortify login, area routing and password flows. */
class WebAppAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function user(?string $role, ?School $school = null, array $attributes = []): User
    {
        $user = User::factory()->create(['password' => 'secret-123', ...$attributes]);
        $role && $user->assignRole(Role::firstOrCreate(['name' => $role]));
        $school && $user->schools()->attach($school);

        return $user;
    }

    private function login(User $user, string $password = 'secret-123')
    {
        return $this->post('/login', ['email' => $user->email, 'password' => $password]);
    }

    public function test_login_screens_render_and_there_is_no_self_registration(): void
    {
        $this->get('/login')->assertOk()->assertSee('Esqueci minha senha');
        $this->get('/forgot-password')->assertOk()->assertSee('Enviar link');
        $this->get('/register')->assertNotFound();
    }

    public function test_each_audience_lands_in_its_own_area(): void
    {
        $this->login($this->user('collector'))->assertRedirect('/app');
        $this->get('/app')->assertOk()->assertSee('Mesa do Cobrador')->assertDontSee('Mesa do Jurídico');
        $this->post('/logout');

        $this->login($this->user('school_viewer', School::factory()->create(['name' => 'Escola Alfa'])))->assertRedirect('/portal');
        $this->get('/portal')->assertOk()->assertSee('Escola Alfa');
    }

    public function test_users_cannot_cross_into_the_other_area(): void
    {
        $this->actingAs($this->user('finance'))->get('/portal')->assertRedirect('/app');
        $this->actingAs($this->user('school_viewer', School::factory()->create()))->get('/app')->assertRedirect('/portal');
        $this->actingAs($this->user('school_viewer'))->get('/portal')->assertForbidden(); // no school assigned
    }

    public function test_inactive_or_roleless_users_cannot_log_in_and_lose_open_sessions(): void
    {
        $this->login($this->user('manager', attributes: ['is_active' => false]))->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->login($this->user(null))->assertSessionHasErrors('email');
        $this->assertGuest();

        // Deactivated while logged in: the next request ends the session.
        $manager = $this->user('manager');
        $this->actingAs($manager)->get('/app')->assertOk();
        $manager->update(['is_active' => false]);
        $this->get('/app')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_guests_are_sent_to_the_web_login(): void
    {
        $this->get('/app')->assertRedirect('/login');
        $this->get('/portal')->assertRedirect('/login');
        $this->get('/app/conta')->assertRedirect('/login');
    }

    public function test_login_is_rate_limited(): void
    {
        $user = $this->user('manager');
        foreach (range(1, 5) as $_) {
            $this->login($user, 'wrong');
        }

        $this->login($user)->assertStatus(429);
    }

    public function test_password_reset_and_change(): void
    {
        Notification::fake();
        $user = $this->user('legal');

        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHas('status');
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
            $this->get("/reset-password/{$notification->token}?email={$user->email}")->assertOk()->assertSee('Criar nova senha');
            $this->post('/reset-password', [
                'token' => $notification->token, 'email' => $user->email,
                'password' => 'Nova-Senha-123', 'password_confirmation' => 'Nova-Senha-123',
            ])->assertSessionHasNoErrors();

            return true;
        });
        $this->assertTrue(Hash::check('Nova-Senha-123', $user->refresh()->password));

        $this->actingAs($user)->get('/app/conta')->assertOk()->assertSee('Alterar senha');
        $this->put('/user/password', [
            'current_password' => 'Nova-Senha-123', 'password' => 'Outra-Senha-456', 'password_confirmation' => 'Outra-Senha-456',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('Outra-Senha-456', $user->refresh()->password));
    }
}

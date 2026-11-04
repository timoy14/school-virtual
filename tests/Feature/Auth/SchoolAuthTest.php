<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SchoolAuthTest extends TestCase
{
    use RefreshDatabase;

    private function signupData(array $overrides = []): array
    {
        return array_merge([
            'student_id' => '2026-0001',
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'teacher_id' => User::factory()->teacher()->create()->id,
            'password' => 'password',
            'password_confirmation' => 'password',
        ], $overrides);
    }

    public function test_student_can_log_in_with_student_id(): void
    {
        $student = User::factory()->student()->create(['student_id' => '2026-0042']);

        $this->post(route('login.store'), ['login' => '2026-0042', 'password' => 'password']);

        $this->assertAuthenticatedAs($student);
    }

    public function test_staff_can_log_in_with_email(): void
    {
        $teacher = User::factory()->teacher()->create(['email' => 'teacher@example.com']);

        $this->post(route('login.store'), ['login' => 'teacher@example.com', 'password' => 'password']);

        $this->assertAuthenticatedAs($teacher);
    }

    public function test_student_id_is_not_matched_as_email(): void
    {
        User::factory()->student()->create(['student_id' => '2026-0042']);

        $this->post(route('login.store'), ['login' => '2026-0042', 'password' => 'wrong']);

        $this->assertGuest();
    }

    public function test_deactivated_user_cannot_log_in(): void
    {
        $user = User::factory()->deactivated()->create(['email' => 'gone@example.com']);

        $response = $this->post(route('login.store'), ['login' => $user->email, 'password' => 'password']);

        $this->assertGuest();
        $response->assertSessionHasErrors(['login' => 'This account has been deactivated.']);
    }

    public function test_signup_with_existing_student_id_fails(): void
    {
        User::factory()->student()->create(['student_id' => '2026-0001']);

        $response = $this->post(route('register.store'), $this->signupData());

        $response->assertSessionHasErrors('student_id');
        $this->assertGuest();
    }

    public function test_signup_creates_pending_student_linked_to_teacher(): void
    {
        $teacher = User::factory()->headTeacher()->create();

        $this->post(route('register.store'), $this->signupData(['teacher_id' => $teacher->id]))
            ->assertRedirect();

        $student = User::where('student_id', '2026-0001')->firstOrFail();
        $this->assertSame(Role::Student, $student->role);
        $this->assertSame(UserStatus::Pending, $student->status);
        $this->assertTrue($student->teachers->contains($teacher));
        $this->assertAuthenticatedAs($student);

        $this->get('/dashboard')->assertRedirect('/pending');
        $this->get('/pending')->assertOk();
    }

    public function test_signup_rejects_non_teaching_teacher_id(): void
    {
        $other = User::factory()->student()->create();

        $this->post(route('register.store'), $this->signupData(['teacher_id' => $other->id]))
            ->assertSessionHasErrors('teacher_id');

        $this->assertGuest();
    }

    public function test_signup_rejects_inactive_teacher(): void
    {
        $teacher = User::factory()->teacher()->deactivated()->create();

        $this->post(route('register.store'), $this->signupData(['teacher_id' => $teacher->id]))
            ->assertSessionHasErrors('teacher_id');
    }

    public function test_name_check_is_case_insensitive(): void
    {
        User::factory()->student()->create(['first_name' => 'Maria', 'last_name' => 'Santos']);

        $this->getJson('/signup/name-check?first_name=maria&last_name=SANTOS')
            ->assertOk()->assertExactJson(['exists' => true]);
        $this->getJson('/signup/name-check?first_name=Jose&last_name=Santos')
            ->assertOk()->assertExactJson(['exists' => false]);
    }

    public function test_active_user_reaches_dashboard_and_pending_user_is_redirected_from_pending_page_when_active(): void
    {
        $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk();
        $this->actingAs(User::factory()->create())->get('/pending')->assertRedirect(route('dashboard'));
    }

    public function test_pending_user_can_log_out(): void
    {
        $this->actingAs(User::factory()->student()->pending()->create())
            ->post(route('logout'))->assertRedirect(route('home'));
        $this->assertGuest();
    }

    public function test_make_principal_command_creates_principal(): void
    {
        $this->artisan('school:make-principal', ['email' => 'boss@example.com', 'first' => 'Ana', 'last' => 'Cruz'])
            ->expectsQuestion('Password', 'secret-pass-1')
            ->assertSuccessful();

        $user = User::where('email', 'boss@example.com')->firstOrFail();
        $this->assertSame(Role::Principal, $user->role);
        $this->assertSame(UserStatus::Active, $user->status);
        $this->assertTrue(\Hash::check('secret-pass-1', $user->password));
    }

    public function test_passkey_login_is_not_available(): void
    {
        $this->assertFalse(Route::has('passkey.login'));
        $this->postJson('/passkeys/login')->assertNotFound();
        $this->getJson('/passkeys/login/options')->assertNotFound();
    }
}

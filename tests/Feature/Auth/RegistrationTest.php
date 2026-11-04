<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Features;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::registration());
    }

    public function test_registration_screen_can_be_rendered()
    {
        $response = $this->get(route('register'));

        $response->assertOk();
    }

    public function test_new_students_can_register()
    {
        $teacher = User::factory()->teacher()->create();

        $response = $this->post(route('register.store'), [
            'student_id' => 'S-1001',
            'first_name' => 'Test',
            'last_name' => 'User',
            'teacher_id' => $teacher->id,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_teacher_id_must_be_an_integer()
    {
        $teacher = User::factory()->teacher()->create();

        $this->post(route('register.store'), [
            'student_id' => 'S-1002',
            'first_name' => 'Test',
            'last_name' => 'User',
            'teacher_id' => $teacher->id.'.0',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasErrors('teacher_id');

        $this->assertGuest();
    }
}

<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get(route('profile.edit'));

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'first_name' => 'Test',
                'last_name' => 'User',
                'email' => 'test@example.com',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $user->refresh();

        $this->assertSame('Test User', $user->full_name);
        $this->assertSame('test@example.com', $user->email);
    }

    public function test_student_can_clear_email_but_not_change_student_id()
    {
        $student = User::factory()->student()->create(['student_id' => 'S-1', 'email' => 'kid@example.com']);

        $this->actingAs($student)
            ->patch(route('profile.update'), [
                'first_name' => 'Kid',
                'last_name' => 'Test',
                'email' => '',
                'student_id' => 'HACKED',
            ])
            ->assertSessionHasNoErrors();

        $student->refresh();
        $this->assertNull($student->email);
        $this->assertSame('S-1', $student->student_id);
    }

    public function test_staff_email_is_required()
    {
        $this->actingAs(User::factory()->create())
            ->patch(route('profile.update'), ['first_name' => 'A', 'last_name' => 'B', 'email' => ''])
            ->assertSessionHasErrors('email');
    }
}

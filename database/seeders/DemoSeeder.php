<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\Room;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Demo data for trying the app locally. Run explicitly:
 *   php artisan db:seed --class=DemoSeeder
 * Not called from DatabaseSeeder; refuses to run in production. All passwords: "password".
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('DemoSeeder must not run in production.');

            return;
        }

        $principal = $this->staff('principal@demo.test', 'Pat', 'Principal', Role::Principal);
        $head = $this->staff('head@demo.test', 'Hannah', 'Head', Role::HeadTeacher);
        $t1 = $this->staff('teacher1@demo.test', 'Tara', 'One', Role::Teacher, $head);
        $t2 = $this->staff('teacher2@demo.test', 'Theo', 'Two', Role::Teacher, $head);

        $students = collect(range(1, 12))->mapWithKeys(fn (int $n) => [
            $n => $this->student($n, UserStatus::Active),
        ]);

        foreach ($students as $n => $student) {
            $student->teachers()->syncWithoutDetaching([($n <= 6 ? $t1 : $t2)->id]);
        }
        $students[6]->teachers()->syncWithoutDetaching([$t2->id]);

        $pending = $this->student(13, UserStatus::Pending);
        $pending->teachers()->syncWithoutDetaching([$t1->id]);

        $this->room('Math 7-A', $t1, $students->only(range(1, 6))->all());
        $this->room('Science 7-B', $t2, $students->only(range(7, 12))->all());
    }

    private function staff(string $email, string $first, string $last, Role $role, ?User $head = null): User
    {
        return User::updateOrCreate(['email' => $email], [
            'first_name' => $first,
            'last_name' => $last,
            'password' => 'password',
            'role' => $role,
            'status' => UserStatus::Active,
            'head_teacher_id' => $head?->id,
        ]);
    }

    private function student(int $n, UserStatus $status): User
    {
        return User::updateOrCreate(['student_id' => sprintf('S-%04d', $n)], [
            'first_name' => 'Student',
            'last_name' => sprintf('%02d', $n),
            'email' => null,
            'password' => 'password',
            'role' => Role::Student,
            'status' => $status,
        ]);
    }

    /** @param  array<int, User>  $students */
    private function room(string $name, User $owner, array $students): Room
    {
        $now = now(config('app.timezone'));
        $startHour = max(0, $now->hour - 1);
        $start = sprintf('%02d:00:00', $startHour);
        $end = $startHour + 3 >= 24 ? '23:59:00' : sprintf('%02d:00:00', $startHour + 3);

        $room = Room::firstOrNew(['name' => $name, 'owner_id' => $owner->id]);
        $room->fill([
            'weekdays' => [1, 2, 3, 4, 5, 6, 7],
            'start_time' => $start,
            'end_time' => $end,
            'starts_on' => $now->copy()->subDays(7)->toDateString(),
            'ends_on' => $now->copy()->addDays(60)->toDateString(),
        ]);
        $room->owner_id = $owner->id;
        $room->livekit_name = $room->livekit_name ?: 'room-'.bin2hex(random_bytes(8));
        $room->save();

        $today = $now->toDateString();
        $room->teachers()->syncWithoutDetaching([$owner->id => ['role' => 'teacher', 'added_on' => $today]]);
        foreach ($students as $s) {
            $room->students()->syncWithoutDetaching([$s->id => ['role' => 'student', 'added_on' => $today]]);
        }

        return $room;
    }
}

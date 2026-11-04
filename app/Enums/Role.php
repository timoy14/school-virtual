<?php

namespace App\Enums;

enum Role: string
{
    case Principal = 'principal';
    case HeadTeacher = 'head_teacher';
    case Teacher = 'teacher';
    case Student = 'student';

    public function isStaff(): bool
    {
        return $this !== self::Student;
    }

    public function teaches(): bool
    {
        return $this === self::Teacher || $this === self::HeadTeacher;
    }

    /** @return array<int, string> role values that can teach (teacher, head teacher) */
    public static function teachingValues(): array
    {
        return array_map(
            fn (self $r) => $r->value,
            array_values(array_filter(self::cases(), fn (self $r) => $r->teaches())),
        );
    }

    public function label(): string
    {
        return match ($this) {
            self::Principal => 'Principal',
            self::HeadTeacher => 'Head Teacher',
            self::Teacher => 'Teacher',
            self::Student => 'Student',
        };
    }
}

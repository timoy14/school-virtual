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

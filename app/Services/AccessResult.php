<?php

namespace App\Services;

final readonly class AccessResult
{
    /** @param  'not_assigned'|'locked'|'full'|'inactive'|null  $reason */
    public function __construct(
        public bool $allowed,
        public ?string $reason = null,
        public bool $observer = false,
        public bool $isTeacher = false,
    ) {}

    public static function allow(bool $observer = false, bool $isTeacher = false): self
    {
        return new self(true, null, $observer, $isTeacher);
    }

    public static function deny(string $reason, bool $isTeacher = false): self
    {
        return new self(false, $reason, false, $isTeacher);
    }
}

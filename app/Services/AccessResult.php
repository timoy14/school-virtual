<?php

namespace App\Services;

final readonly class AccessResult
{
    /** @param  'not_assigned'|'locked'|'full'|'inactive'|null  $reason */
    public function __construct(
        public bool $allowed,
        public ?string $reason = null,
        public bool $observer = false,
    ) {}

    public static function allow(bool $observer = false): self
    {
        return new self(true, null, $observer);
    }

    public static function deny(string $reason): self
    {
        return new self(false, $reason, false);
    }
}

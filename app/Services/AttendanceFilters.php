<?php

namespace App\Services;

use App\Enums\Role;
use Carbon\CarbonImmutable;

final readonly class AttendanceFilters
{
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public ?int $roomId = null,
        public ?int $teacherId = null,
        public ?Role $role = null,
    ) {}
}

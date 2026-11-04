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

    /** @return array{from: string, to: string, room_id: ?int, teacher_id: ?int, role: ?string} */
    public function toArray(): array
    {
        return [
            'from' => $this->from->toDateString(),
            'to' => $this->to->toDateString(),
            'room_id' => $this->roomId,
            'teacher_id' => $this->teacherId,
            'role' => $this->role?->value,
        ];
    }
}

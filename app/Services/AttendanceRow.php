<?php

namespace App\Services;

use App\Enums\Role;

final readonly class AttendanceRow
{
    public function __construct(
        public int $userId,
        public string $name,
        public ?string $studentId,
        public Role $role,
        public int $roomId,
        public string $roomName,
        public string $date,
        public ?string $firstJoined,
        public ?string $lastLeft,
        public int $minutesPresent,
        public ?int $minutesScheduled,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'userId' => $this->userId,
            'name' => $this->name,
            'studentId' => $this->studentId,
            'role' => $this->role->value,
            'roomId' => $this->roomId,
            'roomName' => $this->roomName,
            'date' => $this->date,
            'firstJoined' => $this->firstJoined,
            'lastLeft' => $this->lastLeft,
            'minutesPresent' => $this->minutesPresent,
            'minutesScheduled' => $this->minutesScheduled,
        ];
    }
}

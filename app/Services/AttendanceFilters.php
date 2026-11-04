<?php

namespace App\Services;

use App\Enums\Role;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

final readonly class AttendanceFilters
{
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public ?int $roomId = null,
        public ?int $teacherId = null,
        public ?Role $role = null,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $tz = config('app.timezone');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $parse = function (string $key, CarbonImmutable $default) use ($request, $tz) {
            $v = $request->query($key);
            if (! is_string($v) || $v === '') {
                return $default;
            }
            try {
                return CarbonImmutable::parse($v, $tz)->startOfDay();
            } catch (\Throwable) {
                return $default;
            }
        };
        $int = fn (string $key) => is_numeric($request->query($key)) ? (int) $request->query($key) : null;
        $role = $request->query('role');

        return new self(
            $parse('from', $today->startOfMonth()),
            $parse('to', $today),
            $int('roomId'),
            $int('teacherId'),
            is_string($role) ? Role::tryFrom($role) : null,
        );
    }
}

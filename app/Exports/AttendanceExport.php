<?php

namespace App\Exports;

use App\Services\AttendanceRow;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;

class AttendanceExport implements FromCollection, WithCustomValueBinder, WithHeadings
{
    use StringValueBinder;

    /** @param Collection<int, AttendanceRow> $rows */
    public function __construct(private Collection $rows) {}

    public function headings(): array
    {
        return ['Name', 'ID Number', 'Role', 'Room', 'Date', 'First joined', 'Last left',
            'Minutes present', 'Minutes scheduled', 'Present/Scheduled'];
    }

    public function collection(): Collection
    {
        return $this->rows->map(fn (AttendanceRow $r) => [
            $r->name,
            $r->studentId,
            $r->role->label(),
            $r->roomName,
            $r->date,
            $r->firstJoined,
            $r->lastLeft,
            $r->minutesPresent,
            $r->minutesScheduled,
            $r->minutesPresent.' / '.($r->minutesScheduled ?? '—'),
        ])->values();
    }
}

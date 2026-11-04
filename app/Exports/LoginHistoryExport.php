<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;

class LoginHistoryExport implements FromCollection, WithCustomValueBinder, WithHeadings
{
    use StringValueBinder;

    /** @param Collection<int, array<string, mixed>> $rows rows from AttendanceController::loginRows() */
    public function __construct(private Collection $rows) {}

    public function headings(): array
    {
        return ['Name', 'ID/Email', 'Role', 'Logged in', 'Logged out', 'Ended by', 'Minutes'];
    }

    public function collection(): Collection
    {
        return $this->rows->map(fn (array $r) => [
            $r['name'], $r['identifier'], $r['role'], $r['loggedIn'], $r['loggedOut'], $r['endedBy'], $r['minutes'],
        ])->values();
    }
}

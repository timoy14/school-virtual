<?php

use App\Enums\Role;
use App\Exports\AttendanceExport;
use App\Exports\LoginHistoryExport;
use App\Models\Room;
use App\Models\SiteSession;
use App\Models\User;
use App\Services\AttendanceFilters;
use App\Services\AttendanceReport;
use App\Services\AttendanceRow;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-11-06 12:00:00');
    $this->ht = User::factory()->headTeacher()->create();
    $this->T1 = User::factory()->teacher()->create(['head_teacher_id' => $this->ht->id]);
    $this->T2 = User::factory()->teacher()->create();
    $this->S1 = User::factory()->student()->create();
    $this->S2 = User::factory()->student()->create();
    $this->S1->teachers()->attach($this->T1);
    $this->S2->teachers()->attach($this->T2);
    $this->principal = User::factory()->principal()->create();

    $this->room = Room::forceCreate([
        'name' => 'Math', 'owner_id' => $this->T1->id, 'weekdays' => [1, 3, 5],
        'start_time' => '08:00:00', 'end_time' => '09:00:00',
        'starts_on' => '2026-11-02', 'ends_on' => '2026-11-30', 'livekit_name' => 'room-a',
    ]);
    $this->room->teachers()->attach($this->T1->id, ['role' => 'teacher', 'added_on' => '2026-11-01']);
    $this->room->students()->attach($this->S1->id, ['role' => 'student', 'added_on' => '2026-11-01']);
    $this->room->students()->attach($this->S2->id, ['role' => 'student', 'added_on' => '2026-11-01']);
});

test('students cannot view attendance', function () {
    $this->actingAs($this->S1)->get('/attendance')->assertForbidden();
    $this->actingAs($this->S1)->get('/attendance/export')->assertForbidden();
});

test('teacher sees own students only', function () {
    $this->actingAs($this->T1)->get('/attendance?from=2026-11-01&to=2026-11-06')
        ->assertInertia(fn (Assert $p) => $p->component('Attendance/Index')
            ->where('tab', 'rooms')
            ->has('rows.data', 3) // S1 on Nov 2, 4, 6
            ->where('rows.data.0.userId', $this->S1->id)
            ->where('roles', fn ($r) => collect($r)->pluck('value')->all() === ['student'])
            ->where('filters.from', '2026-11-01'));
});

test('filters are kept in pagination links', function () {
    $this->actingAs($this->T1)->get('/attendance?from=2026-11-01&to=2026-11-06')
        ->assertInertia(fn (Assert $p) => $p->where('rows.path', url('/attendance'))
            ->where('rows.total', 3));
    expect(
        $this->actingAs($this->T1)->get('/attendance?from=2026-11-01&to=2026-11-06')->viewData('page')['props']['rows']['first_page_url']
    )->toContain('from=2026-11-01');
});

test('export downloads exactly the filtered rows', function () {
    Excel::fake();

    $this->actingAs($this->T1)->get('/attendance/export?from=2026-11-01&to=2026-11-30')->assertOk();

    Excel::assertDownloaded('attendance-2026-11-01-2026-11-30.xlsx', function (AttendanceExport $e) {
        $rows = $e->collection();

        return $rows->count() === 3
            && $rows->first()[9] === '0 / 60'
            && $rows->every(fn ($r) => $r[0] === $this->S1->full_name);
    });
});

test('export shows a dash when nothing was scheduled', function () {
    $e = new AttendanceExport(collect([new AttendanceRow(
        1, 'A B', null, Role::Teacher, 1, 'R', '2026-11-03', '08:00', '08:52', 52, null,
    )]));

    expect($e->collection()->first()[9])->toBe('52 / —')
        ->and($e->headings())->toHaveCount(10);
});

test('head teacher cannot filter by principal role', function () {
    $this->actingAs($this->ht)->get('/attendance?role=principal')->assertStatus(302)->assertSessionHasErrors('role');
    $this->actingAs($this->ht)->getJson('/attendance?role=principal')->assertStatus(422);
    $this->actingAs($this->ht)->getJson('/attendance?role=teacher')->assertOk();
});

test('room and teacher filters must be visible to the viewer', function () {
    $other = Room::forceCreate([
        'name' => 'Other', 'owner_id' => $this->T2->id, 'weekdays' => [1],
        'start_time' => '08:00:00', 'end_time' => '09:00:00', 'starts_on' => '2026-11-02', 'ends_on' => '2026-11-30', 'livekit_name' => 'room-b',
    ]);
    $other->teachers()->attach($this->T2->id, ['role' => 'teacher', 'added_on' => '2026-11-01']);

    $this->actingAs($this->T1)->getJson('/attendance?room_id='.$other->id)->assertStatus(422);
    $this->actingAs($this->T1)->getJson('/attendance?teacher_id='.$this->T2->id)->assertStatus(422);
    $this->actingAs($this->T1)->getJson('/attendance?room_id='.$this->room->id)->assertOk();
});

test('date range is validated', function () {
    $this->actingAs($this->principal)->getJson('/attendance?from=2026-11-10&to=2026-11-01')->assertStatus(422);
    $this->actingAs($this->principal)->getJson('/attendance?from=2025-01-01&to=2026-11-01')->assertStatus(422);
    $this->actingAs($this->principal)->getJson('/attendance?from=nope')->assertStatus(422);
});

test('logins tab shows only visible users', function () {
    $mk = fn (User $u, string $in, ?string $out = null, ?string $seen = null) => SiteSession::create([
        'user_id' => $u->id, 'session_key' => uniqid(), 'logged_in_at' => $in,
        'last_seen_at' => $seen ?? $out ?? $in, 'logged_out_at' => $out, 'ended_by' => $out ? 'logout' : null,
    ]);
    $mk($this->S1, '2026-11-03 08:00:00', '2026-11-03 08:30:00');
    $mk($this->S2, '2026-11-03 08:00:00', '2026-11-03 08:30:00');
    $mk($this->T2, '2026-11-03 08:00:00', '2026-11-03 08:30:00');
    $mk($this->T1, '2026-11-04 08:00:00', null, '2026-11-04 08:45:00');
    $mk($this->S1, '2026-10-01 08:00:00', '2026-10-01 08:30:00'); // outside range

    $this->actingAs($this->T1)->get('/attendance?tab=logins&from=2026-11-01&to=2026-11-30')
        ->assertInertia(fn (Assert $p) => $p->where('tab', 'logins')
            ->has('rows.data', 2)
            ->where('rows.data.0.name', $this->T1->full_name)
            ->where('rows.data.0.minutes', 45)
            ->where('rows.data.1.name', $this->S1->full_name)
            ->where('rows.data.1.identifier', $this->S1->student_id)
            ->where('rows.data.1.minutes', 30));

    $this->actingAs($this->principal)->get('/attendance?tab=logins&from=2026-11-01&to=2026-11-30')
        ->assertInertia(fn (Assert $p) => $p->has('rows.data', 4));
});

test('login history export', function () {
    Excel::fake();
    SiteSession::create(['user_id' => $this->S1->id, 'session_key' => 'k', 'logged_in_at' => '2026-11-03 08:00:00',
        'last_seen_at' => '2026-11-03 08:10:00', 'logged_out_at' => '2026-11-03 08:10:00', 'ended_by' => 'logout']);

    $this->actingAs($this->T1)->get('/attendance/logins/export?from=2026-11-01&to=2026-11-30')->assertOk();

    Excel::assertDownloaded('login-history-2026-11-01-2026-11-30.xlsx', fn (LoginHistoryExport $e) => $e->collection()->count() === 1
        && $e->collection()->first()[6] === 10);
});

test('exported cells are strings, never formulas', function () {
    $evil = User::factory()->student()->create(['first_name' => '=1+1', 'last_name' => 'X', 'student_id' => '=2+2']);
    $evil->teachers()->attach($this->T1);
    $this->room->students()->attach($evil->id, ['role' => 'student', 'added_on' => '2026-11-01']);
    $this->room->update(['name' => '+SUM(A1)']);
    SiteSession::create(['user_id' => $evil->id, 'session_key' => 'e', 'logged_in_at' => '2026-11-03 08:00:00',
        'last_seen_at' => '2026-11-03 08:10:00']);

    $load = function (object $export) {
        $path = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        file_put_contents($path, Excel::raw($export, Maatwebsite\Excel\Excel::XLSX));
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);

        return $sheet;
    };
    $f = new AttendanceFilters(
        CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30'));
    $sheet = $load(new AttendanceExport(app(AttendanceReport::class)->rows($this->principal, $f)));

    $found = false;
    foreach ($sheet->getRowIterator(2) as $row) {
        foreach ($row->getCellIterator() as $cell) {
            expect($cell->getDataType())->not->toBe('f');
            $found = $found || $cell->getValue() === '=1+1' || $cell->getValue() === '+SUM(A1)';
        }
    }
    expect($found)->toBeTrue();

    $rows = collect([['name' => '=1+1', 'identifier' => '=2+2', 'role' => 'Student', 'loggedIn' => 'a',
        'loggedOut' => null, 'endedBy' => null, 'minutes' => 5]]);
    $cell = $load(new LoginHistoryExport($rows))->getCell('A2');
    expect($cell->getDataType())->toBe('s')->and($cell->getValue())->toBe('=1+1');
});

test('row cap blocks exports and page tables', function () {
    config(['attendance.export_max_rows' => 2]);

    $this->actingAs($this->principal)->getJson('/attendance/export?from=2026-11-01&to=2026-11-30')
        ->assertStatus(422)->assertJsonValidationErrors('range');
    $this->actingAs($this->principal)->get('/attendance?from=2026-11-01&to=2026-11-30')
        ->assertInertia(fn (Assert $p) => $p->where('error', 'Too many rows — narrow the date range or add a filter.')
            ->has('rows.data', 0));

    SiteSession::insert(array_map(fn ($i) => ['user_id' => $this->S1->id, 'session_key' => "k$i",
        'logged_in_at' => '2026-11-03 08:00:00', 'last_seen_at' => '2026-11-03 08:00:00'], [1, 2, 3]));
    $this->actingAs($this->principal)->getJson('/attendance/logins/export?from=2026-11-01&to=2026-11-30')->assertStatus(422);
});

test('head teacher sees own group only on page and export', function () {
    $ht2 = User::factory()->headTeacher()->create();
    $T3 = User::factory()->teacher()->create(['head_teacher_id' => $ht2->id]);
    $S3 = User::factory()->student()->create();
    $S3->teachers()->attach($T3);
    $this->room->students()->attach($S3->id, ['role' => 'student', 'added_on' => '2026-11-01']);
    $this->room->teachers()->attach($T3->id, ['role' => 'teacher', 'added_on' => '2026-11-01']);

    $page = $this->actingAs($this->ht)->get('/attendance?from=2026-11-01&to=2026-11-06')->viewData('page')['props']['rows']['data'];
    $ids = collect($page)->pluck('userId')->unique();
    expect($ids->all())->toBe([$this->S1->id]);

    Excel::fake();
    $this->actingAs($this->ht)->get('/attendance/export?from=2026-11-01&to=2026-11-06')->assertOk();
    Excel::assertDownloaded('attendance-2026-11-01-2026-11-06.xlsx', fn (AttendanceExport $e) => $e->collection()->count() === 3
        && $e->collection()->every(fn ($r) => $r[0] === $this->S1->full_name));
});

test('teacher export excludes other teachers students', function () {
    Excel::fake();
    $this->actingAs($this->T1)->get('/attendance/export?from=2026-11-01&to=2026-11-06')->assertOk();
    Excel::assertDownloaded('attendance-2026-11-01-2026-11-06.xlsx', fn (AttendanceExport $e) => $e->collection()->doesntContain(fn ($r) => $r[0] === $this->S2->full_name));
});

test('head teacher logins exclude principal and other head teachers', function () {
    $ht2 = User::factory()->headTeacher()->create();
    foreach ([$this->ht, $ht2, $this->principal, $this->T1, $this->T2, $this->S1, $this->S2] as $u) {
        SiteSession::create(['user_id' => $u->id, 'session_key' => "s{$u->id}", 'logged_in_at' => '2026-11-03 08:00:00',
            'last_seen_at' => '2026-11-03 08:10:00']);
    }

    $names = collect($this->actingAs($this->ht)->get('/attendance?tab=logins&from=2026-11-01&to=2026-11-30')
        ->viewData('page')['props']['rows']['data'])->pluck('name')->sort()->values()->all();

    expect($names)->toBe(collect([$this->ht, $this->T1, $this->S1])->map->full_name->sort()->values()->all());
});

test('a capped browser export redirects back to the page with errors.range shared', function () {
    config(['attendance.export_max_rows' => 2]);

    $this->actingAs($this->principal)->from('/attendance?from=2026-11-01&to=2026-11-30')
        ->get('/attendance/export?from=2026-11-01&to=2026-11-30')
        ->assertRedirect('/attendance?from=2026-11-01&to=2026-11-30');

    $this->get('/attendance?from=2026-11-01&to=2026-11-30')
        ->assertInertia(fn (Assert $p) => $p->where('errors.range', 'Too many rows — narrow the date range or add a filter.'));
});

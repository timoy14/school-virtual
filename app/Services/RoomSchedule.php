<?php

namespace App\Services;

use App\Models\Room;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class RoomSchedule
{
    /** @var array<string, true>|null */
    private ?array $cancelled = null;

    public function __construct(private Room $room) {}

    /** @return array{start: CarbonImmutable, end: CarbonImmutable}|null */
    public function windowOn(CarbonImmutable $date): ?array
    {
        $day = $this->local($date)->startOfDay();
        $key = $day->toDateString();

        if (! in_array($day->dayOfWeekIso, $this->room->weekdays, true)
            || $key < $this->room->starts_on->toDateString()
            || $key > $this->room->ends_on->toDateString()
            || isset($this->cancelledDates()[$key])) {
            return null;
        }

        return [
            'start' => $this->at($key, $this->room->start_time),
            'end' => $this->at($key, $this->room->end_time),
        ];
    }

    /** @return array{start: CarbonImmutable, end: CarbonImmutable}|null */
    public function currentWindow(CarbonImmutable $at): ?array
    {
        $at = $this->local($at);
        $w = $this->windowOn($at);

        return $w && $w['start']->lessThanOrEqualTo($at) && $at->lessThan($w['end']) ? $w : null;
    }

    /** Start of the next window that has not yet begun (the current open window does not count). */
    public function nextOpening(CarbonImmutable $at): ?CarbonImmutable
    {
        $at = $this->local($at);
        $last = CarbonImmutable::parse($this->room->ends_on->toDateString(), config('app.timezone'));

        for ($day = $at->startOfDay(); $day->lessThanOrEqualTo($last); $day = $day->addDay()) {
            if (! in_array($day->dayOfWeekIso, $this->room->weekdays, true)) {
                continue;
            }
            $w = $this->windowOn($day);
            if ($w && $w['start']->greaterThan($at)) {
                return $w['start'];
            }
        }

        return null;
    }

    /** @return Collection<int, array{date: string, start: CarbonImmutable, end: CarbonImmutable}> */
    public function occurrencesBetween(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $out = collect();
        $last = $this->local($to)->startOfDay();

        for ($day = $this->local($from)->startOfDay(); $day->lessThanOrEqualTo($last); $day = $day->addDay()) {
            if ($w = $this->windowOn($day)) {
                $out->push(['date' => $day->toDateString(), ...$w]);
            }
        }

        return $out;
    }

    public function label(): string
    {
        $days = collect($this->room->weekdays)->sort()->map(fn ($d) => ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][$d])->implode(', ');
        $fmt = fn (string $t) => Carbon::createFromFormat('H:i:s', strlen($t) === 5 ? $t.':00' : $t)->format('g:i A');

        return $days.' '.$fmt($this->room->start_time).' – '.$fmt($this->room->end_time);
    }

    private function local(CarbonImmutable $d): CarbonImmutable
    {
        return $d->setTimezone(config('app.timezone'));
    }

    private function at(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("$date $time", config('app.timezone'));
    }

    /** @return array<string, true> */
    private function cancelledDates(): array
    {
        $dates = $this->room->relationLoaded('cancellations')
            ? $this->room->cancellations->pluck('date')
            : $this->room->cancellations()->pluck('date');

        return $this->cancelled ??= $dates
            ->mapWithKeys(fn ($d) => [substr((string) $d, 0, 10) => true])->all();
    }
}

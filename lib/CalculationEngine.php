<?php

namespace Bitrix\Timeclock;

/**
 * Pure calculation of one employee-day, independent of Bitrix.
 *
 * Terms (never mix them):
 *  - planned schedule : start_time .. end_time from the employee's schedule
 *  - norm             : required_minutes the employee must work that day
 *  - effective worked : (last out - first in) - unpaid breaks
 *  - balance          : effective worked - norm
 */
class CalculationEngine
{
    /**
     * @param  array<int, array{event_time:string,direction:string}>  $events
     * @param  array{start_time:string,end_time:string,required_minutes:int,break_minutes?:int,break_paid?:bool,tolerance_minutes:int,pause_threshold_minutes?:int}  $schedule
     * @return array{first_in:?string,last_out:?string,worked_minutes:int,expected_minutes:int,delta_minutes:int,status:string,break_minutes:int,late_minutes:int,early_arrival_minutes:int,overtime_minutes:int}
     */
    public function calculate(array $events, array $schedule, bool $isWorkday, ?string $remoteType = null, ?string $autoExitTime = null): array
    {
        $required = $isWorkday ? (int) $schedule['required_minutes'] : 0;
        $breakMinutes = max(0, (int) ($schedule['break_minutes'] ?? 0));
        $breakPaid = (bool) ($schedule['break_paid'] ?? false);
        $pauseThreshold = max(1, (int) ($schedule['pause_threshold_minutes'] ?? 30));
        $tolerance = (int) $schedule['tolerance_minutes'];

        if ($events === []) {
            if ($remoteType !== null) {
                return $this->result(null, null, $required, $required, $remoteType === 'remote' ? 'remote' : 'field_visit');
            }

            return $this->result(null, null, 0, $required, 'absent');
        }

        usort($events, static fn (array $a, array $b) => strcmp((string) $a['event_time'], (string) $b['event_time']));
        $lastDirection = $events[count($events) - 1]['direction'];

        $ins = [];
        $outs = [];
        foreach ($events as $event) {
            if ($event['direction'] === 'in') {
                $ins[] = substr((string) $event['event_time'], 0, 5);
            } elseif ($event['direction'] === 'out') {
                $outs[] = substr((string) $event['event_time'], 0, 5);
            }
        }

        sort($ins);
        sort($outs);

        $firstIn = $ins[0] ?? null;
        $lastOut = $outs === [] ? null : $outs[count($outs) - 1];

        // Last event is an entry: the person is still inside. For closed days (or after
        // the configured auto-exit hour) assume they left at the auto-exit time.
        if ($lastDirection === 'in' && $firstIn !== null) {
            $lastOut = $autoExitTime !== null && $this->toMinutes($autoExitTime) > $this->toMinutes($firstIn)
                ? $autoExitTime
                : null;
        }

        if ($firstIn === null) {
            return $this->result(null, $lastOut, 0, $required, 'incomplete');
        }

        $start = $this->toMinutes((string) $schedule['start_time']);
        $end = $this->toMinutes((string) ($schedule['end_time'] ?? $schedule['start_time']));
        if ($end <= $start) {
            $end += 24 * 60;
        }

        $inMinutes = $this->toMinutes($firstIn);

        if ($lastOut === null) {
            return $this->result($firstIn, null, 0, $required, 'incomplete');
        }

        $outMinutes = $this->toMinutes($lastOut);
        if ($outMinutes < $start) {
            $outMinutes += 24 * 60; // shift that ends after midnight
        }

        // Worked = last out - first in (actual times, no clipping to the shift).
        $presence = max(0, $outMinutes - $inMinutes);

        // Default: only the planned unpaid break is deducted. Long real absences
        // are deducted only when the portal explicitly asks for it, because a
        // lunch outside the building must not erase a full working day.
        $recordedGaps = $this->recordedGaps($events, $pauseThreshold);
        $plannedUnpaid = $breakPaid ? 0 : $breakMinutes;
        $deductRecorded = (bool) ($schedule['deduct_recorded_pauses'] ?? false);
        $deduction = $deductRecorded ? max($plannedUnpaid, $recordedGaps) : $plannedUnpaid;

        $worked = max(0, $presence - $deduction);
        if (! $isWorkday) {
            $worked = $presence; // weekend work: no planned break to deduct
            $deduction = $deductRecorded ? $recordedGaps : 0;
        }

        $lateMinutes = max(0, $inMinutes - $start);
        $status = 'on_time';

        if (! $isWorkday) {
            $status = $worked > 0 ? 'overtime' : 'on_time';
        } elseif ($worked < $required) {
            // A shortfall that is explained by a late arrival is lateness, not
            // an early departure: the person stayed until the end of the shift.
            $shortfall = $required - $worked;
            $status = ($lateMinutes > $tolerance && $shortfall <= $lateMinutes + $tolerance)
                ? 'late'
                : 'early_leave';
        } elseif ($lateMinutes > $tolerance) {
            // Arrived late but stayed long enough: the missing minutes were
            // recovered by leaving later, so this is not a plain lateness.
            $status = $worked >= $required ? 'late_recovered' : 'late';
        } elseif ($worked > $required + $tolerance) {
            $status = 'overtime';
        }

        $result = $this->result($firstIn, $lastOut, $worked, $required, $status);
        $result['break_minutes'] = $deduction;
        $result['late_minutes'] = $lateMinutes;
        $result['early_arrival_minutes'] = max(0, $start - $inMinutes);
        $result['overtime_minutes'] = max(0, $worked - $required);

        return $result;
    }

    /**
     * Sum of the gaps between a recorded exit and the next entry that are longer
     * than the pause threshold. Short door crossings are not breaks.
     *
     * @param  array<int, array{event_time:string,direction:string}>  $events
     */
    private function recordedGaps(array $events, int $threshold): int
    {
        $gaps = 0;
        $previousExit = null;

        foreach ($events as $event) {
            $time = $this->toMinutes((string) $event['event_time']);

            if ($event['direction'] === 'out') {
                $previousExit = $time;
                continue;
            }

            if ($event['direction'] === 'in' && $previousExit !== null) {
                $gap = $time - $previousExit;
                if ($gap < 0) {
                    $gap += 24 * 60;
                }
                if ($gap > $threshold) {
                    $gaps += $gap;
                }
                $previousExit = null;
            }
        }

        return $gaps;
    }

    private function result(?string $firstIn, ?string $lastOut, int $worked, int $expected, string $status): array
    {
        return [
            'first_in' => $firstIn,
            'last_out' => $lastOut,
            'worked_minutes' => $worked,
            'expected_minutes' => $expected,
            'delta_minutes' => $worked - $expected,
            'status' => $status,
            'break_minutes' => 0,
            'late_minutes' => 0,
            'early_arrival_minutes' => 0,
            'overtime_minutes' => 0,
        ];
    }

    public function toMinutes(string $time): int
    {
        [$hours, $minutes] = array_pad(explode(':', substr($time, 0, 5)), 2, '0');

        return ((int) $hours) * 60 + (int) $minutes;
    }

    public function minutesBetween(string $from, string $to): int
    {
        $minutes = $this->toMinutes($to) - $this->toMinutes($from);

        return $minutes < 0 ? $minutes + 24 * 60 : $minutes;
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'on_time' => 'La timp',
            'late' => 'Întârziere',
            'late_recovered' => 'Întârziere + Recuperat',
            'early_leave' => 'Plecare devreme',
            'overtime' => 'Ore suplimentare',
            'absent' => 'Absent',
            'incomplete' => 'Incomplet',
            'remote' => 'Remote',
            'field_visit' => 'Deplasare client',
            'vacation' => 'Concediu',
            default => $status,
        };
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            'on_time' => '#12805c',
            'late' => '#b7791f',
            'late_recovered' => '#8a6d1f',
            'early_leave' => '#c05621',
            'overtime' => '#2b6cb0',
            'absent' => '#c53030',
            'incomplete' => '#718096',
            'remote' => '#6b46c1',
            'field_visit' => '#2c7a7b',
            'vacation' => '#b83280',
            default => '#718096',
        };
    }
}

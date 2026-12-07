<?php

namespace Bitrix\Timeclock;

/**
 * Pure calculation of one employee-day, independent of Bitrix.
 */
class CalculationEngine
{
    /**
     * @param  array<int, array{event_time:string,direction:string}>  $events
     * @param  array{start_time:string,required_minutes:int,tolerance_minutes:int}  $schedule
     * @return array{first_in:?string,last_out:?string,worked_minutes:int,expected_minutes:int,delta_minutes:int,status:string}
     */
    public function calculate(array $events, array $schedule, bool $isWorkday, ?string $remoteType = null, ?string $autoExitTime = null): array
    {
        // Expected = presence required by the schedule (start -> end).
        // The break is informational: it is stored and displayed, never added here,
        // otherwise a 09:00-18:00 schedule with a 60m break demanded 10h.
        $expected = $isWorkday ? (int) $schedule['required_minutes'] : 0;

        if ($events === []) {
            if ($remoteType !== null) {
                return [
                    'first_in' => null,
                    'last_out' => null,
                    'worked_minutes' => $expected,
                    'expected_minutes' => $expected,
                    'delta_minutes' => 0,
                    'status' => $remoteType === 'remote' ? 'remote' : 'field_visit',
                ];
            }

            return [
                'first_in' => null,
                'last_out' => null,
                'worked_minutes' => 0,
                'expected_minutes' => $expected,
                'delta_minutes' => -$expected,
                'status' => 'absent',
            ];
        }

        usort($events, static fn (array $a, array $b) => strcmp((string) $a['event_time'], (string) $b['event_time']));
        $lastDirection = $events === [] ? null : $events[count($events) - 1]['direction'];

        $ins = [];
        $outs = [];
        foreach ($events as $event) {
            if ($event['direction'] === 'in') {
                $ins[] = substr($event['event_time'], 0, 5);
            } elseif ($event['direction'] === 'out') {
                $outs[] = substr($event['event_time'], 0, 5);
            }
        }

        sort($ins);
        sort($outs);

        $firstIn = $ins[0] ?? null;
        $lastOut = $outs === [] ? null : $outs[count($outs) - 1];

        // Last event is an entry: the person is still inside. For closed days (or after
        // the configured auto-exit hour) assume they left at the auto-exit time.
        if ($lastDirection === 'in') {
            if ($autoExitTime !== null && $firstIn !== null && $this->toMinutes($autoExitTime) > $this->toMinutes($firstIn)) {
                $lastOut = $autoExitTime;
            } else {
                $lastOut = null;
            }
        }

        // Worked time is the attendance span. The planned break is a target, not a deduction:
        // a 08:00-17:00 day is 9h worked; the schedule reference is required + break.
        $worked = 0;
        $presence = 0;

        if ($firstIn !== null && $lastOut !== null) {
            $presence = $this->minutesBetween($firstIn, $lastOut);
            $worked = $presence;
        }

        $status = 'incomplete';

        if ($firstIn !== null && $lastOut !== null) {
            if (! $isWorkday) {
                $status = 'overtime';
            } else {
                $start = $this->toMinutes($schedule['start_time']);
                $tolerance = (int) $schedule['tolerance_minutes'];
                $inMinutes = $this->toMinutes($firstIn);

                // Status must never contradict the difference column: "late" is about
                // the arrival clock, but early leave / overtime are decided by the
                // worked minutes, not by the departure clock. Otherwise a person who
                // comes in early and leaves early can show "+13m" and "early leave".
                if ($inMinutes > $start + $tolerance) {
                    $status = 'late';
                } elseif ($worked < $expected - $tolerance) {
                    $status = 'early_leave';
                } elseif ($worked > $expected + $tolerance) {
                    $status = 'overtime';
                } else {
                    $status = 'on_time';
                }
            }
        }

        return [
            'first_in' => $firstIn,
            'last_out' => $lastOut,
            'worked_minutes' => $worked,
            'expected_minutes' => $expected,
            'delta_minutes' => $worked - $expected,
            'status' => $status,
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

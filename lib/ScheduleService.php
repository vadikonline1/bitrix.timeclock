<?php

namespace Bitrix\Timeclock;

/**
 * Single source of truth for "what is this employee's schedule on this date".
 *
 * Every calculation (import, recalculation, reports, dashboards) must go
 * through here instead of reading options or rows on its own.
 */
class ScheduleService
{
    public const DEFAULT_START = '09:00';
    public const DEFAULT_END = '18:00';
    public const DEFAULT_BREAK = 60;
    public const DEFAULT_REQUIRED = 480;

    /** @var array<string,mixed>|null */
    private static ?array $defaultsCache = null;

    public static function flush(): void
    {
        self::$defaultsCache = null;
    }

    /**
     * Raw schedule rows per employee. Deliberately plain SQL: the ORM entity
     * may not know a freshly added column yet, and reading a schedule must
     * never depend on the ORM field cache.
     *
     * @param  array<int,int|string>  $employeeIds
     * @return array<int,array<int,array<string,mixed>>>
     */
    public static function rowsForEmployees(array $employeeIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if ($ids === []) {
            return [];
        }

        $connection = \Bitrix\Main\Application::getConnection();
        $res = $connection->query(
            'SELECT * FROM b_bitrix_timeclock_schedule WHERE EMPLOYEE_ID IN ('.implode(',', $ids).')'
            .' ORDER BY VALID_FROM DESC, ID DESC'
        );

        $map = [];
        while ($row = $res->fetch()) {
            $map[(int) $row['EMPLOYEE_ID']][] = $row;
        }

        return $map;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function rowsAll(): array
    {
        $connection = \Bitrix\Main\Application::getConnection();
        $res = $connection->query(
            'SELECT * FROM b_bitrix_timeclock_schedule ORDER BY VALID_FROM DESC, ID DESC'
        );

        $rows = [];
        while ($row = $res->fetch()) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Planned schedule of the company, used whenever an employee has no
     * personalized schedule enabled.
     *
     * @return array{start_time:string,end_time:string,break_minutes:int,break_paid:bool,required_minutes:int,tolerance_minutes:int,pause_threshold_minutes:int,work_days:array<int>,source:string}
     */
    public static function defaults(): array
    {
        if (self::$defaultsCache !== null) {
            return self::$defaultsCache;
        }

        $start = self::normalizeTime(Settings::startTime(), self::DEFAULT_START);
        $end = self::normalizeTime(Settings::endTime(), self::DEFAULT_END);
        $break = max(0, min(240, Settings::breakMinutes()));
        $paid = Settings::breakPaid();
        $span = self::spanMinutes($start, $end);
        $norm = Settings::requiredMinutes();

        if ($break === 0) {
            $norm = self::zeroBreakNorm($span);
        } elseif ($norm <= 0) {
            $norm = max(60, $span - ($paid ? 0 : $break));
        }

        return self::$defaultsCache = [
            'start_time' => $start,
            'end_time' => $end,
            'break_minutes' => $break,
            'break_paid' => $paid,
            'required_minutes' => $norm,
            'tolerance_minutes' => Settings::toleranceMinutes(),
            'pause_threshold_minutes' => Settings::pauseThresholdMinutes(),
            'deduct_recorded_pauses' => Settings::deductRecordedPauses(),
            'work_days' => Settings::workDays(),
            'source' => 'default',
        ];
    }

    /**
     * Normalizes a raw b_bitrix_timeclock_schedule row into the canonical shape.
     *
     * Legacy rows have no END_TIME: the old REQUIRED_MINUTES was the planned
     * presence (start + required), and the break was separate. They are read as
     * end = start + required, norm = required - unpaid break.
     *
     * @param  array<string,mixed>  $row
     * @return array{start_time:string,end_time:string,break_minutes:int,break_paid:bool,required_minutes:int,tolerance_minutes:int,pause_threshold_minutes:int,work_days:array<int>,source:string}
     */
    public static function fromRow(array $row): array
    {
        $start = self::normalizeTime((string) ($row['START_TIME'] ?? self::DEFAULT_START), self::DEFAULT_START);
        $break = max(0, min(240, (int) ($row['BREAK_MINUTES'] ?? self::DEFAULT_BREAK)));
        $paid = ((string) ($row['BREAK_PAID'] ?? 'N')) === 'Y';
        $storedRequired = (int) ($row['REQUIRED_MINUTES'] ?? 0);

        $endRaw = trim((string) ($row['END_TIME'] ?? ''));
        if ($endRaw !== '') {
            $end = self::normalizeTime($endRaw, self::DEFAULT_END);
            if ($break === 0) {
                // No lunch break planned: the norm is the standard workday
                // (8h), not the whole 09:00-18:00 span.
                $required = self::zeroBreakNorm(self::spanMinutes($start, $end));
            } else {
                // Explicit norm wins when present; otherwise derive it from the plan.
                $required = $storedRequired > 0 ? $storedRequired : max(60, self::spanMinutes($start, $end) - ($paid ? 0 : $break));
            }
        } else {
            if ($storedRequired <= 0) {
                $storedRequired = self::DEFAULT_REQUIRED + ($paid ? 0 : $break);
            }
            $end = self::addMinutes($start, $storedRequired);
            $required = $break === 0
                ? self::zeroBreakNorm(self::spanMinutes($start, $end))
                : max(60, $storedRequired - ($paid ? 0 : $break));
        }

        $workDays = array_values(array_filter(array_map('intval', explode(',', (string) ($row['WORK_DAYS'] ?? '')))));
        $workDays = array_values(array_filter($workDays, static fn (int $day) => $day >= 1 && $day <= 7));

        return [
            'start_time' => $start,
            'end_time' => $end,
            'break_minutes' => $break,
            'break_paid' => $paid,
            'required_minutes' => $required,
            'tolerance_minutes' => Settings::toleranceMinutes(),
            'pause_threshold_minutes' => Settings::pauseThresholdMinutes(),
            'deduct_recorded_pauses' => Settings::deductRecordedPauses(),
            'work_days' => $workDays === [] ? [1, 2, 3, 4, 5] : $workDays,
            'source' => 'custom',
        ];
    }

    /**
     * Picks the schedule valid on $date: the newest custom row that covers the
     * date, or the company default when the employee has no personalized
     * schedule enabled.
     *
     * @param  array<string,mixed>  $employee
     * @param  array<int,array<int,array<string,mixed>>>  $map  employeeId => rows
     */
    public static function resolve(array $employee, string $date, array $map = []): array
    {
        $employeeId = (int) ($employee['ID'] ?? 0);
        $customEnabled = ((string) ($employee['USE_CUSTOM_SCHEDULE'] ?? 'N')) === 'Y';

        if (! $customEnabled) {
            return self::defaults();
        }

        $rows = array_values(array_filter($map[$employeeId] ?? [], static function (array $row) use ($date): bool {
            $from = self::normalizeDate((string) ($row['VALID_FROM'] ?? ''));
            $to = trim((string) ($row['VALID_TO'] ?? ''));
            $to = $to === '' ? '' : self::normalizeDate($to);

            return $from !== '' && $from <= $date && ($to === '' || $to >= $date);
        }));

        if ($rows === []) {
            return self::defaults();
        }

        usort($rows, static fn (array $a, array $b) => strcmp(
            substr((string) $b['VALID_FROM'], 0, 10),
            substr((string) $a['VALID_FROM'], 0, 10)
        ));

        return self::fromRow($rows[0]);
    }

    public static function spanMinutes(string $start, string $end): int
    {
        $startMinutes = self::minutes($start);
        $endMinutes = self::minutes($end);

        if ($endMinutes <= $startMinutes) {
            $endMinutes += 24 * 60;
        }

        return max(1, $endMinutes - $startMinutes);
    }

    public static function minutes(string $time): int
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})/', $time, $matches)) {
            return 0;
        }

        return ((int) $matches[1]) * 60 + (int) $matches[2];
    }

    public static function addMinutes(string $time, int $minutes): string
    {
        $total = (self::minutes($time) + $minutes) % (24 * 60);

        return sprintf('%02d:%02d', intdiv($total, 60), $total % 60);
    }

    /**
     * Norm for a schedule with no planned break: the standard day (8h by
     * default), never more than the scheduled presence. A 0-minute break must
     * not turn a 09:00-18:00 plan into a 9-hour expectation.
     */
    private static function zeroBreakNorm(int $span): int
    {
        $norm = Settings::requiredMinutes();
        if ($norm <= 0) {
            $norm = self::DEFAULT_REQUIRED;
        }

        return max(60, min($span, $norm));
    }

    public static function normalizeTime(string $value, string $fallback): string
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})/', trim($value), $matches)) {
            return $fallback;
        }

        $hours = max(0, min(23, (int) $matches[1]));
        $minutes = max(0, min(59, (int) $matches[2]));

        return sprintf('%02d:%02d', $hours, $minutes);
    }

    public static function normalizeDate(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $matches)) {
            return $matches[1].'-'.$matches[2].'-'.$matches[3];
        }
        if (preg_match('/^(\d{1,2})[.\/](\d{1,2})[.\/](\d{4})/', $value, $matches)) {
            return sprintf('%04d-%02d-%02d', (int) $matches[3], (int) $matches[2], (int) $matches[1]);
        }

        return '';
    }
}

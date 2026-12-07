<?php

namespace Bitrix\Timeclock;

use Bitrix\Timeclock\EmployeeTable;
use Bitrix\Timeclock\EventTable;
use Bitrix\Timeclock\RemoteTable;
use Bitrix\Timeclock\ScheduleTable;
use Bitrix\Timeclock\SessionTable;
use DateTimeImmutable;

class Calculator
{
    public function __construct(private readonly CalculationEngine $engine = new CalculationEngine)
    {
    }

    public function recalculateRange(?string $from, ?string $to, ?array $employeeIds = null): int
    {
        $from = $this->normalizeDate((string) $from);
        $to = $this->normalizeDate((string) $to);

        if ($from === '' || $to === '') {
            return 0;
        }

        // Month-sized windows: a year of data for the whole company used to be
        // loaded into memory at once, which is what exhausted the 256M limit.
        $start = new DateTimeImmutable($from);
        $end = new DateTimeImmutable($to);
        $total = 0;
        $guard = 0;

        while ($start <= $end && $guard++ < 60) {
            $windowEnd = $start->modify('last day of this month');
            if ($windowEnd > $end) {
                $windowEnd = $end;
            }

            $total += $this->recalculateWindow($start->format('Y-m-d'), $windowEnd->format('Y-m-d'), $employeeIds);
            $start = $windowEnd->modify('+1 day');
        }

        return $total;
    }

    /**
     * One month (or less) at a time: events, sessions and rows stay small.
     */
    private function recalculateWindow(?string $from, ?string $to, ?array $employeeIds = null): int
    {
        $from = $from !== null ? trim($from) : '';
        $to = $to !== null ? trim($to) : '';

        if ($from === '' || $to === '') {
            return 0;
        }

        $from = $this->normalizeDate($from);
        $to = $this->normalizeDate($to);

        if ($from === '' || $to === '') {
            return 0;
        }

        try {
            $fromDate = new DateTimeImmutable($from);
            $toDate = new DateTimeImmutable($to);
        } catch (\Throwable) {
            return 0;
        }

        // Never calculate the future: sessions for future days are pure fiction
        // (and were showing up as "absent 0h" months).
        $todayLimit = new DateTimeImmutable(date('Y-m-d'));
        if ($toDate > $todayLimit) {
            $toDate = $todayLimit;
        }

        if ($toDate < $fromDate) {
            return 0;
        }

        if ($employeeIds !== null && $employeeIds === []) {
            return 0;
        }

        $employeeFilter = ['=ACTIVE' => 'Y'];
        if ($employeeIds !== null) {
            $employeeFilter['@ID'] = array_map('intval', $employeeIds);
        }

        try {
            $employees = EmployeeTable::getList([
                'select' => ['ID', 'DEPARTMENT_ID', 'BITRIX_USER_ID', 'CARD_HOLDER_NAME', 'USE_CUSTOM_SCHEDULE'],
                'filter' => $employeeFilter,
                'order' => ['ID' => 'ASC'],
            ])->fetchAll();
        } catch (\Throwable) {
            // Column not migrated yet: keep working on the company default.
            $employees = EmployeeTable::getList([
                'select' => ['ID', 'DEPARTMENT_ID', 'BITRIX_USER_ID', 'CARD_HOLDER_NAME'],
                'filter' => $employeeFilter,
                'order' => ['ID' => 'ASC'],
            ])->fetchAll();
        }

        if ($employees === []) {
            return 0;
        }

        $employeeIds = array_map(static fn (array $row) => (int) $row['ID'], $employees);
        // Only per-employee schedules: department schedules are not used for calculation.
        // Read through plain SQL so a stale ORM field map can never break the engine.
        $scheduleMap = ScheduleService::rowsForEmployees($employeeIds);

        $fromBound = $fromDate->format('Y-m-d');
        $toBound = $toDate->format('Y-m-d');

        // Read rows through plain SQL so the string DATE column can never be
        // compared numerically or fail to parse.
        $eventConnection = \Bitrix\Main\Application::getConnection();
        $eventSql = $eventConnection->getSqlHelper();
        $eventRes = $eventConnection->query(
            'SELECT EMPLOYEE_ID, EVENT_DATE, EVENT_TIME, DIRECTION, DOOR FROM b_bitrix_timeclock_event'
            .' WHERE EMPLOYEE_ID IN ('.implode(',', array_map('intval', $employeeIds)).')'
            ." AND EVENT_DATE >= '".$eventSql->forSql($fromBound)."'"
            ." AND EVENT_DATE <= '".$eventSql->forSql($toBound)."'"
            .' ORDER BY EVENT_DATE ASC, EVENT_TIME ASC'
        );

        $events = [];
        while ($eventRow = $eventRes->fetch()) {
            $eventRow['EVENT_DATE'] = $this->normalizeDate((string) $eventRow['EVENT_DATE']);
            if ($eventRow['EVENT_DATE'] < $fromBound || $eventRow['EVENT_DATE'] > $toBound) {
                continue;
            }
            $events[] = $eventRow;
        }

        $entryDoorIds = Settings::entryDoorIds();
        $exitDoorIds = Settings::exitDoorIds();
        $strictDoors = $entryDoorIds !== [] && $exitDoorIds !== [];

        $eventMap = [];
        foreach ($events as $event) {
            $direction = $event['DIRECTION'];

            if ($strictDoors) {
                $doorId = Settings::doorId((string) $event['DOOR']);
                if ($doorId !== null && in_array($doorId, $entryDoorIds, true)) {
                    $direction = 'in';
                } elseif ($doorId !== null && in_array($doorId, $exitDoorIds, true)) {
                    $direction = 'out';
                } else {
                    continue;
                }
            }

            $eventMap[$event['EMPLOYEE_ID'].'|'.$this->normalizeDate((string) $event['EVENT_DATE'])][] = [
                'event_time' => $event['EVENT_TIME'],
                'direction' => $direction,
            ];
        }

        $remotes = RemoteTable::getList([
            'select' => ['ID', 'EMPLOYEE_ID', 'REMOTE_DATE', 'TYPE', 'STATUS'],
            'filter' => [
                '@EMPLOYEE_ID' => $employeeIds,
                '>=REMOTE_DATE' => $fromDate->format('Y-m-d'),
                '<=REMOTE_DATE' => $toDate->format('Y-m-d'),
                '!STATUS' => 'rejected',
            ],
            'order' => ['ID' => 'ASC'],
        ])->fetchAll();

        $remoteMap = [];
        foreach ($remotes as $remote) {
            $remoteMap[$remote['EMPLOYEE_ID'].'|'.$this->normalizeDate((string) $remote['REMOTE_DATE'])][] = $remote;
        }

        $autoExitEnabled = Settings::autoExitEnabled();
        $autoExitSetting = Settings::autoExitTime();
        $today = date('Y-m-d');
        $now = date('H:i');
        $vacations = VacationService::all();
        $connection = \Bitrix\Main\Application::getConnection();

        // Build all rows first so a failure never leaves the period without data.
        if ($events === [] && $this->countSessions($employeeIds, $fromBound, $toBound) === 0) {
            // Nothing imported for this range and nothing to correct: writing
            // "absent 0h" rows here is exactly how a whole portal turns into zeros.
            return 0;
        }

        $rows = [];
        $signatures = [];

        foreach ($employees as $employee) {
            for ($date = $fromDate; $date <= $toDate; $date = $date->modify('+1 day')) {
                $dateString = $date->format('Y-m-d');
                $key = $employee['ID'].'|'.$dateString;
                $dayEvents = $eventMap[$key] ?? [];
                $remote = $remoteMap[$key][0] ?? null;
                $schedule = $this->resolveSchedule($scheduleMap, $employee, $dateString);
                $isoDay = (int) $date->format('N');
                $isWorkday = in_array($isoDay, $schedule['work_days'], true);

                if ($dayEvents === [] && $remote === null && ! $isWorkday) {
                    continue;
                }

                $vacation = VacationService::find($vacations, (int) $employee['ID'], $dateString);

                if ($dayEvents === [] && $remote === null && $vacation && $isWorkday) {
                    $rows[] = [
                        'EMPLOYEE_ID' => (int) $employee['ID'],
                        'SESSION_DATE' => $dateString,
                        'FIRST_IN' => null,
                        'LAST_OUT' => null,
                        'WORKED_MINUTES' => (int) $schedule['required_minutes'],
                        'EXPECTED_MINUTES' => (int) $schedule['required_minutes'],
                        'DELTA_MINUTES' => 0,
                        'STATUS' => 'vacation',
                        'EVENTS_COUNT' => 0,
                        'REMOTE_ENTRY_ID' => null,
                    ];
                    continue;
                }

                $autoExit = null;
                if ($autoExitEnabled && ($dateString < $today || ($dateString === $today && $now >= $autoExitSetting))) {
                    $autoExit = $autoExitSetting;
                }

                $result = $this->engine->calculate($dayEvents, $schedule, $isWorkday, $remote['TYPE'] ?? null, $autoExit);

                $row = [
                    'EMPLOYEE_ID' => (int) $employee['ID'],
                    'SESSION_DATE' => $dateString,
                    'FIRST_IN' => $result['first_in'],
                    'LAST_OUT' => $result['last_out'],
                    'WORKED_MINUTES' => $result['worked_minutes'],
                    'EXPECTED_MINUTES' => $result['expected_minutes'],
                    'DELTA_MINUTES' => $result['delta_minutes'],
                    'STATUS' => $result['status'],
                    'EVENTS_COUNT' => count($dayEvents),
                    'REMOTE_ENTRY_ID' => $remote ? (int) $remote['ID'] : null,
                ];

                $signatures[$key] = $this->rowSignature($row);
                $rows[] = $row;
            }
        }

        $existing = $this->loadExistingSignatures($employeeIds, $fromDate->format('Y-m-d'), $toDate->format('Y-m-d'));

        if ($rows === [] && $existing === []) {
            return 0;
        }

        // Only rewrite rows that actually changed; never wipe the period.
        $changed = [];
        if ($existing === []) {
            $changed = $rows;
        } else {
            foreach ($rows as $row) {
                $key = $row['EMPLOYEE_ID'].'|'.$row['SESSION_DATE'];
                if (($existing[$key] ?? null) !== $signatures[$key]) {
                    $changed[] = $row;
                }
            }
        }

        if ($changed !== []) {
            $connection->startTransaction();
            try {
                foreach (array_chunk($changed, 200) as $chunk) {
                    $this->dbInsertMany('b_bitrix_timeclock_session', $chunk);
                }
                $connection->commitTransaction();
            } catch (\Throwable $e) {
                $connection->rollbackTransaction();
                throw $e;
            }
        }

        // Sessions are only ever inserted/updated here. Automatic deletion is
        // disabled on purpose: a bad date range must never be able to wipe data.
        return count($changed);
    }

    /**
     * @param  array<int, int>  $employeeIds
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function loadRemotes(array $employeeIds, string $from, string $to): array
    {
        $connection = \Bitrix\Main\Application::getConnection();
        $helper = $connection->getSqlHelper();
        $res = $connection->query(
            "SELECT ID, EMPLOYEE_ID, REMOTE_DATE, TYPE, STATUS FROM b_bitrix_timeclock_remote"
            ." WHERE EMPLOYEE_ID IN (".implode(',', array_map('intval', $employeeIds)).')'
            ." AND REMOTE_DATE >= '".$helper->forSql($from)."'"
            ." AND REMOTE_DATE <= '".$helper->forSql($to)." 23:59:59'"
            ." AND STATUS <> 'rejected' ORDER BY ID ASC"
        );

        $map = [];
        while ($remote = $res->fetch()) {
            $map[(int) $remote['EMPLOYEE_ID'].'|'.$this->normalizeDate((string) $remote['REMOTE_DATE'])][] = $remote;
        }

        return $map;
    }

    /**
     * @param  array<int, int>  $employeeIds
     * @return array<string, string>
     */
    private function loadExistingSignatures(array $employeeIds, string $from, string $to): array
    {
        $connection = \Bitrix\Main\Application::getConnection();
        $helper = $connection->getSqlHelper();
        $res = $connection->query(
            "SELECT EMPLOYEE_ID, SESSION_DATE, FIRST_IN, LAST_OUT, WORKED_MINUTES, EXPECTED_MINUTES,"
            ." DELTA_MINUTES, STATUS, EVENTS_COUNT, REMOTE_ENTRY_ID"
            ." FROM b_bitrix_timeclock_session WHERE EMPLOYEE_ID IN (".implode(',', array_map('intval', $employeeIds)).')'
            ." AND SESSION_DATE >= '".$helper->forSql($from)."'"
            ." AND SESSION_DATE <= '".$helper->forSql($to)." 23:59:59'"
        );

        $signatures = [];
        while ($row = $res->fetch()) {
            $signatures[(int) $row['EMPLOYEE_ID'].'|'.$this->normalizeDate((string) $row['SESSION_DATE'])] =
                $this->rowSignature($row);
        }

        return $signatures;
    }

    /**
     * @param  array<int, int>  $employeeIds
     */
    private function countSessions(array $employeeIds, string $from, string $to): int
    {
        $connection = \Bitrix\Main\Application::getConnection();

        $res = $connection->query(
            'SELECT COUNT(*) AS CNT FROM b_bitrix_timeclock_session'
            .' WHERE EMPLOYEE_ID IN ('.implode(',', array_map('intval', $employeeIds)).')'
            ." AND SESSION_DATE >= '".$connection->getSqlHelper()->forSql($from)."'"
            ." AND SESSION_DATE <= '".$connection->getSqlHelper()->forSql($to)."'"
        );
        $row = $res->fetch();

        return (int) ($row['CNT'] ?? 0);
    }

    private function rowSignature(array $row): string
    {
        $normalize = static function ($value): string {
            return $value === null ? '' : trim((string) $value);
        };

        return implode('|', [
            $normalize($row['FIRST_IN'] ?? null),
            $normalize($row['LAST_OUT'] ?? null),
            (int) ($row['WORKED_MINUTES'] ?? 0),
            (int) ($row['EXPECTED_MINUTES'] ?? 0),
            (int) ($row['DELTA_MINUTES'] ?? 0),
            $normalize($row['STATUS'] ?? null),
            (int) ($row['EVENTS_COUNT'] ?? 0),
            (int) ($row['REMOTE_ENTRY_ID'] ?? 0),
        ]);
    }


    private function normalizeDate(string $value): string
    {
        $value = trim($value);

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $matches)) {
            return $matches[1].'-'.$matches[2].'-'.$matches[3];
        }

        if (preg_match('#^(\d{1,2})[./](\d{1,2})[./](\d{4})#', $value, $matches)) {
            return sprintf('%04d-%02d-%02d', (int) $matches[3], (int) $matches[2], (int) $matches[1]);
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? $value : date('Y-m-d', $timestamp);
    }

    private function dbInsertMany(string $table, array $rows): void
    {
        global $DB;

        if ($rows === []) {
            return;
        }

        $columns = array_keys($rows[0]);
        $values = [];

        foreach ($rows as $row) {
            $line = [];
            foreach ($columns as $column) {
                $value = $row[$column] ?? null;
                $line[] = $value === null ? 'NULL' : "'".$DB->ForSql((string) $value)."'";
            }
            $values[] = '('.implode(', ', $line).')';
        }

        $updates = [];
        foreach ($columns as $column) {
            if ($column !== 'EMPLOYEE_ID' && $column !== 'SESSION_DATE') {
                $updates[] = $column.' = VALUES('.$column.')';
            }
        }

        $DB->Query('INSERT INTO '.$table.' ('.implode(', ', $columns).') VALUES '.implode(', ', $values).' ON DUPLICATE KEY UPDATE '.implode(', ', $updates));
    }

    /**
     * Single entry point for "the schedule that applies on this date".
     *
     * @param  array<int|string, array<int, array<string,mixed>>>  $scheduleMap
     * @return array{start_time:string,end_time:string,required_minutes:int,break_minutes:int,break_paid:bool,tolerance_minutes:int,pause_threshold_minutes:int,work_days:array<int>,source:string}
     */
    private function resolveSchedule(array $scheduleMap, array $employee, string $date): array
    {
        return ScheduleService::resolve($employee, $date, $scheduleMap);
    }
}

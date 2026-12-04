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
        if (! $from || ! $to) {
            return 0;
        }

        $from = $this->normalizeDate((string) $from);
        $to = $this->normalizeDate((string) $to);

        if ($from === '' || $to === '') {
            return 0;
        }

        try {
            $fromDate = new DateTimeImmutable($from);
            $toDate = new DateTimeImmutable($to);
        } catch (\Throwable) {
            return 0;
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

        $employees = EmployeeTable::getList([
            'select' => ['ID', 'DEPARTMENT_ID', 'BITRIX_USER_ID', 'CARD_HOLDER_NAME'],
            'filter' => $employeeFilter,
            'order' => ['ID' => 'ASC'],
        ])->fetchAll();

        if ($employees === []) {
            return 0;
        }

        $employeeIds = array_map(static fn (array $row) => (int) $row['ID'], $employees);
        $departmentIds = array_values(array_unique(array_filter(array_map(
            static fn (array $row) => (int) ($row['DEPARTMENT_ID'] ?? 0),
            $employees
        ))));

        $schedules = ScheduleTable::getList([
            'filter' => [
                'LOGIC' => 'OR',
                '@EMPLOYEE_ID' => $employeeIds,
                '@DEPARTMENT_ID' => $departmentIds === [] ? [-1] : $departmentIds,
            ],
            'order' => ['VALID_FROM' => 'DESC'],
        ])->fetchAll();

        $scheduleMap = [];
        foreach ($schedules as $schedule) {
            $scheduleMap[(int) ($schedule['EMPLOYEE_ID'] ?? 0)][] = $schedule;
            if (empty($schedule['EMPLOYEE_ID'])) {
                $scheduleMap['d'.(int) $schedule['DEPARTMENT_ID']][] = $schedule;
            }
        }

        $events = EventTable::getList([
            'select' => ['EMPLOYEE_ID', 'EVENT_DATE', 'EVENT_TIME', 'DIRECTION', 'DOOR'],
            'filter' => [
                '@EMPLOYEE_ID' => $employeeIds,
                '>=EVENT_DATE' => $fromDate->format('Y-m-d'),
                '<=EVENT_DATE' => $toDate->format('Y-m-d'),
            ],
            'order' => ['EVENT_TIME' => 'ASC'],
        ])->fetchAll();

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

        // Delete existing sessions (ORM delete does not support joins here).
        $connection = \Bitrix\Main\Application::getConnection();
        $connection->queryExecute(sprintf(
            'DELETE FROM b_bitrix_timeclock_session WHERE EMPLOYEE_ID IN (%s) AND SESSION_DATE BETWEEN \'%s\' AND \'%s\'',
            implode(',', $employeeIds),
            $fromDate->format('Y-m-d'),
            $toDate->format('Y-m-d')
        ));

        $rows = [];
        $autoExitEnabled = Settings::autoExitEnabled();
        $autoExitSetting = Settings::autoExitTime();
        $today = date('Y-m-d');
        $now = date('H:i');
        $vacations = VacationService::all();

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
                        'WORKED_MINUTES' => $schedule['required_minutes'] + (int) ($schedule['break_minutes'] ?? 0),
                        'EXPECTED_MINUTES' => $schedule['required_minutes'] + (int) ($schedule['break_minutes'] ?? 0),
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

                $rows[] = [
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
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            $this->dbInsertMany('b_bitrix_timeclock_session', $chunk);
        }

        return count($rows);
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
     * @param  array<int|string, array<int, array<string,mixed>>>  $scheduleMap
     * @return array{start_time:string,required_minutes:int,tolerance_minutes:int,work_days:array<int>}
     */
    private function resolveSchedule(array $scheduleMap, array $employee, string $date): array
    {
        $valid = function (array $schedule) use ($date): bool {
            $from = $this->normalizeDate((string) $schedule['VALID_FROM']);
            $to = empty($schedule['VALID_TO']) ? '' : $this->normalizeDate((string) $schedule['VALID_TO']);

            return $from <= $date && ($to === '' || $to >= $date);
        };

        $matching = array_values(array_filter(
            $scheduleMap[(int) $employee['ID']] ?? [],
            $valid
        ));

        if ($matching === []) {
            $matching = array_values(array_filter(
                $scheduleMap['d'.(int) ($employee['DEPARTMENT_ID'] ?? 0)] ?? [],
                $valid
            ));
        }

        usort($matching, static fn (array $a, array $b) => strcmp((string) $b['VALID_FROM'], (string) $a['VALID_FROM']));

        $schedule = $matching[0] ?? null;

        if ($schedule === null) {
            return [
                'start_time' => Settings::startTime(),
                'required_minutes' => Settings::requiredMinutes(),
                'break_minutes' => Settings::breakMinutes(),
                'tolerance_minutes' => Settings::toleranceMinutes(),
                'work_days' => Settings::workDays(),
            ];
        }

        $workDays = array_values(array_filter(array_map('intval', explode(',', (string) $schedule['WORK_DAYS']))));

        return [
            'start_time' => substr((string) $schedule['START_TIME'], 0, 5),
            'required_minutes' => (int) $schedule['REQUIRED_MINUTES'],
            'break_minutes' => (int) ($schedule['BREAK_MINUTES'] ?? Settings::breakMinutes()),
            'tolerance_minutes' => Settings::toleranceMinutes(),
            'work_days' => $workDays === [] ? [1, 2, 3, 4, 5] : $workDays,
        ];
    }
}

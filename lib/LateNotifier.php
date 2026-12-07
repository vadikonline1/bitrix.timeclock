<?php

namespace Bitrix\Timeclock;

use Bitrix\Main\Application;
use Bitrix\Main\Loader;

/**
 * Sends the "late arrival" notice to the employee and to the managers of the
 * employee's department, through the portal's default notification system
 * (Bitrix IM notifications). Runs only when the setting is enabled and only
 * once per employee per day: the session row remembers NOTIFY_SENT.
 */
class LateNotifier
{
    public static function run(string $from, string $to): int
    {
        if (! Settings::notifyLate()) {
            return 0;
        }

        $from = trim($from);
        $to = trim($to);

        if ($from === '' || $to === '') {
            return 0;
        }

        $connection = Application::getConnection();
        $helper = $connection->getSqlHelper();

        // Never notify about ancient history: a first import or a full rebuild
        // must not flood the portal. Only the last 3 days are eligible.
        $minDate = date('Y-m-d', strtotime('-3 days'));
        if ($from < $minDate) {
            $from = $minDate;
        }

        if (! self::columnExists()) {
            return 0;
        }

        $rows = $connection->query(
            'SELECT ID, EMPLOYEE_ID, SESSION_DATE, FIRST_IN, EXPECTED_MINUTES, DELTA_MINUTES'
            .' FROM b_bitrix_timeclock_session'
            ." WHERE STATUS = 'late' AND NOTIFY_SENT <> 'Y'"
            ." AND SESSION_DATE >= '".$helper->forSql($from)."'"
            ." AND SESSION_DATE <= '".$helper->forSql($to)."'"
            .' ORDER BY SESSION_DATE ASC, ID ASC'
            .' LIMIT 500'
        )->fetchAll();

        if ($rows === []) {
            return 0;
        }

        Loader::includeModule('im');
        Loader::includeModule('intranet');

        $sentIds = [];
        $sent = 0;

        foreach ($rows as $row) {
            $employee = EmployeeTable::getList([
                'select' => ['ID', 'BITRIX_USER_ID', 'CARD_HOLDER_NAME', 'DEPARTMENT_ID'],
                'filter' => ['=ID' => (int) $row['EMPLOYEE_ID']],
                'limit' => 1,
            ])->fetch();

            if (! $employee) {
                $sentIds[] = (int) $row['ID'];
                continue;
            }

            $employeeUserId = (int) ($employee['BITRIX_USER_ID'] ?? 0);
            $managers = self::managerUserIds((int) ($employee['DEPARTMENT_ID'] ?? 0));

            $late = self::lateMinutes((string) $row['FIRST_IN']);
            $message = 'Întârziere: '.$employee['CARD_HOLDER_NAME']
                .' a sosit la '.substr((string) $row['FIRST_IN'], 0, 5)
                .' pe '.date('d.m.Y', strtotime((string) $row['SESSION_DATE']))
                .($late > 0 ? ' ('.$late.' min peste ora de start)' : '').'.';

            $recipients = $managers;
            if ($employeeUserId > 0) {
                $recipients[] = $employeeUserId;
            }
            $recipients = array_values(array_unique(array_filter($recipients)));

            $delivered = false;
            foreach ($recipients as $userId) {
                if (self::notify($userId, $message, (int) $row['ID'])) {
                    $delivered = true;
                }
            }

            if ($delivered) {
                $sentIds[] = (int) $row['ID'];
                $sent++;
            }
        }

        if ($sentIds !== []) {
            $connection->queryExecute(
                "UPDATE b_bitrix_timeclock_session SET NOTIFY_SENT = 'Y'"
                .' WHERE ID IN ('.implode(',', $sentIds).')'
            );
        }

        return $sent;
    }

    private static function notify(int $userId, string $message, int $sessionId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        try {
            if (class_exists('CIMNotify')) {
                $result = \CIMNotify::Add([
                    'TO_USER_ID' => $userId,
                    'FROM_USER_ID' => 0,
                    'NOTIFY_TYPE' => defined('IM_NOTIFY_SYSTEM') ? IM_NOTIFY_SYSTEM : 4,
                    'NOTIFY_MODULE' => 'bitrix.timeclock',
                    'NOTIFY_TAG' => 'TIMECLOCK|LATE|'.$sessionId,
                    'NOTIFY_MESSAGE' => $message,
                    'NOTIFY_MESSAGE_OUT' => $message,
                ]);

                return (int) $result > 0;
            }
        } catch (\Throwable) {
        }

        return false;
    }

    /**
     * Managers of the employee's department chain: the department head and the
     * heads of all parent departments.
     *
     * @return array<int>
     */
    private static function managerUserIds(int $departmentId): array
    {
        if ($departmentId <= 0) {
            return [];
        }

        $managerIds = [];

        try {
            $connection = Application::getConnection();

            $guard = 0;
            $current = $departmentId;
            while ($current > 0 && $guard++ < 10) {
                $row = $connection->query(
                    'SELECT PARENT_SECTION_ID, UF_HEAD FROM b_intranet_department WHERE ID = '.(int) $current
                )->fetch();

                if (! $row) {
                    break;
                }

                $head = (int) ($row['UF_HEAD'] ?? 0);
                if ($head > 0) {
                    $managerIds[] = $head;
                }

                $current = (int) ($row['PARENT_SECTION_ID'] ?? 0);
            }
        } catch (\Throwable) {
        }

        return array_values(array_unique($managerIds));
    }

    private static function lateMinutes(string $firstIn): int
    {
        $start = ScheduleService::defaults()['start_time'];
        [$sh, $sm] = array_map('intval', explode(':', $start));
        [$ih, $im] = array_map('intval', explode(':', substr($firstIn, 0, 5)));

        return max(0, ($ih * 60 + $im) - ($sh * 60 + $sm));
    }

    private static function columnExists(): bool
    {
        static $exists = null;

        if ($exists !== null) {
            return $exists;
        }

        try {
            $connection = Application::getConnection();
            $connection->query('SELECT NOTIFY_SENT FROM b_bitrix_timeclock_session LIMIT 1');
            $exists = true;
        } catch (\Throwable) {
            $exists = false;
        }

        return $exists;
    }
}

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
            ." WHERE STATUS IN ('late', 'late_recovered') AND NOTIFY_SENT <> 'Y'"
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
                'select' => ['ID', 'BITRIX_USER_ID', 'CARD_HOLDER_NAME', 'DEPARTMENT_ID', 'ACS_DEPARTMENT'],
                'filter' => ['=ID' => (int) $row['EMPLOYEE_ID']],
                'limit' => 1,
            ])->fetch();

            if (! $employee) {
                $sentIds[] = (int) $row['ID'];
                continue;
            }

            $employeeUserId = (int) ($employee['BITRIX_USER_ID'] ?? 0);
            $managers = self::managerUserIdsFor($employee);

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
                if (self::notifyUser($userId, 'Întârziere', $message, 'TIMECLOCK|LATE|'.(int) $row['ID'])) {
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

    /**
     * Portal notification through the standard IM notification service (which
     * also drives mobile push) plus a live Pull event, so an open interface
     * hears about it without reloading.
     */
    public static function notifyUser(int $userId, string $title, string $message, string $tag): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $delivered = false;

        try {
            if (Loader::includeModule('im') && class_exists('\CIMNotify')) {
                $result = \CIMNotify::Add([
                    'TO_USER_ID' => $userId,
                    'FROM_USER_ID' => 0,
                    'NOTIFY_TYPE' => defined('IM_NOTIFY_SYSTEM') ? IM_NOTIFY_SYSTEM : 4,
                    'NOTIFY_MODULE' => 'bitrix.timeclock',
                    'NOTIFY_TAG' => $tag,
                    'NOTIFY_TITLE' => $title,
                    'NOTIFY_MESSAGE' => $message,
                    'NOTIFY_MESSAGE_OUT' => $message,
                ]);

                if (is_numeric($result) && (int) $result > 0) {
                    $delivered = true;
                }
                self::log('im', $userId, (is_scalar($result) ? (string) $result : gettype($result)));
            }
        } catch (\Throwable $exception) {
            self::log('im-error', $userId, $exception->getMessage());
        }

        try {
            if (Loader::includeModule('pull') && class_exists('\CPullStack')) {
                \CPullStack::AddByUser($userId, [
                    'module_id' => 'bitrix.timeclock',
                    'command' => 'timeclock_notify',
                    'params' => [
                        'title' => $title,
                        'message' => $message,
                        'tag' => $tag,
                    ],
                ]);
            }
            self::log('pull', $userId, 'sent');
        } catch (\Throwable $exception) {
            self::log('pull-error', $userId, $exception->getMessage());
        }

        return $delivered;
    }

    /**
     * Employee submitted a remote / field-visit declaration: tell the
     * department heads.
     */
    public static function remoteSubmitted(array $entry): void
    {
        if (! Settings::notifyRemote()) {
            return;
        }

        $employee = self::employee((int) ($entry['EMPLOYEE_ID'] ?? 0));
        if (! $employee) {
            return;
        }

        $entryId = (int) ($entry['ID'] ?? 0);

        $message = 'Declarație '.self::remoteType((string) ($entry['TYPE'] ?? ''))
            .': '.$employee['CARD_HOLDER_NAME']
            .' pentru '.self::formatDate((string) ($entry['REMOTE_DATE'] ?? ''))
            .'. Așteaptă confirmarea managerului.';

        // One-click decision straight from the notification: the link carries a
        // signed action bound to this manager and this declaration.
        $line = [];
        foreach (self::managerUserIdsFor($employee) as $managerId) {
            $approve = self::decisionUrl($entryId, $managerId, 'approved');
            $reject = self::decisionUrl($entryId, $managerId, 'rejected');
            if ($approve !== '' && $reject !== '') {
                $line[$managerId] = '[URL='.$approve.']Aprobă[/URL] · [URL='.$reject.']Respinge[/URL]';
            }
        }

        $managers = self::managerUserIdsFor($employee);
        self::log('remote', (int) ($entry['EMPLOYEE_ID'] ?? 0), 'managers='.implode(',', $managers));

        foreach ($managers as $managerId) {
            $text = $message.(isset($line[$managerId]) ? "\n".$line[$managerId] : '');
            self::notifyUser($managerId, 'Declarație remote', $text, 'TIMECLOCK|REMOTE|'.$entryId.'|'.$managerId);
        }
    }

    /**
     * A declaration was approved or rejected: tell the employee.
     */
    public static function remoteDecision(array $entry, string $decision): void
    {
        if (! Settings::notifyRemote()) {
            return;
        }

        $employee = self::employee((int) ($entry['EMPLOYEE_ID'] ?? 0));
        $userId = (int) ($employee['BITRIX_USER_ID'] ?? 0);
        if (! $employee || $userId <= 0) {
            return;
        }

        $message = 'Declarația '.self::remoteType((string) ($entry['TYPE'] ?? ''))
            .' pentru '.self::formatDate((string) ($entry['REMOTE_DATE'] ?? ''))
            .' a fost '.($decision === 'approved' ? 'aprobată' : 'respinsă').'.';

        self::notifyUser($userId, 'Declarație remote', $message, 'TIMECLOCK|REMOTE-DECISION|'.(int) ($entry['ID'] ?? 0).'|'.$decision);
    }

    /**
     * Sends a notification to the current user, so the delivery path can be
     * verified from Settings.
     *
     * @return array{ok:bool,report:string}
     */
    public static function test(int $userId): array
    {
        $ok = self::notifyUser(
            $userId,
            'Test TimeClock',
            'Notificare de test trimisă la '.date('d.m.Y H:i').'.',
            'TIMECLOCK|TEST|'.time()
        );

        return [
            'ok' => $ok,
            'report' => self::lastLog(),
        ];
    }

    /**
     * Delivery environment check: modules, current user's employee link and the
     * managers that would receive a declaration right now.
     *
     * @return array{ok:bool,report:string}
     */
    public static function diagnostics(int $userId): array
    {
        $lines = [];
        $lines[] = 'im='.(Loader::includeModule('im') ? 'Y' : 'N');
        $lines[] = 'pull='.(Loader::includeModule('pull') ? 'Y' : 'N');
        $lines[] = 'CIMNotify='.(class_exists('\CIMNotify') ? 'Y' : 'N');
        $lines[] = 'CPullStack='.(class_exists('\CPullStack') ? 'Y' : 'N');

        $employee = null;
        if ($userId > 0) {
            $employee = EmployeeTable::getList([
                'select' => ['ID', 'BITRIX_USER_ID', 'CARD_HOLDER_NAME', 'DEPARTMENT_ID', 'ACS_DEPARTMENT'],
                'filter' => ['=BITRIX_USER_ID' => $userId],
                'limit' => 1,
            ])->fetch() ?: null;
        }

        $lines[] = 'user='.$userId.' employee='.($employee ? (int) $employee['ID'] : 'none');
        if ($userId > 0) {
            $lines[] = 'uf_head_orm='.self::supervisorId($userId);
            $lines[] = 'uf_head_sql='.self::supervisorIdSql($userId);
        }

        if ($employee) {
            $lines[] = 'acs_department='.($employee['ACS_DEPARTMENT'] ?? '').' dept_id='.(int) ($employee['DEPARTMENT_ID'] ?? 0);
            $managers = self::managerUserIdsFor($employee);
            $lines[] = 'managers=['.implode(',', $managers).']';
        }

        $lines[] = 'base_url='.(self::baseUrl() !== '' ? self::baseUrl() : '(relative)');

        return ['ok' => true, 'report' => implode("\n", $lines)];
    }

    /**
     * Signed decision link (works from IM/mobile without extra steps).
     */
    public static function decisionUrl(int $entryId, int $userId, string $decision): string
    {
        if ($entryId <= 0 || $userId <= 0 || ! in_array($decision, ['approved', 'rejected'], true)) {
            return '';
        }

        $base = self::baseUrl();

        try {
            $signer = new \Bitrix\Main\Security\Sign\Signer;
            $signature = $signer->sign($decision.'|'.$entryId.'|'.$userId);
        } catch (\Throwable) {
            return '';
        }

        // Relative when the host cannot be determined: Bitrix resolves it
        // against the portal address.
        return $base.'/timeclock/index.php?tcp_rt='.$decision.'&id='.$entryId.'&uid='.$userId.'&sig='.urlencode($signature);
    }

    private static function baseUrl(): string
    {
        try {
            $server = Application::getInstance()->getContext()->getServer();
            $host = (string) $server->getHttpHost();
            if ($host === '') {
                return '';
            }

            return ($server->isHttps() ? 'https' : 'http').'://'.$host;
        } catch (\Throwable) {
        }

        try {
            $site = false;
            foreach (\CSite::GetList('sort', 'asc', ['ACTIVE' => 'Y']) as $row) {
                if ((string) ($row['SERVER_NAME'] ?? '') !== '') {
                    $site = $row;
                    break;
                }
            }

            if ($site) {
                $dir = rtrim((string) ($site['DIR'] ?? '/'), '/');

                return ($site['DEF'] === 'Y' && isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
                    .'://'.$site['SERVER_NAME'].$dir;
            }
        } catch (\Throwable) {
        }

        return '';
    }

    public static function lastLog(): string
    {
        $log = (string) \Bitrix\Main\Config\Option::get('bitrix.timeclock', 'NOTIFY_LOG', '');

        return $log;
    }

    private static function log(string $stage, int $userId, string $detail): void
    {
        try {
            $entry = date('H:i:s').' '.$stage.' user='.$userId.' '.substr(preg_replace('/\s+/', ' ', $detail) ?? '', 0, 160);
            $log = (string) \Bitrix\Main\Config\Option::get('bitrix.timeclock', 'NOTIFY_LOG', '');
            $lines = array_values(array_filter(explode("\n", $log)));
            $lines[] = $entry;
            $lines = array_slice($lines, -5);
            \Bitrix\Main\Config\Option::set('bitrix.timeclock', 'NOTIFY_LOG', implode("\n", $lines));
        } catch (\Throwable) {
        }
    }

    private static function employee(int $employeeId): ?array
    {
        if ($employeeId <= 0) {
            return null;
        }

        $row = EmployeeTable::getList([
            'select' => ['ID', 'BITRIX_USER_ID', 'CARD_HOLDER_NAME', 'DEPARTMENT_ID', 'ACS_DEPARTMENT'],
            'filter' => ['=ID' => $employeeId],
            'limit' => 1,
        ])->fetch();

        return $row ?: null;
    }

    private static function remoteType(string $type): string
    {
        return $type === 'field_visit' ? 'deplasare client' : 'remote';
    }

    private static function formatDate(string $date): string
    {
        $timestamp = strtotime($date);

        return $timestamp === false ? $date : date('d.m.Y', $timestamp);
    }

    /**
     * Managers to notify for an employee: heads of the Bitrix department chain
     * (from the portal user's own departments), then the ACS department, and
     * as a last resort the module's settings group, so a supervisor never
     * silently misses a declaration because the ACS department name differs
     * from the intranet one.
     *
     * @param  array<string,mixed>  $employee
     * @return array<int>
     */
    private static function managerUserIdsFor(array $employee): array
    {
        $userId = (int) ($employee['BITRIX_USER_ID'] ?? 0);

        // The authoritative "Supervisor" of a user is the UF_HEAD user field,
        // exactly what the profile shows under "Additional information".
        $managerIds = [];

        if ($userId > 0) {
            $supervisorId = self::supervisorId($userId);
            if ($supervisorId > 0) {
                $managerIds[] = $supervisorId;
                self::log('supervisor', $userId, 'uf_head='.$supervisorId);
            }
        }

        // Fallback to the intranet department head chain only when the profile
        // has no supervisor assigned. Never broadcast to administrators.
        if ($managerIds === []) {
            $departmentIds = [];
            if ((int) ($employee['DEPARTMENT_ID'] ?? 0) > 0) {
                $departmentIds[] = (int) $employee['DEPARTMENT_ID'];
            }

            if ($userId > 0) {
                try {
                    if (Loader::includeModule('intranet') && class_exists('\CIntranetUtils')) {
                        foreach ((array) \CIntranetUtils::GetUserDepartments($userId) as $departmentId) {
                            $departmentIds[] = (int) $departmentId;
                        }
                    }
                } catch (\Throwable) {
                }
            }

            $managerIds = self::headsOf($departmentIds);

            if ($managerIds === [] && trim((string) ($employee['ACS_DEPARTMENT'] ?? '')) !== '') {
                try {
                    $connection = Application::getConnection();
                    $value = $connection->queryScalar(
                        'SELECT ID FROM b_intranet_department WHERE UPPER(NAME) = UPPER(\''
                        .$connection->getSqlHelper()->forSql(trim((string) $employee['ACS_DEPARTMENT'])).'\') LIMIT 1'
                    );
                    if ($value) {
                        $managerIds = self::headsOf([(int) $value]);
                    }
                } catch (\Throwable) {
                }
            }

            self::log('dept-heads', $userId, 'managers='.implode(',', $managerIds));
        }

        return array_values(array_unique(array_filter($managerIds)));
    }

    /**
     * Direct supervisor of a portal user (profile field UF_HEAD).
     */
    private static function supervisorId(int $userId): int
    {
        try {
            $row = \Bitrix\Main\UserTable::getList([
                'select' => ['ID', 'UF_HEAD'],
                'filter' => ['=ID' => $userId],
                'limit' => 1,
            ])->fetch();

            $supervisor = (int) ($row['UF_HEAD'] ?? 0);
            if ($supervisor > 0) {
                return $supervisor;
            }
        } catch (\Throwable) {
        }

        return self::supervisorIdSql($userId);
    }

    private static function supervisorIdSql(int $userId): int
    {
        try {
            return (int) Application::getConnection()->queryScalar(
                'SELECT UF_HEAD FROM b_uts_user WHERE VALUE_ID = '.(int) $userId
            );
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Department heads, walking up the parent chain.
     *
     * @param  array<int>  $departmentIds
     * @return array<int>
     */
    private static function headsOf(array $departmentIds): array
    {
        $managerIds = [];
        $connection = Application::getConnection();

        foreach (array_values(array_unique(array_filter($departmentIds))) as $departmentId) {
            $guard = 0;
            $current = (int) $departmentId;

            while ($current > 0 && $guard++ < 10) {
                try {
                    // SELECT * because the parent column name differs between
                    // Bitrix versions (PARENT / PARENT_ID / PARENT_SECTION_ID).
                    $row = $connection->query(
                        'SELECT * FROM b_intranet_department WHERE ID = '.(int) $current
                    )->fetch();
                } catch (\Throwable) {
                    break;
                }

                if (! $row) {
                    break;
                }

                $head = (int) ($row['UF_HEAD'] ?? 0);
                if ($head > 0) {
                    $managerIds[] = $head;
                }

                $parent = (int) ($row['PARENT'] ?? ($row['PARENT_ID'] ?? ($row['PARENT_SECTION_ID'] ?? 0)));
                $current = $parent;
            }
        }

        return array_values(array_unique($managerIds));
    }

    /**
     * @return array<int>
     */
    private static function settingsGroupUsers(): array
    {
        $groupIds = [];
        $accountGroup = Settings::adminGroupId();
        if ($accountGroup > 0) {
            $groupIds[] = $accountGroup;
        }

        try {
            foreach (PermissionTable::getList(['select' => ['GROUP_ID']])->fetchAll() as $row) {
                $groupIds[] = (int) $row['GROUP_ID'];
            }
        } catch (\Throwable) {
        }

        $groupIds = array_values(array_unique(array_filter($groupIds)));
        if ($groupIds === []) {
            return [];
        }

        try {
            $connection = Application::getConnection();
            $rows = $connection->query(
                'SELECT DISTINCT USER_ID FROM b_user_group WHERE GROUP_ID IN ('.implode(',', $groupIds).')'
            )->fetchAll();
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_unique(array_map(static fn ($row) => (int) $row['USER_ID'], $rows ?: [])));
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

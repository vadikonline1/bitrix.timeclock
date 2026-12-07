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
    public static function notifyUser(int $userId, string $title, string $message, string $tag, ?array $buttons = null): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $delivered = false;

        try {
            if (Loader::includeModule('im') && class_exists('\CIMNotify')) {
                $fields = [
                    'TO_USER_ID' => $userId,
                    'FROM_USER_ID' => 0,
                    'NOTIFY_TYPE' => defined('IM_NOTIFY_SYSTEM') ? IM_NOTIFY_SYSTEM : 4,
                    'NOTIFY_MODULE' => 'bitrix.timeclock',
                    'NOTIFY_TAG' => $tag,
                    'NOTIFY_TITLE' => $title,
                    'NOTIFY_MESSAGE' => $message,
                    'NOTIFY_MESSAGE_OUT' => $message,
                ];

                // Confirmation buttons (Aprobă / Respinge) in the notification.
                if ($buttons && defined('IM_NOTIFY_CONFIRM')) {
                    $fields['NOTIFY_TYPE'] = IM_NOTIFY_CONFIRM;
                    $fields['NOTIFY_BUTTONS'] = $buttons;
                    $fields['FROM_USER_ID'] = 1;
                }

                $result = \CIMNotify::Add($fields);

                // If the confirmation notification is rejected, still deliver
                // the text (with its links) as a plain system notification.
                if ($buttons && (! is_numeric($result) || (int) $result <= 0)) {
                    $fields['NOTIFY_TYPE'] = defined('IM_NOTIFY_SYSTEM') ? IM_NOTIFY_SYSTEM : 4;
                    unset($fields['NOTIFY_BUTTONS']);
                    $result = \CIMNotify::Add($fields);
                }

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
            // Plain system notification with signed action links. Native IM
            // confirm buttons are not actionable for module notifications on
            // every portal, so we do not show dead buttons.
            self::notifyUser($managerId, 'Declarație remote', $text, 'TIMECLOCK|REMOTE|'.$entryId.'|'.$managerId);
        }
    }

    /**
     * A declaration was approved or rejected: tell the employee.
     */
    public static function remoteDecision(array $entry, string $decision): void
    {
        // Clear the pending notification even when decision mails are off.
        self::clearRemoteNotifications((int) ($entry['ID'] ?? 0));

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
     * Removes the pending-declaration notification from every supervisor once
     * the declaration has been decided.
     */
    public static function clearRemoteNotifications(int $entryId): void
    {
        $entryId = (int) $entryId;
        if ($entryId <= 0) {
            return;
        }

        try {
            if (! Loader::includeModule('im') || ! class_exists('\CIMNotify')) {
                return;
            }

            $tags = ['TIMECLOCK|REMOTE|'.$entryId];

            $entry = RemoteTable::getList(['filter' => ['=ID' => $entryId], 'limit' => 1])->fetch();
            if ($entry) {
                $employee = self::employee((int) $entry['EMPLOYEE_ID']);
                if ($employee) {
                    foreach (self::managerUserIdsFor($employee) as $managerId) {
                        $tags[] = 'TIMECLOCK|REMOTE|'.$entryId.'|'.$managerId;
                    }
                }
            }

            if (method_exists('\CIMNotify', 'DeleteByTag')) {
                foreach (array_unique($tags) as $tag) {
                    \CIMNotify::DeleteByTag($tag);
                }
            }
        } catch (\Throwable) {
        }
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
            $departmentIds = self::userDepartmentIds($userId);
        $lines[] = 'uf_department=['.implode(',', $departmentIds).']';
        foreach ($departmentIds as $departmentId) {
            $lines[] = 'dept '.$departmentId.': '.self::departmentDebug($departmentId);
        }
        }

        if ($employee) {
            $lines[] = 'acs_department='.($employee['ACS_DEPARTMENT'] ?? '').' dept_id='.(int) ($employee['DEPARTMENT_ID'] ?? 0);
            $managers = self::managerUserIdsFor($employee);
            $lines[] = 'managers=['.implode(',', $managers).']';
        }

        if ($userId > 0) {
            $lines[] = 'hr_nodes='.implode(',', self::hrNodeIds($userId));
            $lines[] = 'hr_supervisor='.implode(',', self::hrSupervisors($userId));
        }

        $lines[] = 'http_host='.(string) ($_SERVER['HTTP_HOST'] ?? '');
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
            $host = (string) ($_SERVER['HTTP_HOST'] ?? $server->getHttpHost());
            if ($host !== '') {
                $host = preg_replace('/:(443|80)$/', '', $host) ?? $host;
                $https = (($_SERVER['HTTPS'] ?? '') === 'on') || (($_SERVER['SERVER_PORT'] ?? '') === '443');

                return ($https ? 'https' : 'http').'://'.$host;
            }
        } catch (\Throwable) {
        }

        try {
            $connection = Application::getConnection();
            $row = $connection->query(
                "SELECT SERVER_NAME, DIR, DEF FROM b_lang WHERE ACTIVE = 'Y' AND SERVER_NAME <> '' ORDER BY DEF DESC, SORT ASC"
            )->fetch();

            if ($row && (string) $row['SERVER_NAME'] !== '') {
                $dir = rtrim((string) ($row['DIR'] ?? '/'), '/');
                $https = \Bitrix\Main\Context::getCurrent()->getRequest()->isHttps();

                return ($https ? 'https' : 'http').'://'.$row['SERVER_NAME'].$dir;
            }
        } catch (\Throwable) {
        }

        return '';
    }

    /**
     * IM confirmation callback: a manager pressed Aprobă/Respinge directly in
     * the notification. Registered on the im module event.
     */
    public static function onConfirmNotify(...$args): bool
    {
        self::log('confirm-args', 0, json_encode($args, JSON_UNESCAPED_UNICODE) ?: '');

        $tag = '';
        $value = '';

        foreach ($args as $arg) {
            if (is_string($arg)) {
                if ($tag === '' && str_contains($arg, 'TIMECLOCK|REMOTE|')) {
                    $tag = $arg;
                }
                if (in_array($arg, ['approved', 'rejected'], true)) {
                    $value = $arg;
                }
                continue;
            }

            if (is_array($arg)) {
                foreach (['TAG', 'NOTIFY_TAG'] as $key) {
                    if ($tag === '' && isset($arg[$key]) && str_contains((string) $arg[$key], 'TIMECLOCK|REMOTE|')) {
                        $tag = (string) $arg[$key];
                    }
                }
                foreach (['VALUE', 'BUTTON_VALUE'] as $key) {
                    if ($value === '' && isset($arg[$key]) && in_array($arg[$key], ['approved', 'rejected'], true)) {
                        $value = (string) $arg[$key];
                    }
                }
            }
        }

        if ($tag === '' || $value === '') {
            return false;
        }

        $parts = explode('|', $tag);
        $entryId = (int) ($parts[2] ?? 0);
        $managerId = (int) ($parts[3] ?? 0);
        if ($entryId <= 0 || $managerId <= 0 || $managerId !== Permissions::userId()) {
            return false;
        }

        $entry = RemoteTable::getList(['filter' => ['=ID' => $entryId], 'limit' => 1])->fetch();
        if (! $entry || $entry['STATUS'] !== 'pending' || ! Permissions::canEditEmployee((int) $entry['EMPLOYEE_ID'])) {
            return false;
        }

        $connection = Application::getConnection();
        $connection->queryExecute(
            'UPDATE b_bitrix_timeclock_remote SET STATUS = \''.$connection->getSqlHelper()->forSql($value).'\', APPROVED_BY = '.$managerId
            .', DECIDED_AT = \''.date('Y-m-d H:i:s').'\' WHERE ID = '.$entryId
        );

        try {
            (new Calculator)->recalculateRange((string) $entry['REMOTE_DATE'], (string) $entry['REMOTE_DATE'], [(int) $entry['EMPLOYEE_ID']]);
            self::remoteDecision($entry, $value);
        } catch (\Throwable) {
        }

        self::log('confirm', $managerId, 'entry='.$entryId.' '.$value);

        return true;
    }

    public static function logEvent(string $stage, string $detail): void
    {
        self::log($stage, Permissions::userId(), $detail);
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
        $managerIds = [];

        // Bitrix24 HR company structure: the user's node and its HEAD member.
        if ($userId > 0) {
            $managerIds = self::hrSupervisors($userId);
            if ($managerIds !== []) {
                self::log('hr-head', $userId, 'managers='.implode(',', $managerIds));
            }
        }

        if ($managerIds === []) {
            $supervisor = $userId > 0 ? self::supervisorId($userId) : 0;
            if ($supervisor > 0) {
                $managerIds = [$supervisor];
                self::log('supervisor', $userId, 'uf_head='.$supervisor);
            }
        }

        if ($managerIds === []) {
            $departmentIds = [];
            if ((int) ($employee['DEPARTMENT_ID'] ?? 0) > 0) {
                $departmentIds[] = (int) $employee['DEPARTMENT_ID'];
            }

            if ($userId > 0) {
                foreach (self::userDepartmentIds($userId) as $departmentId) {
                    $departmentIds[] = (int) $departmentId;
                }
            }

            $heads = self::headsOf($departmentIds);
            $managerIds = $heads !== [] ? [$heads[0]] : [];

            if ($managerIds === [] && trim((string) ($employee['ACS_DEPARTMENT'] ?? '')) !== '') {
                try {
                    $connection = Application::getConnection();
                    $value = $connection->queryScalar(
                        'SELECT ID FROM b_intranet_department WHERE UPPER(NAME) = UPPER(\''
                        .$connection->getSqlHelper()->forSql(trim((string) $employee['ACS_DEPARTMENT'])).'\') LIMIT 1'
                    );
                    if ($value) {
                        $heads = self::headsOf([(int) $value]);
                        $managerIds = $heads !== [] ? [$heads[0]] : [];
                    }
                } catch (\Throwable) {
                }
            }

            self::log('dept-heads', $userId, 'managers='.implode(',', $managerIds));
        }

        return array_values(array_unique(array_filter($managerIds)));
    }

    /**
     * Supervisors from the Bitrix24 HR company structure: nodes the user is a
     * member of, nearest HEAD (not deputy) member, walking up the parent chain.
     *
     * @return array<int>
     */
    private static function hrSupervisors(int $userId): array
    {
        $connection = Application::getConnection();

        try {
            $rows = $connection->query(
                'SELECT DISTINCT NODE_ID FROM b_hr_structure_node_member WHERE ENTITY_ID = '.(int) $userId
            )->fetchAll();
        } catch (\Throwable) {
            return [];
        }

        foreach ($rows as $row) {
            $nodeId = (int) ($row['NODE_ID'] ?? 0);
            $guard = 0;

            while ($nodeId > 0 && $guard++ < 10) {
                $head = self::hrNodeHead($nodeId, $userId);
                if ($head > 0) {
                    return [$head];
                }

                try {
                    $node = $connection->query(
                        'SELECT PARENT_ID FROM b_hr_structure_node WHERE ID = '.(int) $nodeId
                    )->fetch();
                } catch (\Throwable) {
                    break;
                }

                $nodeId = $node ? (int) ($node['PARENT_ID'] ?? 0) : 0;
            }
        }

        return [];
    }

    /**
     * HR structure nodes the user belongs to.
     *
     * @return array<int>
     */
    private static function hrNodeIds(int $userId): array
    {
        try {
            $rows = Application::getConnection()->query(
                'SELECT DISTINCT NODE_ID FROM b_hr_structure_node_member WHERE ENTITY_ID = '.(int) $userId
            )->fetchAll();
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_unique(array_map(static fn ($row) => (int) $row['NODE_ID'], $rows ?: [])));
    }

    /**
     * HEAD member (Supervisor) of one HR structure node.
     */
    private static function hrNodeHead(int $nodeId, int $excludeUserId): int
    {
        try {
            $members = Application::getConnection()->query(
                'SELECT * FROM b_hr_structure_node_member WHERE NODE_ID = '.(int) $nodeId
            )->fetchAll();
        } catch (\Throwable) {
            return 0;
        }

        foreach ($members as $member) {
            $memberUserId = (int) ($member['ENTITY_ID'] ?? 0);
            if ($memberUserId <= 0 || $memberUserId === $excludeUserId) {
                continue;
            }

            if (self::memberIsHead($member)) {
                return $memberUserId;
            }
        }

        return 0;
    }

    private static function memberIsHead(array $member): bool
    {
        $candidates = [];

        foreach (['ROLE', 'ROLE_ID', 'ROLE_NAME', 'ROLE_CODE'] as $key) {
            if (isset($member[$key])) {
                $candidates[] = (string) $member[$key];
            }
        }

        $memberId = (int) ($member['ID'] ?? 0);
        if ($memberId > 0) {
            try {
                $links = Application::getConnection()->query(
                    'SELECT * FROM b_hr_structure_node_member_role WHERE MEMBER_ID = '.(int) $memberId
                )->fetchAll();
            } catch (\Throwable) {
                $links = [];
            }

            foreach ($links as $link) {
                $roleId = (int) ($link['ROLE_ID'] ?? 0);
                if ($roleId <= 0) {
                    continue;
                }

                try {
                    $role = Application::getConnection()->query(
                        'SELECT * FROM b_hr_structure_role WHERE ID = '.(int) $roleId
                    )->fetch();
                } catch (\Throwable) {
                    $role = null;
                }

                if ($role) {
                    foreach (['NAME', 'CODE', 'XML_ID', 'TITLE'] as $key) {
                        if (isset($role[$key])) {
                            $candidates[] = (string) $role[$key];
                        }
                    }
                }
            }
        }

        foreach ($candidates as $candidate) {
            $name = strtoupper(trim($candidate));
            if ($name === '') {
                continue;
            }
            if ((str_contains($name, 'HEAD') || str_contains($name, 'SUPERVISOR')) && ! str_contains($name, 'DEPUTY')) {
                return true;
            }
        }

        return false;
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

    /**
     * Departments the user belongs to, read from the intranet user field
     * (b_uts_user.UF_DEPARTMENT), exactly what department.get reports.
     *
     * @return array<int>
     */
    private static function userDepartmentIds(int $userId): array
    {
        try {
            $raw = (string) Application::getConnection()->queryScalar(
                'SELECT UF_DEPARTMENT FROM b_uts_user WHERE VALUE_ID = '.(int) $userId
            );
        } catch (\Throwable) {
            return [];
        }

        if ($raw === '') {
            return [];
        }

        $value = @unserialize($raw, ['allowed_classes' => false]);
        if (is_array($value)) {
            $ids = $value;
        } else {
            $ids = preg_split('/[^0-9]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    private static function departmentDebug(int $departmentId): string
    {
        $parts = [];
        $connection = Application::getConnection();

        $dump = static function (string $sql, int $limit = 3) use ($connection): string {
            try {
                $rows = $connection->query($sql.' LIMIT '.$limit)->fetchAll();
                if ($rows === []) {
                    return 'empty';
                }
                $out = [];
                foreach ($rows as $row) {
                    $pair = [];
                    foreach ($row as $key => $value) {
                        if (! is_scalar($value)) {
                            continue;
                        }
                        $text = (string) $value;
                        if (strlen($text) > 40) {
                            $text = substr($text, 0, 40).'...';
                        }
                        $pair[] = $key.'='.$text;
                    }
                    $out[] = '{'.implode(',', $pair).'}';
                }

                return implode(' ', $out);
            } catch (\Throwable $exception) {
                return 'err: '.substr($exception->getMessage(), 0, 120);
            }
        };

        $parts[] = 'nodes: '.$dump('SELECT * FROM b_hr_structure_node');
        $parts[] = 'node'.$departmentId.': '.$dump('SELECT * FROM b_hr_structure_node WHERE ID = '.(int) $departmentId, 1);
        $parts[] = 'rel: '.$dump('SELECT * FROM b_hr_structure_node_relation');
        $parts[] = 'members: '.$dump('SELECT * FROM b_hr_structure_node_member');
        $parts[] = 'member_roles: '.$dump('SELECT * FROM b_hr_structure_node_member_role');
        $parts[] = 'role_dict: '.$dump('SELECT * FROM b_hr_structure_role');
        $parts[] = 'node_roles: '.$dump('SELECT * FROM b_hr_structure_node_role');

        return implode(' | ', $parts);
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
     * Department heads, walking up the parent chain. Supports both the classic
     * intranet table and the Bitrix24 HR company structure (b_hr_structure_*).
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
                $head = self::hrHead($current);
                $parent = 0;

                if ($head > 0) {
                    $managerIds[] = $head;
                }

                try {
                    $row = $connection->query(
                        'SELECT * FROM b_hr_structure_node WHERE ID = '.(int) $current
                    )->fetch();
                    if ($row) {
                        $parent = (int) ($row['PARENT_ID'] ?? 0);
                    }
                } catch (\Throwable) {
                }

                if ($parent === 0) {
                    // Legacy intranet table fallback.
                    try {
                        $row = $connection->query(
                            'SELECT * FROM b_intranet_department WHERE ID = '.(int) $current
                        )->fetch();
                        if ($row) {
                            if ($head === 0) {
                                $legacyHead = (int) ($row['UF_HEAD'] ?? 0);
                                if ($legacyHead > 0) {
                                    $managerIds[] = $legacyHead;
                                }
                            }
                            $parent = (int) ($row['PARENT'] ?? ($row['PARENT_ID'] ?? ($row['PARENT_SECTION_ID'] ?? 0)));
                        }
                    } catch (\Throwable) {
                    }
                }

                $current = $parent;
            }
        }

        return array_values(array_unique($managerIds));
    }

    /**
     * Head of a Bitrix24 HR company-structure node (Supervisor role).
     */
    private static function hrHead(int $nodeId): int
    {
        try {
            $rows = Application::getConnection()->query(
                'SELECT * FROM b_hr_structure_node_member WHERE NODE_ID = '.(int) $nodeId
            )->fetchAll();
        } catch (\Throwable) {
            return 0;
        }

        foreach ($rows as $row) {
            $role = strtoupper((string) ($row['ROLE'] ?? ''));
            if (str_contains($role, 'HEAD') && ! str_contains($role, 'DEPUTY')) {
                $userId = (int) ($row['USER_ID'] ?? 0);
                if ($userId > 0) {
                    return $userId;
                }
            }
        }

        return 0;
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

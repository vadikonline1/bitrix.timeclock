<?php

require_once $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Bitrix\Timeclock\Calculator;
use Bitrix\Timeclock\EmployeeTable;
use Bitrix\Timeclock\EventTable;
use Bitrix\Timeclock\Permissions;
use Bitrix\Timeclock\RemoteTable;
use Bitrix\Timeclock\ScheduleTable;
use Bitrix\Timeclock\SessionTable;
use Bitrix\Timeclock\Settings;

Loader::includeModule('bitrix.timeclock');

// Structural upgrade (new schedule columns). No-op once the version is stored.
try {
    \Bitrix\Timeclock\Schema::migrate();
} catch (\Throwable) {
    // Never block the public page.
}

// One-time-per-day legacy date repair (dd.mm.yyyy -> Y-m-d).
try {
    \Bitrix\Timeclock\DateRepair::runOncePerDay();
} catch (\Throwable) {
    // Never block the public page.
}

global $USER;

if (! $USER->IsAuthorized()) {
    LocalRedirect('/auth/');
    exit;
}

$messages = [];
$errors = [];

// One-click approve/reject from the IM notification (signed link).
if (isset($_GET['tcp_rt'], $_GET['id'])) {
    $rtDecision = (string) $_GET['tcp_rt'];
    $rtId = (int) $_GET['id'];
    $rtUid = (int) ($_GET['uid'] ?? Permissions::userId());

    $rtEntry = null;
    $rtReason = '';

    if (! in_array($rtDecision, ['approved', 'rejected'], true)) {
        $rtReason = 'decizie invalidă';
    } elseif ($rtUid !== Permissions::userId()) {
        $rtReason = 'link emis pentru alt utilizator';
    } else {
        $sigValid = false;
        if (! empty($_GET['sig'])) {
            try {
                $sigValid = (new \Bitrix\Main\Security\Sign\Signer)->unsign((string) $_GET['sig']) === $rtDecision.'|'.$rtId.'|'.$rtUid;
            } catch (\Throwable) {
                $sigValid = false;
            }
        }

        $rtEntry = tc_remote_entry($rtId);

        if (! $rtEntry) {
            $rtReason = 'declarația nu există';
        } elseif ($rtEntry['STATUS'] !== 'pending') {
            $rtReason = 'deja decisă ('.$rtEntry['STATUS'].')';
        } elseif (! Permissions::canEditEmployee((int) $rtEntry['EMPLOYEE_ID'])) {
            $rtReason = 'fără drept pe angajat';
        } else {
            $rtConn = \Bitrix\Main\Application::getConnection();
            $rtConn->queryExecute(
                'UPDATE b_bitrix_timeclock_remote SET STATUS = \''.$rtConn->getSqlHelper()->forSql($rtDecision).'\', APPROVED_BY = '.Permissions::userId().', DECIDED_AT = \''.date('Y-m-d H:i:s').'\' WHERE ID = '.$rtId
            );

            (new Calculator)->recalculateRange((string) $rtEntry['REMOTE_DATE'], (string) $rtEntry['REMOTE_DATE'], [(int) $rtEntry['EMPLOYEE_ID']]);

            try {
                \Bitrix\Timeclock\LateNotifier::remoteDecision($rtEntry, $rtDecision);
            } catch (\Throwable) {
            }

            \Bitrix\Timeclock\LateNotifier::logEvent('link', 'entry='.$rtId.' '.$rtDecision.' uid='.$rtUid.' sig='.($sigValid ? 'ok' : 'bad'));
            $messages[] = $rtDecision === 'approved' ? 'Declarația a fost aprobată.' : 'Declarația a fost respinsă.';
        }
    }

    if ($rtReason !== '') {
        \Bitrix\Timeclock\LateNotifier::logEvent('link-fail', 'entry='.$rtId.' '.$rtReason.' uid='.$rtUid);
        $errors[] = 'Decizia nu a putut fi aplicată: '.$rtReason.'.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ! empty($_POST['tcp_action'])) {
    if (! check_bitrix_sessid()) {
        $errors[] = 'Sesiunea a expirat. Reîncărcați pagina.';
    } else {
        $action = (string) $_POST['tcp_action'];

        try {
            switch ($action) {
                case 'remote_save':
                    $employee = Permissions::employeeForUser();
                    if (! $employee) {
                        throw new RuntimeException('Contul nu este asociat unui angajat ACS.');
                    }

                    $date = (string) ($_POST['date'] ?? '');
                    $type = (string) ($_POST['type'] ?? '');

                    if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
                        || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
                        || ! in_array($type, ['remote', 'field_visit'], true)) {
                        throw new RuntimeException('Completați o dată validă și tipul declarației.');
                    }

                    if ($date < date('Y-m-d', strtotime('-'.Settings::retentionMonths().' months')) || $date > date('Y-m-d', strtotime('+2 months'))) {
                        throw new RuntimeException('Data este în afara intervalului permis.');
                    }

                    $conn = \Bitrix\Main\Application::getConnection();
                    $dupSql = $conn->getSqlHelper();
                    $duplicate = $conn->queryScalar(
                        'SELECT ID FROM b_bitrix_timeclock_remote WHERE EMPLOYEE_ID = '.(int) $employee['ID']
                        ." AND REMOTE_DATE = '".$dupSql->forSql($date)."'"
                    );
                    if ($duplicate) {
                        throw new RuntimeException('Există deja o declarație pentru această zi. Una singură pe zi este permisă.');
                    }
                    $sql = $conn->getSqlHelper();
                    $clientName = trim((string) ($_POST['client_name'] ?? ''));
                    $comment = trim((string) ($_POST['comment'] ?? ''));

                    if ($clientName === '') {
                        throw new RuntimeException('Completați numele clientului.');
                    }

                    $remoteValues = [
                        (int) $employee['ID'],
                        $sql->forSql($date),
                        $sql->forSql($type),
                        $clientName !== '' ? $sql->forSql($clientName) : null,
                        $comment !== '' ? $sql->forSql($comment) : null,
                        'pending',
                        date('Y-m-d H:i:s'),
                    ];
                    $quoted = array_map(static fn ($value) => $value === null ? 'NULL' : "'".$value."'", $remoteValues);
                    $conn->queryExecute(
                        'INSERT INTO b_bitrix_timeclock_remote (EMPLOYEE_ID, REMOTE_DATE, TYPE, CLIENT_NAME, COMMENT, STATUS, CREATED_AT) VALUES ('
                        .implode(', ', $quoted).')'
                    );

$newId = (int) $conn->getInsertedId();
                    (new Calculator)->recalculateRange($date, $date, [(int) $employee['ID']]);
                    try {
                        \Bitrix\Timeclock\LateNotifier::remoteSubmitted([
                            'ID' => $newId,
                            'EMPLOYEE_ID' => (int) $employee['ID'],
                            'REMOTE_DATE' => $date,
                            'TYPE' => $type,
                            'CLIENT_NAME' => $clientName,
                        ]);
                    } catch (\Throwable) {
                        // Notification must never break the declaration.
                    }
                    $messages[] = 'Declarația a fost înregistrată și așteaptă confirmarea managerului.';
                    break;

                case 'remote_delete':
                    $entry = tc_remote_entry((int) ($_POST['id'] ?? 0));
                    $employee = Permissions::employeeForUser();

                    if (! $entry || ! $employee || (int) $entry['EMPLOYEE_ID'] !== (int) $employee['ID']) {
                        throw new RuntimeException('Declarația nu a fost găsită.');
                    }
                    if ($entry['STATUS'] !== 'pending') {
                        throw new RuntimeException('Doar declarațiile în așteptare pot fi șterse.');
                    }

                    \Bitrix\Main\Application::getConnection()->queryExecute('DELETE FROM b_bitrix_timeclock_remote WHERE ID = '.(int) $entry['ID']);
                    (new Calculator)->recalculateRange($entry['REMOTE_DATE'], $entry['REMOTE_DATE'], [(int) $entry['EMPLOYEE_ID']]);
                    $messages[] = 'Declarația a fost ștearsă.';
                    break;

                case 'remote_update':
                    $entry = tc_remote_entry((int) ($_POST['id'] ?? 0));
                    $employee = Permissions::employeeForUser();

                    if (! $entry || ! $employee || (int) $entry['EMPLOYEE_ID'] !== (int) $employee['ID']) {
                        throw new RuntimeException('Declarația nu a fost găsită.');
                    }
                    if ($entry['STATUS'] !== 'pending') {
                        throw new RuntimeException('Doar declarațiile în așteptare pot fi modificate.');
                    }

                    $date = (string) ($_POST['date'] ?? '');
                    $type = (string) ($_POST['type'] ?? '');

                    if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
                        || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
                        || ! in_array($type, ['remote', 'field_visit'], true)) {
                        throw new RuntimeException('Completați o dată validă și tipul declarației.');
                    }

                    $clientName = trim((string) ($_POST['client_name'] ?? ''));
                    $comment = trim((string) ($_POST['comment'] ?? ''));

                    if ($clientName === '') {
                        throw new RuntimeException('Completați numele clientului.');
                    }

                    $updateConn = \Bitrix\Main\Application::getConnection();
                    $dupSql = $updateConn->getSqlHelper();
                    $duplicate = $updateConn->queryScalar(
                        'SELECT ID FROM b_bitrix_timeclock_remote WHERE EMPLOYEE_ID = '.(int) $entry['EMPLOYEE_ID']
                        ." AND REMOTE_DATE = '".$dupSql->forSql($date)."' AND ID <> ".(int) $entry['ID'].''
                    );
                    if ($duplicate) {
                        throw new RuntimeException('Există deja o declarație pentru această zi. Una singură pe zi este permisă.');
                    }
                    $updateSql = $updateConn->getSqlHelper();
                    $updateConn->queryExecute(
                        'UPDATE b_bitrix_timeclock_remote SET'
                        ." REMOTE_DATE = '".$updateSql->forSql($date)."',"
                        ." TYPE = '".$updateSql->forSql($type)."',"
                        .' CLIENT_NAME = '.($clientName !== '' ? "'".$updateSql->forSql($clientName)."'" : 'NULL').','
                        .' COMMENT = '.($comment !== '' ? "'".$updateSql->forSql($comment)."'" : 'NULL').","
                        ." STATUS = 'pending', APPROVED_BY = NULL, DECIDED_AT = NULL"
                        .' WHERE ID = '.(int) $entry['ID']
                    );

                    (new Calculator)->recalculateRange((string) $entry['REMOTE_DATE'], (string) $entry['REMOTE_DATE'], [(int) $entry['EMPLOYEE_ID']]);
                    if ($date !== (string) $entry['REMOTE_DATE']) {
                        (new Calculator)->recalculateRange($date, $date, [(int) $entry['EMPLOYEE_ID']]);
                    }

                    try {
                        \Bitrix\Timeclock\LateNotifier::remoteSubmitted([
                            'ID' => (int) $entry['ID'],
                            'EMPLOYEE_ID' => (int) $entry['EMPLOYEE_ID'],
                            'REMOTE_DATE' => $date,
                            'TYPE' => $type,
                            'CLIENT_NAME' => $clientName,
                        ]);
                    } catch (\Throwable) {
                    }

                    $messages[] = 'Declarația a fost actualizată și trimisă spre confirmare.';
                    break;

                case 'remote_decide':
                    $entry = tc_remote_entry((int) ($_POST['id'] ?? 0));
                    if (! $entry || ! Permissions::canEditEmployee((int) $entry['EMPLOYEE_ID'])) {
                        throw new RuntimeException('Nu aveți dreptul să decideți această declarație.');
                    }

                    $decision = (string) ($_POST['decision'] ?? '');
                    if (! in_array($decision, ['approved', 'rejected'], true)) {
                        throw new RuntimeException('Decizie invalidă.');
                    }

                    $decisionConn = \Bitrix\Main\Application::getConnection();
                    $decisionConn->queryExecute(
                        'UPDATE b_bitrix_timeclock_remote SET STATUS = \''.$decisionConn->getSqlHelper()->forSql($decision).'\', APPROVED_BY = '.Permissions::userId().', DECIDED_AT = \''.date('Y-m-d H:i:s').'\' WHERE ID = '.(int) $entry['ID']
                    );

                    (new Calculator)->recalculateRange($entry['REMOTE_DATE'], $entry['REMOTE_DATE'], [(int) $entry['EMPLOYEE_ID']]);
                    try {
                        \Bitrix\Timeclock\LateNotifier::remoteDecision($entry, $decision);
                    } catch (\Throwable) {
                        // Notification must never break the decision.
                    }
                    $messages[] = $decision === 'approved' ? 'Declarația a fost aprobată.' : 'Declarația a fost respinsă.';
                    break;

                case 'schedule_delete':
                    $scheduleId = (int) ($_POST['id'] ?? 0);
                    $row = \Bitrix\Main\Application::getConnection()->query(
                        'SELECT EMPLOYEE_ID, VALID_FROM, VALID_TO FROM b_bitrix_timeclock_schedule WHERE ID = '.(int) $scheduleId
                    )->fetch();

                    if (! $row || ! Permissions::canEditEmployee((int) $row['EMPLOYEE_ID'])) {
                        throw new RuntimeException('Orarul nu a fost găsit sau nu aveți dreptul să îl ștergeți.');
                    }

                    \Bitrix\Main\Application::getConnection()->queryExecute('DELETE FROM b_bitrix_timeclock_schedule WHERE ID = '.(int) $scheduleId);

                    $from = tc_normalize_date((string) $row['VALID_FROM']);
                    $to = $row['VALID_TO'] ? tc_normalize_date((string) $row['VALID_TO']) : date('Y-m-d', strtotime('+1 year'));
                    (new Calculator)->recalculateRange($from, $to, [(int) $row['EMPLOYEE_ID']]);
                    $messages[] = 'Orarul a fost șters și pontajul recalculat.';
                    break;

                case 'schedule_save':
                    $employeeId = (int) ($_POST['employee_id'] ?? 0);
                    if (! $employeeId || ! Permissions::canEditEmployee($employeeId)) {
                        throw new RuntimeException('Nu aveți dreptul să modificați orarul acestui angajat.');
                    }

                    $workDays = array_values(array_filter(array_map('intval', (array) ($_POST['work_days'] ?? [])), static fn (int $day) => $day >= 1 && $day <= 7));
                    if ($workDays === []) {
                        $workDays = [1, 2, 3, 4, 5];
                    }

                    $validFrom = tc_normalize_date((string) ($_POST['valid_from'] ?? date('Y-m-d')));
                    $validToRaw = trim((string) ($_POST['valid_to'] ?? ''));
                    $validTo = $validToRaw !== '' ? tc_normalize_date($validToRaw) : '';

                    $conn = \Bitrix\Main\Application::getConnection();
                    $sql = $conn->getSqlHelper();

                    $columns = ['EMPLOYEE_ID', 'START_TIME', 'END_TIME', 'REQUIRED_MINUTES', 'BREAK_MINUTES', 'BREAK_PAID', 'WORK_DAYS', 'VALID_FROM', 'VALID_TO', 'CREATED_BY', 'CREATED_AT'];
                    $startTime = \Bitrix\Timeclock\ScheduleService::normalizeTime((string) ($_POST['start_time'] ?? '09:00'), '09:00');
                    $endTime = \Bitrix\Timeclock\ScheduleService::normalizeTime((string) ($_POST['end_time'] ?? '18:00'), '18:00');
                    $breakMinutes = max(0, min(240, (int) ($_POST['break_minutes'] ?? 60)));
                    $breakPaid = ! empty($_POST['break_paid']);
                    $norm = max(60, tc_span_minutes($startTime, $endTime) - ($breakPaid ? 0 : $breakMinutes));
                    $values = [
                        (int) $employeeId,
                        $sql->forSql($startTime),
                        $sql->forSql($endTime),
                        $norm,
                        $breakMinutes,
                        $breakPaid ? 'Y' : 'N',
                        $sql->forSql(implode(',', $workDays)),
                        $sql->forSql($validFrom),
                        $validTo !== '' ? $sql->forSql($validTo) : null,
                        Permissions::userId(),
                        date('Y-m-d H:i:s'),
                    ];

                    $quoted = array_map(static fn ($value) => $value === null ? 'NULL' : "'".$value."'", $values);
                    $conn->queryExecute('INSERT INTO b_bitrix_timeclock_schedule ('.implode(', ', $columns).') VALUES ('.implode(', ', $quoted).')');
                    $conn->queryExecute("UPDATE b_bitrix_timeclock_employee SET USE_CUSTOM_SCHEDULE = 'Y' WHERE ID = ".(int) $employeeId);

                    try {
                        (new Calculator)->recalculateRange($validFrom, $validTo !== '' ? $validTo : date('Y-m-d', strtotime('+1 year')), [(int) $employeeId]);
                    } catch (Throwable $recalcError) {
                        $errors[] = 'Orarul a fost salvat, dar recalcularea a raportat: '.$recalcError->getMessage();
                    }

                    $messages[] = 'Orarul a fost salvat.';
                    break;
            }
        } catch (Throwable $exception) {
            $errors[] = $exception->getMessage();
        }
    }
}

// Binary export must run before the site header is rendered.
if (isset($_GET['export'])) {
    while (ob_get_level()) {
        ob_end_clean();
    }

    $report = new \Bitrix\Timeclock\ReportService;
    $employeeId = (int) ($_GET['employee_id'] ?? 0);

    if (! $employeeId) {
        $own = Permissions::employeeForUser();
        $employeeId = $own ? (int) $own['ID'] : 0;
    }

    $exportMonth = tc_month($employeeId);

    if (! $employeeId || ! Permissions::canSeeEmployee($employeeId)) {
        http_response_code(403);
        die('Acces interzis.');
    }

    if ($_GET['export'] === 'xlsx') {
        $path = $report->xlsx($employeeId, $exportMonth);
        if ($path) {
            $report->streamFile($path, 'pontaj-'.$employeeId.'-'.$exportMonth.'.csv');
        }
        die();
    }

    if ($_GET['export'] === 'pdf') {
        $content = $report->pdf($employeeId, $exportMonth);
        if ($content !== null) {
            \Bitrix\Timeclock\ReportService::outputPdf($content, 'pontaj-'.$employeeId.'-'.$exportMonth.'.pdf');
        }
        die();
    }

    http_response_code(400);
    die('Export necunoscut.');
}

$employee = Permissions::employeeForUser();
$month = tc_month($employee ? (int) $employee['ID'] : 0);
$canTeam = Permissions::canViewAll() || Permissions::isManager();
$tab = (string) ($_GET['tab'] ?? 'my');
if ($tab === 'team' && ! $canTeam) {
    $tab = 'my';
}

$myData = null;
$teamData = null;

try {
    $myData = $employee ? tc_employee_month((int) $employee['ID'], $month) : null;
    $teamData = $canTeam ? tc_team_data($month) : null;
} catch (\Throwable $exception) {
    $errors[] = $exception->getMessage().' — '.basename($exception->getFile()).':'.$exception->getLine();

    if ($myData === null && $employee) {
        $myData = [
            'sessions' => [], 'events' => [], 'remotes' => [], 'weeks' => [],
            'summary' => ['worked' => 0, 'expected' => 0, 'delta' => 0, 'late' => 0, 'absent' => 0, 'remote' => 0, 'field' => 0, 'overtime' => 0, 'incomplete' => 0, 'days' => 0],
        ];
    }

    if ($teamData === null && $canTeam) {
        $teamData = [
            'employees' => [], 'employeeNames' => [], 'selectedId' => 0, 'selected' => null,
            'month' => null, 'schedules' => [], 'pending' => [], 'canEditSelected' => false,
        ];
    }
}

$result = [
    'TAB' => $tab,
    'VIEW' => in_array($_GET['view'] ?? '', ['table', 'calendar'], true) ? $_GET['view'] : 'table',
    'MONTH' => $month,
    'MONTH_LABEL' => tc_month_label($month),
    'PREV_MONTH' => date('Y-m', strtotime($month.'-01 -1 month')),
    'NEXT_MONTH' => date('Y-m', strtotime($month.'-01 +1 month')),
    'EMPLOYEE' => $employee,
    'CAN_TEAM' => $canTeam,
    'CAN_SETTINGS' => Permissions::canManageSettings(),
    'CAN_VIEW_ALL' => Permissions::canViewAll(),
    'CAN_APPROVE' => Permissions::canManageSettings() || Permissions::isManager(),
    'MESSAGES' => $messages,
    'ERRORS' => $errors,
    'MY' => $myData,
    'TEAM' => $teamData,
];

$APPLICATION->SetTitle('TimeClock ACSM');
$publicCss = @file_get_contents(__DIR__.'/style.css') ?: '';

require $_SERVER['DOCUMENT_ROOT'].'/bitrix/header.php';
echo '<style>'.$publicCss.'</style>';
require __DIR__.'/_view.php';
require $_SERVER['DOCUMENT_ROOT'].'/bitrix/footer.php';

function tc_recalculate_if_needed(int $employeeId, string $month): void
{
    $from = $month.'-01';
    $to = date('Y-m-t', strtotime($from));

    $eventCount = (int) EventTable::getCount([
        '=EMPLOYEE_ID' => $employeeId,
        '>=EVENT_DATE' => $from,
        '<=EVENT_DATE' => $to,
    ]);

    if ($eventCount === 0) {
        return;
    }

    $sessionCount = (int) SessionTable::getCount([
        '=EMPLOYEE_ID' => $employeeId,
        '>=SESSION_DATE' => $from,
        '<=SESSION_DATE' => $to,
    ]);

    $absentCount = (int) SessionTable::getCount([
        '=EMPLOYEE_ID' => $employeeId,
        '=STATUS' => 'absent',
        '>=SESSION_DATE' => $from,
        '<=SESSION_DATE' => $to,
    ]);

    if ($sessionCount === 0 || $absentCount === $sessionCount) {
        (new Calculator)->recalculateRange($from, $to, [$employeeId]);
    }
}

function tc_is_system_exit(array $session, array $events): bool
{
    if (empty($session['LAST_OUT'])) {
        return false;
    }

    if (substr((string) $session['LAST_OUT'], 0, 5) !== substr(Settings::autoExitTime(), 0, 5)) {
        return false;
    }

    $last = $events === [] ? null : $events[count($events) - 1];

    return $last !== null && ($last['DIRECTION'] ?? '') === 'in';
}

function tc_span_minutes(string $start, string $end, int $fallback = 540): int
{
    if (! preg_match('/^(\d{1,2}):(\d{2})/', $start, $startMatch)
        || ! preg_match('/^(\d{1,2}):(\d{2})/', $end, $endMatch)) {
        return $fallback;
    }

    $startMinutes = ((int) $startMatch[1]) * 60 + (int) $startMatch[2];
    $endMinutes = ((int) $endMatch[1]) * 60 + (int) $endMatch[2];

    if ($endMinutes <= $startMinutes) {
        $endMinutes += 24 * 60;
    }

    return max(60, min(1440, $endMinutes - $startMinutes));
}

function tc_normalize_date(string $value): string
{
    $value = trim($value);

    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $matches)) {
        return $matches[1].'-'.$matches[2].'-'.$matches[3];
    }

    if (preg_match('#^(\d{1,2})[./](\d{1,2})[./](\d{4})#', $value, $matches)) {
        return sprintf('%04d-%02d-%02d', (int) $matches[3], (int) $matches[2], (int) $matches[1]);
    }

    $timestamp = strtotime($value);

    return $timestamp === false ? date('Y-m-d') : date('Y-m-d', $timestamp);
}

function tc_month(int $employeeId = 0): string
{
    $month = (string) ($_GET['month'] ?? '');

    if (preg_match('/^\d{4}-\d{2}$/', $month)) {
        return $month;
    }

    if ($employeeId > 0) {
        $latest = SessionTable::getList([
            'select' => ['SESSION_DATE'],
            'filter' => ['=EMPLOYEE_ID' => $employeeId],
            'order' => ['SESSION_DATE' => 'DESC'],
            'limit' => 1,
        ])->fetch();

        if (! empty($latest['SESSION_DATE'])) {
            return substr(tc_normalize_date((string) $latest['SESSION_DATE']), 0, 7);
        }
    }

    return date('Y-m');
}

function tc_month_label(string $month): string
{
    $months = [1 => 'ianuarie', 2 => 'februarie', 3 => 'martie', 4 => 'aprilie', 5 => 'mai', 6 => 'iunie',
        7 => 'iulie', 8 => 'august', 9 => 'septembrie', 10 => 'octombrie', 11 => 'noiembrie', 12 => 'decembrie'];
    $time = strtotime($month.'-01');

    return $months[(int) date('n', $time)].' '.date('Y', $time);
}

function tc_remote_entry(int $id): ?array
{
    if (! $id) {
        return null;
    }

    $row = RemoteTable::getList(['filter' => ['=ID' => $id], 'limit' => 1])->fetch();

    return $row ?: null;
}

function tc_employee_month(int $employeeId, string $month): array
{
    static $recalculated = [];

    if (! isset($recalculated[$employeeId.'|'.$month])) {
        $recalculated[$employeeId.'|'.$month] = true;
        tc_recalculate_if_needed($employeeId, $month);
    }

    $from = $month.'-01';
    $to = date('Y-m-t', strtotime($from));

    $sessions = [];
    foreach (SessionTable::getList([
        'filter' => ['=EMPLOYEE_ID' => $employeeId, '>=SESSION_DATE' => $from, '<=SESSION_DATE' => $to],
    ])->fetchAll() as $row) {
        $dateKey = tc_normalize_date((string) $row['SESSION_DATE']);
        $row['SESSION_DATE'] = $dateKey;
        $sessions[$dateKey] = $row;
    }

    $events = [];
    foreach (EventTable::getList([
        'filter' => ['=EMPLOYEE_ID' => $employeeId, '>=EVENT_DATE' => $from, '<=EVENT_DATE' => $to],
        'order' => ['EVENT_TIME' => 'ASC'],
    ])->fetchAll() as $row) {
        $dateKey = tc_normalize_date((string) $row['EVENT_DATE']);
        $row['EVENT_DATE'] = $dateKey;
        $events[$dateKey][] = $row;
    }

    $remotes = [];
    foreach (RemoteTable::getList([
        'filter' => ['=EMPLOYEE_ID' => $employeeId, '>=REMOTE_DATE' => $from, '<=REMOTE_DATE' => $to],
        'order' => ['REMOTE_DATE' => 'ASC'],
    ])->fetchAll() as $row) {
        $dateKey = tc_normalize_date((string) $row['REMOTE_DATE']);
        $row['REMOTE_DATE'] = $dateKey;
        $remotes[$dateKey][] = $row;
    }

    $summary = [
        'worked' => 0, 'expected' => 0, 'delta' => 0, 'late' => 0, 'absent' => 0,
        'remote' => 0, 'field' => 0, 'overtime' => 0, 'incomplete' => 0, 'days' => 0,
    ];

    foreach ($sessions as $session) {
        $summary['worked'] += (int) $session['WORKED_MINUTES'];
        $summary['expected'] += (int) $session['EXPECTED_MINUTES'];
        $summary['delta'] += (int) $session['DELTA_MINUTES'];
        $summary['days']++;

        match ($session['STATUS']) {
            'late' => $summary['late']++,
            'absent' => $summary['absent']++,
            'remote' => $summary['remote']++,
            'field_visit' => $summary['field']++,
            'overtime' => $summary['overtime']++,
            'incomplete' => $summary['incomplete']++,
            default => null,
        };
    }

    return [
        'sessions' => $sessions,
        'events' => $events,
        'remotes' => $remotes,
        'summary' => $summary,
        'weeks' => tc_calendar_weeks($month, $sessions, $events, $remotes),
    ];
}

function tc_calendar_weeks(string $month, array $sessions, array $events, array $remotes): array
{
    $first = new DateTimeImmutable($month.'-01');
    $last = new DateTimeImmutable(date('Y-m-t', strtotime($month.'-01')));
    $cursor = $first->modify('-'.((int) $first->format('N') - 1).' days');

    $weeks = [];
    $week = [];

    while ($cursor <= $last || $week !== []) {
        $key = $cursor->format('Y-m-d');
        $week[] = [
            'date' => $key,
            'day' => (int) $cursor->format('j'),
            'in_month' => $cursor->format('Y-m') === $month,
            'session' => $sessions[$key] ?? null,
            'events' => $events[$key] ?? [],
            'remotes' => $remotes[$key] ?? [],
        ];

        if (count($week) === 7) {
            $weeks[] = $week;
            $week = [];
        }

        if ($cursor > $last && $week === []) {
            break;
        }

        $cursor = $cursor->modify('+1 day');
    }

    if ($week !== []) {
        while (count($week) < 7) {
            $week[] = ['date' => null, 'day' => null, 'in_month' => false, 'session' => null, 'events' => [], 'remotes' => []];
        }
        $weeks[] = $week;
    }

    return $weeks;
}

function tc_team_data(string $month): array
{
    $visible = Permissions::visibleEmployeeIds();
    $filter = ['=ACTIVE' => 'Y'];
    if ($visible !== null) {
        $filter['@ID'] = $visible === [] ? [-1] : $visible;
    }

    $employees = EmployeeTable::getList([
        'select' => ['ID', 'CARD_HOLDER_NAME', 'BITRIX_USER_ID', 'DEPARTMENT_ID', 'ACS_DEPARTMENT'],
        'filter' => $filter,
        'order' => ['CARD_HOLDER_NAME' => 'ASC'],
    ])->fetchAll();

    $ids = array_map('intval', array_column($employees, 'ID'));
    $selectedId = (int) ($_GET['employee_id'] ?? 0);

    if ($selectedId && ! in_array($selectedId, $ids, true)) {
        $selectedId = 0;
    }
    if (! $selectedId && $ids !== []) {
        $selectedId = $ids[0];
    }

    $pending = [];
    if ($ids !== []) {
        $pending = RemoteTable::getList([
            'filter' => [
                '@EMPLOYEE_ID' => $ids,
                '=STATUS' => 'pending',
                '>=REMOTE_DATE' => date('Y-m-d', strtotime('-'.Settings::retentionMonths().' months')),
            ],
            'order' => ['REMOTE_DATE' => 'ASC'],
            'limit' => 100,
        ])->fetchAll();
    }

    $employeeNames = [];
    foreach ($employees as $employee) {
        $employeeNames[(int) $employee['ID']] = $employee['CARD_HOLDER_NAME'];
    }

    $selected = null;
    $monthData = null;
    $schedules = [];

    foreach ($employees as $employee) {
        if ((int) $employee['ID'] === $selectedId) {
            $selected = $employee;
            break;
        }
    }

    if ($selected) {
        $monthData = tc_employee_month($selectedId, $month);
        // Plain SQL: independent of the ORM field map and of newly added columns.
        $schedules = \Bitrix\Timeclock\ScheduleService::rowsForEmployees([$selectedId])[$selectedId] ?? [];
        $schedules = array_slice($schedules, 0, 50);
    }

    return [
        'employees' => $employees,
        'employeeNames' => $employeeNames,
        'selectedId' => $selectedId,
        'selected' => $selected,
        'month' => $monthData,
        'schedules' => $schedules,
        'pending' => $pending,
        'canEditSelected' => $selectedId > 0 && Permissions::canEditEmployee($selectedId),
    ];
}

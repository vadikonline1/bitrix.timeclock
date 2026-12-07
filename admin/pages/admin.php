<?php

use Bitrix\Timeclock\Calculator;
use Bitrix\Timeclock\Cleanup;
use Bitrix\Timeclock\ImportService;
use Bitrix\Timeclock\NameMatcher;
use Bitrix\Timeclock\Permissions;
use Bitrix\Timeclock\ReportService;
use Bitrix\Timeclock\Settings;
use Bitrix\Timeclock\BatchTable;
use Bitrix\Timeclock\EmployeeTable;
use Bitrix\Timeclock\EventTable;
use Bitrix\Timeclock\PermissionTable;
use Bitrix\Timeclock\ScheduleTable;
use Bitrix\Timeclock\VacationService;
use Bitrix\Timeclock\SessionTable;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;

global $USER;

Loader::includeModule('bitrix.timeclock');

// Structural upgrade (new schedule columns). No-op once the version is stored.
try {
    \Bitrix\Timeclock\Schema::migrate();
} catch (\Throwable) {
    // Never block the admin page.
}

// One-time-per-day legacy date repair (dd.mm.yyyy -> Y-m-d). Cheap no-op once clean.
try {
    \Bitrix\Timeclock\DateRepair::runOncePerDay();
} catch (\Throwable) {
    // Never block the admin page.
}

if (! ($USER instanceof \CUser)) {
    $APPLICATION->AuthForm('Sesiune Bitrix invalidă.');
    die();
}

// Administration is limited to portal administrators and the module's own
// group (TimeClock ACSM); the module right alone is not enough.
if (! Permissions::canManageSettings()) {
    $APPLICATION->AuthForm('Nu aveți acces la administrarea TimeClock ACSM.');
    die();
}

if (Permissions::canManageSettings() && Option::get('bitrix.timeclock', 'LAST_CLEANUP', '') !== date('Y-m-d')) {
    try {
        Cleanup::deleteOldNow();
        Option::set('bitrix.timeclock', 'LAST_CLEANUP', date('Y-m-d'));
    } catch (\Throwable) {
    }
}

$APPLICATION->SetTitle('TimeClock ACSM');
$acsmAdminCss = @file_get_contents(__DIR__.'/admin.css') ?: '';

$tab = (string) ($_GET['tab'] ?? 'dashboard');
$allowedTabs = ['dashboard', 'import', 'matching', 'schedules', 'settings', 'access', 'reports'];
if (! in_array($tab, $allowedTabs, true)) {
    $tab = 'dashboard';
}
if ($tab === 'access' && ! Permissions::isAdmin()) {
    $tab = 'dashboard';
}

function acsm_h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function acsm_fmt(int $minutes): string
{
    $minutes = abs($minutes);

    return sprintf('%dh %02dm', intdiv($minutes, 60), $minutes % 60);
}

/**
 * Presence span between two HH:MM values. Overnight spans are supported.
 */
function acsm_span_minutes(string $start, string $end, int $fallback): int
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

function acsm_normalize_date(string $value): string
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

function acsm_month(): string
{
    $month = (string) ($_REQUEST['month'] ?? '');

    if (preg_match('/^\d{4}-\d{2}$/', $month)) {
        return $month;
    }

    $latest = SessionTable::getList([
        'select' => ['SESSION_DATE'],
        'order' => ['SESSION_DATE' => 'DESC'],
        'limit' => 1,
    ])->fetch();

    return ! empty($latest['SESSION_DATE']) ? substr(acsm_normalize_date((string) $latest['SESSION_DATE']), 0, 7) : date('Y-m');
}

function acsm_status_badge(string $status): string
{
    $colors = [
        'on_time' => 'green', 'late' => 'amber', 'late_recovered' => 'amber', 'early_leave' => 'orange', 'overtime' => 'blue',
        'absent' => 'red', 'incomplete' => 'gray', 'remote' => 'violet', 'field_visit' => 'teal', 'vacation' => 'pink',
    ];

    return '<span class="acsm-badge '.($colors[$status] ?? 'gray').'">'.acsm_h(\Bitrix\Timeclock\CalculationEngine::statusLabel($status)).'</span>';
}

/**
 * Difference between worked and expected time: an arrow instead of a sign,
 * green when extra time was worked, red when it is missing.
 */
function acsm_delta_html(int $minutes): string
{
    $absolute = abs($minutes);
    $label = sprintf('%dh %02dm', intdiv($absolute, 60), $absolute % 60);

    if ($minutes === 0) {
        return '0h 00m';
    }

    $color = $minutes > 0 ? '#12805c' : '#c53030';
    $arrow = $minutes > 0 ? '↑' : '↓';

    return '<span style="color:'.$color.';font-weight:600;white-space:nowrap">'.$arrow.' '.$label.'</span>';
}

function acsm_bitrix_departments(): array
{
    try {
        $connection = Application::getConnection();
        $rows = $connection->query('SELECT ID, NAME, PARENT_ID FROM b_intranet_department ORDER BY NAME')->fetchAll();
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['ID']] = $row;
        }

        return $map;
    } catch (\Throwable) {
        return [];
    }
}

function acsm_users(): array
{
    $users = [];
    $rows = \Bitrix\Main\UserTable::getList([
        'select' => ['ID', 'NAME', 'LAST_NAME', 'EMAIL', 'ACTIVE'],
        'filter' => ['=ACTIVE' => 'Y'],
        'order' => ['NAME' => 'ASC', 'LAST_NAME' => 'ASC'],
    ])->fetchAll();

    foreach ($rows as $row) {
        $name = trim($row['NAME'].' '.$row['LAST_NAME']) ?: ('#'.$row['ID']);
        $users[(int) $row['ID']] = [
            'ID' => (int) $row['ID'],
            'NAME' => $name,
            'EMAIL' => (string) $row['EMAIL'],
        ];
    }

    return $users;
}

$error = '';
$notice = '';

$isImportPost = ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_FILES['ACSM_FILE']) || ($_POST['acsm_action'] ?? '') === 'import'));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['acsm_action']) || $isImportPost)) {
    if (! check_bitrix_sessid()) {
        $error = 'Sesiunea a expirat (sessid invalid). Reîncărcați pagina și încercați din nou.';
    } else {
        $action = (string) ($_POST['acsm_action'] ?? 'import');
        $connection = Application::getConnection();

        try {
            switch ($action) {
                case 'import':
                    $file = $_FILES['ACSM_FILE'] ?? null;
                    $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
                    if (! $file || $uploadError !== UPLOAD_ERR_OK) {
                        throw new \RuntimeException('Fișierul nu a fost încărcat (cod PHP '.$uploadError.'). Selectați un fișier .xls sau .xlsx.');
                    }

                    $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
                    if (! in_array($extension, ['xls', 'xlsx'], true)) {
                        throw new \RuntimeException('Sunt acceptate doar fișiere .xls sau .xlsx.');
                    }

                    $batch = (new ImportService)->import($file['tmp_name'], (string) $file['name'], Permissions::userId(), ! empty($_POST['replace_existing']));
                    $_SESSION['ACSM_IMPORT_RESULT'] = $batch;
                    LocalRedirect($APPLICATION->GetCurPage().'?tab=import&ok=import&lang='.LANGUAGE_ID);
                    break;

                case 'import_delete':
                    (new ImportService)->deleteBatch((int) ($_POST['batch_id'] ?? 0));
                    LocalRedirect($APPLICATION->GetCurPage().'?tab=import&ok=deleted&lang='.LANGUAGE_ID);
                    break;

                case 'match':
                    $employeeId = (int) ($_POST['employee_id'] ?? 0);
                    $userId = (int) ($_POST['user_id'] ?? 0);
                    if (! $employeeId || ! $userId) {
                        throw new \RuntimeException('Alegeți angajatul și utilizatorul.');
                    }
                    EmployeeTable::update($employeeId, ['BITRIX_USER_ID' => $userId]);
                    LocalRedirect($APPLICATION->GetCurPage().'?tab=matching&ok=matched&lang='.LANGUAGE_ID);
                    break;

                case 'match_unlink':
                    EmployeeTable::update((int) ($_POST['employee_id'] ?? 0), ['BITRIX_USER_ID' => null]);
                    LocalRedirect($APPLICATION->GetCurPage().'?tab=matching&ok=unlinked&lang='.LANGUAGE_ID);
                    break;

                case 'custom_schedule_toggle':
                    $targetEmployee = (int) ($_POST['employee_id'] ?? 0);
                    if ($targetEmployee) {
                        EmployeeTable::update($targetEmployee, [
                            'USE_CUSTOM_SCHEDULE' => ! empty($_POST['enable']) ? 'Y' : 'N',
                        ]);
                    }
                    LocalRedirect(
                        $APPLICATION->GetCurPage().'?tab='.((string) ($_POST['return_tab'] ?? 'matching'))
                        .'&ok=schedule_flag&lang='.LANGUAGE_ID
                    );
                    break;

                case 'match_auto':
                    $matcher = new NameMatcher;
                    $users = array_values(acsm_users());
                    $validUserIds = array_map(static fn (array $user) => (int) $user['ID'], $users);

                    // Repair links to users that no longer exist (prevents null user lookups).
                    foreach (EmployeeTable::getList(['select' => ['ID', 'BITRIX_USER_ID']])->fetchAll() as $row) {
                        if (! empty($row['BITRIX_USER_ID']) && ! in_array((int) $row['BITRIX_USER_ID'], $validUserIds, true)) {
                            EmployeeTable::update((int) $row['ID'], ['BITRIX_USER_ID' => null]);
                        }
                    }

                    $linked = array_map('intval', array_column(EmployeeTable::getList([
                        'select' => ['BITRIX_USER_ID'],
                        'filter' => ['!BITRIX_USER_ID' => false],
                    ])->fetchAll(), 'BITRIX_USER_ID'));
                    $count = 0;

                    $unmatched = array_values(array_filter(EmployeeTable::getList([
                        'select' => ['ID', 'CARD_HOLDER_NAME', 'BITRIX_USER_ID'],
                        'filter' => ['=ACTIVE' => 'Y'],
                    ])->fetchAll(), static fn (array $row) => empty($row['BITRIX_USER_ID'])));

                    foreach ($unmatched as $employee) {
                        $suggestions = $matcher->suggestions((string) $employee['CARD_HOLDER_NAME'], $users, 2);
                        if ($suggestions === []) {
                            continue;
                        }
                        $best = $suggestions[0];
                        $second = $suggestions[1]['score'] ?? 0;
                        $isExact = (int) $best['score'] === 100;
                        if (($isExact || ($best['score'] >= 92 && ($best['score'] - $second) >= 5)) && ! in_array((int) $best['user']['ID'], $linked, true)) {
                            EmployeeTable::update((int) $employee['ID'], ['BITRIX_USER_ID' => (int) $best['user']['ID']]);
                            $linked[] = (int) $best['user']['ID'];
                            $count++;
                        }
                    }

                    LocalRedirect($APPLICATION->GetCurPage().'?tab=matching&ok=auto&n='.$count.'&lang='.LANGUAGE_ID);
                    break;

                case 'settings':
                    $calcSnapshot = [Settings::startTime(), Settings::endTime(), Settings::breakMinutes(), Settings::breakPaid(), Settings::requiredMinutes(), Settings::toleranceMinutes(), Settings::pauseThresholdMinutes(), Settings::deductRecordedPauses(), Settings::workDays()];
                    $workDays = array_map('intval', (array) ($_POST['work_days'] ?? []));
                    $workDays = array_values(array_filter($workDays, static fn (int $day) => $day >= 1 && $day <= 7));
                    if ($workDays === []) {
                        $workDays = [1, 2, 3, 4, 5];
                    }

                    $defaultStart = \Bitrix\Timeclock\ScheduleService::normalizeTime((string) ($_POST['start_time'] ?? '09:00'), '09:00');
                    $defaultEnd = \Bitrix\Timeclock\ScheduleService::normalizeTime((string) ($_POST['end_time'] ?? '18:00'), '18:00');
                    $defaultBreak = max(0, min(240, (int) ($_POST['break_minutes'] ?? 60)));
                    $defaultPaid = ! empty($_POST['break_paid']);
                    $defaultSpan = acsm_span_minutes($defaultStart, $defaultEnd, 540);
                    // A 0-minute break means "8h standard day", not the whole span.
                    $autoNorm = $defaultBreak === 0
                        ? min($defaultSpan, \Bitrix\Timeclock\ScheduleService::DEFAULT_REQUIRED)
                        : max(60, $defaultSpan - ($defaultPaid ? 0 : $defaultBreak));
                    $overrideNorm = trim((string) ($_POST['required_minutes'] ?? ''));

                    Settings::save([
                        'DEFAULT_START_TIME' => $defaultStart,
                        'DEFAULT_END_TIME' => $defaultEnd,
                        'REQUIRED_MINUTES' => $overrideNorm !== '' ? max(60, min(1440, (int) $overrideNorm)) : $autoNorm,
                        'BREAK_PAID' => $defaultPaid ? 'Y' : 'N',
                        'BREAK_MINUTES' => $defaultBreak,
                        'TOLERANCE_MINUTES' => max(0, min(120, (int) ($_POST['tolerance_minutes'] ?? 10))),
                        'PAUSE_THRESHOLD_MINUTES' => max(0, min(240, (int) ($_POST['pause_threshold_minutes'] ?? 30))),
                        'WORK_DAYS' => implode(',', $workDays),
                        'ENTRY_DOOR_IDS' => implode(',', array_values(array_unique(array_filter(array_map('intval', preg_split('/[^0-9]+/', (string) ($_POST['entry_door_ids'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: []))))),
                        'EXIT_DOOR_IDS' => implode(',', array_values(array_unique(array_filter(array_map('intval', preg_split('/[^0-9]+/', (string) ($_POST['exit_door_ids'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: []))))),
                        'AUTO_EXIT_ENABLED' => ! empty($_POST['auto_exit_enabled']) ? 'Y' : 'N',
                        'AUTO_EXIT_TIME' => (string) ($_POST['auto_exit_time'] ?? '19:00'),
                        'VACATION_IBLOCK_ID' => max(0, (int) ($_POST['vacation_iblock_id'] ?? 0)),
                        'VACATION_USER_PROPERTY' => trim((string) ($_POST['vacation_user_property'] ?? '')),
                        'VACATION_FROM_PROPERTY' => trim((string) ($_POST['vacation_from_property'] ?? '')),
                        'VACATION_TO_PROPERTY' => trim((string) ($_POST['vacation_to_property'] ?? '')),
                        'RETENTION_MONTHS' => max(1, (int) ($_POST['retention_months'] ?? 12)),
                        'NOTIFY_LATE' => ! empty($_POST['notify_late']) ? 'Y' : 'N',
                        'NOTIFY_REMOTE' => ! empty($_POST['notify_remote']) ? 'Y' : 'N',
                        'DEDUCT_RECORDED_PAUSES' => ! empty($_POST['deduct_recorded_pauses']) ? 'Y' : 'N',
                    ]);

                    if (! empty($_POST['notify_late'])) {
                        try {
                            \Bitrix\Timeclock\LateNotifier::run(date('Y-m-d'), date('Y-m-d'));
                        } catch (\Throwable) {
                        }
                    }

                    if (! empty($_POST['notify_diag'])) {
                        try {
                            $diag = \Bitrix\Timeclock\LateNotifier::diagnostics((int) $USER->GetID());
                            $_SESSION['ACSM_NOTIFY_TEST'] = $diag['report'];
                        } catch (\Throwable $diagException) {
                            $_SESSION['ACSM_NOTIFY_TEST'] = 'Eroare: '.$diagException->getMessage();
                        }
                    }

                    if (! empty($_POST['notify_test'])) {
                        try {
                            $testResult = \Bitrix\Timeclock\LateNotifier::test((int) $USER->GetID());
                            $_SESSION['ACSM_NOTIFY_TEST'] = ($testResult['ok'] ? 'Livrat' : 'NELIVRAT').' — '.$testResult['report'];
                        } catch (\Throwable $notifyException) {
                            $_SESSION['ACSM_NOTIFY_TEST'] = 'Eroare: '.$notifyException->getMessage();
                        }
                    }

                    $calcNow = [Settings::startTime(), Settings::endTime(), Settings::breakMinutes(), Settings::breakPaid(), Settings::requiredMinutes(), Settings::toleranceMinutes(), Settings::pauseThresholdMinutes(), Settings::deductRecordedPauses(), Settings::workDays()];
                    if ($calcNow !== $calcSnapshot) {
                        Settings::save(['NEEDS_RECALC' => 'Y']);
                    }

                    if (! empty($_POST['recalculate'])) {
                        $from = EventTable::getList(['select' => ['EVENT_DATE'], 'order' => ['EVENT_DATE' => 'ASC'], 'limit' => 1])->fetch();
                        $fromDate = acsm_normalize_date((string) ($from['EVENT_DATE'] ?? date('Y-m-d')));
                        try {
                            (new Calculator)->recalculateRange($fromDate, date('Y-m-d'));
                        } catch (\Throwable $recalcError) {
                            $_SESSION['ACSM_RECALC_ERROR'] = $recalcError->getMessage();
                        }
                    }

                    LocalRedirect($APPLICATION->GetCurPage().'?tab=settings&ok=settings&lang='.LANGUAGE_ID);
                    break;

                case 'permissions':
                    if (! Permissions::isAdmin()) {
                        throw new \RuntimeException('Doar administratorii pot modifica drepturile.');
                    }

                    $access = (array) ($_POST['access'] ?? []);
                    foreach ($access as $groupId => $level) {
                        $groupId = (int) $groupId;
                        $level = in_array($level, ['settings', 'viewer'], true) ? $level : '';

                        $existing = PermissionTable::getList([
                            'filter' => ['=GROUP_ID' => $groupId],
                            'limit' => 1,
                        ])->fetch();

                        if ($level === '') {
                            if ($existing) {
                                PermissionTable::delete((int) $existing['ID']);
                            }
                        } elseif ($existing) {
                            PermissionTable::update((int) $existing['ID'], ['ACCESS_LEVEL' => $level]);
                        } else {
                            PermissionTable::add(['GROUP_ID' => $groupId, 'ACCESS_LEVEL' => $level]);
                        }
                    }

                    LocalRedirect($APPLICATION->GetCurPage().'?tab=access&ok=permissions&lang='.LANGUAGE_ID);
                    break;

                case 'department_map':
                    $map = (array) ($_POST['map'] ?? []);
                    foreach ($map as $acsDepartment => $bitrixDepartmentId) {
                        $bitrixDepartmentId = (int) $bitrixDepartmentId;
                        $connection->queryExecute(
                            'UPDATE b_bitrix_timeclock_employee SET DEPARTMENT_ID = '.($bitrixDepartmentId ?: 'NULL')
                            .' WHERE ACS_DEPARTMENT = \''.$connection->getSqlHelper()->forSql((string) $acsDepartment).'\''
                        );
                    }
                    LocalRedirect($APPLICATION->GetCurPage().'?tab=departments&ok=mapped&lang='.LANGUAGE_ID);
                    break;

                case 'schedule':
                    $employeeId = (int) ($_POST['employee_id'] ?? 0);
                    if (! $employeeId) {
                        throw new \RuntimeException('Alegeți angajatul pentru care se salvează orarul.');
                    }

                    // Schedules are always per-employee: no department-wide writes, ever.
                    $departmentId = 0;

                    $workDays = array_values(array_filter(array_map('intval', (array) ($_POST['work_days'] ?? [])), static fn (int $day) => $day >= 1 && $day <= 7));
                    if ($workDays === []) {
                        $workDays = [1, 2, 3, 4, 5];
                    }

                    $validFrom = acsm_normalize_date((string) ($_POST['valid_from'] ?? date('Y-m-d')));
                    $validToRaw = trim((string) ($_POST['valid_to'] ?? ''));
                    $validTo = $validToRaw !== '' ? acsm_normalize_date($validToRaw) : '';

                    $globalConn = Application::getConnection();
                    $globalSql = $globalConn->getSqlHelper();

                    $startTime = \Bitrix\Timeclock\ScheduleService::normalizeTime((string) ($_POST['start_time'] ?? '09:00'), '09:00');
                    $endTime = \Bitrix\Timeclock\ScheduleService::normalizeTime((string) ($_POST['end_time'] ?? '18:00'), '18:00');
                    $breakMinutes = max(0, min(240, (int) ($_POST['break_minutes'] ?? 60)));
                    $breakPaid = ! empty($_POST['break_paid']);
                    $span = acsm_span_minutes($startTime, $endTime, 540);
                    $autoNorm = $breakMinutes === 0
                        ? min($span, \Bitrix\Timeclock\ScheduleService::DEFAULT_REQUIRED)
                        : max(60, $span - ($breakPaid ? 0 : $breakMinutes));
                    $overrideNorm = trim((string) ($_POST['required_minutes'] ?? ''));
                    $requiredMinutes = $overrideNorm !== ''
                        ? max(60, min(1440, (int) $overrideNorm))
                        : $autoNorm;

                    $globalValues = [
                        $employeeId ?: null,
                        $departmentId ?: null,
                        $globalSql->forSql($startTime),
                        $globalSql->forSql($endTime),
                        $requiredMinutes,
                        $breakMinutes,
                        $breakPaid ? 'Y' : 'N',
                        $globalSql->forSql(implode(',', $workDays)),
                        $globalSql->forSql($validFrom),
                        $validTo !== '' ? $globalSql->forSql($validTo) : null,
                        Permissions::userId(),
                        date('Y-m-d H:i:s'),
                    ];

                    $globalQuoted = array_map(static fn ($value) => $value === null ? 'NULL' : "'".$value."'", $globalValues);
                    $globalConn->queryExecute(
                        'INSERT INTO b_bitrix_timeclock_schedule (EMPLOYEE_ID, DEPARTMENT_ID, START_TIME, END_TIME, REQUIRED_MINUTES, BREAK_MINUTES, BREAK_PAID, WORK_DAYS, VALID_FROM, VALID_TO, CREATED_BY, CREATED_AT) VALUES ('
                        .implode(', ', $globalQuoted).')'
                    );
                    // Saving a personal schedule activates it for that employee.
                    $globalConn->queryExecute(
                        "UPDATE b_bitrix_timeclock_employee SET USE_CUSTOM_SCHEDULE = 'Y' WHERE ID = ".(int) $employeeId
                    );

try {
                        (new Calculator)->recalculateRange(
                            $validFrom,
                            $validTo !== '' ? $validTo : date('Y-m-d', strtotime('+1 year')),
                            [(int) $employeeId]
                        );
                    } catch (\Throwable $recalcError) {
                        // Schedule is saved; a recalculation problem must never
                        // break the page or look like data loss.
                        $_SESSION['ACSM_RECALC_ERROR'] = $recalcError->getMessage();
                    }
                    LocalRedirect($APPLICATION->GetCurPage().'?tab=schedules&ok=schedule&lang='.LANGUAGE_ID);
                    break;

                case 'date_repair':
                    $repaired = \Bitrix\Timeclock\DateRepair::run();
                    $repairedTotal = array_sum($repaired);
                    $_SESSION['ACSM_DATE_REPAIR'] = $repairedTotal;
                    LocalRedirect($APPLICATION->GetCurPage().'?tab=settings&ok=date_repair&n='.$repairedTotal.'&lang='.LANGUAGE_ID);
                    break;

                case 'cleanup':
                    $cleanup = Cleanup::deleteOldNow();
                    LocalRedirect($APPLICATION->GetCurPage().'?tab=settings&ok=cleanup&n='.(int) $cleanup['events'].'&lang='.LANGUAGE_ID);
                    break;

                case 'recalculate':
                    Settings::save(['NEEDS_RECALC' => 'N']);
                    \Bitrix\Timeclock\DateRepair::run();
                    // Explicit global rebuild: drop phantom future sessions only.
                    $connection->queryExecute(
                        "DELETE FROM b_bitrix_timeclock_session WHERE SESSION_DATE > '".date('Y-m-d')."'"
                    );
                    $from = EventTable::getList(['select' => ['EVENT_DATE'], 'order' => ['EVENT_DATE' => 'ASC'], 'limit' => 1])->fetch();
                    if (empty($from['EVENT_DATE'])) {
                        $messages[] = 'Nu există evenimente importate — nu se poate recalcula pontajul.';
                        LocalRedirect($APPLICATION->GetCurPage().'?tab=dashboard&lang='.LANGUAGE_ID);
                    }
                    try {
                        $recalcFrom = acsm_normalize_date((string) ($from['EVENT_DATE'] ?? date('Y-m-d')));
                        (new Calculator)->recalculateRange($recalcFrom, date('Y-m-d'));
                        \Bitrix\Timeclock\LateNotifier::run($recalcFrom, date('Y-m-d'));
                    } catch (\Throwable $recalcError) {
                        $messages[] = 'Recalculare parțială: '.$recalcError->getMessage();
                    }
                    LocalRedirect($APPLICATION->GetCurPage().'?tab='.$tab.'&ok=recalculated&lang='.LANGUAGE_ID);
                    break;
            }
        } catch (\Throwable $exception) {
            $error = $exception->getMessage();

            if (($action ?? '') === 'import' && ImportService::$lastBatchId) {
                BatchTable::update(ImportService::$lastBatchId, [
                    'ROWS_FAILED' => 1,
                    'ERRORS' => json_encode([$exception->getMessage(), 'File: '.$exception->getFile().':'.$exception->getLine()], JSON_UNESCAPED_UNICODE),
                ]);
            }
        }
    }
}

// Export endpoints (must run before any HTML output).
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['export'])) {
    $reports = new ReportService;
    $month = acsm_month();

    if ($_GET['export'] === 'team_xlsx') {
        $path = $reports->teamXlsx($month);
        if ($path) {
            $reports->streamFile($path, 'pontaj-echipa-'.$month.'.csv');
        }
        die();
    }

    $employeeId = (int) ($_GET['employee_id'] ?? 0);
    if ($employeeId) {
        if ($_GET['export'] === 'xlsx') {
            $path = $reports->xlsx($employeeId, $month);
            if ($path) {
                $reports->streamFile($path, 'pontaj-'.$employeeId.'-'.$month.'.csv');
            }
        } elseif ($_GET['export'] === 'pdf') {
            $content = $reports->pdf($employeeId, $month);
            if ($content !== null) {
                ReportService::outputPdf($content, 'pontaj-'.$employeeId.'-'.$month.'.pdf');
            }
        }
    }
    die();
}

$ok = (string) ($_GET['ok'] ?? '');
$noticeMessages = [
    'import' => 'Importul a fost finalizat.',
    'deleted' => 'Importul a fost șters, iar pontajul a fost recalculat.',
    'matched' => 'Asocierea a fost salvată.',
    'unlinked' => 'Asocierea a fost eliminată.',
    'settings' => 'Setările au fost salvate.',
    'permissions' => 'Drepturile au fost salvate.',
    'mapped' => 'Maparea departamentelor a fost salvată.',
    'schedule' => 'Orarul a fost salvat.',
    'recalculated' => 'Pontajul a fost recalculat.',
    'auto' => 'Potrivire automată finalizată: '.((int) ($_GET['n'] ?? 0)).' angajați asociați.',
    'cleanup' => 'Curățare finalizată: '.((int) ($_GET['n'] ?? 0)).' evenimente vechi șterse.',
    'date_repair' => 'Date reparate: '.((int) ($_GET['n'] ?? 0)).' înregistrări convertite în format Y-m-d.',
];
$notice = $noticeMessages[$ok] ?? '';

if ($ok === 'import' && ! empty($_SESSION['ACSM_IMPORT_RESULT'])) {
    $batch = $_SESSION['ACSM_IMPORT_RESULT'];
    $notice .= ' Evenimente noi: '.(int) $batch['ROWS_IMPORTED'].', duplicate: '.(int) $batch['ROWS_SKIPPED'].', erori: '.(int) $batch['ROWS_FAILED'].'.';

    if (! empty($batch['DUPLICATE_EXAMPLES'])) {
        $notice .= ' Duplicatele sunt scanări identice (același angajat, aceeași zi, aceeași oră, aceeași ușă și direcție) — de obicei cartela citită de două ori sau o suprapunere cu un import anterior. Exemple: '
            .implode('; ', array_map('strval', $batch['DUPLICATE_EXAMPLES'])).'.';
    }
    unset($_SESSION['ACSM_IMPORT_RESULT']);
}

$tabs = [
    'dashboard' => 'Panou',
    'import' => 'Import ACS',
    'matching' => 'Potrivire angajați',
    'schedules' => 'Orare',
    'settings' => 'Setări',
    'access' => 'Acces pe grupuri',
    'reports' => 'Rapoarte',
];

require_once $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_admin_after.php';

if ($error !== '') {
    CAdminMessage::ShowMessage(['MESSAGE' => $error, 'TYPE' => 'ERROR']);
}
if ($notice !== '') {
    CAdminMessage::ShowMessage(['MESSAGE' => $notice, 'TYPE' => 'OK']);
}
if (Settings::get('NEEDS_RECALC', 'N') === 'Y') {
    CAdminMessage::ShowMessage([
        'MESSAGE' => 'Formula de calcul a fost actualizată (program, pauză, normă). '
            .'Pontajul existent păstrează cifrele vechi până la recalculare: '
            .'Setări → „Recalculează tot pontajul”.',
        'TYPE' => 'ERROR',
    ]);
}
?>
<style><?= $acsmAdminCss ?></style>
<div class="acsm-wrap">
    <div class="acsm-tabs">
        <?php foreach ($tabs as $key => $label): ?>
            <?php if ($key === 'access' && ! Permissions::isAdmin()) { continue; } ?>
            <a href="<?= acsm_h($APPLICATION->GetCurPage()) ?>?tab=<?= acsm_h($key) ?>&lang=<?= LANGUAGE_ID ?>" class="<?= $tab === $key ? 'active' : '' ?>"><?= acsm_h($label) ?></a>
        <?php endforeach; ?>
    </div>
<?php if ($tab === 'dashboard'): ?>
    <?php
    $employees = EmployeeTable::getList(['select' => ['ID', 'BITRIX_USER_ID', 'ACTIVE']])->fetchAll();
    $employeeCount = count($employees);
    $matched = count(array_filter($employees, static fn (array $row) => ! empty($row['BITRIX_USER_ID'])));
    $unmatched = $employeeCount - $matched;
    $eventCount = EventTable::getCount();
    $sessionTotal = SessionTable::getCount();
    $sessionCount = SessionTable::getCount([
        '>=SESSION_DATE' => date('Y-m-01'),
        '<=SESSION_DATE' => date('Y-m-t'),
    ]);
    $lastBatches = BatchTable::getList(['order' => ['ID' => 'DESC'], 'limit' => 5])->fetchAll();
    ?>
    <div class="acsm-grid-4">
        <div class="acsm-stat"><div class="lbl">Angajați ACS</div><div class="val"><?= $employeeCount ?></div><div class="acsm-muted"><?= $matched ?> asociați</div></div>
        <div class="acsm-stat <?= $unmatched > 0 ? 'bad' : 'good' ?>"><div class="lbl">Nepotriviți</div><div class="val"><?= $unmatched ?></div><div class="acsm-muted">necesită potrivire</div></div>
        <div class="acsm-stat"><div class="lbl">Evenimente ACS</div><div class="val"><?= number_format($eventCount, 0, ',', '.') ?></div></div>
        <div class="acsm-stat"><div class="lbl">Sesiuni calculate</div><div class="val"><?= number_format($sessionTotal, 0, ',', '.') ?></div><div class="acsm-muted">luna curentă: <?= $sessionCount ?></div></div>
    </div>

    <?php if ($eventCount > 0 && $sessionTotal === 0): ?>
        <div class="acsm-card" style="margin-top:16px;border-color:#f3c9c9;background:#fff8f8;">
            <h2 style="color:#c53030;">Evenimentele există, dar pontajul nu a fost calculat</h2>
            <p style="font-size:13px;">Au fost importate <?= number_format($eventCount, 0, ',', '.') ?> evenimente, dar tabela de sesiuni este goală. Apasă butonul pentru a recalcula pontajul din evenimentele existente.</p>
            <form method="post">
                <?= bitrix_sessid_post() ?>
                <input type="hidden" name="acsm_action" value="recalculate">
                <button class="acsm-btn primary" type="submit">Recalculează pontajul acum</button>
            </form>
        </div>
    <?php endif; ?>

    <div class="acsm-grid" style="margin-top:16px;">
        <div class="acsm-card">
            <h2>Ultimele importuri</h2>
            <?php if ($lastBatches === []): ?>
                <div class="acsm-empty">Nu există importuri.</div>
            <?php else: ?>
                <table class="acsm-table">
                    <thead><tr><th>Fișier</th><th>Perioadă</th><th class="num">Noi</th><th class="num">Erori</th></tr></thead>
                    <tbody>
                    <?php foreach ($lastBatches as $batch): ?>
                        <?php
                        $periodFrom = (string) ($batch['PERIOD_FROM'] ?? '');
                        $periodTo = (string) ($batch['PERIOD_TO'] ?? '');
                        if ($periodFrom === '') {
                            [$periodFrom, $periodTo] = ImportService::periodFromFileName((string) $batch['FILE_NAME']);
                        }
                        ?>
                        <tr>
                            <td><?= acsm_h($batch['FILE_NAME']) ?></td>
                            <td><?= acsm_h((string) $periodFrom) ?> – <?= acsm_h((string) $periodTo) ?></td>
                            <td class="num"><?= (int) $batch['ROWS_IMPORTED'] ?></td>
                            <td class="num"><?= (int) $batch['ROWS_FAILED'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <div class="acsm-card">
            <h2>Pași rapizi</h2>
            <ol style="margin:0;padding-left:18px;font-size:13px;line-height:1.7;">
                <li><a href="<?= acsm_h($APPLICATION->GetCurPage()) ?>?tab=import&lang=<?= LANGUAGE_ID ?>">Importați exportul ACS (.xls / .xlsx)</a></li>
                <li><a href="<?= acsm_h($APPLICATION->GetCurPage()) ?>?tab=matching&lang=<?= LANGUAGE_ID ?>">Asociați numele ACS cu utilizatorii portalului</a></li>
                <li><a href="<?= acsm_h($APPLICATION->GetCurPage()) ?>?tab=schedules&lang=<?= LANGUAGE_ID ?>">Configurați orarele</a></li>
                <li>Adăugați un link către <b>/timeclock/</b> în meniul public</li>
            </ol>
        </div>
    </div>

<?php elseif ($tab === 'import'): ?>
    <?php if ($_SERVER['REQUEST_METHOD'] === 'POST'): ?>
        <div class="acsm-notice">
            <b>Diagnostic upload:</b>
            action=<?= acsm_h((string) ($_POST['acsm_action'] ?? 'LIPSĂ')) ?>;
            fișier=<?= acsm_h((string) ($_FILES['ACSM_FILE']['name'] ?? 'LIPSĂ')) ?>;
            mărime=<?= (int) ($_FILES['ACSM_FILE']['size'] ?? 0) ?> bytes;
            eroare PHP=<?= (int) ($_FILES['ACSM_FILE']['error'] ?? UPLOAD_ERR_NO_FILE) ?>;
            sessid=<?= check_bitrix_sessid() ? 'OK' : 'INVALID' ?>;
            limit=<?= acsm_h((string) ini_get('upload_max_filesize')) ?> / <?= acsm_h((string) ini_get('post_max_size')) ?>
        </div>
    <?php endif; ?>
    <div class="acsm-grid">
        <div class="acsm-card">
            <h2>Încarcă export ACS</h2>
            <form method="post" action="<?= acsm_h($APPLICATION->GetCurPage()) ?>?tab=import&lang=<?= LANGUAGE_ID ?>" enctype="multipart/form-data" class="acsm-form">
                <?= bitrix_sessid_post() ?>
                <input type="hidden" name="acsm_action" value="import">
                <div class="field">
                    <label for="ACSM_FILE">Fișier .xls / .xlsx</label>
                    <input type="file" id="ACSM_FILE" name="ACSM_FILE" accept=".xls,.xlsx" required>
                </div>
                <label class="checkbox" style="margin-bottom:8px;"><input type="checkbox" name="replace_existing" value="1"> Înlocuiește datele existente pentru perioada importată</label>
                <button class="acsm-btn primary" type="submit">Importă fișierul</button>
            </form>
            <div class="acsm-notice">
                Acceptă ambele exporturi ACS: „All cardholders passes” și „Журнал событий входа-выхода” (cu coloanele приход/уход). Importul este idempotent: evenimentele identice (angajat, dată, oră, ușă, direcție) sunt ignorate.
                Celulele combinate (dată, departament, nume) sunt reconstructe automat, iar pontajul perioadei este recalculat după import.
            </div>
        </div>
        <div class="acsm-card">
            <h2>Reguli de interpretare</h2>
            <table class="acsm-table">
                <tr><td>Intrare</td><td><b>inside / in</b></td></tr>
                <tr><td>Ieșire</td><td><b>outside / out</b></td></tr>
                <tr><td>Prezență</td><td><b>prima intrare – ultima ieșire</b>, limitată la ora de start a programului</td></tr>
                <tr><td>Pauze</td><td><b>se scad o singură dată</b>: pauzele reale &gt; prag, altfel pauza planificată (dacă nu e plătită)</td></tr>
                <tr><td>Necesar / zi</td><td><b>ore obligatorii</b> = program − pauză neplătită (implicit 8h pentru 09:00–18:00)</td></tr>
                <tr><td>Sold</td><td><b>timp efectiv − necesar</b>; statusul urmează soldul</td></tr>
                <tr><td>Orare</td><td><b>individuale pe angajat → global</b> (fără orare pe departament)</td></tr>
            </table>
        </div>
    </div>

    <div class="acsm-card">
        <h2>Istoric importuri</h2>
        <table class="acsm-table">
            <thead><tr><th>ID</th><th>Fișier</th><th>Perioadă</th><th class="num">Noi</th><th class="num">Ignorate</th><th class="num">Erori</th><th>Data</th><th></th></tr></thead>
            <tbody>
            <?php
            $batches = BatchTable::getList(['order' => ['ID' => 'DESC'], 'limit' => 100])->fetchAll();
            foreach ($batches as $batch):
                $errors = json_decode((string) $batch['ERRORS'], true) ?: [];
                ?>
                <tr>
                    <td><?= (int) $batch['ID'] ?></td>
                    <td><?= acsm_h($batch['FILE_NAME']) ?>
                        <?php if ($errors !== []): ?>
                            <details><summary class="acsm-muted"><?= count($errors) ?> erori</summary><ul style="margin:4px 0 0;padding-left:16px;"><?php foreach ($errors as $err): ?><li class="acsm-muted"><?= acsm_h($err) ?></li><?php endforeach; ?></ul></details>
                        <?php endif; ?>
                    </td>
                    <?php
                    $periodFrom = (string) ($batch['PERIOD_FROM'] ?? '');
                    $periodTo = (string) ($batch['PERIOD_TO'] ?? '');
                    if ($periodFrom === '') {
                        [$periodFrom, $periodTo] = ImportService::periodFromFileName((string) $batch['FILE_NAME']);
                    }
                    ?>
                    <td><?= acsm_h((string) $periodFrom) ?> – <?= acsm_h((string) $periodTo) ?></td>
                    <td class="num"><?= (int) $batch['ROWS_IMPORTED'] ?></td>
                    <td class="num"><?= (int) $batch['ROWS_SKIPPED'] ?></td>
                    <td class="num"><?= (int) $batch['ROWS_FAILED'] ?></td>
                    <td><?= acsm_h((string) $batch['CREATED_AT']) ?></td>
                    <td>
                        <form method="post" onsubmit="return confirm('Ștergeți importul și evenimentele lui? Pontajul va fi recalculat.')">
                            <?= bitrix_sessid_post() ?>
                            <input type="hidden" name="acsm_action" value="import_delete">
                            <input type="hidden" name="batch_id" value="<?= (int) $batch['ID'] ?>">
                            <button class="acsm-btn danger sm" type="submit">Șterge</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($batches === []): ?>
                <tr><td colspan="8" class="acsm-empty">Niciun import încă.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

<?php elseif ($tab === 'matching'): ?>
    <?php
    $users = acsm_users();
    $allEmployees = EmployeeTable::getList([
        'order' => ['CARD_HOLDER_NAME' => 'ASC'],
    ])->fetchAll();
    $unmatchedEmployees = array_values(array_filter($allEmployees, static fn (array $row) => empty($row['BITRIX_USER_ID'])));
    $matchedEmployees = array_values(array_filter($allEmployees, static fn (array $row) => ! empty($row['BITRIX_USER_ID'])));
    $matcher = new NameMatcher;
    ?>
    <div class="acsm-card">
        <div class="row" style="display:flex;justify-content:space-between;align-items:center;gap:10px;">
            <h2 style="margin:0;">Nepotriviți (<?= count($unmatchedEmployees) ?>)</h2>
            <form method="post">
                <?= bitrix_sessid_post() ?>
                <input type="hidden" name="acsm_action" value="match_auto">
                <button class="acsm-btn primary" type="submit">Potrivire automată (≥ 92%)</button>
            </form>
        </div>
        <div class="acsm-notice">Sugestiile sunt calculate după similaritatea numelui și adresa de email. Verificați-le înainte de asociere.</div>

        <?php foreach ($unmatchedEmployees as $employee): ?>
            <?php $suggestions = $matcher->suggestions((string) $employee['CARD_HOLDER_NAME'], array_values($users), 3); ?>
            <div class="acsm-match">
                <div style="font-weight:700;"><?= acsm_h($employee['CARD_HOLDER_NAME']) ?></div>
                <div class="acsm-muted"><?= acsm_h((string) $employee['ACS_DEPARTMENT']) ?></div>

                <?php if ($suggestions !== []): ?>
                    <div class="acsm-suggestions">
                        <?php foreach ($suggestions as $suggestion): ?>
                            <form method="post" style="display:inline;">
                                <?= bitrix_sessid_post() ?>
                                <input type="hidden" name="acsm_action" value="match">
                                <input type="hidden" name="employee_id" value="<?= (int) $employee['ID'] ?>">
                                <input type="hidden" name="user_id" value="<?= (int) $suggestion['user']['ID'] ?>">
                                <button class="acsm-suggestion" type="submit"><?= acsm_h($suggestion['user']['NAME']) ?> <span class="acsm-score"><?= (int) $suggestion['score'] ?>%</span></button>
                            </form>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <form method="post" class="acsm-form" style="display:flex;gap:8px;align-items:flex-end;">
                    <?= bitrix_sessid_post() ?>
                    <input type="hidden" name="acsm_action" value="match">
                    <input type="hidden" name="employee_id" value="<?= (int) $employee['ID'] ?>">
                    <div class="field" style="margin:0;flex:1;">
                        <select name="user_id" required>
                            <option value="">— alege utilizator —</option>
                            <?php foreach ($users as $user): ?>
                                <option value="<?= (int) $user['ID'] ?>"><?= acsm_h($user['NAME']) ?> (<?= acsm_h($user['EMAIL']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button class="acsm-btn sm" type="submit">Asociază</button>
                </form>
            </div>
        <?php endforeach; ?>
        <?php if ($unmatchedEmployees === []): ?>
            <div class="acsm-empty">Toți angajații ACS sunt asociați.</div>
        <?php endif; ?>
    </div>

    <div class="acsm-card">
        <h2>Asociați (<?= count($matchedEmployees) ?>)</h2>
        <table class="acsm-table">
            <thead><tr><th>Nume ACS</th><th>Utilizator portal</th><th>Departament ACS</th><th>Program</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($matchedEmployees as $employee): ?>
                <tr>
                    <td><?= acsm_h($employee['CARD_HOLDER_NAME']) ?></td>
                    <td><?= acsm_h($users[(int) $employee['BITRIX_USER_ID']]['NAME'] ?? ('#'.(int) $employee['BITRIX_USER_ID'])) ?></td>
                    <td><?= acsm_h((string) $employee['ACS_DEPARTMENT']) ?></td>
                    <td>
                        <form method="post" style="display:inline;">
                            <?= bitrix_sessid_post() ?>
                            <input type="hidden" name="acsm_action" value="custom_schedule_toggle">
                            <input type="hidden" name="employee_id" value="<?= (int) $employee['ID'] ?>">
                            <input type="hidden" name="return_tab" value="matching">
                            <input type="hidden" name="enable" value="<?= ((string) ($employee['USE_CUSTOM_SCHEDULE'] ?? 'N')) === 'Y' ? '0' : '1' ?>">
                            <button class="acsm-btn sm <?= ((string) ($employee['USE_CUSTOM_SCHEDULE'] ?? 'N')) === 'Y' ? 'primary' : '' ?>" type="submit">
                                <?= ((string) ($employee['USE_CUSTOM_SCHEDULE'] ?? 'N')) === 'Y' ? 'Personalizat' : 'Standard' ?>
                            </button>
                        </form>
                    </td>
                    <td>
                        <form method="post" onsubmit="return confirm('Eliminați asocierea?')">
                            <?= bitrix_sessid_post() ?>
                            <input type="hidden" name="acsm_action" value="match_unlink">
                            <input type="hidden" name="employee_id" value="<?= (int) $employee['ID'] ?>">
                            <button class="acsm-btn danger sm" type="submit">Anulează</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($matchedEmployees === []): ?>
                <tr><td colspan="5" class="acsm-empty">Nu există asocieri.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

<?php elseif ($tab === 'departments'): ?>
    <?php
    $bitrixDepartments = acsm_bitrix_departments();
    $acsDepartments = [];
    try {
        $acsDepartments = Application::getConnection()->query(
            'SELECT ACS_DEPARTMENT, COUNT(*) AS CNT FROM b_bitrix_timeclock_employee WHERE ACS_DEPARTMENT IS NOT NULL GROUP BY ACS_DEPARTMENT ORDER BY ACS_DEPARTMENT'
        )->fetchAll();
    } catch (\Throwable) {
    }
    ?>
    <div class="acsm-card">
        <h2>Mapare departamente ACS → Bitrix24</h2>
        <div class="acsm-notice">
            Se aplică tuturor angajaților cu același departament din exportul ACS. Managerii se desemnează în structura departamentelor Bitrix24 (șeful departamentului).
        </div>
        <?php if ($bitrixDepartments === []): ?>
            <div class="acsm-empty">Modulul Intranet nu este disponibil sau nu există departamente Bitrix24.</div>
        <?php else: ?>
            <form method="post" class="acsm-form">
                <?= bitrix_sessid_post() ?>
                <input type="hidden" name="acsm_action" value="department_map">
                <table class="acsm-table">
                    <thead><tr><th>Departament ASC</th><th class="num">Angajați</th><th>Departament Bitrix24</th></tr></thead>
                    <tbody>
                    <?php foreach ($acsDepartments as $acs): ?>
                        <?php
                        $current = EmployeeTable::getList([
                            'select' => ['DEPARTMENT_ID'],
                            'filter' => ['=ACS_DEPARTMENT' => $acs['ACS_DEPARTMENT']],
                            'limit' => 1,
                        ])->fetch();
                        ?>
                        <tr>
                            <td><?= acsm_h($acs['ACS_DEPARTMENT']) ?></td>
                            <td class="num"><?= (int) $acs['CNT'] ?></td>
                            <td>
                                <select name="map[<?= acsm_h($acs['ACS_DEPARTMENT']) ?>]">
                                    <option value="0">— nemapat —</option>
                                    <?php foreach ($bitrixDepartments as $department): ?>
                                        <option value="<?= (int) $department['ID'] ?>" <?= (int) ($current['DEPARTMENT_ID'] ?? 0) === (int) $department['ID'] ? 'selected' : '' ?>><?= acsm_h($department['NAME']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <button class="acsm-btn primary" type="submit">Salvează maparea</button>
            </form>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'schedules'): ?>
    <?php if (! empty($_SESSION['ACSM_RECALC_ERROR'])): ?>
        <?php $recalcError = (string) $_SESSION['ACSM_RECALC_ERROR']; unset($_SESSION['ACSM_RECALC_ERROR']); ?>
        <div class="acsm-alert warn">Orarul a fost salvat, dar recalcularea a raportat: <?= acsm_h($recalcError) ?></div>
    <?php endif; ?>
    <?php
    $employees = EmployeeTable::getList(['order' => ['CARD_HOLDER_NAME' => 'ASC']])->fetchAll();
    $schedules = \Bitrix\Timeclock\ScheduleService::rowsAll();
    $employeeNames = [];
    foreach ($employees as $employee) {
        $employeeNames[(int) $employee['ID']] = $employee['CARD_HOLDER_NAME'];
    }
    $dayNames = [1 => 'Luni', 2 => 'Marți', 3 => 'Miercuri', 4 => 'Joi', 5 => 'Vineri', 6 => 'Sâmbătă', 7 => 'Duminică'];
    ?>
    <div class="acsm-card">
        <h2>Orar nou</h2>
        <form method="post" class="acsm-form">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="acsm_action" value="schedule">
            <div class="row">
                <div class="field">
                    <label>Angajat</label>
                    <select name="employee_id" required>
                        <option value="0">— alegeți angajatul —</option>
                        <?php foreach ($employees as $employee): ?>
                            <option value="<?= (int) $employee['ID'] ?>"><?= acsm_h($employee['CARD_HOLDER_NAME']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field"><label>Ora start</label><input type="time" name="start_time" value="<?= acsm_h(Settings::startTime()) ?>" required></div>
                <div class="field"><label>Ora sfârșit</label><input type="time" name="end_time" value="<?= acsm_h(Settings::endTime()) ?>" required></div>
                <div class="field"><label>Pauză (min)</label><input type="number" name="break_minutes" value="<?= (int) Settings::breakMinutes() ?>" min="0" max="240"></div>
                <div class="field"><label>Pauză plătită</label><label style="font-weight:400;display:flex;gap:6px;align-items:center;margin-top:8px;"><input type="checkbox" name="break_paid" value="1" <?= Settings::breakPaid() ? 'checked' : '' ?>> da</label></div>
                <div class="field"><label>Ore obligatorii (min)</label><input type="number" name="required_minutes" placeholder="auto: sfârșit − start − pauză" min="60" max="1440"></div>
                <div class="field"><label>Valabil de la</label><input type="date" name="valid_from" value="<?= date('Y-m-d') ?>" required></div>
                <div class="field"><label>Valabil până la</label><input type="date" name="valid_to"></div>
            </div>
            <div class="acsm-days" style="margin-bottom:10px;">
                <?php foreach ($dayNames as $value => $label): ?>
                    <label><input type="checkbox" name="work_days[]" value="<?= $value ?>" <?= $value <= 5 ? 'checked' : '' ?>> <?= $label ?></label>
                <?php endforeach; ?>
            </div>
            <button class="acsm-btn primary" type="submit">Salvează orarul</button>
        </form>
    </div>

    <div class="acsm-card">
        <h2>Orare existente</h2>
        <table class="acsm-table">
            <thead><tr><th>Angajat</th><th>Start</th><th>Sfârșit</th><th class="num">Necesar</th><th class="num">Pauză</th><th>Zile</th><th>Valabil</th></tr></thead>
            <tbody>
            <?php foreach ($schedules as $schedule): ?>
                <tr>
                    <td><?= acsm_h($employeeNames[(int) $schedule['EMPLOYEE_ID']] ?? ('#'.(int) $schedule['EMPLOYEE_ID'])) ?></td>
                    <td><?= acsm_h((string) $schedule['START_TIME']) ?></td>
                    <td><?= acsm_h((string) ($schedule['END_TIME'] ?? BitrixTimeclockScheduleService::addMinutes((string) $schedule['START_TIME'], (int) $schedule['REQUIRED_MINUTES']))) ?></td>
                    <td class="num"><?= acsm_fmt((int) $schedule['REQUIRED_MINUTES']) ?></td>
                    <td class="num"><?= (int) $schedule['BREAK_MINUTES'] ?>m<?= ((string) ($schedule['BREAK_PAID'] ?? 'N')) === 'Y' ? ' (plătită)' : '' ?></td>
                    <td><?= acsm_h((string) $schedule['WORK_DAYS']) ?></td>
                    <td><?= acsm_h((string) $schedule['VALID_FROM']) ?> – <?= acsm_h((string) $schedule['VALID_TO']) ?: 'nedeterminat' ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($schedules === []): ?>
                <tr><td colspan="7" class="acsm-empty">Nu există orare. Se aplică setările globale.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

<?php elseif ($tab === 'settings'): ?>
    <?php
    $workDays = Settings::workDays();
    $defaultEndTime = Settings::endTime();
    $dayNames = [1 => 'Luni', 2 => 'Marți', 3 => 'Miercuri', 4 => 'Joi', 5 => 'Vineri', 6 => 'Sâmbătă', 7 => 'Duminică']; ?>
    <div class="acsm-card">
        <h2>Parametrii globali de calcul</h2>
        <form method="post" class="acsm-form">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="acsm_action" value="settings">
            <div class="acsm-notice" style="border-color:#bcd0ff;background:#f2f6ff;">
                <b>Principal: turnichetele reale de intrare și ieșire.</b><br>
                Indicați ID-urile din paranteze: <code>Turniket 2 In (4)</code> → ID <b>4</b>.
                Doar aceste turnichete contează pentru pontaj; celelalte „inside/outside” (uși interne) sunt ignorate.
            </div>
            <div class="row">
                <div class="field"><label>ID turnichete IN (intrare)</label><input type="text" name="entry_door_ids" value="<?= acsm_h(implode(',', Settings::entryDoorIds())) ?>" placeholder="ex: 2,4"></div>
                <div class="field"><label>ID turnichete OUT (ieșire)</label><input type="text" name="exit_door_ids" value="<?= acsm_h(implode(',', Settings::exitDoorIds())) ?>" placeholder="ex: 1,3"></div>
            </div>
            <div class="row">
                <div class="field"><label>Ieșire automată la ora</label><input type="time" name="auto_exit_time" value="<?= acsm_h(Settings::autoExitTime()) ?>"></div>
                <div class="field"><label>Păstrare istoric (luni)</label><input type="number" name="retention_months" value="<?= Settings::retentionMonths() ?>" min="1" max="120"></div>
                <div class="field" style="align-self:end;"><label class="checkbox" style="font-weight:400;"><input type="checkbox" name="auto_exit_enabled" value="1" <?= Settings::autoExitEnabled() ? 'checked' : '' ?>> Activează „Sistem exit” dacă lipsește ieșirea</label></div>
            </div>
            <div class="acsm-notice">
                <b>Concedii din Bitrix (infoblock).</b>
                Elementele active din infoblock sunt citite ca zile de concediu și nu mai apar ca absențe.
            </div>
            <div class="row">
                <div class="field"><label>ID infoblock concedii</label><input type="number" name="vacation_iblock_id" value="<?= (int) Settings::vacationIblockId() ?>" min="0"></div>
                <div class="field"><label>Proprietate utilizator (cod)</label><input type="text" name="vacation_user_property" value="<?= acsm_h(Settings::vacationUserProperty()) ?>" placeholder="auto"></div>
                <div class="field"><label>Proprietate dată început</label><input type="text" name="vacation_from_property" value="<?= acsm_h(Settings::vacationFromProperty()) ?>" placeholder="auto"></div>
                <div class="field"><label>Proprietate dată sfârșit</label><input type="text" name="vacation_to_property" value="<?= acsm_h(Settings::vacationToProperty()) ?>" placeholder="auto"></div>
            </div>
            <div class="acsm-muted" style="margin-bottom:10px;">Concedii detectate acum: <b><?= (int) VacationService::count() ?></b></div>
            <?php $vacationProps = VacationService::diagnostic(); ?>
            <?php if ($vacationProps !== []): ?>
                <details style="margin-bottom:10px;">
                    <summary class="acsm-muted" style="cursor:pointer;">Proprietățile infoblock-ului (pentru codurile de mai sus)</summary>
                    <table class="acsm-table" style="margin-top:8px;">
                        <thead><tr><th>Cod</th><th>Nume</th></tr></thead>
                        <tbody>
                        <?php foreach ($vacationProps as $prop): ?>
                            <tr><td><code><?= acsm_h($prop['code']) ?></code></td><td><?= acsm_h($prop['name']) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </details>
            <?php endif; ?>
            <div class="row">
                <div class="field"><label>Ora implicită de start</label><input type="time" name="start_time" value="<?= acsm_h(Settings::startTime()) ?>" required></div>
                <div class="field"><label>Ora implicită de sfârșit</label><input type="time" name="end_time" value="<?= acsm_h($defaultEndTime) ?>" required></div>
                <div class="field"><label>Pauză (min)</label><input type="number" name="break_minutes" value="<?= Settings::breakMinutes() ?>" min="0" max="240"></div>
                <div class="field"><label>Pauză plătită</label><label style="font-weight:400;display:flex;gap:6px;align-items:center;margin-top:8px;"><input type="checkbox" name="break_paid" value="1" <?= Settings::breakPaid() ? 'checked' : '' ?>> da</label></div>
                <div class="field"><label>Ore obligatorii (min)</label><input type="number" name="required_minutes" value="" placeholder="auto: <?= Settings::requiredMinutes() ?> (sfârșit − start − pauză)" min="60" max="1440"></div>
                <div class="field"><label>Toleranță întârziere (min)</label><input type="number" name="tolerance_minutes" value="<?= Settings::toleranceMinutes() ?>" min="0" max="120"><div class="acsm-hint">Sosirea până la start + toleranță nu se consideră întârziere. Peste acest prag statusul devine „Întârziere”.</div></div>
                <div class="field"><label>Prag pauză lungă (min)</label><input type="number" name="pause_threshold_minutes" value="<?= Settings::pauseThresholdMinutes() ?>" min="0" max="240"><div class="acsm-hint">Se folosește doar dacă opțiunea de mai jos e activă: o absență reală dintre ieșire și reintrare mai mare decât acest prag este tratată ca pauză.</div></div>
                <div class="field"><label>Scade pauzele lungi din Lucrat</label><label style="font-weight:400;display:flex;gap:6px;align-items:center;margin-top:8px;"><input type="checkbox" name="deduct_recorded_pauses" value="1" <?= Settings::deductRecordedPauses() ? 'checked' : '' ?>> da</label><div class="acsm-hint">Implicit NU: Lucrat = ieșire − intrare minus pauza planificată. Dacă activezi, o absență reală mai mare decât pragul se scade în locul pauzei planificate (nu ambele).</div></div>
                <div class="field"><label>Notificări întârziere</label><label style="font-weight:400;display:flex;gap:6px;align-items:center;margin-top:8px;"><input type="checkbox" name="notify_late" value="1" <?= Settings::notifyLate() ? 'checked' : '' ?>> trimite</label><div class="acsm-hint">La fiecare întârziere (peste toleranță) se trimite o notificare în sistemul Bitrix către angajat și către șefii departamentului, o singură dată pe zi. Se folosesc notificările IM (cu push mobil) și evenimentul Pull pentru interfața deschisă.</div></div>
                <div class="field"><label>Notificări declarații remote / deplasare</label><label style="font-weight:400;display:flex;gap:6px;align-items:center;margin-top:8px;"><input type="checkbox" name="notify_remote" value="1" <?= Settings::notifyRemote() ? 'checked' : '' ?>> trimite</label><div class="acsm-hint">La depunerea unei declarații se notifică șefii departamentului; la aprobare/respingere se notifică angajatul.</div></div>
                <div class="field"><label>Test notificări</label><button class="acsm-btn" type="submit" name="notify_test" value="1">Trimite notificare de test</button> <button class="acsm-btn" type="submit" name="notify_diag" value="1">Diagnostic</button><?php if (! empty($_SESSION['ACSM_NOTIFY_TEST'])): ?><pre style="font-size:11px;white-space:pre-wrap;background:#fff8e1;padding:6px;border-radius:4px;margin-top:6px;"><?= acsm_h((string) $_SESSION['ACSM_NOTIFY_TEST']) ?></pre><?php unset($_SESSION['ACSM_NOTIFY_TEST']); ?><?php endif; ?><div class="acsm-hint">Trimite o notificare contului tău și afișează rezultatul livrării (IM / Pull).</div><?php $notifyLog = \Bitrix\Timeclock\LateNotifier::lastLog(); ?><?php if ($notifyLog !== ''): ?><pre style="font-size:11px;white-space:pre-wrap;background:#f6f8fa;padding:6px;border-radius:4px;margin-top:6px;"><?= acsm_h($notifyLog) ?></pre><?php endif; ?></div>
            </div>
            <div class="acsm-days" style="margin:8px 0 14px;">
                <?php foreach ($dayNames as $value => $label): ?>
                    <label><input type="checkbox" name="work_days[]" value="<?= $value ?>" <?= in_array($value, $workDays, true) ? 'checked' : '' ?>> <?= $label ?></label>
                <?php endforeach; ?>
            </div>
            <label style="font-weight:400;font-size:13px;"><input type="checkbox" name="recalculate" value="1" checked> Recalculează pontajul existent după salvare</label>
            <div style="margin-top:12px;"><button class="acsm-btn primary" type="submit">Salvează setările</button></div>
        </form>
    </div>

    <div class="acsm-card">
        <h2>Turnichete detectate în import</h2>
        <p class="acsm-muted">Copiați ID-ul din paranteze în câmpurile de mai sus.</p>
        <?php
        $doorRows = [];
        try {
            $doorRows = Application::getConnection()->query(
                'SELECT DOOR, COUNT(*) AS CNT FROM b_bitrix_timeclock_event GROUP BY DOOR ORDER BY CNT DESC'
            )->fetchAll();
        } catch (\Throwable) {
        }
        ?>
        <table class="acsm-table">
            <thead><tr><th>Turnichet / ușă</th><th class="num">ID</th><th class="num">Evenimente</th></tr></thead>
            <tbody>
            <?php foreach ($doorRows as $door): ?>
                <tr>
                    <td><?= acsm_h((string) $door['DOOR']) ?></td>
                    <td class="num"><b><?= Settings::doorId((string) $door['DOOR']) ?? '—' ?></b></td>
                    <td class="num"><?= (int) $door['CNT'] ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($doorRows === []): ?>
                <tr><td colspan="3" class="acsm-empty">Nu există evenimente importate.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="acsm-card">
        <h2>Reguli implementate</h2>
        <table class="acsm-table">
            <tr><td>Total lucrat</td><td>ultima ieșire − prima intrare</td></tr>
            <tr><td>Pauze</td><td>informative; nu se scad din total</td></tr>
            <tr><td>Referință</td><td>ora sosirii + minutele necesare (ex. 9h = 8h lucru + 1h pauză)</td></tr>
            <tr><td>Întârziere</td><td>intrare &gt; start + toleranță</td></tr>
            <tr><td>Plecare devreme</td><td>ieșire &lt; start + necesar − toleranță</td></tr>
            <tr><td>Remote / client</td><td>zilele declarate nu sunt absențe; necesită confirmarea managerului</td></tr>
        </table>
        <div class="row" style="margin-top:10px;">
            <form method="post">
                <?= bitrix_sessid_post() ?>
                <input type="hidden" name="acsm_action" value="recalculate">
                <button class="acsm-btn" type="submit">Recalculează tot pontajul</button>
            </form>
            <form method="post" onsubmit="return confirm('Ștergeți definitiv înregistrările mai vechi de <?= Settings::retentionMonths() ?> luni?')">
                <?= bitrix_sessid_post() ?>
                <input type="hidden" name="acsm_action" value="cleanup">
                <button class="acsm-btn danger" type="submit">Curăță acum > <?= Settings::retentionMonths() ?> luni</button>
            </form>
            <form method="post">
                <?= bitrix_sessid_post() ?>
                <input type="hidden" name="acsm_action" value="date_repair">
                <button class="acsm-btn" type="submit">Repară datele (format vechi dd.mm.yyyy)</button>
            </form>
        </div>
    </div>

<?php elseif ($tab === 'access'): ?>
    <?php
    $groups = \Bitrix\Main\GroupTable::getList([
        'select' => ['ID', 'NAME', 'C_SORT'],
        'order' => ['C_SORT' => 'ASC', 'NAME' => 'ASC'],
    ])->fetchAll();
    $permissions = [];
    foreach (PermissionTable::getList()->fetchAll() as $row) {
        $permissions[(int) $row['GROUP_ID']] = $row['ACCESS_LEVEL'];
    }
    ?>
    <div class="acsm-card">
        <h2>Acces pe grupuri Bitrix24</h2>
        <div class="acsm-notice">
            Grupul administratorilor (ID <?= Settings::adminGroupId() ?>) are automat acces total și nu poate fi modificat aici.
            „Setări complete” permite import, potrivire, orare, setări și vederea tuturor angajaților. „Doar vizualizare” permite doar rapoarte.
        </div>
        <form method="post" class="acsm-form">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="acsm_action" value="permissions">
            <table class="acsm-table">
                <thead><tr><th>Grup</th><th>Nivel de acces</th></tr></thead>
                <tbody>
                <?php foreach ($groups as $group): ?>
                    <?php if ((int) $group['ID'] === Settings::adminGroupId()) { continue; } ?>
                    <tr>
                        <td><?= acsm_h($group['NAME']) ?> <span class="acsm-muted">#<?= (int) $group['ID'] ?></span></td>
                        <td>
                            <select name="access[<?= (int) $group['ID'] ?>]">
                                <option value="">Fără acces</option>
                                <option value="settings" <?= ($permissions[(int) $group['ID']] ?? '') === 'settings' ? 'selected' : '' ?>>Setări complete</option>
                                <option value="viewer" <?= ($permissions[(int) $group['ID']] ?? '') === 'viewer' ? 'selected' : '' ?>>Doar vizualizare</option>
                            </select>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <div style="margin-top:12px;"><button class="acsm-btn primary" type="submit">Salvează drepturile</button></div>
        </form>
    </div>

<?php elseif ($tab === 'reports'): ?>
    <?php
    $month = acsm_month();
    $reports = new ReportService;
    $employees = EmployeeTable::getList([
        'filter' => ['=ACTIVE' => 'Y'],
        'order' => ['CARD_HOLDER_NAME' => 'ASC'],
    ])->fetchAll();
    $totals = ['worked' => 0, 'delta' => 0, 'absent' => 0, 'late' => 0, 'remote' => 0];
    ?>
    <div class="acsm-card">
        <form method="get" class="acsm-form" style="display:flex;gap:10px;align-items:flex-end;">
            <input type="hidden" name="tab" value="reports">
            <input type="hidden" name="lang" value="<?= LANGUAGE_ID ?>">
            <div class="field" style="max-width:180px;"><label>Luna</label><input type="month" name="month" value="<?= acsm_h($month) ?>"></div>
            <button class="acsm-btn" type="submit">Afișează</button>
            <a class="acsm-btn primary" href="<?= acsm_h($APPLICATION->GetCurPage()) ?>?tab=reports&lang=<?= LANGUAGE_ID ?>&month=<?= acsm_h($month) ?>&export=team_xlsx">Export CSV echipă</a>
        </form>
    </div>

    <div class="acsm-card">
        <h2>Sumar <?= acsm_h($month) ?></h2>
        <table class="acsm-table">
            <thead><tr><th>Angajat</th><th>Departament</th><th class="num">Lucrat</th><th class="num">Așteptat</th><th class="num">Diferență</th><th class="num">Absențe</th><th class="num">Întârzieri</th><th class="num">Remote</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($employees as $employee): ?>
                <?php
                $data = $reports->monthData((int) $employee['ID'], $month);
                $summary = $data['summary'];
                $totals['worked'] += $summary['worked_minutes'];
                $totals['delta'] += $summary['delta_minutes'];
                $totals['absent'] += $summary['absent_days'];
                $totals['late'] += $summary['late_days'];
                $totals['remote'] += $summary['remote_days'];
                ?>
                <tr>
                    <td><?= acsm_h($employee['CARD_HOLDER_NAME']) ?></td>
                    <td><?= acsm_h((string) $employee['ACS_DEPARTMENT']) ?></td>
                    <td class="num"><?= acsm_fmt($summary['worked_minutes']) ?></td>
                    <td class="num"><?= acsm_fmt($summary['expected_minutes']) ?></td>
                    <td class="num"><?= acsm_delta_html((int) $summary['delta_minutes']) ?></td>
                    <td class="num"><?= $summary['absent_days'] ?></td>
                    <td class="num"><?= $summary['late_days'] ?></td>
                    <td class="num"><?= $summary['remote_days'] ?></td>
                    <td>
                        <a class="acsm-btn sm" href="<?= acsm_h($APPLICATION->GetCurPage()) ?>?tab=reports&lang=<?= LANGUAGE_ID ?>&month=<?= acsm_h($month) ?>&export=xlsx&employee_id=<?= (int) $employee['ID'] ?>">CSV</a>
                        <a class="acsm-btn sm" href="<?= acsm_h($APPLICATION->GetCurPage()) ?>?tab=reports&lang=<?= LANGUAGE_ID ?>&month=<?= acsm_h($month) ?>&export=pdf&employee_id=<?= (int) $employee['ID'] ?>">PDF</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($employees === []): ?>
                <tr><td colspan="9" class="acsm-empty">Nu există angajați activi.</td></tr>
            <?php endif; ?>
            </tbody>
            <tfoot>
            <tr style="font-weight:700;background:#fafbfd;">
                <td colspan="2">Total</td>
                <td class="num"><?= acsm_fmt($totals['worked']) ?></td>
                <td></td>
                <td class="num"><?= acsm_delta_html((int) $totals['delta']) ?></td>
                <td class="num"><?= $totals['absent'] ?></td>
                <td class="num"><?= $totals['late'] ?></td>
                <td class="num"><?= $totals['remote'] ?></td>
                <td></td>
            </tr>
            </tfoot>
        </table>
    </div>
<?php endif; ?>
</div>
<?php
require_once $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/epilog_admin.php';

<?php

require $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Timeclock\Permissions;
use Bitrix\Timeclock\ReportService;
use Bitrix\Main\Loader;

global $USER;

Loader::includeModule('bitrix.timeclock');

if (! $USER->IsAuthorized()) {
    LocalRedirect('/?login=yes&backurl='.urlencode('/timeclock/'));
}

$month = (string) ($_GET['month'] ?? date('Y-m'));
if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
    $month = date('Y-m');
}

$employeeId = (int) ($_GET['employee_id'] ?? 0);
if (! $employeeId) {
    $own = Permissions::employeeForUser();
    $employeeId = $own ? (int) $own['ID'] : 0;
}

if (! $employeeId || ! Permissions::canSeeEmployee($employeeId)) {
    http_response_code(403);
    die('Acces interzis.');
}

$export = (string) ($_GET['export'] ?? '');
$reports = new ReportService;

if ($export === 'xlsx') {
    $path = $reports->xlsx($employeeId, $month);
    if ($path) {
        $reports->streamFile($path, 'pontaj-'.$employeeId.'-'.$month.'.csv');
    }
    die();
}

if ($export === 'pdf') {
    $content = $reports->pdf($employeeId, $month);
    if ($content !== null) {
        ReportService::outputPdf($content, 'pontaj-'.$employeeId.'-'.$month.'.pdf');
    }
    die();
}

http_response_code(400);
die('Export necunoscut.');

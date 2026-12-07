<?php

use Bitrix\Main\Loader;

$module_id = 'bitrix.timeclock';

global $MODULE_ID, $MODULE_VERSION, $MODULE_VERSION_DATE, $MODULE_NAME, $MODULE_DESCRIPTION, $PARTNER_NAME, $PARTNER_URI;

$MODULE_ID = 'bitrix.timeclock';
$MODULE_VERSION = '1.4.3';
$MODULE_VERSION_DATE = '2026-12-07';
$MODULE_NAME = 'TimeClock ACSM';
$MODULE_DESCRIPTION = 'Employee attendance based on ACS access-control exports';
$PARTNER_NAME = 'vadikonline1';
$PARTNER_URI = 'https://github.com/vadikonline1/bitrix.timeclock/';

if (file_exists(__DIR__.'/lib/vendor/autoload.php')) {
    require_once __DIR__.'/lib/vendor/autoload.php';
}

Loader::registerAutoLoadClasses($module_id, [
    'Bitrix\Timeclock\EmployeeTable' => 'lib/EmployeeTable.php',
    'Bitrix\Timeclock\EventTable' => 'lib/EventTable.php',
    'Bitrix\Timeclock\SessionTable' => 'lib/SessionTable.php',
    'Bitrix\Timeclock\ScheduleTable' => 'lib/ScheduleTable.php',
    'Bitrix\Timeclock\RemoteTable' => 'lib/RemoteTable.php',
    'Bitrix\Timeclock\BatchTable' => 'lib/BatchTable.php',
    'Bitrix\Timeclock\PermissionTable' => 'lib/PermissionTable.php',
    'Bitrix\Timeclock\AcsParser' => 'lib/AcsParser.php',
    'Bitrix\Timeclock\CalculationEngine' => 'lib/CalculationEngine.php',
    'Bitrix\Timeclock\Calculator' => 'lib/Calculator.php',
    'Bitrix\Timeclock\ImportService' => 'lib/ImportService.php',
    'Bitrix\Timeclock\ReportService' => 'lib/ReportService.php',
    'Bitrix\Timeclock\NameMatcher' => 'lib/NameMatcher.php',
    'Bitrix\Timeclock\Permissions' => 'lib/Permissions.php',
    'Bitrix\Timeclock\Settings' => 'lib/Settings.php',
    'Bitrix\Timeclock\Schema' => 'lib/Schema.php',
    'Bitrix\Timeclock\VacationService' => 'lib/VacationService.php',
    'Bitrix\Timeclock\Cleanup' => 'lib/Cleanup.php',
    'Bitrix\Timeclock\DateRepair' => 'lib/DateRepair.php',
    'Bitrix\Timeclock\ScheduleService' => 'lib/ScheduleService.php',
]);

// IM confirmation buttons (Aprobă / Respinge) for remote declarations.
if (class_exists('Bitrix\\Main\\EventManager')) {
    $__tcEventManager = \Bitrix\Main\EventManager::getInstance();
    $__tcEventManager->addEventHandler("im", "OnConfirmNotify", ["\\Bitrix\\Timeclock\\LateNotifier", "onConfirmNotify"]);
}

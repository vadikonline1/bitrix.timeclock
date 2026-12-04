<?php
// Static guard: recalculation must never delete sessions.
$src = file_get_contents(__DIR__.'/../lib/Calculator.php');

$checks = [
    'no period DELETE' => ! preg_match('/DELETE FROM b_bitrix_timeclock_session WHERE EMPLOYEE_ID IN/', $src),
    'no DELETE at all' => ! str_contains($src, 'DELETE FROM b_bitrix_timeclock_session'),
    'upsert insert' => str_contains($src, 'ON DUPLICATE KEY UPDATE'),
    'signature compare' => str_contains($src, 'loadExistingSignatures'),
    'transaction' => str_contains($src, 'startTransaction') && str_contains($src, 'rollbackTransaction'),
    'empty-range guard' => str_contains($src, 'countSessions'),
];

$import = file_get_contents(__DIR__.'/../lib/ImportService.php');
$checks['replace deletes by normalized date'] = str_contains($import, 'deleteRowsInPeriod')
    && ! str_contains($import, "DELETE FROM b_bitrix_timeclock_event WHERE EVENT_DATE BETWEEN");

$ok = true;
foreach ($checks as $name => $pass) {
    echo ($pass ? '  OK  ' : ' FAIL ').$name.PHP_EOL;
    $ok = $ok && $pass;
}

exit($ok ? 0 : 1);

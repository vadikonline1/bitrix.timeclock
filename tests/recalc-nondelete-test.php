<?php
// Static guard: recalculation must never blanket-delete a period.
$src = file_get_contents(__DIR__.'/../lib/Calculator.php');

$checks = [
    'no period DELETE' => ! preg_match('/DELETE FROM b_bitrix_timeclock_session WHERE EMPLOYEE_ID IN/', $src),
    'per-row delete only' => substr_count($src, 'DELETE FROM b_bitrix_timeclock_session WHERE EMPLOYEE_ID = %d') === 1,
    'upsert insert' => str_contains($src, 'ON DUPLICATE KEY UPDATE'),
    'signature compare' => str_contains($src, 'loadExistingSignatures'),
    'transaction' => str_contains($src, 'startTransaction') && str_contains($src, 'rollbackTransaction'),
    'rows built before delete' => strpos($src, 'loadExistingSignatures') < strpos($src, 'DELETE FROM'),
];

$ok = true;
foreach ($checks as $name => $pass) {
    echo ($pass ? '  OK  ' : ' FAIL ').$name.PHP_EOL;
    $ok = $ok && $pass;
}

exit($ok ? 0 : 1);

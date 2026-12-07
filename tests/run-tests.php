<?php

require __DIR__.'/../lib/vendor/autoload.php';
require __DIR__.'/../lib/CalculationEngine.php';
require __DIR__.'/../lib/AcsParser.php';
require __DIR__.'/../lib/NameMatcher.php';

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ($condition) {
        echo "  OK  {$message}\n";
    } else {
        $failures++;
        echo "FAIL  {$message}\n";
    }
};

echo "CalculationEngine\n";
$engine = new Bitrix\Timeclock\CalculationEngine;
$schedule = ['start_time' => '09:00', 'required_minutes' => 540, 'tolerance_minutes' => 10];

$schedule60 = ['start_time' => '08:00', 'required_minutes' => 480, 'break_minutes' => 60, 'tolerance_minutes' => 10];
$fullDay = $engine->calculate([
    ['event_time' => '08:00', 'direction' => 'in'],
    ['event_time' => '16:00', 'direction' => 'out'],
], $schedule60, true);
$assert($fullDay['worked_minutes'] === 480, '08:00-16:00 is 8h worked');
$assert($fullDay['expected_minutes'] === 480, 'break is not added to expected');
$assert($fullDay['delta_minutes'] === 0, 'full day has zero difference');
$assert($fullDay['status'] === 'on_time', 'full day is on time');

// 09:00-18:00 schedule with a 60m break must not demand 10h.
$schedule9to18 = ['start_time' => '09:00', 'required_minutes' => 540, 'break_minutes' => 60, 'tolerance_minutes' => 10];
$officeDay = $engine->calculate([
    ['event_time' => '08:38', 'direction' => 'in'],
    ['event_time' => '18:02', 'direction' => 'out'],
], $schedule9to18, true);
$assert($officeDay['expected_minutes'] === 540, '09:00-18:00 with break expects 9h');
$assert($officeDay['status'] !== 'early_leave', 'leaving at 18:02 is not an early leave');
$assert($officeDay['status'] !== 'late', 'arriving at 08:38 is not late');

$schedule0 = ['start_time' => '08:00', 'required_minutes' => 480, 'break_minutes' => 0, 'tolerance_minutes' => 10];
$noBreak = $engine->calculate([
    ['event_time' => '08:00', 'direction' => 'in'],
    ['event_time' => '16:00', 'direction' => 'out'],
], $schedule0, true);
$assert($noBreak['worked_minutes'] === 480, '08:00-16:00 without break is 8h');
$assert($noBreak['status'] === 'on_time', '8h day without break is on time');

$normal = $engine->calculate([
    ['event_time' => '08:58', 'direction' => 'in'],
    ['event_time' => '12:00', 'direction' => 'out'],
    ['event_time' => '12:30', 'direction' => 'in'],
    ['event_time' => '18:02', 'direction' => 'out'],
], $schedule, true);
$assert($normal['status'] === 'on_time', '08:58–18:02 is on time (mid-day gap ignored)');
$assert($normal['worked_minutes'] === 544, 'worked minutes = last out - first in');

// Early arrival + late departure must not be reported as an early leave.
$earlyInLateOut = $engine->calculate([
    ['event_time' => '07:51', 'direction' => 'in'],
    ['event_time' => '18:04', 'direction' => 'out'],
], ['start_time' => '08:00', 'required_minutes' => 540, 'tolerance_minutes' => 10], true);
$assert($earlyInLateOut['delta_minutes'] === 73, '07:51-18:04 is +1h13m');
$assert($earlyInLateOut['status'] === 'overtime', 'positive difference is not an early leave');

$earlyInEarlyOut = $engine->calculate([
    ['event_time' => '07:51', 'direction' => 'in'],
    ['event_time' => '17:02', 'direction' => 'out'],
], ['start_time' => '08:00', 'required_minutes' => 540, 'tolerance_minutes' => 10], true);
$assert($earlyInEarlyOut['delta_minutes'] === 11, '07:51-17:02 is +11m');
$assert($earlyInEarlyOut['status'] !== 'early_leave', 'slight overrun is not an early leave');

$late = $engine->calculate([
    ['event_time' => '09:25', 'direction' => 'in'],
    ['event_time' => '18:25', 'direction' => 'out'],
], $schedule, true);
$assert($late['status'] === 'late', '09:25 is late');

$early = $engine->calculate([
    ['event_time' => '09:00', 'direction' => 'in'],
    ['event_time' => '17:30', 'direction' => 'out'],
], $schedule, true);
$assert($early['status'] === 'early_leave', '17:30 is early leave');

$incomplete = $engine->calculate([
    ['event_time' => '09:00', 'direction' => 'in'],
], $schedule, true);
$assert($incomplete['status'] === 'incomplete', 'missing out is incomplete');

$absent = $engine->calculate([], $schedule, true);
$assert($absent['status'] === 'absent', 'no events on workday is absent');

$remote = $engine->calculate([], $schedule, true, 'remote');
$assert($remote['status'] === 'remote' && $remote['delta_minutes'] === 0, 'remote day is not absent');

$weekend = $engine->calculate([
    ['event_time' => '10:00', 'direction' => 'in'],
    ['event_time' => '14:00', 'direction' => 'out'],
], $schedule, false);
$assert($weekend['status'] === 'overtime', 'weekend work is overtime');

echo "NameMatcher\n";
$matcher = new Bitrix\Timeclock\NameMatcher;
$assert($matcher->score('Irina.Timofeeva', 'Irina Timofeeva') >= 90, 'dot-separated name matches');
$assert($matcher->score('Bordian Alexandru', 'Alexandru Bordian') >= 80, 'reversed name matches');

echo "AcsParser\n";
$sample = getenv('ACSM_SAMPLE_XLS');
if ($sample && is_file($sample)) {
    $parsed = (new Bitrix\Timeclock\AcsParser)->parse($sample);
    $names = array_unique(array_column($parsed['events'], 'card_holder_name'));
    $dates = array_unique(array_column($parsed['events'], 'date'));
    $assert(count($parsed['events']) === 3954, 'sample has 3954 events');
    $assert(count($names) === 100, 'sample has 100 card holders');
    $assert(count($dates) === 8, 'sample has 8 dates');
    $assert($parsed['events'][0]['time'] === '09:00', 'first event time parsed');
    $assert($parsed['begin'] === '2026-11-23', 'begin date parsed');
} else {
    echo "  SKIP  sample file not provided (set ACSM_SAMPLE_XLS)\n";
}

echo $failures === 0 ? "\nALL TESTS PASSED\n" : "\n{$failures} FAILURES\n";
exit($failures === 0 ? 0 : 1);

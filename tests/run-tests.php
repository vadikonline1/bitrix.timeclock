<?php

// Minimal Settings stub: the real class lives inside Bitrix in production.
namespace Bitrix\Timeclock {
    class Settings
    {
        public static function startTime(): string { return '09:00'; }
        public static function endTime(): string { return '18:00'; }
        public static function requiredMinutes(): int { return 480; }
        public static function breakMinutes(): int { return 60; }
        public static function breakPaid(): bool { return false; }
        public static function toleranceMinutes(): int { return 10; }
        public static function pauseThresholdMinutes(): int { return 30; }
        public static function deductRecordedPauses(): bool { return false; }
        public static function workDays(): array { return [1, 2, 3, 4, 5]; }
    }
}

namespace {
require __DIR__.'/../lib/vendor/autoload.php';
require __DIR__.'/../lib/CalculationEngine.php';
require __DIR__.'/../lib/ScheduleService.php';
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

// 08:00-17:00, 60m unpaid break -> 8h norm.
$s8to17 = [
    'start_time' => '08:00', 'end_time' => '17:00',
    'required_minutes' => 480, 'break_minutes' => 60, 'break_paid' => false,
    'tolerance_minutes' => 10, 'pause_threshold_minutes' => 30,
];

$fullDay = $engine->calculate([
    ['event_time' => '08:00', 'direction' => 'in'],
    ['event_time' => '17:00', 'direction' => 'out'],
], $s8to17, true);
$assert($fullDay['worked_minutes'] === 480, '08:00-17:00 minus 60m break is 8h');
$assert($fullDay['expected_minutes'] === 480, 'norm is 8h');
$assert($fullDay['delta_minutes'] === 0, 'full day has zero difference');
$assert($fullDay['status'] === 'on_time', 'full day is on time');

// Arriving 10 minutes early counts in worked time (out - in), inside tolerance.
$earlyArrival = $engine->calculate([
    ['event_time' => '07:50', 'direction' => 'in'],
    ['event_time' => '17:00', 'direction' => 'out'],
], $s8to17, true);
$assert($earlyArrival['worked_minutes'] === 490, 'pre-shift minutes count as worked time');
$assert($earlyArrival['early_arrival_minutes'] === 10, 'early arrival is reported separately');
$assert($earlyArrival['status'] === 'on_time', 'early arrival is not overtime');

// Late arrival, long stay: late but the hours are recovered.
$late = $engine->calculate([
    ['event_time' => '08:25', 'direction' => 'in'],
    ['event_time' => '17:25', 'direction' => 'out'],
], $s8to17, true);
$assert($late['status'] === 'late_recovered', '08:25 arrival is late but recovered');
$assert($late['worked_minutes'] === 480, 'leaving the same delay later gives 8h');

// 09:00-18:00 default with one hour for lunch.
$s9to18 = [
    'start_time' => '09:00', 'end_time' => '18:00',
    'required_minutes' => 480, 'break_minutes' => 60, 'break_paid' => false,
    'tolerance_minutes' => 10, 'pause_threshold_minutes' => 30,
];
$officeDay = $engine->calculate([
    ['event_time' => '08:58', 'direction' => 'in'],
    ['event_time' => '12:00', 'direction' => 'out'],
    ['event_time' => '12:30', 'direction' => 'in'],
    ['event_time' => '18:02', 'direction' => 'out'],
], $s9to18, true);
$assert($officeDay['worked_minutes'] === 484, 'mid-day 30m gap is not a long break');
$assert($officeDay['status'] === 'on_time', '09:00-18:02 is on time');

// Default: a long lunch does not eat the day, only the planned break counts.
$longLunch = $engine->calculate([
    ['event_time' => '09:00', 'direction' => 'in'],
    ['event_time' => '12:00', 'direction' => 'out'],
    ['event_time' => '14:00', 'direction' => 'in'],
    ['event_time' => '18:00', 'direction' => 'out'],
], $s9to18, true);
$assert($longLunch['worked_minutes'] === 480, 'long lunch ignored by default');

$gapsOn = $s9to18;
$gapsOn['deduct_recorded_pauses'] = true;
$gapsDay = $engine->calculate([
    ['event_time' => '09:00', 'direction' => 'in'],
    ['event_time' => '12:00', 'direction' => 'out'],
    ['event_time' => '14:00', 'direction' => 'in'],
    ['event_time' => '18:00', 'direction' => 'out'],
], $gapsOn, true);
$assert($gapsDay['worked_minutes'] === 420, '2h absence is deducted when enabled');

$paid = $s9to18;
$paid['break_paid'] = true;
$paidDay = $engine->calculate([
    ['event_time' => '09:00', 'direction' => 'in'],
    ['event_time' => '18:00', 'direction' => 'out'],
], $paid, true);
$assert($paidDay['worked_minutes'] === 540, 'paid break is not deducted');

$shortDay = $engine->calculate([
    ['event_time' => '09:00', 'direction' => 'in'],
    ['event_time' => '17:30', 'direction' => 'out'],
], $s9to18, true);
$assert($shortDay['status'] === 'early_leave', '17:30 is an early leave');
$assert($shortDay['delta_minutes'] < 0, 'early leave has a negative difference');

$incomplete = $engine->calculate([
    ['event_time' => '09:00', 'direction' => 'in'],
], $s9to18, true);
$assert($incomplete['status'] === 'incomplete', 'missing out is incomplete');

$autoExit = $engine->calculate([
    ['event_time' => '09:00', 'direction' => 'in'],
], $s9to18, true, null, '18:00');
$assert($autoExit['last_out'] === '18:00', 'auto-exit closes an open day');

$absent = $engine->calculate([], $s9to18, true);
$assert($absent['status'] === 'absent' && $absent['delta_minutes'] === -480, 'absent day is -8h');

$remote = $engine->calculate([], $s9to18, true, 'remote');
$assert($remote['status'] === 'remote' && $remote['delta_minutes'] === 0, 'remote day is not absent');

$weekend = $engine->calculate([
    ['event_time' => '10:00', 'direction' => 'in'],
    ['event_time' => '14:00', 'direction' => 'out'],
], $s9to18, false);
$assert($weekend['status'] === 'overtime' && $weekend['worked_minutes'] === 240, 'weekend work is overtime');

echo "ScheduleService\n";
$assert(Bitrix\Timeclock\ScheduleService::spanMinutes('09:00', '18:00') === 540, 'span 09:00-18:00 is 9h');
$assert(Bitrix\Timeclock\ScheduleService::spanMinutes('22:00', '06:00') === 480, 'overnight span is supported');
$legacy = Bitrix\Timeclock\ScheduleService::fromRow([
    'START_TIME' => '09:00', 'REQUIRED_MINUTES' => 540, 'BREAK_MINUTES' => 60, 'WORK_DAYS' => '1,2,3,4,5',
]);
$assert($legacy['end_time'] === '18:00', 'legacy row keeps its end time');
$assert($legacy['required_minutes'] === 480, 'legacy row becomes an 8h norm');
$modern = Bitrix\Timeclock\ScheduleService::fromRow([
    'START_TIME' => '08:00', 'END_TIME' => '17:00', 'REQUIRED_MINUTES' => 480,
    'BREAK_MINUTES' => 60, 'BREAK_PAID' => 'N', 'WORK_DAYS' => '1,2,3,4,5',
]);
$assert($modern['end_time'] === '17:00' && $modern['required_minutes'] === 480, 'modern row is read as saved');

echo "NameMatcher\n";
$matcher = new Bitrix\Timeclock\NameMatcher;
$assert($matcher->score('Irina.Timofeeva', 'Irina Timofeeva') >= 90, 'dot-separated name matches');
$assert($matcher->score('Bordian Alexandru', 'Alexandru Bordian') >= 80, 'reversed name matches');

echo "ScheduleService\n";
$zeroBreak = Bitrix\Timeclock\ScheduleService::fromRow([
    'START_TIME' => '09:00', 'END_TIME' => '18:00', 'BREAK_MINUTES' => 0,
    'BREAK_PAID' => 'N', 'REQUIRED_MINUTES' => 0,
]);
$assert($zeroBreak['required_minutes'] === 480, '0-minute break keeps the 8h norm');
$assert($zeroBreak['end_time'] === '18:00', '0-minute break keeps the planned end');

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
}

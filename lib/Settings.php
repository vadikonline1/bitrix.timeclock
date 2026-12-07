<?php

namespace Bitrix\Timeclock;

use Bitrix\Main\Config\Option;

class Settings
{
    public const MODULE_ID = 'bitrix.timeclock';

    public static function get(string $key, string $default = ''): string
    {
        return (string) Option::get(self::MODULE_ID, $key, $default);
    }

    public static function getInt(string $key, int $default): int
    {
        $value = Option::get(self::MODULE_ID, $key, (string) $default);

        return $value === '' ? $default : (int) $value;
    }

    public static function startTime(): string
    {
        return self::get('DEFAULT_START_TIME', '09:00');
    }

    public static function endTime(): string
    {
        return self::get('DEFAULT_END_TIME', '18:00');
    }

    public static function breakPaid(): bool
    {
        return self::get('BREAK_PAID', 'N') === 'Y';
    }

    public static function requiredMinutes(): int
    {
        return self::getInt('REQUIRED_MINUTES', 480);
    }

    public static function breakMinutes(): int
    {
        return self::getInt('BREAK_MINUTES', 60);
    }

    public static function toleranceMinutes(): int
    {
        return self::getInt('TOLERANCE_MINUTES', 10);
    }

    public static function deductRecordedPauses(): bool
    {
        return self::get('DEDUCT_RECORDED_PAUSES', 'N') === 'Y';
    }

    public static function notifyLate(): bool
    {
        return self::get('NOTIFY_LATE', 'N') === 'Y';
    }

    public static function notifyRemote(): bool
    {
        return self::get('NOTIFY_REMOTE', 'Y') === 'Y';
    }

    public static function pauseThresholdMinutes(): int
    {
        return self::getInt('PAUSE_THRESHOLD_MINUTES', 30);
    }

    /**
     * @return array<int>
     */
    public static function workDays(): array
    {
        $raw = self::get('WORK_DAYS', '1,2,3,4,5');
        $days = array_values(array_filter(array_map('intval', explode(',', $raw)), static fn (int $day) => $day >= 1 && $day <= 7));

        return $days === [] ? [1, 2, 3, 4, 5] : $days;
    }

    public static function adminGroupId(): int
    {
        return self::getInt('ADMIN_GROUP_ID', 1);
    }

    /**
     * @return array<int>
     */
    public static function entryDoorIds(): array
    {
        return self::parseDoorIds(self::get('ENTRY_DOOR_IDS', ''));
    }

    /**
     * @return array<int>
     */
    public static function exitDoorIds(): array
    {
        return self::parseDoorIds(self::get('EXIT_DOOR_IDS', ''));
    }

    public static function autoExitEnabled(): bool
    {
        return self::get('AUTO_EXIT_ENABLED', 'Y') === 'Y';
    }

    public static function autoExitTime(): string
    {
        return self::get('AUTO_EXIT_TIME', '19:00');
    }

    public static function vacationIblockId(): int
    {
        return self::getInt('VACATION_IBLOCK_ID', 1);
    }

    public static function vacationUserProperty(): string
    {
        return self::get('VACATION_USER_PROPERTY', '');
    }

    public static function vacationFromProperty(): string
    {
        return self::get('VACATION_FROM_PROPERTY', '');
    }

    public static function vacationToProperty(): string
    {
        return self::get('VACATION_TO_PROPERTY', '');
    }

    public static function retentionMonths(): int
    {
        return max(1, self::getInt('RETENTION_MONTHS', 12));
    }

    public static function doorId(string $door): ?int
    {
        if (preg_match('/\((\d+)\)\s*$/', $door, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * @return array<int>
     */
    private static function parseDoorIds(string $value): array
    {
        $ids = array_map('intval', preg_split('/[^0-9]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return array_values(array_unique(array_filter($ids)));
    }

    public static function save(array $values): void
    {
        foreach ($values as $key => $value) {
            Option::set(self::MODULE_ID, $key, (string) $value);
        }

        // Defaults are cached per request; settings changed mid-request must win.
        if (class_exists(ScheduleService::class)) {
            ScheduleService::flush();
        }
    }
}

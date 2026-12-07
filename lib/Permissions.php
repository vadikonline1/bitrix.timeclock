<?php

namespace Bitrix\Timeclock;

use Bitrix\Timeclock\EmployeeTable;
use Bitrix\Timeclock\PermissionTable;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;

class Permissions
{
    public const ACCESS_SETTINGS = 'settings';
    public const ACCESS_VIEWER = 'viewer';

    private static ?string $accessCache = null;

    public static function user(): ?\CUser
    {
        global $USER;

        return $USER instanceof \CUser ? $USER : null;
    }

    public static function userId(): int
    {
        return (int) (self::user()?->GetID() ?? 0);
    }

    public static function isAdmin(): bool
    {
        $user = self::user();

        if (! $user || ! $user->IsAuthorized()) {
            return false;
        }

        if ($user->IsAdmin()) {
            return true;
        }

        return in_array(Settings::adminGroupId(), array_map('intval', $user->GetUserGroupArray()), true);
    }

    public static function accessLevel(): string
    {
        if (self::isAdmin()) {
            return self::ACCESS_SETTINGS;
        }

        if (self::$accessCache !== null) {
            return self::$accessCache;
        }

        $user = self::user();
        if (! $user || ! $user->IsAuthorized()) {
            return self::$accessCache = '';
        }

        $groups = array_map('intval', $user->GetUserGroupArray());
        $level = '';

        $moduleGroupId = (int) Option::get(Settings::MODULE_ID, 'timeclock_group_id', 0);
        if ($moduleGroupId > 0 && in_array($moduleGroupId, $groups, true)) {
            return self::$accessCache = self::ACCESS_SETTINGS;
        }

        if ($groups !== []) {
            $rows = PermissionTable::getList([
                'filter' => ['@GROUP_ID' => $groups],
            ])->fetchAll();

            foreach ($rows as $row) {
                if ($row['ACCESS_LEVEL'] === self::ACCESS_SETTINGS) {
                    return self::$accessCache = self::ACCESS_SETTINGS;
                }

                if ($row['ACCESS_LEVEL'] === self::ACCESS_VIEWER) {
                    $level = self::ACCESS_VIEWER;
                }
            }
        }

        return self::$accessCache = $level;
    }

    public static function canManageSettings(): bool
    {
        return self::accessLevel() === self::ACCESS_SETTINGS;
    }

    public static function canViewAll(): bool
    {
        return in_array(self::accessLevel(), [self::ACCESS_SETTINGS, self::ACCESS_VIEWER], true);
    }

    /**
     * @return array<int>|null Null means all employees are visible.
     */
    public static function visibleEmployeeIds(): ?array
    {
        if (self::canViewAll()) {
            return null;
        }

        $user = self::user();
        if (! $user || ! $user->IsAuthorized()) {
            return [];
        }

        $employeeIds = [];

        $own = EmployeeTable::getList([
            'select' => ['ID'],
            'filter' => ['=BITRIX_USER_ID' => self::userId()],
        ])->fetch();

        if ($own) {
            $employeeIds[] = (int) $own['ID'];
        }

        $departmentIds = self::managerDepartmentIds();

        if ($departmentIds !== []) {
            $rows = EmployeeTable::getList([
                'select' => ['ID'],
                'filter' => ['@DEPARTMENT_ID' => $departmentIds, '=ACTIVE' => 'Y'],
            ])->fetchAll();

            foreach ($rows as $row) {
                $employeeIds[] = (int) $row['ID'];
            }
        }

        return array_values(array_unique($employeeIds));
    }

    /**
     * Departments where the current user is manager (including subdepartments).
     *
     * @return array<int>
     */
    public static function managerDepartmentIds(): array
    {
        $userId = self::userId();
        if (! $userId) {
            return [];
        }

        $ids = [];

        if (Loader::includeModule('intranet') && class_exists('CIntranetUtils')) {
            try {
                $subordinate = \CIntranetUtils::GetSubordinateDepts($userId);
                if (is_array($subordinate)) {
                    foreach ($subordinate as $item) {
                        $id = is_array($item) ? (int) ($item['ID'] ?? 0) : (int) $item;
                        if ($id > 0) {
                            $ids[] = $id;
                        }
                    }
                }
            } catch (\Throwable) {
            }
        }

        // Fallback for portals where the intranet helper is unavailable.
        if ($ids === []) {
            try {
                $connection = \Bitrix\Main\Application::getConnection();
                $helper = $connection->getSqlHelper();
                $rows = $connection->query(
                    'SELECT ID FROM b_intranet_department WHERE UF_HEAD = '.(int) $userId
                )->fetchAll();

                foreach ($rows as $row) {
                    $ids[] = (int) $row['ID'];
                }
            } catch (\Throwable) {
            }
        }

        return array_values(array_unique($ids));
    }

    public static function employeeForUser(?int $userId = null): ?array
    {
        $userId = $userId ?? self::userId();
        if (! $userId) {
            return null;
        }

        $row = EmployeeTable::getList([
            'filter' => ['=BITRIX_USER_ID' => $userId],
            'limit' => 1,
        ])->fetch();

        return $row ?: null;
    }

    public static function canSeeEmployee(int $employeeId): bool
    {
        $visible = self::visibleEmployeeIds();

        return $visible === null || in_array($employeeId, $visible, true);
    }

    public static function canEditEmployee(int $employeeId): bool
    {
        if (self::canManageSettings()) {
            return true;
        }

        $visible = self::visibleEmployeeIds();

        return $visible !== null && in_array($employeeId, $visible, true);
    }

    public static function isManager(): bool
    {
        return self::managerDepartmentIds() !== [];
    }

    public static function accessLabel(string $level): string
    {
        return match ($level) {
            self::ACCESS_SETTINGS => 'Setări complete',
            self::ACCESS_VIEWER => 'Doar vizualizare',
            default => 'Fără acces',
        };
    }

    public static function resetCache(): void
    {
        self::$accessCache = null;
    }
}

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

    /**
     * Full company visibility is reserved for administrators and the module's
     * settings group. A viewer only sees their own team.
     */
    public static function canViewAll(): bool
    {
        return self::accessLevel() === self::ACCESS_SETTINGS;
    }

    /**
     * @return array<int>|null Null means all employees are visible.
     */
    public static function visibleEmployeeIds(): ?array
    {
        if (self::canManageSettings()) {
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

        // Subordinates from the HR company structure: the user's own members
        // and everyone in the departments they supervise.
        $nodes = self::hrSubtreeNodeIds(self::hrHeadNodeIds(self::userId()));
        if ($nodes !== []) {
            $userIds = self::hrUserIdsInNodes($nodes);
            if ($userIds !== []) {
                $rows = EmployeeTable::getList([
                    'select' => ['ID'],
                    'filter' => ['@BITRIX_USER_ID' => $userIds, '=ACTIVE' => 'Y'],
                ])->fetchAll();

                foreach ($rows as $row) {
                    $employeeIds[] = (int) $row['ID'];
                }
            }
        } else {
            // Legacy intranet departments fallback.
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
        }

        return array_values(array_unique($employeeIds));
    }

    /**
     * HR nodes where the user is HEAD or DEPUTY_HEAD.
     *
     * @return array<int>
     */
    public static function hrHeadNodeIds(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        try {
            $connection = \Bitrix\Main\Application::getConnection();
            $rows = $connection->query(
                'SELECT DISTINCT m.NODE_ID, r.NAME FROM b_hr_structure_node_member m'
                .' LEFT JOIN b_hr_structure_node_member_role mr ON mr.MEMBER_ID = m.ID'
                .' LEFT JOIN b_hr_structure_role r ON r.ID = mr.ROLE_ID'
                .' WHERE m.ENTITY_ID = '.(int) $userId
            )->fetchAll();
        } catch (\Throwable) {
            return [];
        }

        $nodes = [];
        foreach ($rows as $row) {
            $role = strtoupper((string) ($row['NAME'] ?? ''));
            if ((str_contains($role, 'HEAD') || str_contains($role, 'SUPERVISOR')) && ! str_contains($role, 'DEPUTY')) {
                $nodes[] = (int) $row['NODE_ID'];
            }
        }

        return array_values(array_unique($nodes));
    }

    /**
     * @param  array<int>  $roots
     * @return array<int>
     */
    public static function hrSubtreeNodeIds(array $roots): array
    {
        $roots = array_values(array_unique(array_filter($roots)));
        if ($roots === []) {
            return [];
        }

        $all = $roots;
        $frontier = $roots;

        try {
            $connection = \Bitrix\Main\Application::getConnection();

            for ($depth = 0; $depth < 10 && $frontier !== []; $depth++) {
                $rows = $connection->query(
                    'SELECT ID FROM b_hr_structure_node WHERE PARENT_ID IN ('.implode(',', $frontier).')'
                )->fetchAll();

                $frontier = [];
                foreach ($rows as $row) {
                    $id = (int) $row['ID'];
                    if (! in_array($id, $all, true)) {
                        $all[] = $id;
                        $frontier[] = $id;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return $all;
    }

    /**
     * @param  array<int>  $nodes
     * @return array<int>
     */
    public static function hrUserIdsInNodes(array $nodes): array
    {
        if ($nodes === []) {
            return [];
        }

        try {
            $rows = \Bitrix\Main\Application::getConnection()->query(
                'SELECT DISTINCT ENTITY_ID FROM b_hr_structure_node_member'
                .' WHERE ENTITY_TYPE = \'USER\' AND NODE_ID IN ('.implode(',', array_map('intval', $nodes)).')'
            )->fetchAll();
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_unique(array_map(static fn ($row) => (int) $row['ENTITY_ID'], $rows ?: [])));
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
        return self::hrHeadNodeIds(self::userId()) !== [] || self::managerDepartmentIds() !== [];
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

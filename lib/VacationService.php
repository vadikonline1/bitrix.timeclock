<?php

namespace Bitrix\Timeclock;

use Bitrix\Main\Application;
use Bitrix\Main\Loader;

/**
 * Reads vacation/leave elements directly from the infoblock tables.
 * Avoids CIBlockElement user-property formatting (getFullName on deleted users).
 */
class VacationService
{
    private static ?array $items = null;

    /**
     * @return array<int, array{employee_id:int,from:string,to:string,title:string}>
     */
    public static function all(): array
    {
        if (self::$items !== null) {
            return self::$items;
        }

        try {
            self::$items = self::load();
        } catch (\Throwable) {
            self::$items = [];
        }

        return self::$items;
    }

    /**
     * @return array<int, array{employee_id:int,from:string,to:string,title:string}>
     */
    private static function load(): array
    {
        $iblockId = Settings::vacationIblockId();
        if ($iblockId <= 0 || ! Loader::includeModule('iblock')) {
            return [];
        }

        $connection = Application::getConnection();
        $helper = $connection->getSqlHelper();

        $properties = $connection->query(
            'SELECT ID, CODE, NAME FROM b_iblock_property WHERE IBLOCK_ID = '.(int) $iblockId.' AND ACTIVE = \'Y\''
        )->fetchAll();

        $byId = [];
        $byCode = [];
        foreach ($properties as $property) {
            $byId[(int) $property['ID']] = $property;
            if (! empty($property['CODE'])) {
                $byCode[(string) $property['CODE']] = $property;
            }
        }

        $userCode = Settings::vacationUserProperty() ?: self::detectUserProperty($byCode);
        $fromCode = Settings::vacationFromProperty() ?: self::detectFromProperty($byCode);
        $toCode = Settings::vacationToProperty() ?: self::detectToProperty($byCode);

        $userId = $userCode !== '' && isset($byCode[$userCode]) ? (int) $byCode[$userCode]['ID'] : 0;
        $fromId = $fromCode !== '' && isset($byCode[$fromCode]) ? (int) $byCode[$fromCode]['ID'] : 0;
        $toId = $toCode !== '' && isset($byCode[$toCode]) ? (int) $byCode[$toCode]['ID'] : 0;

        $elements = $connection->query(
            'SELECT ID, NAME, ACTIVE_FROM, ACTIVE_TO, CREATED_BY FROM b_iblock_element WHERE IBLOCK_ID = '.(int) $iblockId." AND ACTIVE = 'Y' ORDER BY ID DESC"
        )->fetchAll();

        if ($elements === []) {
            return [];
        }

        $elementIds = array_map('intval', array_column($elements, 'ID'));
        $propertyIds = array_values(array_filter([$userId, $fromId, $toId]));

        $values = [];
        if ($propertyIds !== []) {
            $rows = $connection->query(
                'SELECT IBLOCK_ELEMENT_ID, IBLOCK_PROPERTY_ID, VALUE FROM b_iblock_element_property WHERE IBLOCK_ELEMENT_ID IN ('.implode(',', $elementIds).')'
                .' AND IBLOCK_PROPERTY_ID IN ('.implode(',', $propertyIds).')'
            )->fetchAll();

            foreach ($rows as $row) {
                $values[(int) $row['IBLOCK_ELEMENT_ID']][(int) $row['IBLOCK_PROPERTY_ID']] = (string) $row['VALUE'];
            }
        }

        $employees = EmployeeTable::getList([
            'select' => ['ID', 'CARD_HOLDER_NAME', 'BITRIX_USER_ID'],
        ])->fetchAll();

        $byUser = [];
        $byName = [];
        foreach ($employees as $employee) {
            if (! empty($employee['BITRIX_USER_ID'])) {
                $byUser[(int) $employee['BITRIX_USER_ID']] = (int) $employee['ID'];
            }
            $byName[self::normalizeName((string) $employee['CARD_HOLDER_NAME'])] = (int) $employee['ID'];
        }

        $items = [];

        foreach ($elements as $element) {
            $elementId = (int) $element['ID'];
            $elementValues = $values[$elementId] ?? [];

            $userValue = $userId ? ($elementValues[$userId] ?? null) : null;
            if ($userValue === null || $userValue === '') {
                $userValue = (string) ($element['CREATED_BY'] ?? '');
            }

            $employeeId = 0;
            if (is_numeric($userValue) && (int) $userValue > 0) {
                $employeeId = $byUser[(int) $userValue] ?? 0;
            } else {
                $employeeId = $byName[self::normalizeName((string) $userValue)] ?? 0;
            }

            if (! $employeeId) {
                continue;
            }

            $from = $fromId ? self::normalizeDate((string) ($elementValues[$fromId] ?? '')) : '';
            $to = $toId ? self::normalizeDate((string) ($elementValues[$toId] ?? '')) : '';

            if ($from === '') {
                $from = self::normalizeDate((string) ($element['ACTIVE_FROM'] ?? ''));
            }
            if ($to === '') {
                $to = self::normalizeDate((string) ($element['ACTIVE_TO'] ?? ''));
            }
            if ($from === '') {
                continue;
            }
            if ($to === '' || $to < $from) {
                $to = $from;
            }

            $items[] = [
                'employee_id' => $employeeId,
                'from' => $from,
                'to' => $to,
                'title' => (string) ($element['NAME'] ?? ''),
            ];
        }

        return $items;
    }

    /**
     * @param  array<int, array{employee_id:int,from:string,to:string,title:string}>  $items
     */
    public static function find(array $items, int $employeeId, string $date): ?array
    {
        foreach ($items as $item) {
            if ($item['employee_id'] === $employeeId && $date >= $item['from'] && $date <= $item['to']) {
                return $item;
            }
        }

        return null;
    }

    public static function count(): int
    {
        return count(self::all());
    }

    /**
     * @return array<int, array<string,string>>
     */
    public static function diagnostic(): array
    {
        $iblockId = Settings::vacationIblockId();
        if ($iblockId <= 0 || ! Loader::includeModule('iblock')) {
            return [];
        }

        try {
            $connection = Application::getConnection();
            $rows = $connection->query(
                'SELECT CODE, NAME FROM b_iblock_property WHERE IBLOCK_ID = '.(int) $iblockId." AND ACTIVE = 'Y' ORDER BY SORT"
            )->fetchAll();

            return array_map(static fn (array $row) => [
                'code' => (string) ($row['CODE'] ?? ''),
                'name' => (string) ($row['NAME'] ?? ''),
            ], $rows);
        } catch (\Throwable) {
            return [];
        }
    }

    private static function detectUserProperty(array $byCode): string
    {
        foreach ($byCode as $code => $property) {
            $haystack = mb_strtolower($code.' '.($property['NAME'] ?? ''));
            if (str_contains($haystack, 'user') || str_contains($haystack, 'employee')
                || str_contains($haystack, 'сотруд') || str_contains($haystack, 'работник')) {
                return (string) $code;
            }
        }

        return '';
    }

    private static function detectFromProperty(array $byCode): string
    {
        foreach ($byCode as $code => $property) {
            $haystack = mb_strtolower($code.' '.($property['NAME'] ?? ''));
            if (str_contains($haystack, 'from') || str_contains($haystack, 'start') || str_contains($haystack, 'начал')) {
                return (string) $code;
            }
        }

        return '';
    }

    private static function detectToProperty(array $byCode): string
    {
        foreach ($byCode as $code => $property) {
            $haystack = mb_strtolower($code.' '.($property['NAME'] ?? ''));
            if (str_contains($haystack, 'to') || str_contains($haystack, 'end') || str_contains($haystack, 'оконч')) {
                return (string) $code;
            }
        }

        return '';
    }

    public static function normalizeDate(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $matches)) {
            return $matches[1].'-'.$matches[2].'-'.$matches[3];
        }

        if (preg_match('#^(\d{1,2})[./](\d{1,2})[./](\d{4})#', $value, $matches)) {
            return sprintf('%04d-%02d-%02d', (int) $matches[3], (int) $matches[2], (int) $matches[1]);
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? '' : date('Y-m-d', $timestamp);
    }

    private static function normalizeName(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $transliterated = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if ($transliterated !== false) {
            $value = $transliterated;
        }

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $value) ?? '');
    }
}

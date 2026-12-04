<?php

namespace Bitrix\Timeclock;

use Bitrix\Main\Config\Option;

/**
 * Rewrites legacy non-ISO date values (dd.mm.yyyy / dd/mm/yyyy) into Y-m-d.
 *
 * Every date column in the module is a varchar, so a single legacy value makes
 * SQL comparisons (>= / <= / BETWEEN) silently return nothing. Repairing the
 * rows once removes that whole class of bug.
 */
class DateRepair
{
    private const MODULE_ID = 'bitrix.timeclock';
    private const FLAG = 'LAST_DATE_REPAIR';

    /**
     * @return array<string,int> table => repaired rows
     */
    public static function run(): array
    {
        $connection = \Bitrix\Main\Application::getConnection();
        $map = [
            'b_bitrix_timeclock_event' => ['EVENT_DATE'],
            'b_bitrix_timeclock_session' => ['SESSION_DATE'],
            'b_bitrix_timeclock_remote' => ['REMOTE_DATE'],
            'b_bitrix_timeclock_schedule' => ['VALID_FROM', 'VALID_TO'],
            'b_bitrix_timeclock_batch' => ['PERIOD_FROM', 'PERIOD_TO'],
        ];

        $result = [];

        foreach ($map as $table => $columns) {
            $result[$table] = 0;

            try {
                $where = [];
                foreach ($columns as $column) {
                    $where[] = $column." <> '' AND ".$column." NOT REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}'";
                }

                $res = $connection->query(
                    'SELECT ID, '.implode(', ', $columns).' FROM '.$table
                    .' WHERE '.implode(' OR ', $where)
                );
            } catch (\Throwable) {
                continue;
            }

            while ($row = $res->fetch()) {
                $set = [];
                foreach ($columns as $column) {
                    $current = (string) ($row[$column] ?? '');
                    if ($current === '') {
                        continue;
                    }
                    $normalized = VacationService::normalizeDate($current);
                    if ($normalized === '' || $normalized === $current) {
                        continue;
                    }
                    $set[$column] = $normalized;
                }

                if ($set === []) {
                    continue;
                }

                $assignments = [];
                foreach ($set as $column => $value) {
                    $assignments[] = $column." = '".$connection->getSqlHelper()->forSql($value)."'";
                }

                $connection->queryExecute(
                    'UPDATE '.$table.' SET '.implode(', ', $assignments).' WHERE ID = '.(int) $row['ID']
                );
                $result[$table]++;
            }
        }

        Option::set(self::MODULE_ID, self::FLAG, (string) time());

        return $result;
    }

    /**
     * Runs the repair at most once per day per portal.
     *
     * @return array<string,int>
     */
    public static function runOncePerDay(): array
    {
        $last = (int) Option::get(self::MODULE_ID, self::FLAG, '0');

        if ($last > 0 && (time() - $last) < 86400) {
            return [];
        }

        try {
            return self::run();
        } catch (\Throwable) {
            return [];
        }
    }
}

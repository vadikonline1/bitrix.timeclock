<?php

namespace Bitrix\Timeclock;

/**
 * Daily retention cleanup. Keeps the last N months (default 12).
 */
class Cleanup
{
    public static function run(): string
    {
        self::deleteOldNow();

        return '\\Bitrix\\Timeclock\\Cleanup::run();';
    }

    /**
     * @return array{events:int,sessions:int,remotes:int,batches:int,cutoff:string}
     */
    public static function deleteOldNow(): array
    {
        global $DB;

        $months = Settings::retentionMonths();
        $cutoff = date('Y-m-d', strtotime('-'.$months.' months'));
        $cutoffDateTime = $cutoff.' 00:00:00';
        $safeCutoff = $DB->ForSql($cutoff);
        $safeDateTime = $DB->ForSql($cutoffDateTime);

        $counts = ['events' => 0, 'sessions' => 0, 'remotes' => 0, 'batches' => 0, 'cutoff' => $cutoff];

        foreach ([
            'events' => ['b_bitrix_timeclock_event', 'EVENT_DATE'],
            'sessions' => ['b_bitrix_timeclock_session', 'SESSION_DATE'],
            'remotes' => ['b_bitrix_timeclock_remote', 'REMOTE_DATE'],
        ] as $key => [$table, $column]) {
            $counts[$key] = (int) $DB->Query(
                "SELECT COUNT(*) AS CNT FROM ".$table." WHERE ".$column." < '".$safeCutoff."'"
            )->Fetch()['CNT'];

            $DB->Query("DELETE FROM ".$table." WHERE ".$column." < '".$safeCutoff."'");
        }

        $counts['batches'] = (int) $DB->Query(
            "SELECT COUNT(*) AS CNT FROM b_bitrix_timeclock_batch WHERE CREATED_AT < '".$safeDateTime."'"
        )->Fetch()['CNT'];

        $DB->Query(
            "DELETE FROM b_bitrix_timeclock_batch WHERE CREATED_AT < '".$safeDateTime."'"
        );

        return $counts;
    }
}

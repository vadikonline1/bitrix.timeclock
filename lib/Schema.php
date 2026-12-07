<?php

namespace Bitrix\Timeclock;

/**
 * Idempotent schema and stub maintenance.
 * Module may live in /local/modules (standard) or /bitrix/modules (legacy).
 */
class Schema
{
    public const VERSION = '1.1.1';

    /**
     * Idempotent structural upgrades. Runs once per module version, on the first
     * admin/public request after deploy, so no manual SQL is ever needed.
     *
     * @return array<int,string>
     */
    public static function migrate(): array
    {
        if (Settings::get('SCHEMA_VERSION', '') === self::VERSION) {
            return [];
        }

        $connection = \Bitrix\Main\Application::getConnection();
        $report = [];

        $step = static function (string $label, callable $action) use (&$report): void {
            try {
                $action();
                $report[] = 'OK: '.$label;
            } catch (\Throwable $exception) {
                // "Duplicate column name" just means a previous attempt already ran.
                $report[] = 'SKIP: '.$label.' ('.$exception->getMessage().')';
            }
        };

        $step('employee.USE_CUSTOM_SCHEDULE', static function () use ($connection): void {
            $connection->queryExecute(
                "ALTER TABLE b_bitrix_timeclock_employee ADD COLUMN USE_CUSTOM_SCHEDULE CHAR(1) NOT NULL DEFAULT 'N'"
            );
        });

        $step('schedule.END_TIME', static function () use ($connection): void {
            $connection->queryExecute(
                'ALTER TABLE b_bitrix_timeclock_schedule ADD COLUMN END_TIME VARCHAR(5) NULL'
            );
        });

        $step('schedule.BREAK_PAID', static function () use ($connection): void {
            $connection->queryExecute(
                "ALTER TABLE b_bitrix_timeclock_schedule ADD COLUMN BREAK_PAID CHAR(1) NOT NULL DEFAULT 'N'"
            );
        });

        $step('session.NOTIFY_SENT', static function () use ($connection): void {
            $connection->queryExecute(
                "ALTER TABLE b_bitrix_timeclock_session ADD COLUMN NOTIFY_SENT CHAR(1) NOT NULL DEFAULT 'N'"
            );
        });

        // Legacy rows: REQUIRED_MINUTES used to mean "planned presence" and the
        // break was added on top. Convert them to end_time + effective norm.
        $step('backfill schedule end/norm', static function () use ($connection): void {
            $res = $connection->query(
                'SELECT ID, START_TIME, REQUIRED_MINUTES, BREAK_MINUTES FROM b_bitrix_timeclock_schedule'
                .' WHERE END_TIME IS NULL OR END_TIME = \'\''
            );
            while ($row = $res->fetch()) {
                $start = ScheduleService::normalizeTime((string) $row['START_TIME'], ScheduleService::DEFAULT_START);
                $presence = max(60, (int) $row['REQUIRED_MINUTES']);
                $break = max(0, min(240, (int) $row['BREAK_MINUTES']));
                $end = ScheduleService::addMinutes($start, $presence);
                $norm = max(60, $presence - $break);

                $connection->queryExecute(
                    'UPDATE b_bitrix_timeclock_schedule SET END_TIME = \''.$end.'\', REQUIRED_MINUTES = '.$norm
                    .' WHERE ID = '.(int) $row['ID']
                );
            }
        });

        // Anyone who already had a personal row keeps it enabled.
        $step('enable custom schedules', static function () use ($connection): void {
            $connection->queryExecute(
                'UPDATE b_bitrix_timeclock_employee SET USE_CUSTOM_SCHEDULE = \'Y\' '
                .'WHERE ID IN (SELECT EMPLOYEE_ID FROM b_bitrix_timeclock_schedule WHERE EMPLOYEE_ID IS NOT NULL)'
            );
        });

        // Global option: same shift of meaning as the schedule rows.
        $step('migrate global default', static function (): void {
            if (Settings::get('SCHEDULE_MIGRATED', '') === 'Y') {
                return;
            }

            // getRealValue ignores default_option.php, so a fresh install (no stored
            // value) is never mistaken for an old one.
            $stored = \Bitrix\Main\Config\Option::getRealValue(Settings::MODULE_ID, 'REQUIRED_MINUTES');
            if ($stored !== null && $stored !== '') {
                $presence = max(60, (int) $stored);
                $break = Settings::getInt('BREAK_MINUTES', 60);
                $start = Settings::startTime();
                Settings::save([
                    'DEFAULT_END_TIME' => ScheduleService::addMinutes($start, $presence),
                    'REQUIRED_MINUTES' => $break === 0
                        ? min($presence, ScheduleService::DEFAULT_REQUIRED)
                        : max(60, $presence - $break),
                ]);
            }

            Settings::save(['SCHEDULE_MIGRATED' => 'Y']);
        });

        // Existing sessions were computed with the old formula: ask for one rebuild.
        try {
            if ((int) $connection->queryScalar('SELECT COUNT(*) FROM b_bitrix_timeclock_session') > 0) {
                Settings::save(['NEEDS_RECALC' => 'Y']);
            }
        } catch (\Throwable) {
            // Fresh install or missing table: nothing to rebuild.
        }

        Settings::save(['SCHEMA_VERSION' => self::VERSION]);

        return $report;
    }

    public static function adminPages(): array
    {
        return [
            'admin' => 'bitrix_timeclock_admin.php',
        ];
    }

    public static function publicPages(): array
    {
        return [
            'index' => 'index.php',
            'export' => 'export.php',
        ];
    }

    public static function buildAdminStub(string $pageName): string
    {
        return '<?php
// Auto-generated stub - TimeClock ACSM module (do not edit manually).
$__timeclock_root = is_dir($_SERVER["DOCUMENT_ROOT"]."/local/modules/bitrix.timeclock")
    ? $_SERVER["DOCUMENT_ROOT"]."/local/modules/bitrix.timeclock"
    : $_SERVER["DOCUMENT_ROOT"]."/bitrix/modules/bitrix.timeclock";
require_once($_SERVER["DOCUMENT_ROOT"]."/bitrix/modules/main/include/prolog_admin_before.php");
require_once($__timeclock_root."/admin/pages/'.$pageName.'.php");
require($_SERVER["DOCUMENT_ROOT"]."/bitrix/modules/main/include/epilog_admin.php");
?>';
    }

    public static function buildPublicStub(string $filePath): string
    {
        return '<?php
// Auto-generated stub - TimeClock ACSM module (do not edit manually).
$__timeclock_root = is_dir($_SERVER["DOCUMENT_ROOT"]."/local/modules/bitrix.timeclock")
    ? $_SERVER["DOCUMENT_ROOT"]."/local/modules/bitrix.timeclock"
    : $_SERVER["DOCUMENT_ROOT"]."/bitrix/modules/bitrix.timeclock";
require_once($__timeclock_root."/public/'.$filePath.'");
?>';
    }

    /**
     * @return array{ok:bool,report:array<int,string>}
     */
    public static function refreshAdminStubs(): array
    {
        $report = [];
        $adminDir = $_SERVER['DOCUMENT_ROOT'].'/bitrix/admin';

        if (! is_dir($adminDir) || ! is_writable($adminDir)) {
            return ['ok' => false, 'report' => ['Admin directory is not writable: '.$adminDir]];
        }

        foreach (self::adminPages() as $pageName => $fileName) {
            $stubFile = $adminDir.'/'.$fileName;
            if (@file_put_contents($stubFile, self::buildAdminStub($pageName)) !== false) {
                @chmod($stubFile, 0644);
                $report[] = 'OK: '.$fileName;
            } else {
                $report[] = 'ERR: could not write '.$fileName;
            }
        }

        return ['ok' => true, 'report' => $report];
    }

    /**
     * @return array{ok:bool,report:array<int,string>}
     */
    public static function refreshPublicStubs(?string $publicPath = null): array
    {
        $publicPath = $publicPath ?: $_SERVER['DOCUMENT_ROOT'].'/timeclock';
        $report = [];

        @mkdir($publicPath, 0755, true);

        foreach (self::publicPages() as $pageName => $fileName) {
            $target = $publicPath.'/'.$fileName;
            $dir = dirname($target);
            if (! is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }

            if (@file_put_contents($target, self::buildPublicStub($fileName)) !== false) {
                @chmod($target, 0644);
                $report[] = 'OK: '.$fileName;
            } else {
                $report[] = 'ERR: could not write '.$fileName;
            }
        }

        return ['ok' => true, 'report' => $report];
    }

    /**
     * Verifies that the expected tables exist. Used by the admin UI.
     *
     * @return array{ok:bool,report:array<int,string>}
     */
    public static function ensureUpToDate(): array
    {
        try {
            self::migrate();
        } catch (\Throwable) {
            // Report below still lists what is missing.
        }

        $tables = [
            'b_bitrix_timeclock_employee',
            'b_bitrix_timeclock_event',
            'b_bitrix_timeclock_session',
            'b_bitrix_timeclock_schedule',
            'b_bitrix_timeclock_remote',
            'b_bitrix_timeclock_batch',
            'b_bitrix_timeclock_permission',
        ];
        $report = [];

        try {
            $connection = \Bitrix\Main\Application::getConnection();
            foreach ($tables as $table) {
                try {
                    $connection->query('SELECT 1 FROM '.$table.' LIMIT 1');
                    $report[] = 'OK: '.$table;
                } catch (\Throwable $exception) {
                    $report[] = 'MISSING: '.$table;
                }
            }

        } catch (\Throwable $exception) {
            return ['ok' => false, 'report' => [$exception->getMessage()]];
        }

        return ['ok' => true, 'report' => $report];
    }
}

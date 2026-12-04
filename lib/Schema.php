<?php

namespace Bitrix\Timeclock;

/**
 * Idempotent schema and stub maintenance.
 * Module may live in /local/modules (standard) or /bitrix/modules (legacy).
 */
class Schema
{
    public const VERSION = '1.0.0';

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

<?php

use Bitrix\Main\Config\Option;
use Bitrix\Main\ModuleManager;

class bitrix_timeclock extends CModule
{
    public $MODULE_ID = 'bitrix.timeclock';
    public $MODULE_VERSION;
    public $MODULE_VERSION_DATE;
    public $MODULE_NAME = 'TimeClock ACSM';
    public $MODULE_DESCRIPTION = 'Employee attendance based on ACS access-control exports';
    public $PARTNER_NAME = 'vadikonline1';
    public $PARTNER_URI = 'https://github.com/vadikonline1/bitrix.timeclock/';

    public function __construct()
    {
        $arModuleVersion = [];
        include __DIR__.'/version.php';
        $this->MODULE_VERSION = $arModuleVersion['VERSION'];
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
    }

    public function DoInstall()
    {
        global $APPLICATION;

        $this->InstallDB();
        $this->InstallFiles();
        $this->InstallUserGroup();
        $this->CreatePublicFolder();
        $this->InstallDefaultOptions();
        $this->InstallAgents();

        ModuleManager::registerModule($this->MODULE_ID);

        $APPLICATION->IncludeAdminFile(
            'Installing module '.$this->MODULE_ID,
            __DIR__.'/step.php'
        );

        return true;
    }

    public function DoUninstall()
    {
        global $APPLICATION;

        $this->UnInstallAgents();
        $this->UnInstallDB();
        $this->UnInstallFiles();

        Option::delete($this->MODULE_ID);

        ModuleManager::unRegisterModule($this->MODULE_ID);

        $APPLICATION->IncludeAdminFile(
            'Uninstalling module '.$this->MODULE_ID,
            __DIR__.'/unstep.php'
        );

        return true;
    }

    public function InstallDB()
    {
        global $DB;

        $sql = file_get_contents(__DIR__.'/db/install.sql');
        if ($sql) {
            foreach (explode(';', $sql) as $query) {
                $query = trim($query);
                if ($query !== '') {
                    $DB->Query($query);
                }
            }
        }

        return true;
    }

    public function UnInstallDB()
    {
        global $DB;

        $DB->Query('SET FOREIGN_KEY_CHECKS = 0');
        $tables = [
            'b_bitrix_timeclock_event',
            'b_bitrix_timeclock_session',
            'b_bitrix_timeclock_remote',
            'b_bitrix_timeclock_schedule',
            'b_bitrix_timeclock_employee',
            'b_bitrix_timeclock_batch',
            'b_bitrix_timeclock_permission',
        ];

        foreach ($tables as $table) {
            $DB->Query('DROP TABLE IF EXISTS '.$table);
        }

        $DB->Query('SET FOREIGN_KEY_CHECKS = 1');

        return true;
    }

    public function InstallFiles()
    {
        if (! class_exists('Bitrix\Timeclock\Schema')) {
            @require_once __DIR__.'/../lib/Schema.php';
        }

        if (class_exists('Bitrix\Timeclock\Schema')) {
            \Bitrix\Timeclock\Schema::refreshAdminStubs();
        }

        return true;
    }

    public function UnInstallFiles()
    {
        $adminDir = $_SERVER['DOCUMENT_ROOT'].'/bitrix/admin';
        foreach (['bitrix_timeclock_admin.php'] as $file) {
            $path = $adminDir.'/'.$file;
            if (file_exists($path)) {
                @unlink($path);
            }
        }

        $publicDir = $_SERVER['DOCUMENT_ROOT'].'/timeclock';
        if (is_dir($publicDir)) {
            $this->deleteDirectory($publicDir);
        }

        return true;
    }

    public function deleteDirectory($dir)
    {
        if (! file_exists($dir)) {
            return true;
        }
        if (! is_dir($dir)) {
            return unlink($dir);
        }

        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            if (! $this->deleteDirectory($dir.DIRECTORY_SEPARATOR.$item)) {
                return false;
            }
        }

        return rmdir($dir);
    }

    public function InstallUserGroup()
    {
        global $APPLICATION;

        $groupId = null;
        $dbGroup = CGroup::GetList('', '', ['STRING_ID' => 'BITRIX_TIMECLOCK_GROUP']);
        if ($arGroup = $dbGroup->Fetch()) {
            $groupId = $arGroup['ID'];
        }

        if (! $groupId) {
            $cGroup = new CGroup();
            $groupId = $cGroup->Add([
                'NAME' => 'TimeClock ACSM',
                'STRING_ID' => 'BITRIX_TIMECLOCK_GROUP',
                'DESCRIPTION' => 'Users with access to the TimeClock ACSM module',
                'ACTIVE' => 'Y',
                'C_SORT' => 200,
            ]);
        }

        if ($groupId) {
            $APPLICATION->SetGroupRight($this->MODULE_ID, $groupId, 'W');
            Option::set($this->MODULE_ID, 'timeclock_group_id', $groupId);
        }

        return true;
    }

    public function CreatePublicFolder()
    {
        if (! class_exists('Bitrix\Timeclock\Schema')) {
            @require_once __DIR__.'/../lib/Schema.php';
        }

        if (class_exists('Bitrix\Timeclock\Schema')) {
            \Bitrix\Timeclock\Schema::refreshPublicStubs($_SERVER['DOCUMENT_ROOT'].'/timeclock');
        }

        return true;
    }

    public function InstallAgents()
    {
        $agent = '\\Bitrix\\Timeclock\\Cleanup::run();';

        CAgent::RemoveAgent($agent, $this->MODULE_ID);
        CAgent::AddAgent(
            $agent,
            $this->MODULE_ID,
            'N',
            86400,
            ConvertTimeStamp(time() + 3600, 'FULL'),
            'Y',
            100
        );

        return true;
    }

    public function UnInstallAgents()
    {
        CAgent::RemoveAgent('\\Bitrix\\Timeclock\\Cleanup::run();', $this->MODULE_ID);

        return true;
    }

    public function InstallDefaultOptions()
    {
        $defaults = [
            'DEFAULT_START_TIME' => '09:00',
            'REQUIRED_MINUTES' => '540',
            'BREAK_MINUTES' => '60',
            'TOLERANCE_MINUTES' => '10',
            'PAUSE_THRESHOLD_MINUTES' => '30',
            'WORK_DAYS' => '1,2,3,4,5',
            'RETENTION_MONTHS' => '12',
            'AUTO_EXIT_ENABLED' => 'Y',
            'AUTO_EXIT_TIME' => '19:00',
            'VACATION_IBLOCK_ID' => '1',
        ];

        foreach ($defaults as $key => $value) {
            if (Option::get($this->MODULE_ID, $key, '') === '') {
                Option::set($this->MODULE_ID, $key, $value);
            }
        }

        return true;
    }
}

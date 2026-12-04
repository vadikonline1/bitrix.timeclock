<?php

if ($APPLICATION->GetGroupRight('bitrix.timeclock') < 'R') {
    return false;
}

$aMenu = [
    'parent_menu' => 'global_menu_services',
    'sort' => 200,
    'text' => 'TimeClock ACSM',
    'title' => 'Employee attendance based on ACS exports',
    'icon' => 'form_menu_icon',
    'page_icon' => 'form_page_icon',
    'items_id' => 'menu_bitrix_timeclock',
    'items' => [
        [
            'text' => 'Dashboard',
            'url' => '/bitrix/admin/bitrix_timeclock_admin.php?tab=dashboard&lang='.LANGUAGE_ID,
            'more_url' => ['/bitrix/admin/bitrix_timeclock_admin.php'],
            'title' => 'TimeClock dashboard',
        ],
        [
            'text' => 'Import ACS',
            'url' => '/bitrix/admin/bitrix_timeclock_admin.php?tab=import&lang='.LANGUAGE_ID,
            'title' => 'Import ACS export',
        ],
        [
            'text' => 'Employee matching',
            'url' => '/bitrix/admin/bitrix_timeclock_admin.php?tab=matching&lang='.LANGUAGE_ID,
            'title' => 'Match ACS card holders to Bitrix users',
        ],
        [
            'text' => 'Schedules',
            'url' => '/bitrix/admin/bitrix_timeclock_admin.php?tab=schedules&lang='.LANGUAGE_ID,
            'title' => 'Work schedules',
        ],
        [
            'text' => 'Settings',
            'url' => '/bitrix/admin/bitrix_timeclock_admin.php?tab=settings&lang='.LANGUAGE_ID,
            'title' => 'Calculation settings',
        ],
        [
            'text' => 'Group access',
            'url' => '/bitrix/admin/bitrix_timeclock_admin.php?tab=access&lang='.LANGUAGE_ID,
            'title' => 'Access by Bitrix groups',
        ],
        [
            'text' => 'Reports',
            'url' => '/bitrix/admin/bitrix_timeclock_admin.php?tab=reports&lang='.LANGUAGE_ID,
            'title' => 'Monthly reports',
        ],
    ],
];

return $aMenu;

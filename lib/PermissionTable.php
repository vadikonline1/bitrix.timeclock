<?php

namespace Bitrix\Timeclock;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

class PermissionTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'b_bitrix_timeclock_permission';
    }

    public static function getMap(): array
    {
        return [
            new IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new IntegerField('GROUP_ID', ['required' => true]),
            new StringField('ACCESS_LEVEL', ['default' => 'settings']),
        ];
    }
}

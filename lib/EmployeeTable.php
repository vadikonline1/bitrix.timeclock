<?php

namespace Bitrix\Timeclock;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

class EmployeeTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'b_bitrix_timeclock_employee';
    }

    public static function getMap(): array
    {
        return [
            new IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new IntegerField('BITRIX_USER_ID'),
            new StringField('CARD_HOLDER_NAME', ['required' => true]),
            new StringField('ACS_DEPARTMENT'),
            new IntegerField('DEPARTMENT_ID'),
            new BooleanField('ACTIVE', ['values' => ['N', 'Y'], 'default' => 'Y']),
            new BooleanField('USE_CUSTOM_SCHEDULE', ['values' => ['N', 'Y'], 'default' => 'N']),
        ];
    }
}

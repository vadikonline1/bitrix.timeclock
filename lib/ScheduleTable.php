<?php

namespace Bitrix\Timeclock;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

class ScheduleTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'b_bitrix_timeclock_schedule';
    }

    public static function getMap(): array
    {
        return [
            new IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new IntegerField('EMPLOYEE_ID'),
            new IntegerField('DEPARTMENT_ID'),
            new StringField('START_TIME', ['default' => '09:00']),
            new StringField('END_TIME'),
            new IntegerField('REQUIRED_MINUTES', ['default' => 480]),
            new IntegerField('BREAK_MINUTES', ['default' => 60]),
            new BooleanField('BREAK_PAID', ['values' => ['N', 'Y'], 'default' => 'N']),
            new StringField('WORK_DAYS', ['default' => '1,2,3,4,5']),
            new StringField('VALID_FROM', ['required' => true]),
            new StringField('VALID_TO'),
            new IntegerField('CREATED_BY'),
            new StringField('CREATED_AT'),
        ];
    }
}

<?php

namespace Bitrix\Timeclock;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

class SessionTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'b_bitrix_timeclock_session';
    }

    public static function getMap(): array
    {
        return [
            new IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new IntegerField('EMPLOYEE_ID', ['required' => true]),
            new StringField('SESSION_DATE', ['required' => true]),
            new StringField('FIRST_IN'),
            new StringField('LAST_OUT'),
            new IntegerField('WORKED_MINUTES', ['default' => 0]),
            new IntegerField('EXPECTED_MINUTES', ['default' => 0]),
            new IntegerField('DELTA_MINUTES', ['default' => 0]),
            new StringField('STATUS', ['required' => true]),
            new IntegerField('EVENTS_COUNT', ['default' => 0]),
            new IntegerField('REMOTE_ENTRY_ID'),
        ];
    }
}

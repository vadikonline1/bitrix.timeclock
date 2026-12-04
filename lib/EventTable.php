<?php

namespace Bitrix\Timeclock;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

class EventTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'b_bitrix_timeclock_event';
    }

    public static function getMap(): array
    {
        return [
            new IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new IntegerField('EMPLOYEE_ID', ['required' => true]),
            new StringField('EVENT_DATE', ['required' => true]),
            new StringField('EVENT_TIME', ['required' => true]),
            new StringField('DOOR'),
            new StringField('DIRECTION', ['required' => true]),
            new StringField('SOURCE', ['default' => 'acs_import']),
            new IntegerField('IMPORT_BATCH_ID'),
        ];
    }
}

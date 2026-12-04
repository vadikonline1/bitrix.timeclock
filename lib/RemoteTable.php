<?php

namespace Bitrix\Timeclock;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;

class RemoteTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'b_bitrix_timeclock_remote';
    }

    public static function getMap(): array
    {
        return [
            new IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new IntegerField('EMPLOYEE_ID', ['required' => true]),
            new StringField('REMOTE_DATE', ['required' => true]),
            new StringField('TYPE', ['required' => true]),
            new StringField('CLIENT_NAME'),
            new StringField('START_TIME'),
            new StringField('END_TIME'),
            new TextField('COMMENT'),
            new StringField('STATUS', ['default' => 'pending']),
            new IntegerField('APPROVED_BY'),
            new StringField('DECIDED_AT'),
            new StringField('CREATED_AT'),
        ];
    }
}

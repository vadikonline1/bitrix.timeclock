<?php

namespace Bitrix\Timeclock;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;

class BatchTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'b_bitrix_timeclock_batch';
    }

    public static function getMap(): array
    {
        return [
            new IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new IntegerField('UPLOADED_BY'),
            new StringField('FILE_NAME', ['required' => true]),
            new StringField('PERIOD_FROM'),
            new StringField('PERIOD_TO'),
            new IntegerField('ROWS_IMPORTED', ['default' => 0]),
            new IntegerField('ROWS_SKIPPED', ['default' => 0]),
            new IntegerField('ROWS_FAILED', ['default' => 0]),
            new TextField('ERRORS'),
            new StringField('CREATED_AT'),
        ];
    }
}

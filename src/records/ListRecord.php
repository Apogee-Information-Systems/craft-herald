<?php

namespace Apogee\Herald\records;

use Apogee\Herald\db\Table;
use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property string $name
 * @property string $handle
 * @property string|null $description
 * @property string|null $defaultFromName
 * @property string|null $defaultFromEmail
 */
class ListRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return Table::LISTS;
    }
}

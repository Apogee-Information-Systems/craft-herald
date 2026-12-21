<?php

namespace Apogee\Herald\records;

use Apogee\Herald\db\Table;
use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property int $campaignId
 * @property int $subscriberId
 * @property string $status
 * @property int $attempts
 * @property string|null $messageId
 * @property string|null $error
 * @property string|null $sentAt
 * @property string|null $dateCreated
 */
class CampaignSendRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return Table::CAMPAIGN_SENDS;
    }
}

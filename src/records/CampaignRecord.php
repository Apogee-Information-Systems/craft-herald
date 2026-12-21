<?php

namespace Apogee\Herald\records;

use Apogee\Herald\db\Table;
use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property string $title
 * @property string $subject
 * @property string|null $preheader
 * @property string|null $fromName
 * @property string|null $fromEmail
 * @property string|null $replyToEmail
 * @property string $templateHandle
 * @property string|null $bodyHtml
 * @property string|null $listsJson
 * @property string $status
 * @property string|null $scheduledAt
 * @property string|null $sendingStartedAt
 * @property string|null $completedAt
 * @property int $batchSize
 * @property int $rateLimitPerMinute
 * @property int $totalRecipients
 * @property int $sentCount
 * @property int $failedCount
 */
class CampaignRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return Table::CAMPAIGNS;
    }
}

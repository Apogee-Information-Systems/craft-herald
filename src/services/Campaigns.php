<?php

namespace Apogee\Herald\services;

use Apogee\Herald\db\Table;
use Apogee\Herald\elements\Subscriber;
use Apogee\Herald\jobs\SendCampaignBatch;
use Apogee\Herald\Plugin;
use Apogee\Herald\records\CampaignRecord;
use Apogee\Herald\records\CampaignSendRecord;
use Craft;
use craft\db\Query;
use RuntimeException;
use yii\base\Component;
use yii\db\IntegrityException;

/**
 * Campaign storage, queueing and delivery.
 */
class Campaigns extends Component
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_SENDING = 'sending';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_SENT = 'sent';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_FAILED = 'failed';

    public function getById(int $id): ?CampaignRecord
    {
        return CampaignRecord::findOne(['id' => $id]);
    }

    /**
     * @return CampaignRecord[]
     */
    public function all(): array
    {
        return CampaignRecord::find()
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->all();
    }

    public function createDefault(): CampaignRecord
    {
        $campaign = new CampaignRecord();
        $campaign->title = '';
        $campaign->subject = '';
        $campaign->templateHandle = 'campaign';
        $campaign->status = self::STATUS_DRAFT;
        $campaign->batchSize = 50;
        $campaign->rateLimitPerMinute = 0;
        $campaign->totalRecipients = 0;
        $campaign->sentCount = 0;
        $campaign->failedCount = 0;
        $campaign->listsJson = '[]';

        return $campaign;
    }

    public function save(CampaignRecord $campaign, array $attributes): CampaignRecord
    {
        $title = trim((string)($attributes['title'] ?? $campaign->title));
        $subject = trim((string)($attributes['subject'] ?? $campaign->subject));

        if ($title === '') {
            throw new RuntimeException('A campaign title is required.');
        }
        if ($subject === '') {
            throw new RuntimeException('A campaign subject is required.');
        }

        $campaign->title = $title;
        $campaign->subject = $subject;
        $campaign->preheader = $this->cleanNullable($attributes['preheader'] ?? $campaign->preheader);
        $campaign->fromName = $this->cleanNullable($attributes['fromName'] ?? $campaign->fromName);
        $campaign->fromEmail = $this->cleanNullable($attributes['fromEmail'] ?? $campaign->fromEmail);
        $campaign->replyToEmail = $this->cleanNullable($attributes['replyToEmail'] ?? $campaign->replyToEmail);
        $campaign->templateHandle = trim((string)($attributes['templateHandle'] ?? $campaign->templateHandle)) ?: 'campaign';
        $campaign->bodyHtml = (string)($attributes['bodyHtml'] ?? $campaign->bodyHtml ?? '');
        $campaign->batchSize = max(1, (int)($attributes['batchSize'] ?? $campaign->batchSize ?? 50));
        $campaign->rateLimitPerMinute = max(0, (int)($attributes['rateLimitPerMinute'] ?? $campaign->rateLimitPerMinute ?? 0));

        if (array_key_exists('lists', $attributes)) {
            $lists = array_values(array_map('intval', (array)$attributes['lists']));
            $campaign->listsJson = json_encode($lists);
        } elseif (array_key_exists('listsJson', $attributes)) {
            $campaign->listsJson = is_array($attributes['listsJson'])
                ? json_encode(array_map('intval', $attributes['listsJson']))
                : (string)$attributes['listsJson'];
        } elseif ($campaign->listsJson === null) {
            $campaign->listsJson = '[]';
        }

        $scheduledAt = $this->cleanNullable($attributes['scheduledAt'] ?? $campaign->scheduledAt);
        $campaign->scheduledAt = $scheduledAt;

        if (in_array($campaign->status, [self::STATUS_DRAFT, self::STATUS_SCHEDULED], true)) {
            $campaign->status = $scheduledAt ? self::STATUS_SCHEDULED : self::STATUS_DRAFT;
        }

        if (!$campaign->save(false)) {
            throw new RuntimeException('Could not save the campaign.');
        }

        return $campaign;
    }

    /**
     * @return int[]
     */
    public function listIds(CampaignRecord $campaign): array
    {
        $decoded = json_decode((string)($campaign->listsJson ?: '[]'), true);

        return array_values(array_filter(array_map('intval', is_array($decoded) ? $decoded : [])));
    }

    /**
     * @return int[]
     */
    public function activeSubscriberIds(array $listIds): array
    {
        $ids = [];

        foreach ($listIds as $listId) {
            /** @var Subscriber $subscriber */
            foreach (Subscriber::find()->listId($listId)->status(Subscriber::STATUS_ACTIVE)->all() as $subscriber) {
                $ids[(int)$subscriber->id] = (int)$subscriber->id;
            }
        }

        return array_values($ids);
    }

    /**
     * Snapshots recipients and pushes the send jobs.
     *
     * @return array{queued: int, jobs: int}
     */
    public function queue(int $campaignId): array
    {
        $campaign = $this->getById($campaignId);
        if (!$campaign) {
            throw new RuntimeException('Campaign not found.');
        }

        if (!in_array($campaign->status, [self::STATUS_DRAFT, self::STATUS_SCHEDULED], true)) {
            throw new RuntimeException("Campaign cannot be sent from status “{$campaign->status}”.");
        }

        $listIds = $this->listIds($campaign);
        if (!$listIds) {
            throw new RuntimeException('Select at least one mailing list.');
        }

        $subscriberIds = $this->activeSubscriberIds($listIds);
        if (!$subscriberIds) {
            throw new RuntimeException('No active subscribers were found in the selected list(s).');
        }

        $now = date('Y-m-d H:i:s');

        $campaign->status = self::STATUS_SENDING;
        $campaign->sendingStartedAt = $now;
        $campaign->completedAt = null;
        $campaign->totalRecipients = count($subscriberIds);
        $campaign->sentCount = 0;
        $campaign->failedCount = 0;
        $campaign->save(false);

        $inserted = 0;

        foreach ($subscriberIds as $subscriberId) {
            try {
                Craft::$app->getDb()->createCommand()
                    ->insert(Table::CAMPAIGN_SENDS, [
                        'campaignId' => $campaign->id,
                        'subscriberId' => $subscriberId,
                        'status' => 'queued',
                        'attempts' => 0,
                    ])
                    ->execute();
                $inserted++;
            } catch (IntegrityException) {
                // Recipient already has a send row for this campaign.
            }
        }

        $batchSize = max(1, (int)$campaign->batchSize);
        $jobs = max(1, (int)ceil($inserted / $batchSize));
        $queue = Craft::$app->getQueue();

        for ($i = 0; $i < $jobs; $i++) {
            $queue->push(new SendCampaignBatch([
                'campaignId' => (int)$campaign->id,
                'limit' => $batchSize,
            ]));
        }

        return ['queued' => $inserted, 'jobs' => $jobs];
    }

    /**
     * Processes up to $limit queued recipients for a campaign.
     */
    public function processBatch(int $campaignId, int $limit = 50): int
    {
        $plugin = Plugin::getInstance();
        $campaign = $this->getById($campaignId);

        if (!$campaign || $campaign->status !== self::STATUS_SENDING) {
            return 0;
        }

        $sendIds = (new Query())
            ->select(['id'])
            ->from(Table::CAMPAIGN_SENDS)
            ->where(['campaignId' => $campaignId, 'status' => 'queued'])
            ->orderBy(['id' => SORT_ASC])
            ->limit(max(1, $limit))
            ->column();

        if (!$sendIds) {
            $this->maybeComplete($campaignId);
            return 0;
        }

        $processed = 0;
        $sleepMicros = $campaign->rateLimitPerMinute > 0
            ? (int)floor(60_000_000 / $campaign->rateLimitPerMinute)
            : 0;

        foreach ($sendIds as $sendId) {
            /** @var CampaignSendRecord|null $send */
            $send = CampaignSendRecord::findOne(['id' => $sendId, 'campaignId' => $campaignId, 'status' => 'queued']);
            if (!$send) {
                continue;
            }

            $campaign = $this->getById($campaignId);
            if (!$campaign || $campaign->status !== self::STATUS_SENDING) {
                break;
            }

            $subscriber = $plugin->subscribers->getById((int)$send->subscriberId);
            $now = date('Y-m-d H:i:s');

            if (!$subscriber || $subscriber->status !== Subscriber::STATUS_ACTIVE) {
                Craft::$app->getDb()->createCommand()
                    ->update(Table::CAMPAIGN_SENDS, [
                        'status' => 'failed',
                        'error' => 'Subscriber is not active or was deleted.',
                        'sentAt' => $now,
                    ], ['id' => $send->id])
                    ->execute();
                $this->increment($campaignId, 'failedCount');
                $processed++;
                continue;
            }

            try {
                $messageId = $plugin->mailer->sendCampaign($subscriber, $campaign, 0);
                Craft::$app->getDb()->createCommand()
                    ->update(Table::CAMPAIGN_SENDS, [
                        'status' => 'sent',
                        'messageId' => $messageId,
                        'error' => null,
                        'sentAt' => $now,
                        'attempts' => (int)$send->attempts + 1,
                    ], ['id' => $send->id])
                    ->execute();
                $this->increment($campaignId, 'sentCount');
            } catch (\Throwable $e) {
                $attempts = (int)$send->attempts + 1;
                $updates = [
                    'attempts' => $attempts,
                    'error' => mb_substr($e->getMessage(), 0, 2000),
                ];

                if ($attempts >= 3) {
                    $updates['status'] = 'failed';
                    $updates['sentAt'] = $now;
                    $this->increment($campaignId, 'failedCount');
                }

                Craft::$app->getDb()->createCommand()
                    ->update(Table::CAMPAIGN_SENDS, $updates, ['id' => $send->id])
                    ->execute();
            }

            $processed++;

            if ($sleepMicros > 0) {
                usleep($sleepMicros);
            }
        }

        $campaign = $this->getById($campaignId);
        if ($campaign && $campaign->status === self::STATUS_SENDING) {
            $remaining = (int)(new Query())
                ->from(Table::CAMPAIGN_SENDS)
                ->where(['campaignId' => $campaignId, 'status' => 'queued'])
                ->count();

            if ($remaining > 0) {
                $queue = Craft::$app->getQueue();
                $job = new SendCampaignBatch([
                    'campaignId' => $campaignId,
                    'limit' => max(1, (int)$campaign->batchSize),
                ]);
                if ($this->hasRetry($campaignId) && method_exists($queue, 'delay')) {
                    $queue->delay(60)->push($job);
                } else {
                    $queue->push($job);
                }
            } else {
                $this->maybeComplete($campaignId);
            }
        }

        return $processed;
    }

    public function pause(int $campaignId): void
    {
        $campaign = $this->requireCampaign($campaignId);
        if ($campaign->status !== self::STATUS_SENDING) {
            throw new RuntimeException('Only a sending campaign can be paused.');
        }
        $campaign->status = self::STATUS_PAUSED;
        $campaign->save(false);
    }

    public function resume(int $campaignId): void
    {
        $campaign = $this->requireCampaign($campaignId);
        if ($campaign->status !== self::STATUS_PAUSED) {
            throw new RuntimeException('Only a paused campaign can be resumed.');
        }
        $campaign->status = self::STATUS_SENDING;
        $campaign->save(false);

        $remaining = (int)(new Query())
            ->from(Table::CAMPAIGN_SENDS)
            ->where(['campaignId' => $campaignId, 'status' => 'queued'])
            ->count();

        if ($remaining === 0) {
            $this->maybeComplete($campaignId);
            return;
        }

        $batchSize = max(1, (int)$campaign->batchSize);
        $jobs = max(1, (int)ceil($remaining / $batchSize));
        $queue = Craft::$app->getQueue();
        for ($i = 0; $i < $jobs; $i++) {
            $queue->push(new SendCampaignBatch(['campaignId' => $campaignId, 'limit' => $batchSize]));
        }
    }

    public function cancel(int $campaignId): void
    {
        $campaign = $this->requireCampaign($campaignId);
        if (!in_array($campaign->status, [self::STATUS_SENDING, self::STATUS_PAUSED, self::STATUS_SCHEDULED, self::STATUS_DRAFT], true)) {
            throw new RuntimeException('This campaign cannot be cancelled.');
        }

        Craft::$app->getDb()->createCommand()
            ->update(Table::CAMPAIGN_SENDS, ['status' => 'failed', 'error' => 'Campaign cancelled.'], ['campaignId' => $campaignId, 'status' => 'queued'])
            ->execute();

        $campaign->status = self::STATUS_CANCELLED;
        $campaign->completedAt = date('Y-m-d H:i:s');
        $campaign->save(false);
    }

    public function retryFailed(int $campaignId): int
    {
        $campaign = $this->requireCampaign($campaignId);

        $count = Craft::$app->getDb()->createCommand()
            ->update(Table::CAMPAIGN_SENDS, [
                'status' => 'queued',
                'attempts' => 0,
                'error' => null,
                'sentAt' => null,
            ], ['campaignId' => $campaignId, 'status' => 'failed'])
            ->execute();

        if ($count === 0) {
            return 0;
        }

        $campaign->failedCount = max(0, (int)$campaign->failedCount - $count);
        if (in_array($campaign->status, [self::STATUS_SENT, self::STATUS_FAILED], true)) {
            $campaign->status = self::STATUS_SENDING;
            $campaign->completedAt = null;
        }
        $campaign->save(false);

        if ($campaign->status === self::STATUS_SENDING) {
            Craft::$app->getQueue()->push(new SendCampaignBatch([
                'campaignId' => $campaignId,
                'limit' => max(1, (int)$campaign->batchSize),
            ]));
        }

        return (int)$count;
    }

    /**
     * Sends a test message to one address. Does not touch the send log.
     *
     * @return array{messageId: string|null}
     */
    public function testSend(int $campaignId, string $email, ?string $firstName = null): array
    {
        $plugin = Plugin::getInstance();
        $campaign = $this->requireCampaign($campaignId);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Enter a valid email address for the test send.');
        }

        $subscriber = new Subscriber();
        $subscriber->email = $email;
        $subscriber->firstName = $firstName ?: 'Test';

        $originalSubject = $campaign->subject;
        $campaign->subject = '[TEST] ' . $originalSubject;

        try {
            $messageId = $plugin->mailer->sendCampaign($subscriber, $campaign, 0);
        } finally {
            $campaign->subject = $originalSubject;
        }

        return ['messageId' => $messageId];
    }

    /**
     * Queues any scheduled campaigns that are due.
     */
    public function sendDueScheduled(): int
    {
        $now = date('Y-m-d H:i:s');
        $due = CampaignRecord::find()
            ->where(['status' => self::STATUS_SCHEDULED])
            ->andWhere(['not', ['scheduledAt' => null]])
            ->andWhere(['<=', 'scheduledAt', $now])
            ->all();

        $queued = 0;

        foreach ($due as $campaign) {
            try {
                $this->queue((int)$campaign->id);
                $queued++;
            } catch (\Throwable $e) {
                Craft::warning("Could not queue scheduled campaign {$campaign->id}: {$e->getMessage()}", __METHOD__);
            }
        }

        return $queued;
    }

    /**
     * @return array{sent: int, failed: int, queued: int, total: int}
     */
    public function stats(int $campaignId): array
    {
        $rows = (new Query())
            ->select(['status', 'count' => 'COUNT(*)'])
            ->from(Table::CAMPAIGN_SENDS)
            ->where(['campaignId' => $campaignId])
            ->groupBy(['status'])
            ->all();

        $stats = ['sent' => 0, 'failed' => 0, 'queued' => 0, 'total' => 0];
        foreach ($rows as $row) {
            $stats[$row['status']] = (int)$row['count'];
            $stats['total'] += (int)$row['count'];
        }

        return $stats;
    }

    private function requireCampaign(int $campaignId): CampaignRecord
    {
        $campaign = $this->getById($campaignId);
        if (!$campaign) {
            throw new RuntimeException('Campaign not found.');
        }

        return $campaign;
    }

    private function maybeComplete(int $campaignId): void
    {
        $campaign = $this->getById($campaignId);
        if (!$campaign || $campaign->status !== self::STATUS_SENDING) {
            return;
        }

        $remaining = (int)(new Query())
            ->from(Table::CAMPAIGN_SENDS)
            ->where(['campaignId' => $campaignId, 'status' => 'queued'])
            ->count();

        if ($remaining === 0) {
            $campaign->status = self::STATUS_SENT;
            $campaign->completedAt = date('Y-m-d H:i:s');
            $campaign->save(false);
        }
    }

    private function hasRetry(int $campaignId): bool
    {
        return (bool)(new Query())
            ->from(Table::CAMPAIGN_SENDS)
            ->where(['campaignId' => $campaignId, 'status' => 'queued'])
            ->andWhere(['>', 'attempts', 0])
            ->exists();
    }

    private function increment(int $campaignId, string $column): void
    {
        if (!in_array($column, ['sentCount', 'failedCount'], true)) {
            return;
        }

        Craft::$app->getDb()->createCommand(
            "UPDATE {{%herald_campaigns}} SET [[{$column}]] = [[{$column}]] + 1 WHERE [[id]] = :id",
            [':id' => $campaignId]
        )->execute();
    }

    private function cleanNullable(mixed $value): ?string
    {
        $value = trim((string)($value ?? ''));

        return $value === '' ? null : $value;
    }
}

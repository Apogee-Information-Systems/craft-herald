<?php

namespace Apogee\Herald\elements\db;

use Apogee\Herald\db\Table;
use Apogee\Herald\elements\Subscriber;
use craft\db\Query;
use craft\elements\db\ElementQuery;
use craft\helpers\Db;
use yii\db\Expression;

/**
 * @method Subscriber[] all($db = null)
 * @method Subscriber|null one($db = null)
 * @method Subscriber|null nth(int $n, ?\yii\db\Connection $db = null)
 */
class SubscriberQuery extends ElementQuery
{
    public mixed $email = null;
    public mixed $listId = null;
    public mixed $listHandle = null;
    public mixed $subscriberStatus = null;

    public function email(mixed $value): static
    {
        $this->email = $value;
        return $this;
    }

    public function listId(mixed $value): static
    {
        $this->listId = $value;
        return $this;
    }

    public function listHandle(mixed $value): static
    {
        $this->listHandle = $value;
        return $this;
    }

    /**
     * Filter by subscriber status (pending/active/unsubscribed/bounced/complained)
     * without colliding with ElementQuery::$status.
     */
    public function subscriberStatus(mixed $value): static
    {
        $this->subscriberStatus = $value;
        return $this;
    }

    protected function beforePrepare(): bool
    {
        $this->joinElementTable(Table::SUBSCRIBERS_RAW);
        $this->query->select(['herald_subscribers.*']);

        if ($this->email !== null) {
            $this->subQuery->andWhere(Db::parseParam('herald_subscribers.email', $this->email));
        }

        if ($this->subscriberStatus !== null) {
            $this->subQuery->andWhere(Db::parseParam('herald_subscribers.status', $this->subscriberStatus));
        }

        if ($this->listId !== null) {
            $this->subQuery->andWhere([
                'exists',
                (new Query())
                    ->select(new Expression('1'))
                    ->from(['sl' => Table::SUBSCRIBERS_LISTS])
                    ->where('[[sl.subscriberId]] = [[elements.id]]')
                    ->andWhere(['sl.listId' => $this->listId, 'sl.status' => 'active']),
            ]);
        }

        if ($this->listHandle !== null) {
            $this->subQuery->andWhere([
                'exists',
                (new Query())
                    ->select(new Expression('1'))
                    ->from(['sl' => Table::SUBSCRIBERS_LISTS])
                    ->innerJoin(['hl' => Table::LISTS], '[[hl.id]] = [[sl.listId]]')
                    ->where('[[sl.subscriberId]] = [[elements.id]]')
                    ->andWhere(['hl.handle' => $this->listHandle, 'sl.status' => 'active']),
            ]);
        }

        return parent::beforePrepare();
    }

    protected function statusCondition(string $status): mixed
    {
        return match ($status) {
            Subscriber::STATUS_PENDING,
            Subscriber::STATUS_ACTIVE,
            Subscriber::STATUS_UNSUBSCRIBED,
            Subscriber::STATUS_BOUNCED,
            Subscriber::STATUS_COMPLAINED => ['herald_subscribers.status' => $status],
            default => parent::statusCondition($status),
        };
    }
}

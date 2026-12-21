<?php

namespace Apogee\Herald\services;

use Apogee\Herald\db\Table;
use Apogee\Herald\records\ListRecord;
use Craft;
use craft\db\Query;
use yii\base\Component;

/**
 * Mailing list management.
 */
class Lists extends Component
{
    /**
     * @return ListRecord[]
     */
    public function all(): array
    {
        return ListRecord::find()
            ->orderBy(['name' => SORT_ASC])
            ->all();
    }

    public function getById(int $id): ?ListRecord
    {
        return ListRecord::findOne(['id' => $id]);
    }

    public function getByHandle(string $handle): ?ListRecord
    {
        return ListRecord::findOne(['handle' => $handle]);
    }

    /**
     * Returns the requested list, or the first available list.
     */
    public function resolve(?string $handle = null): ?ListRecord
    {
        if ($handle) {
            return $this->getByHandle($handle);
        }

        $list = $this->getByHandle('newsletter');
        if ($list) {
            return $list;
        }

        return ListRecord::find()->orderBy(['id' => SORT_ASC])->one();
    }

    public function save(ListRecord $list, array $attributes): bool
    {
        $list->setAttributes($attributes);

        if (!$list->validate()) {
            return false;
        }

        return $list->save();
    }

    public function delete(int $listId): bool
    {
        $list = $this->getById($listId);
        if (!$list) {
            return false;
        }

        Craft::$app->getDb()->createCommand()
            ->delete(Table::SUBSCRIBERS_LISTS, ['listId' => $listId])
            ->execute();

        return (bool)$list->delete();
    }

    public function addMembership(int $subscriberId, int $listId, string $status = 'pending'): void
    {
        $existing = $this->getMembership($subscriberId, $listId);
        $now = date('Y-m-d H:i:s');

        if ($existing) {
            Craft::$app->getDb()->createCommand()
                ->update(
                    Table::SUBSCRIBERS_LISTS,
                    ['status' => $status],
                    ['subscriberId' => $subscriberId, 'listId' => $listId]
                )
                ->execute();
            return;
        }

        Craft::$app->getDb()->createCommand()
            ->insert(
                Table::SUBSCRIBERS_LISTS,
                [
                    'subscriberId' => $subscriberId,
                    'listId' => $listId,
                    'subscribedAt' => $now,
                    'status' => $status,
                ]
            )
            ->execute();
    }

    public function getMembership(int $subscriberId, int $listId): ?array
    {
        return (new Query())
            ->from(Table::SUBSCRIBERS_LISTS)
            ->where(['subscriberId' => $subscriberId, 'listId' => $listId])
            ->one() ?: null;
    }

    public function setMembershipStatus(int $subscriberId, int $listId, string $status): void
    {
        Craft::$app->getDb()->createCommand()
            ->update(
                Table::SUBSCRIBERS_LISTS,
                ['status' => $status],
                ['subscriberId' => $subscriberId, 'listId' => $listId]
            )
            ->execute();
    }

    public function setAllMembershipsStatus(int $subscriberId, string $status): void
    {
        Craft::$app->getDb()->createCommand()
            ->update(
                Table::SUBSCRIBERS_LISTS,
                ['status' => $status],
                ['subscriberId' => $subscriberId]
            )
            ->execute();
    }

    /**
     * @return string[] List names for a subscriber.
     */
    public function namesForSubscriber(int $subscriberId): array
    {
        return (new Query())
            ->select(['l.name'])
            ->from(['l' => Table::LISTS])
            ->innerJoin(['sl' => Table::SUBSCRIBERS_LISTS], '[[sl.listId]] = [[l.id]]')
            ->where(['sl.subscriberId' => $subscriberId])
            ->orderBy(['l.name' => SORT_ASC])
            ->column();
    }

    /**
     * @return int[]
     */
    public function idsForSubscriber(int $subscriberId): array
    {
        return array_map(
            'intval',
            (new Query())
                ->select(['listId'])
                ->from(Table::SUBSCRIBERS_LISTS)
                ->where(['subscriberId' => $subscriberId])
                ->column()
        );
    }

    public function membersCount(int $listId, string $status = 'active'): int
    {
        return (int)(new Query())
            ->from(Table::SUBSCRIBERS_LISTS)
            ->where(['listId' => $listId, 'status' => $status])
            ->count();
    }
}

<?php

namespace Apogee\Herald\elements;

use Apogee\Herald\db\Table;
use Apogee\Herald\elements\db\SubscriberQuery;
use craft\base\Element;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\UrlHelper;

/**
 * Newsletter subscriber element.
 */
class Subscriber extends Element
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_UNSUBSCRIBED = 'unsubscribed';
    public const STATUS_BOUNCED = 'bounced';
    public const STATUS_COMPLAINED = 'complained';

    public ?string $email = null;
    public ?string $firstName = null;
    public ?string $lastName = null;
    public string $status = self::STATUS_PENDING;
    public ?string $confirmationTokenHash = null;
    public ?string $confirmationExpiresAt = null;
    public ?string $confirmedAt = null;
    public ?string $unsubscribedAt = null;
    public ?string $source = null;
    public ?string $sourceDetail = null;
    public ?string $ipAddress = null;
    public ?string $userAgent = null;

    public static function displayName(): string
    {
        return 'Subscriber';
    }

    public static function pluralDisplayName(): string
    {
        return 'Subscribers';
    }

    public static function refHandle(): ?string
    {
        return 'subscriber';
    }

    public static function hasTitles(): bool
    {
        return false;
    }

    public static function hasUris(): bool
    {
        return false;
    }

    public static function hasStatuses(): bool
    {
        return true;
    }

    public static function statuses(): array
    {
        return [
            self::STATUS_ACTIVE => ['label' => 'Active', 'color' => 'live'],
            self::STATUS_PENDING => ['label' => 'Pending', 'color' => 'pending'],
            self::STATUS_UNSUBSCRIBED => ['label' => 'Unsubscribed', 'color' => 'disabled'],
            self::STATUS_BOUNCED => ['label' => 'Bounced', 'color' => 'expired'],
            self::STATUS_COMPLAINED => ['label' => 'Complained', 'color' => 'expired'],
        ];
    }

    public static function find(): SubscriberQuery
    {
        return new SubscriberQuery(static::class);
    }

    public function getStatus(): ?string
    {
        return $this->status ?: self::STATUS_PENDING;
    }

    public function getUiLabel(): string
    {
        return $this->email ?? ('#' . $this->id);
    }

    public function attributes(): array
    {
        return array_merge(parent::attributes(), [
            'email',
            'firstName',
            'lastName',
            'status',
            'confirmationTokenHash',
            'confirmationExpiresAt',
            'confirmedAt',
            'unsubscribedAt',
            'source',
            'sourceDetail',
            'ipAddress',
            'userAgent',
        ]);
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['email'], 'required'];
        $rules[] = [['email'], 'email'];
        $rules[] = [[
            'firstName',
            'lastName',
            'status',
            'confirmationTokenHash',
            'confirmationExpiresAt',
            'confirmedAt',
            'unsubscribedAt',
            'source',
            'sourceDetail',
            'ipAddress',
            'userAgent',
        ], 'safe'];
        $rules[] = [['status'], 'in', 'range' => array_keys(static::statuses())];

        return $rules;
    }

    public function getCpEditUrl(): ?string
    {
        return $this->id ? UrlHelper::cpUrl('herald/subscribers/' . $this->id) : null;
    }

    public function canView(User $user): bool
    {
        return parent::canView($user) && $user->can('herald:manageSubscribers');
    }

    public function canSave(User $user): bool
    {
        return parent::canSave($user) && $user->can('herald:manageSubscribers');
    }

    public function canDelete(User $user): bool
    {
        return parent::canDelete($user) && $user->can('herald:manageSubscribers');
    }

    public function afterSave(bool $isNew): void
    {
        if (!$this->propagating) {
            $data = [
                'id' => $this->id,
                'email' => $this->email,
                'firstName' => $this->firstName,
                'lastName' => $this->lastName,
                'status' => $this->status ?: self::STATUS_PENDING,
                'confirmationTokenHash' => $this->confirmationTokenHash,
                'confirmationExpiresAt' => $this->confirmationExpiresAt,
                'confirmedAt' => $this->confirmedAt,
                'unsubscribedAt' => $this->unsubscribedAt,
                'source' => $this->source,
                'sourceDetail' => $this->sourceDetail,
                'ipAddress' => $this->ipAddress,
                'userAgent' => $this->userAgent,
            ];
            $updates = $data;
            unset($updates['id']);

            Db::upsert(Table::SUBSCRIBERS, $data, $updates);
        }

        parent::afterSave($isNew);
    }

    public function afterDelete(): void
    {
        Db::delete(Table::SUBSCRIBERS, ['id' => $this->id]);
        Db::delete(Table::SUBSCRIBERS_LISTS, ['subscriberId' => $this->id]);

        parent::afterDelete();
    }

    protected static function defineSources(string $context): array
    {
        return [
            [
                'key' => '*',
                'label' => 'All Subscribers',
                'criteria' => [],
            ],
            [
                'heading' => 'Status',
            ],
            [
                'key' => 'active',
                'label' => 'Active',
                'criteria' => ['status' => self::STATUS_ACTIVE],
            ],
            [
                'key' => 'pending',
                'label' => 'Pending',
                'criteria' => ['status' => self::STATUS_PENDING],
            ],
            [
                'key' => 'unsubscribed',
                'label' => 'Unsubscribed',
                'criteria' => ['status' => self::STATUS_UNSUBSCRIBED],
            ],
            [
                'key' => 'bounced',
                'label' => 'Bounced',
                'criteria' => ['status' => self::STATUS_BOUNCED],
            ],
        ];
    }

    protected static function defineSortOptions(): array
    {
        return [
            'email' => 'Email',
            'status' => 'Status',
            'dateCreated' => 'Date Subscribed',
            'dateUpdated' => 'Date Updated',
        ];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'email' => 'Email',
            'firstName' => 'First Name',
            'lastName' => 'Last Name',
            'status' => 'Status',
            'source' => 'Source',
            'confirmedAt' => 'Confirmed',
            'dateCreated' => 'Date Subscribed',
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['email', 'firstName', 'lastName', 'status', 'source', 'dateCreated'];
    }

    protected static function defineSearchableAttributes(): array
    {
        return ['email', 'firstName', 'lastName'];
    }
}

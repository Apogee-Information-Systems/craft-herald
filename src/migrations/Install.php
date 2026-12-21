<?php

namespace Apogee\Herald\migrations;

use craft\db\Migration;
use craft\db\Query;

/**
 * Install migration: creates the Herald tables and seeds the default list.
 */
class Install extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%herald_subscribers}}')) {
            $this->createTable('{{%herald_subscribers}}', [
                'id' => $this->integer()->notNull(),
                'email' => $this->string(255)->notNull(),
                'firstName' => $this->string(255),
                'lastName' => $this->string(255),
                'status' => $this->string(20)->notNull()->defaultValue('pending'),
                'confirmationTokenHash' => $this->char(64),
                'confirmationExpiresAt' => $this->dateTime(),
                'confirmedAt' => $this->dateTime(),
                'unsubscribedAt' => $this->dateTime(),
                'source' => $this->string(64),
                'sourceDetail' => $this->text(),
                'ipAddress' => $this->string(45),
                'userAgent' => $this->string(255),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);

            $this->addPrimaryKey(null, '{{%herald_subscribers}}', ['id']);
            $this->createIndex(null, '{{%herald_subscribers}}', ['email'], true);
            $this->createIndex(null, '{{%herald_subscribers}}', ['status'], false);
            $this->createIndex(null, '{{%herald_subscribers}}', ['confirmationTokenHash'], false);

            $this->addForeignKey(
                null,
                '{{%herald_subscribers}}',
                ['id'],
                '{{%elements}}',
                ['id'],
                'CASCADE',
                null
            );
        }

        if (!$this->db->tableExists('{{%herald_lists}}')) {
            $this->createTable('{{%herald_lists}}', [
                'id' => $this->primaryKey(),
                'name' => $this->string(255)->notNull(),
                'handle' => $this->string(64)->notNull(),
                'description' => $this->text(),
                'defaultFromName' => $this->string(255),
                'defaultFromEmail' => $this->string(255),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);

            $this->createIndex(null, '{{%herald_lists}}', ['handle'], true);
        }

        if (!$this->db->tableExists('{{%herald_subscribers_lists}}')) {
            $this->createTable('{{%herald_subscribers_lists}}', [
                'subscriberId' => $this->integer()->notNull(),
                'listId' => $this->integer()->notNull(),
                'subscribedAt' => $this->dateTime()->notNull(),
                'status' => $this->string(20)->notNull()->defaultValue('pending'),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);

            $this->addPrimaryKey(null, '{{%herald_subscribers_lists}}', ['subscriberId', 'listId']);
            $this->createIndex(null, '{{%herald_subscribers_lists}}', ['listId', 'status'], false);
            $this->addForeignKey(
                null,
                '{{%herald_subscribers_lists}}',
                ['subscriberId'],
                '{{%herald_subscribers}}',
                ['id'],
                'CASCADE',
                'CASCADE'
            );
            $this->addForeignKey(
                null,
                '{{%herald_subscribers_lists}}',
                ['listId'],
                '{{%herald_lists}}',
                ['id'],
                'CASCADE',
                'CASCADE'
            );
        }

        if (!$this->db->tableExists('{{%herald_campaigns}}')) {
            $this->createTable('{{%herald_campaigns}}', [
                'id' => $this->primaryKey(),
                'title' => $this->string(255)->notNull(),
                'subject' => $this->string(255)->notNull(),
                'preheader' => $this->string(255),
                'fromName' => $this->string(255),
                'fromEmail' => $this->string(255),
                'replyToEmail' => $this->string(255),
                'templateHandle' => $this->string(64)->notNull()->defaultValue('campaign'),
                'bodyHtml' => $this->mediumText(),
                'listsJson' => $this->text(),
                'status' => $this->string(20)->notNull()->defaultValue('draft'),
                'scheduledAt' => $this->dateTime(),
                'sendingStartedAt' => $this->dateTime(),
                'completedAt' => $this->dateTime(),
                'batchSize' => $this->integer()->notNull()->defaultValue(50),
                'rateLimitPerMinute' => $this->integer()->notNull()->defaultValue(0),
                'totalRecipients' => $this->integer()->notNull()->defaultValue(0),
                'sentCount' => $this->integer()->notNull()->defaultValue(0),
                'failedCount' => $this->integer()->notNull()->defaultValue(0),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);

            $this->createIndex(null, '{{%herald_campaigns}}', ['status'], false);
        }

        if (!$this->db->tableExists('{{%herald_campaign_sends}}')) {
            $this->createTable('{{%herald_campaign_sends}}', [
                'id' => $this->primaryKey(),
                'campaignId' => $this->integer()->notNull(),
                'subscriberId' => $this->integer()->notNull(),
                'status' => $this->string(20)->notNull()->defaultValue('queued'),
                'attempts' => $this->smallInteger()->notNull()->defaultValue(0),
                'messageId' => $this->string(255),
                'error' => $this->text(),
                'sentAt' => $this->dateTime(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);

            $this->createIndex(null, '{{%herald_campaign_sends}}', ['campaignId', 'subscriberId'], true);
            $this->createIndex(null, '{{%herald_campaign_sends}}', ['campaignId', 'status'], false);
            $this->createIndex(null, '{{%herald_campaign_sends}}', ['subscriberId'], false);
            $this->addForeignKey(
                null,
                '{{%herald_campaign_sends}}',
                ['campaignId'],
                '{{%herald_campaigns}}',
                ['id'],
                'CASCADE',
                null
            );
            $this->addForeignKey(
                null,
                '{{%herald_campaign_sends}}',
                ['subscriberId'],
                '{{%herald_subscribers}}',
                ['id'],
                'CASCADE',
                null
            );
        }

        if (!(new Query())->from('{{%herald_lists}}')->where(['handle' => 'newsletter'])->exists()) {
            $this->insert('{{%herald_lists}}', [
                'name' => 'Newsletter',
                'handle' => 'newsletter',
                'description' => null,
            ]);
        }

        return true;
    }

    public function safeDown(): bool
    {
        foreach ([
            '{{%herald_campaign_sends}}',
            '{{%herald_campaigns}}',
            '{{%herald_subscribers_lists}}',
            '{{%herald_subscribers}}',
            '{{%herald_lists}}',
        ] as $table) {
            $this->dropTableIfExists($table);
        }

        return true;
    }
}

<?php

namespace Apogee\Herald\console\controllers;

use Apogee\Herald\db\Table;
use craft\console\Controller;
use craft\helpers\Console;
use yii\console\ExitCode;

/**
 * Prunes expired tokens and old send logs.
 */
class PruneController extends Controller
{
    public int $days = 90;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['days']);
    }

    /**
     * Clears expired confirmation tokens and prunes old sent campaign rows.
     */
    public function actionIndex(): int
    {
        $db = \Craft::$app->getDb();
        $now = date('Y-m-d H:i:s');

        $tokens = $db->createCommand()
            ->update(
                Table::SUBSCRIBERS,
                ['confirmationTokenHash' => null, 'confirmationExpiresAt' => null],
                ['and', ['not', ['confirmationTokenHash' => null]], ['<', 'confirmationExpiresAt', $now]]
            )
            ->execute();

        $cutoff = date('Y-m-d H:i:s', time() - max(1, $this->days) * 86400);

        $sends = $db->createCommand()
            ->delete(
                Table::CAMPAIGN_SENDS,
                ['and', ['status' => 'sent'], ['<', 'sentAt', $cutoff]]
            )
            ->execute();

        $this->stdout("Cleared {$tokens} expired token(s); deleted {$sends} old send row(s).\n", Console::FG_GREEN);

        return ExitCode::OK;
    }
}

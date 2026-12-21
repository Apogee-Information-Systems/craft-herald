<?php

namespace Apogee\Herald\console\controllers;

use Apogee\Herald\Plugin;
use craft\console\Controller;
use craft\helpers\Console;
use yii\console\ExitCode;

/**
 * Sends a test email for a campaign.
 */
class SendTestController extends Controller
{
    /**
     * Sends campaign #<campaignId> to <email>.
     */
    public function actionIndex(int $campaignId, string $email): int
    {
        try {
            $result = Plugin::getInstance()->campaigns->testSend($campaignId, $email);
        } catch (\Throwable $e) {
            $this->stderr($e->getMessage() . "\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout("Test email sent to {$email}" . ($result['messageId'] ? " (id {$result['messageId']})" : '') . "\n", Console::FG_GREEN);

        return ExitCode::OK;
    }
}

<?php

namespace Apogee\Herald\console\controllers;

use Apogee\Herald\Plugin;
use craft\console\Controller;
use craft\helpers\Console;
use yii\console\ExitCode;

/**
 * Queues scheduled campaigns that are due.
 */
class SendScheduledController extends Controller
{
    /**
     * Queues any scheduled campaign whose scheduledAt is due.
     */
    public function actionIndex(): int
    {
        $queued = Plugin::getInstance()->campaigns->sendDueScheduled();

        $this->stdout("queued={$queued}\n", Console::FG_GREEN);

        return ExitCode::OK;
    }
}

<?php

namespace Apogee\Herald\console\controllers;

use craft\console\Controller;
use craft\helpers\App;
use craft\helpers\Console;
use yii\console\ExitCode;

/**
 * Checks HERALD_SECRET configuration.
 */
class SecretController extends Controller
{
    /**
     * Reports whether HERALD_SECRET is set and prints guidance.
     */
    public function actionIndex(): int
    {
        $secret = App::parseEnv('$HERALD_SECRET');

        if (is_string($secret) && $secret !== '') {
            $this->stdout("HERALD_SECRET is set. Unsubscribe links use it.\n", Console::FG_GREEN);
            return ExitCode::OK;
        }

        $this->warning('HERALD_SECRET is not set — Herald is falling back to Craft’s security key.');
        $this->stdout("Add a line like this to .env (generate your own value, keep it secret):\n\n", Console::FG_YELLOW);
        $this->stdout('HERALD_SECRET=' . bin2hex(random_bytes(32)) . "\n\n", Console::FG_CYAN);
        $this->stdout("Rotating the secret invalidates previously sent unsubscribe links.\n");

        return ExitCode::OK;
    }
}

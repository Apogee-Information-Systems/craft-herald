<?php

namespace Apogee\Herald\console\controllers;

use Apogee\Herald\Plugin;
use craft\console\Controller;
use craft\helpers\Console;
use yii\console\ExitCode;

/**
 * One-shot import of subscribers from Dispatch (justinholtweb/craft-dispatch).
 */
class ImportDispatchController extends Controller
{
    public bool $dryRun = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['dryRun']);
    }

    /**
     * Imports subscribers and list memberships from Dispatch tables.
     */
    public function actionIndex(): int
    {
        try {
            $result = Plugin::getInstance()->subscribers->importDispatch($this->dryRun);
        } catch (\Throwable $e) {
            $this->stderr($e->getMessage() . "\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $prefix = $result['dryRun'] ? '[dry run] ' : '';
        $this->stdout(
            $prefix . "found={$result['found']} created={$result['created']} existing={$result['updated']} skipped={$result['skipped']}\n",
            Console::FG_GREEN
        );

        return ExitCode::OK;
    }
}

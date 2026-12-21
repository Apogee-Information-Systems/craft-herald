<?php

namespace Apogee\Herald\console\controllers;

use Apogee\Herald\Plugin;
use craft\console\Controller;
use craft\helpers\Console;
use yii\console\ExitCode;

/**
 * Imports subscribers from a CSV file.
 */
class ImportController extends Controller
{
    public ?string $list = null;
    public string $status = 'active';

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['list', 'status']);
    }

    /**
     * Imports subscribers from a CSV file (email, firstName, lastName).
     */
    public function actionIndex(string $file): int
    {
        if (!is_file($file)) {
            $this->stderr("File not found: {$file}\n", Console::FG_RED);
            return ExitCode::USAGE;
        }

        $result = Plugin::getInstance()->subscribers->importCsv($file, $this->list, $this->status);

        $this->stdout("created={$result['created']} updated={$result['updated']} failed={$result['failed']}\n", Console::FG_GREEN);

        foreach (array_slice($result['errors'], 0, 20) as $error) {
            $this->stderr("  ! {$error}\n", Console::FG_YELLOW);
        }

        return $result['failed'] > 0 ? ExitCode::TEMPFAIL : ExitCode::OK;
    }
}

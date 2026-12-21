<?php

namespace Apogee\Herald\console\controllers;

use Apogee\Herald\Plugin;
use craft\console\Controller;
use craft\helpers\Console;
use yii\console\ExitCode;

/**
 * Exports subscribers to CSV.
 */
class ExportController extends Controller
{
    public ?string $list = null;
    public ?string $status = null;
    public ?string $out = null;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['list', 'status', 'out']);
    }

    /**
     * Exports subscribers to CSV (stdout, or a file with --out).
     */
    public function actionIndex(): int
    {
        $result = Plugin::getInstance()->subscribers->exportCsv($this->list, $this->status, $this->out);

        if ($result['path']) {
            $this->stdout("Wrote {$result['path']}\n", Console::FG_GREEN);
        } else {
            $this->stdout($result['csv']);
        }

        return ExitCode::OK;
    }
}

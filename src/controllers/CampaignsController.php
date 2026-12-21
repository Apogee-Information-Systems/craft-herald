<?php

namespace Apogee\Herald\controllers;

use Apogee\Herald\db\Table;
use Apogee\Herald\Plugin;
use Apogee\Herald\records\CampaignRecord;
use Craft;
use craft\db\Query;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * CP: campaigns.
 */
class CampaignsController extends Controller
{
    public function actionIndex(): Response
    {
        $this->requirePermission('herald:manageCampaigns');

        $plugin = Plugin::getInstance();
        $campaigns = $plugin->campaigns->all();
        $stats = [];
        foreach ($campaigns as $campaign) {
            $stats[$campaign->id] = $plugin->campaigns->stats((int)$campaign->id);
        }

        return $this->renderTemplate('herald/campaigns/index', [
            'campaigns' => $campaigns,
            'stats' => $stats,
            'selectedSubnavItem' => 'campaigns',
        ]);
    }

    public function actionNew(): Response
    {
        $this->requirePermission('herald:manageCampaigns');

        return $this->renderEdit(Plugin::getInstance()->campaigns->createDefault());
    }

    public function actionEdit(int $id): Response
    {
        $this->requirePermission('herald:manageCampaigns');

        $campaign = Plugin::getInstance()->campaigns->getById($id);
        if (!$campaign) {
            throw new NotFoundHttpException('Campaign not found.');
        }

        return $this->renderEdit($campaign);
    }

    public function actionSave(): Response
    {
        $this->requirePermission('herald:manageCampaigns');
        $this->requirePostRequest();

        $plugin = Plugin::getInstance();
        $request = Craft::$app->getRequest();
        $id = (int)$request->getBodyParam('id', 0);
        $campaign = $id ? $plugin->campaigns->getById($id) : $plugin->campaigns->createDefault();

        if (!$campaign) {
            throw new NotFoundHttpException('Campaign not found.');
        }

        $lists = $request->getBodyParam('lists', []);
        $lists = is_array($lists) ? $lists : [];

        try {
            $plugin->campaigns->save($campaign, [
                'title' => $request->getBodyParam('title', ''),
                'subject' => $request->getBodyParam('subject', ''),
                'preheader' => $request->getBodyParam('preheader', ''),
                'fromName' => $request->getBodyParam('fromName', ''),
                'fromEmail' => $request->getBodyParam('fromEmail', ''),
                'replyToEmail' => $request->getBodyParam('replyToEmail', ''),
                'templateHandle' => $request->getBodyParam('templateHandle', 'campaign'),
                'bodyHtml' => $request->getBodyParam('bodyHtml', ''),
                'lists' => $lists,
                'batchSize' => $request->getBodyParam('batchSize', 50),
                'rateLimitPerMinute' => $request->getBodyParam('rateLimitPerMinute', 0),
                'scheduledAt' => $request->getBodyParam('scheduledAt', ''),
            ]);
        } catch (\Throwable $e) {
            Craft::$app->getSession()->setFlash('error', $e->getMessage());
            return $this->redirect(UrlHelper::cpUrl('herald/campaigns/' . ($id ?: 'new')));
        }

        Craft::$app->getSession()->setFlash('notice', 'Campaign saved.');

        if ($request->getBodyParam('sendNow')) {
            $this->requirePermission('herald:sendCampaigns');

            try {
                $result = $plugin->campaigns->queue((int)$campaign->id);
                Craft::$app->getSession()->setFlash('notice', "Queued {$result['queued']} recipient(s) across {$result['jobs']} job(s).");
            } catch (\Throwable $e) {
                Craft::$app->getSession()->setFlash('error', $e->getMessage());
            }
        }

        return $this->redirect(UrlHelper::cpUrl("herald/campaigns/{$campaign->id}"));
    }

    public function actionAction(int $id, string $action): Response
    {
        $this->requirePostRequest();

        $plugin = Plugin::getInstance();
        $campaign = $plugin->campaigns->getById($id);
        if (!$campaign) {
            throw new NotFoundHttpException('Campaign not found.');
        }

        $redirect = UrlHelper::cpUrl("herald/campaigns/{$id}");

        try {
            switch ($action) {
                case 'test':
                    $this->requirePermission('herald:manageCampaigns');
                    $email = trim((string)Craft::$app->getRequest()->getBodyParam('testEmail', ''));
                    $plugin->campaigns->testSend($id, $email);
                    Craft::$app->getSession()->setFlash('notice', "Test email sent to {$email}.");
                    break;

                case 'send':
                    $this->requirePermission('herald:sendCampaigns');
                    $result = $plugin->campaigns->queue($id);
                    Craft::$app->getSession()->setFlash('notice', "Queued {$result['queued']} recipient(s) across {$result['jobs']} job(s).");
                    break;

                case 'pause':
                    $this->requirePermission('herald:sendCampaigns');
                    $plugin->campaigns->pause($id);
                    Craft::$app->getSession()->setFlash('notice', 'Campaign paused.');
                    break;

                case 'resume':
                    $this->requirePermission('herald:sendCampaigns');
                    $plugin->campaigns->resume($id);
                    Craft::$app->getSession()->setFlash('notice', 'Campaign resumed.');
                    break;

                case 'cancel':
                    $this->requirePermission('herald:sendCampaigns');
                    $plugin->campaigns->cancel($id);
                    Craft::$app->getSession()->setFlash('notice', 'Campaign cancelled.');
                    break;

                case 'retry':
                    $this->requirePermission('herald:sendCampaigns');
                    $count = $plugin->campaigns->retryFailed($id);
                    Craft::$app->getSession()->setFlash('notice', "Re-queued {$count} failed recipient(s).");
                    break;

                case 'delete':
                    $this->requirePermission('herald:manageCampaigns');
                    Craft::$app->getDb()->createCommand()
                        ->delete(Table::CAMPAIGN_SENDS, ['campaignId' => $id])
                        ->execute();
                    $campaign->delete();
                    Craft::$app->getSession()->setFlash('notice', 'Campaign deleted.');
                    return $this->redirect(UrlHelper::cpUrl('herald/campaigns'));

                default:
                    throw new \RuntimeException('Unknown campaign action.');
            }
        } catch (\Throwable $e) {
            Craft::$app->getSession()->setFlash('error', $e->getMessage());
        }

        return $this->redirect($redirect);
    }

    private function renderEdit(CampaignRecord $campaign): Response
    {
        $plugin = Plugin::getInstance();
        $lists = $plugin->lists->all();
        $listIds = $campaign->id ? $plugin->campaigns->listIds($campaign) : [];
        $stats = $campaign->id ? $plugin->campaigns->stats((int)$campaign->id) : ['sent' => 0, 'failed' => 0, 'queued' => 0, 'total' => 0];
        $sends = [];

        if ($campaign->id) {
            $sends = (new Query())
                ->select([
                    's.id',
                    's.status',
                    's.attempts',
                    's.messageId',
                    's.error',
                    's.sentAt',
                    'email' => 'sub.email',
                ])
                ->from(['s' => Table::CAMPAIGN_SENDS])
                ->leftJoin(['sub' => Table::SUBSCRIBERS], '[[sub.id]] = [[s.subscriberId]]')
                ->where(['s.campaignId' => $campaign->id])
                ->orderBy(['s.id' => SORT_DESC])
                ->limit(100)
                ->all();
        }

        return $this->renderTemplate('herald/campaigns/_edit', [
            'campaign' => $campaign,
            'lists' => $lists,
            'listIds' => $listIds,
            'stats' => $stats,
            'sends' => $sends,
            'selectedSubnavItem' => 'campaigns',
        ]);
    }
}

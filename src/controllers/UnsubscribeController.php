<?php

namespace Apogee\Herald\controllers;

use Apogee\Herald\elements\Subscriber;
use Apogee\Herald\Plugin;
use Craft;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use craft\web\View;
use yii\web\Response;

/**
 * Public unsubscribe endpoint (GET landing page + RFC 8058 one-click POST).
 */
class UnsubscribeController extends Controller
{
    protected array|bool|int $allowAnonymous = ['index'];

    public function beforeAction($action): bool
    {
        // RFC 8058 one-click POSTs carry no CSRF token; the signed token authenticates them.
        if ($action->id === 'index' && Craft::$app->getRequest()->getIsPost()) {
            $this->enableCsrfValidation = false;
        }

        return parent::beforeAction($action);
    }

    public function actionIndex(string $token): Response
    {
        $plugin = Plugin::getInstance();
        $request = Craft::$app->getRequest();
        $wantsJson = $request->getAcceptsJson() || $request->getIsAjax();

        if ($request->getIsPost()) {
            $subscriber = $plugin->subscribers->unsubscribeByToken($token);

            if (!$subscriber) {
                if ($wantsJson) {
                    $response = $this->asJson(['ok' => false, 'error' => 'Invalid unsubscribe link.']);
                    $response->setStatusCode(403);

                    return $response;
                }

                return $this->renderUnsubscribe($token, true);
            }

            if ($wantsJson) {
                return $this->asJson(['ok' => true]);
            }

            return $this->redirect(UrlHelper::siteUrl('herald/unsubscribe/' . $token));
        }

        return $this->renderUnsubscribe($token, false);
    }

    private function renderUnsubscribe(string $token, bool $invalid): Response
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $template = $settings->unsubscribeTemplate ?: 'herald/unsubscribe';

        if (!Craft::$app->getView()->doesTemplateExist($template, View::TEMPLATE_MODE_SITE)) {
            $template = 'herald/unsubscribe';
        }

        $parsed = $invalid ? null : $plugin->tokens->parseUnsubscribeToken($token);
        $subscriber = $parsed ? $plugin->subscribers->getById($parsed['subscriberId']) : null;

        return $this->renderTemplate($template, [
            'subscriber' => $subscriber,
            'lists' => $subscriber ? implode(', ', $plugin->lists->namesForSubscriber((int)$subscriber->id)) : '',
            'token' => $token,
            'invalid' => !$parsed || !$subscriber,
            'unsubscribed' => $subscriber && $subscriber->status === Subscriber::STATUS_UNSUBSCRIBED,
        ], View::TEMPLATE_MODE_SITE);
    }
}

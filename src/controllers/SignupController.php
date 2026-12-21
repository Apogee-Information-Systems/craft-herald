<?php

namespace Apogee\Herald\controllers;

use Apogee\Herald\Plugin;
use Craft;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use craft\web\View;
use yii\web\Response;

/**
 * Public signup + confirmation endpoints.
 */
class SignupController extends Controller
{
    protected array|bool|int $allowAnonymous = ['subscribe', 'confirm', 'confirm-page'];

    public function actionSubscribe(): Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $wantsJson = $request->getAcceptsJson() || $request->getIsAjax();

        try {
            $email = trim((string)$request->getBodyParam('email', ''));

            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return $this->errorResponse('Enter a valid email address.', $wantsJson);
            }

            if (trim((string)$request->getBodyParam('website', '')) !== '') {
                return $this->errorResponse('Subscription could not be processed.', $wantsJson);
            }

            $ts = (int)$request->getBodyParam('ts', 0);
            if ($ts > 0) {
                $age = time() - $ts;
                if ($age < 2 || $age > 7200) {
                    return $this->errorResponse('Subscription could not be processed.', $wantsJson);
                }
            }

            if (!$this->checkRateLimit((int)$settings->signupsPerMinute)) {
                return $this->errorResponse('Too many attempts. Please try again in a minute.', $wantsJson);
            }

            $firstName = trim((string)$request->getBodyParam('firstName', $request->getBodyParam('name', '')));
            $lastName = trim((string)$request->getBodyParam('lastName', ''));
            $list = trim((string)$request->getBodyParam('list', 'newsletter')) ?: 'newsletter';
            $source = trim((string)$request->getBodyParam('source', ''));
            $formId = trim((string)$request->getBodyParam('formId', ''));

            $sourceDetail = json_encode(array_filter([
                'page' => (string)$request->getReferrer(),
                'form' => $formId ?: null,
            ]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $result = $plugin->subscribers->signup(
                $email,
                $firstName !== '' ? $firstName : null,
                $lastName !== '' ? $lastName : null,
                $list,
                $source,
                $sourceDetail ?: null,
                $request->getUserIP(),
                substr((string)$request->getUserAgent(), 0, 255),
            );

            $message = match ($result['result']) {
                'exists' => 'You are already subscribed to the newsletter.',
                'active' => 'You are subscribed to the newsletter.',
                default => 'Please check your inbox to confirm your subscription.',
            };

            if ($wantsJson) {
                return $this->asJson([
                    'ok' => true,
                    'result' => $result['result'],
                    'message' => $message,
                ]);
            }

            Craft::$app->getSession()->setFlash('notice', $message);

            return $this->redirect(UrlHelper::siteUrl('/'));
        } catch (\Throwable $e) {
            Craft::error('Herald signup failed: ' . $e->getMessage(), __METHOD__);

            return $this->errorResponse('Something went wrong. Please try again.', $wantsJson);
        }
    }

    public function actionConfirmPage(string $code): Response
    {
        $plugin = Plugin::getInstance();
        $result = $plugin->subscribers->checkConfirmToken($code);

        return $this->renderConfirm($result['state'], $result['subscriber'], $code);
    }

    public function actionConfirm(): Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $code = trim((string)$request->getBodyParam('code', ''));
        $plugin = Plugin::getInstance();

        if ($code === '') {
            return $this->renderConfirm('invalid', null, $code);
        }

        $subscriber = $plugin->subscribers->confirm($code);
        if ($subscriber) {
            return $this->renderConfirm('confirmed', $subscriber, '');
        }

        $check = $plugin->subscribers->checkConfirmToken($code);

        return $this->renderConfirm('invalid', $check['subscriber'], $code);
    }

    private function renderConfirm(string $state, $subscriber, string $code): Response
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $view = Craft::$app->getView();
        $template = $settings->confirmationTemplate ?: 'herald/confirm';

        if (!$view->doesTemplateExist($template, View::TEMPLATE_MODE_SITE)) {
            $template = 'herald/confirm';
        }

        $lists = '';
        if ($subscriber) {
            $lists = implode(', ', $plugin->lists->namesForSubscriber((int)$subscriber->id));
        }

        return $this->renderTemplate($template, [
            'state' => $state,
            'subscriber' => $subscriber,
            'code' => $code,
            'lists' => $lists,
        ], View::TEMPLATE_MODE_SITE);
    }

    private function errorResponse(string $message, bool $wantsJson): Response
    {
        if ($wantsJson) {
            $response = $this->asJson(['ok' => false, 'error' => $message]);
            $response->setStatusCode(422);

            return $response;
        }

        Craft::$app->getSession()->setFlash('error', $message);

        return $this->redirect(UrlHelper::siteUrl('/'));
    }

    private function checkRateLimit(int $limitPerMinute): bool
    {
        if ($limitPerMinute <= 0) {
            return true;
        }

        $ip = Craft::$app->getRequest()->getUserIP() ?: 'unknown';
        $key = 'herald:signup:' . hash('sha256', $ip . '|' . date('YmdHi'));
        $cache = Craft::$app->getCache();
        $count = (int)$cache->get($key);

        if ($count >= $limitPerMinute) {
            return false;
        }

        $cache->set($key, $count + 1, 120);

        return true;
    }
}

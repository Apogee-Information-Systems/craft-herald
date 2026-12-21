<?php

namespace Apogee\Herald\controllers;

use Apogee\Herald\elements\Subscriber;
use Apogee\Herald\Plugin;
use Craft;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * CP: subscriber management.
 */
class SubscribersController extends Controller
{
    public function actionNew(): Response
    {
        $this->requirePermission('herald:manageSubscribers');

        $subscriber = new Subscriber();
        $subscriber->status = Subscriber::STATUS_PENDING;

        return $this->renderEdit($subscriber);
    }

    public function actionEdit(int $id): Response
    {
        $this->requirePermission('herald:manageSubscribers');

        $subscriber = Plugin::getInstance()->subscribers->getById($id);
        if (!$subscriber) {
            throw new NotFoundHttpException('Subscriber not found.');
        }

        return $this->renderEdit($subscriber);
    }

    public function actionSave(): Response
    {
        $this->requirePermission('herald:manageSubscribers');
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $plugin = Plugin::getInstance();
        $id = (int)$request->getBodyParam('id', 0);
        $isNew = $id === 0;
        $subscriber = $isNew ? new Subscriber() : $plugin->subscribers->getById($id);

        if (!$subscriber) {
            throw new NotFoundHttpException('Subscriber not found.');
        }

        $backUrl = UrlHelper::cpUrl('herald/subscribers/' . ($isNew ? 'new' : (string)$subscriber->id));
        $email = strtolower(trim((string)$request->getBodyParam('email', '')));

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Craft::$app->getSession()->setFlash('error', 'Enter a valid email address.');
            return $this->redirect($backUrl);
        }

        $duplicate = $plugin->subscribers->findByEmail($email);
        if ($duplicate && (int)$duplicate->id !== (int)$subscriber->id) {
            Craft::$app->getSession()->setFlash('error', 'Another subscriber already uses that email address.');
            return $this->redirect($backUrl);
        }

        $status = (string)$request->getBodyParam('status', Subscriber::STATUS_PENDING);
        if (!array_key_exists($status, Subscriber::statuses())) {
            $status = Subscriber::STATUS_PENDING;
        }

        $subscriber->email = $email;
        $subscriber->firstName = trim((string)$request->getBodyParam('firstName', '')) ?: null;
        $subscriber->lastName = trim((string)$request->getBodyParam('lastName', '')) ?: null;
        $subscriber->status = $status;

        if ($status === Subscriber::STATUS_ACTIVE && !$subscriber->confirmedAt) {
            $subscriber->confirmedAt = date('Y-m-d H:i:s');
        }
        if (in_array($status, [Subscriber::STATUS_ACTIVE, Subscriber::STATUS_PENDING], true)) {
            $subscriber->unsubscribedAt = null;
        } elseif ($status === Subscriber::STATUS_UNSUBSCRIBED && !$subscriber->unsubscribedAt) {
            $subscriber->unsubscribedAt = date('Y-m-d H:i:s');
        }

        if (!Craft::$app->getElements()->saveElement($subscriber, true, false)) {
            Craft::$app->getSession()->setFlash('error', 'Could not save the subscriber: ' . json_encode($subscriber->getErrors()));
            return $this->redirect($backUrl);
        }

        if ($isNew) {
            $list = $plugin->lists->resolve('newsletter');
            if ($list) {
                $plugin->lists->addMembership(
                    $subscriber->id,
                    $list->id,
                    $status === Subscriber::STATUS_ACTIVE ? 'active' : 'pending'
                );
            }
        } else {
            if ($status === Subscriber::STATUS_ACTIVE) {
                Craft::$app->getDb()->createCommand()
                    ->update('{{%herald_subscribers_lists}}', ['status' => 'active'], ['subscriberId' => $subscriber->id, 'status' => 'pending'])
                    ->execute();
            } elseif ($status === Subscriber::STATUS_UNSUBSCRIBED) {
                $plugin->lists->setAllMembershipsStatus($subscriber->id, 'unsubscribed');
            }
        }

        Craft::$app->getSession()->setFlash('notice', 'Subscriber saved.');
        return $this->redirect(UrlHelper::cpUrl('herald/subscribers'));
    }

    public function actionDelete(): Response
    {
        $this->requirePermission('herald:manageSubscribers');
        $this->requirePostRequest();

        $id = (int)Craft::$app->getRequest()->getBodyParam('id', 0);
        if ($id) {
            Craft::$app->getElements()->deleteElementById($id);
            Craft::$app->getSession()->setFlash('notice', 'Subscriber deleted.');
        }

        return $this->redirect(UrlHelper::cpUrl('herald/subscribers'));
    }

    private function renderEdit(Subscriber $subscriber): Response
    {
        $plugin = Plugin::getInstance();

        return $this->renderTemplate('herald/subscribers/_edit', [
            'subscriber' => $subscriber,
            'lists' => $subscriber->id ? $plugin->lists->namesForSubscriber((int)$subscriber->id) : [],
            'statuses' => Subscriber::statuses(),
            'selectedSubnavItem' => 'subscribers',
        ]);
    }
}

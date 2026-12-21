<?php

namespace Apogee\Herald\controllers;

use Apogee\Herald\Plugin;
use Apogee\Herald\records\ListRecord;
use Craft;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * CP: mailing lists.
 */
class ListsController extends Controller
{
    public function actionIndex(): Response
    {
        $this->requirePermission('herald:manageSubscribers');

        $plugin = Plugin::getInstance();
        $lists = $plugin->lists->all();
        $counts = [];
        foreach ($lists as $list) {
            $counts[$list->id] = $plugin->lists->membersCount((int)$list->id);
        }

        return $this->renderTemplate('herald/lists/index', [
            'lists' => $lists,
            'counts' => $counts,
            'selectedSubnavItem' => 'lists',
        ]);
    }

    public function actionEdit(?int $id = null): Response
    {
        $this->requirePermission('herald:manageSubscribers');

        $list = $id ? Plugin::getInstance()->lists->getById($id) : null;
        if ($id && !$list) {
            throw new NotFoundHttpException('List not found.');
        }
        if (!$list) {
            $list = new ListRecord();
            $list->handle = '';
        }

        return $this->renderTemplate('herald/lists/_edit', [
            'list' => $list,
            'selectedSubnavItem' => 'lists',
        ]);
    }

    public function actionSave(): Response
    {
        $this->requirePermission('herald:manageSubscribers');
        $this->requirePostRequest();

        $plugin = Plugin::getInstance();
        $request = Craft::$app->getRequest();
        $id = (int)$request->getBodyParam('id', 0);
        $list = $id ? $plugin->lists->getById($id) : new ListRecord();

        if (!$list) {
            throw new NotFoundHttpException('List not found.');
        }

        $name = trim((string)$request->getBodyParam('name', ''));
        $handle = strtolower(trim((string)$request->getBodyParam('handle', '')));

        if ($name === '' || $handle === '') {
            Craft::$app->getSession()->setFlash('error', 'Name and handle are required.');
            return $this->redirect(UrlHelper::cpUrl('herald/lists/' . ($id ?: 'edit')));
        }

        if (!preg_match('/^[a-z0-9][a-z0-9\-_]*$/', $handle)) {
            Craft::$app->getSession()->setFlash('error', 'Handle may contain lowercase letters, numbers, dashes and underscores only.');
            return $this->redirect(UrlHelper::cpUrl('herald/lists/' . ($id ?: 'edit')));
        }

        $existing = $plugin->lists->getByHandle($handle);
        if ($existing && (int)$existing->id !== (int)$list->id) {
            Craft::$app->getSession()->setFlash('error', 'Another list already uses that handle.');
            return $this->redirect(UrlHelper::cpUrl('herald/lists/' . ($id ?: 'edit')));
        }

        $list->name = $name;
        $list->handle = $handle;
        $list->description = trim((string)$request->getBodyParam('description', '')) ?: null;
        $list->defaultFromName = trim((string)$request->getBodyParam('defaultFromName', '')) ?: null;
        $list->defaultFromEmail = trim((string)$request->getBodyParam('defaultFromEmail', '')) ?: null;

        if (!$list->save()) {
            Craft::$app->getSession()->setFlash('error', 'Could not save the list.');
            return $this->redirect(UrlHelper::cpUrl('herald/lists/' . ($id ?: 'edit')));
        }

        Craft::$app->getSession()->setFlash('notice', 'List saved.');
        return $this->redirect(UrlHelper::cpUrl('herald/lists'));
    }

    public function actionDelete(): Response
    {
        $this->requirePermission('herald:manageSubscribers');
        $this->requirePostRequest();

        $id = (int)Craft::$app->getRequest()->getBodyParam('id', 0);
        if ($id) {
            Plugin::getInstance()->lists->delete($id);
            Craft::$app->getSession()->setFlash('notice', 'List deleted.');
        }

        return $this->redirect(UrlHelper::cpUrl('herald/lists'));
    }
}

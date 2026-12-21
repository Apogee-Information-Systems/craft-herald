<?php

namespace Apogee\Herald;

use Apogee\Herald\elements\Subscriber;
use Apogee\Herald\models\Settings;
use Apogee\Herald\services\Campaigns;
use Apogee\Herald\services\Lists;
use Apogee\Herald\services\Mailer;
use Apogee\Herald\services\Subscribers;
use Apogee\Herald\services\Tokens;
use Apogee\Herald\variables\HeraldVariable;
use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterTemplateRootsEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\services\Elements;
use craft\services\UserPermissions;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use yii\base\Event;

/**
 * @property-read Tokens $tokens
 * @property-read Lists $lists
 * @property-read Subscribers $subscribers
 * @property-read Mailer $mailer
 * @property-read Campaigns $campaigns
 */
class Plugin extends BasePlugin
{
    public string $schemaVersion = '1.0.0';
    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;

    public function init(): void
    {
        parent::init();

        $this->setComponents([
            'tokens' => Tokens::class,
            'lists' => Lists::class,
            'subscribers' => Subscribers::class,
            'mailer' => Mailer::class,
            'campaigns' => Campaigns::class,
        ]);

        $this->registerEvents();
    }

    public function getTokens(): Tokens
    {
        return $this->get('tokens');
    }

    public function getLists(): Lists
    {
        return $this->get('lists');
    }

    public function getSubscribers(): Subscribers
    {
        return $this->get('subscribers');
    }

    public function getMailer(): Mailer
    {
        return $this->get('mailer');
    }

    public function getCampaigns(): Campaigns
    {
        return $this->get('campaigns');
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('herald/settings', [
            'settings' => $this->getSettings(),
        ]);
    }

    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();
        $item['label'] = 'Herald';
        $item['subnav'] = [
            'dashboard' => ['label' => 'Dashboard', 'url' => 'herald'],
            'subscribers' => ['label' => 'Subscribers', 'url' => 'herald/subscribers'],
            'lists' => ['label' => 'Lists', 'url' => 'herald/lists'],
            'campaigns' => ['label' => 'Campaigns', 'url' => 'herald/campaigns'],
            'settings' => ['label' => 'Settings', 'url' => 'settings/plugins/herald'],
        ];

        return $item;
    }

    private function registerEvents(): void
    {
        Event::on(
            Elements::class,
            Elements::EVENT_REGISTER_ELEMENT_TYPES,
            function (RegisterComponentTypesEvent $event): void {
                $event->types[] = Subscriber::class;
            }
        );

        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function (RegisterUrlRulesEvent $event): void {
                $event->rules['herald'] = ['template' => 'herald/index'];
                $event->rules['herald/subscribers'] = ['template' => 'herald/subscribers/_index'];
                $event->rules['herald/subscribers/new'] = 'herald/subscribers/new';
                $event->rules['herald/subscribers/<id:\d+>'] = 'herald/subscribers/edit';
                $event->rules['herald/lists'] = 'herald/lists/index';
                $event->rules['herald/lists/save'] = 'herald/lists/save';
                $event->rules['herald/lists/delete'] = 'herald/lists/delete';
                $event->rules['herald/lists/<id:\d+>'] = 'herald/lists/edit';
                $event->rules['herald/campaigns'] = 'herald/campaigns/index';
                $event->rules['herald/campaigns/new'] = 'herald/campaigns/new';
                $event->rules['herald/campaigns/<id:\d+>/<action:send|test|pause|resume|cancel|retry|delete>'] = 'herald/campaigns/action';
                $event->rules['herald/campaigns/<id:\d+>'] = 'herald/campaigns/edit';
            }
        );

        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            function (RegisterUrlRulesEvent $event): void {
                $event->rules['herald/signup/subscribe'] = 'herald/signup/subscribe';
                $event->rules['herald/signup/confirm'] = 'herald/signup/confirm';
                $event->rules['herald/confirm/<code:[A-Za-z0-9]+>'] = 'herald/signup/confirm-page';
                $event->rules['herald/unsubscribe/<token:[A-Za-z0-9_\-\.=]+>'] = 'herald/unsubscribe/index';
            }
        );

        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function (RegisterUserPermissionsEvent $event): void {
                $event->permissions[] = [
                    'heading' => 'Herald',
                    'permissions' => [
                        'herald:manageSubscribers' => ['label' => 'Manage subscribers'],
                        'herald:manageCampaigns' => ['label' => 'Manage campaigns'],
                        'herald:sendCampaigns' => ['label' => 'Send campaigns'],
                        'herald:manageSettings' => ['label' => 'Manage settings'],
                    ],
                ];
            }
        );

        Event::on(
            CraftVariable::class,
            CraftVariable::EVENT_INIT,
            function (Event $event): void {
                /** @var CraftVariable $variable */
                $variable = $event->sender;
                $variable->set('herald', HeraldVariable::class);
            }
        );

        Event::on(
            View::class,
            View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS,
            function (RegisterTemplateRootsEvent $event): void {
                $event->roots['herald'] = __DIR__ . '/templates/site';
            }
        );
    }
}

<?php

namespace Apogee\Herald\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;

/**
 * Herald settings.
 *
 * Stored in project config under `plugins.herald.settings`.
 */
class Settings extends Model
{
    public ?string $defaultFromName = null;
    public ?string $defaultFromEmail = null;
    public ?string $defaultReplyToEmail = null;

    public bool $doubleOptIn = true;
    public int $confirmationExpiryHours = 48;
    public string $confirmationSubject = 'Confirm your {siteName} subscription';
    public string $confirmationBody = "Thanks for signing up to {lists} from {siteName}.\n\nOpen this link to confirm your address:\n\n{link}\n\nIt works for {hours} hours. If you didn't sign up, ignore this email and you won't hear from us again.";

    public string $confirmationTemplate = 'herald/confirm';
    public string $unsubscribeTemplate = 'herald/unsubscribe';
    public int $signupsPerMinute = 5;

    public ?string $listId = null;
    public ?string $webhookKey = null;

    public function defineRules(): array
    {
        return [
            [['confirmationExpiryHours', 'signupsPerMinute'], 'integer', 'min' => 0],
            [['defaultFromEmail', 'defaultReplyToEmail'], 'email', 'skipOnEmpty' => true],
            [['confirmationSubject', 'confirmationTemplate', 'unsubscribeTemplate'], 'string'],
        ];
    }

    public function resolvedFromName(): string
    {
        if ($this->defaultFromName) {
            return $this->defaultFromName;
        }

        $mail = App::mailSettings();
        return (string)(App::parseEnv($mail->fromName) ?: Craft::$app->getSystemName());
    }

    public function resolvedFromEmail(): string
    {
        if ($this->defaultFromEmail) {
            return $this->defaultFromEmail;
        }

        $mail = App::mailSettings();
        return (string)App::parseEnv($mail->fromEmail);
    }

    public function resolvedReplyToEmail(): string
    {
        if ($this->defaultReplyToEmail) {
            return $this->defaultReplyToEmail;
        }

        $mail = App::mailSettings();
        return (string)(App::parseEnv($mail->replyToEmail) ?: $this->resolvedFromEmail());
    }

    public function resolvedListId(): string
    {
        if ($this->listId) {
            return $this->listId;
        }

        $host = parse_url(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), PHP_URL_HOST) ?: 'localhost';
        return 'newsletter.' . $host;
    }
}

<?php

namespace Apogee\Herald\services;

use Apogee\Herald\elements\Subscriber;
use Apogee\Herald\Plugin;
use Apogee\Herald\records\CampaignRecord;
use Craft;
use craft\mail\Message;
use craft\web\View;
use RuntimeException;
use yii\base\Component;

/**
 * Renders and sends Herald emails through Craft's configured mailer.
 */
class Mailer extends Component
{
    public function sendConfirmation(Subscriber $subscriber, array $lists, string $confirmUrl, int $hours): void
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $siteName = (string)Craft::$app->getSystemName();
        $unsubscribeUrl = $plugin->tokens->unsubscribeUrl((int)($subscriber->id ?? 0), 0);
        $listsText = implode(', ', $lists);

        $bodyText = strtr($settings->confirmationBody, [
            '{lists}' => $listsText,
            '{siteName}' => $siteName,
            '{link}' => $confirmUrl,
            '{hours}' => (string)$hours,
        ]);

        $vars = [
            'subscriber' => $subscriber,
            'lists' => $lists,
            'listsText' => $listsText,
            'confirmUrl' => $confirmUrl,
            'hours' => $hours,
            'unsubscribeUrl' => $unsubscribeUrl,
            'siteName' => $siteName,
            'siteUrl' => $this->siteUrl(),
            'bodyText' => $bodyText,
        ];

        $subject = strtr($settings->confirmationSubject, ['{siteName}' => $siteName]);
        $html = $this->renderEmailTemplate('herald/_emails/confirmation', $vars);
        $message = $this->compose($subscriber->email, $subject, $html, $bodyText, $unsubscribeUrl);

        if (!Craft::$app->getMailer()->send($message)) {
            throw new RuntimeException('The mailer did not accept the confirmation message.');
        }
    }

    /**
     * Sends a campaign email to one subscriber.
     *
     * @return string|null The provider message ID, when available.
     */
    public function sendCampaign(Subscriber $subscriber, CampaignRecord $campaign, int $tokenListId = 0): ?string
    {
        $plugin = Plugin::getInstance();
        $view = Craft::$app->getView();
        $siteName = (string)Craft::$app->getSystemName();
        $unsubscribeUrl = $plugin->tokens->unsubscribeUrl((int)($subscriber->id ?? 0), $tokenListId);

        $vars = [
            'campaign' => $campaign,
            'subscriber' => $subscriber,
            'unsubscribeUrl' => $unsubscribeUrl,
            'preferencesUrl' => $unsubscribeUrl,
            'viewInBrowserUrl' => null,
            'siteName' => $siteName,
            'siteUrl' => $this->siteUrl(),
            'logoUrl' => null,
        ];

        $bodyHtml = $view->renderString((string)($campaign->bodyHtml ?? ''), $vars, View::TEMPLATE_MODE_SITE);
        $vars['bodyHtml'] = $bodyHtml;

        $templateHandle = $campaign->templateHandle ?: 'campaign';
        $template = "herald/_emails/{$templateHandle}";
        if (!$view->doesTemplateExist($template, View::TEMPLATE_MODE_SITE)) {
            $template = 'herald/_emails/campaign';
        }

        $html = $view->renderTemplate($template, $vars, View::TEMPLATE_MODE_SITE);
        $text = $this->htmlToText($bodyHtml) . "\n\n---\nUnsubscribe: {$unsubscribeUrl}";
        $subject = trim($view->renderString((string)$campaign->subject, $vars, View::TEMPLATE_MODE_SITE));

        $message = $this->compose(
            $subscriber->email,
            $subject ?: $campaign->title,
            $html,
            $text,
            $unsubscribeUrl,
            $campaign->fromName,
            $campaign->fromEmail,
            $campaign->replyToEmail,
            ['X-Campaign-Id' => (string)($campaign->uid ?? $campaign->id)]
        );

        if (!Craft::$app->getMailer()->send($message)) {
            throw new RuntimeException('The mailer did not accept the message.');
        }

        try {
            return $message->getSymfonyEmail()->getHeaders()->get('Message-ID')?->getBodyAsString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function compose(
        string $toEmail,
        string $subject,
        string $html,
        string $text,
        string $unsubscribeUrl,
        ?string $fromName = null,
        ?string $fromEmail = null,
        ?string $replyTo = null,
        array $extraHeaders = [],
    ): Message {
        $settings = Plugin::getInstance()->getSettings();

        $fromName = $fromName ?: $settings->resolvedFromName();
        $fromEmail = $fromEmail ?: $settings->resolvedFromEmail();
        $replyTo = $replyTo ?: $settings->resolvedReplyToEmail();

        if (!$fromEmail) {
            throw new RuntimeException('No From email address is configured. Set it in Herald’s settings.');
        }

        /** @var Message $message */
        $message = Craft::$app->getMailer()->compose();
        $message->setTo($toEmail);
        $message->setFrom([$fromEmail => $fromName]);

        if ($replyTo) {
            $message->setReplyTo($replyTo);
        }

        $message->setSubject($subject);
        $message->setHtmlBody($html);
        $message->setTextBody($text);

        $mailto = 'mailto:' . ($replyTo ?: $fromEmail) . '?subject=unsubscribe';
        $message->setHeader('List-Unsubscribe', "<{$unsubscribeUrl}>, <{$mailto}>");
        $message->setHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        $message->setHeader('List-Id', $settings->resolvedListId());
        $message->setHeader('Precedence', 'bulk');

        foreach ($extraHeaders as $name => $value) {
            $message->setHeader($name, $value);
        }

        return $message;
    }

    private function renderEmailTemplate(string $template, array $vars): string
    {
        $view = Craft::$app->getView();
        if (!$view->doesTemplateExist($template, View::TEMPLATE_MODE_SITE)) {
            $template = 'herald/_emails/fallback';
        }

        return $view->renderTemplate($template, $vars, View::TEMPLATE_MODE_SITE);
    }

    private function siteUrl(): string
    {
        return rtrim((string)Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/');
    }

    private function htmlToText(string $html): string
    {
        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
        $text = preg_replace('#<br\s*/?>#i', "\n", $text) ?? $text;
        $text = preg_replace('#</(p|div|h[1-6]|li|tr)>#i', "\n", $text) ?? $text;
        $text = preg_replace('#<li\b[^>]*>#i', '- ', $text) ?? $text;
        $text = preg_replace('#<a\b[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)</a>#is', '$2 ($1)', $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }
}

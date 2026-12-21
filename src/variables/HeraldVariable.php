<?php

namespace Apogee\Herald\variables;

use Apogee\Herald\Plugin;
use Apogee\Herald\records\CampaignRecord;
use craft\helpers\Html;
use craft\helpers\Template;
use craft\helpers\UrlHelper;
use craft\web\View;
use Twig\Markup;

/**
 * `craft.herald` Twig variable.
 */
class HeraldVariable
{
    /**
     * Renders a newsletter signup form.
     *
     * Options: askName, emailLabel, buttonLabel, consentText, source, formId, list.
     */
    public function signupForm(string $listHandle = 'newsletter', array $options = []): Markup
    {
        $formId = (string)($options['formId'] ?? 'herald-signup');
        $askName = (bool)($options['askName'] ?? false);
        $emailLabel = (string)($options['emailLabel'] ?? 'Email');
        $buttonLabel = (string)($options['buttonLabel'] ?? 'Subscribe');
        $source = (string)($options['source'] ?? '');
        $consentText = (string)($options['consentText'] ?? '');
        $list = (string)($options['list'] ?? $listHandle);
        $action = UrlHelper::siteUrl('herald/signup/subscribe');

        $html = '<form class="herald-signup" id="' . Html::encode($formId) . '" method="post" action="' . Html::encode($action) . '" data-herald-signup>';
        $html .= Html::csrfInput();
        $html .= '<input type="hidden" name="list" value="' . Html::encode($list) . '">';
        $html .= '<input type="hidden" name="source" value="' . Html::encode($source) . '">';
        $html .= '<input type="hidden" name="formId" value="' . Html::encode($formId) . '">';
        $html .= '<input type="hidden" name="ts" value="' . time() . '">';
        $html .= '<div class="herald-signup-hp" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden">'
            . '<label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';

        if ($askName) {
            $html .= '<label for="' . Html::encode($formId) . '-first-name">First name</label>'
                . '<input id="' . Html::encode($formId) . '-first-name" type="text" name="firstName" autocomplete="given-name">';
        }

        $html .= '<label for="' . Html::encode($formId) . '-email">' . Html::encode($emailLabel) . '</label>'
            . '<input id="' . Html::encode($formId) . '-email" type="email" name="email" autocomplete="email" required>';

        if ($consentText !== '') {
            $consentHtml = preg_replace(
                '/\[([^\]]+)\]\(([^)]+)\)/',
                '<a href="$2">$1</a>',
                Html::encode($consentText)
            );
            $html .= '<p class="herald-signup-consent">' . $consentHtml . '</p>';
        }

        $html .= '<button type="submit" class="herald-signup-submit">' . Html::encode($buttonLabel) . '</button>';
        $html .= '<p class="herald-signup-success" hidden role="status"></p>';
        $html .= '<p class="herald-signup-error" hidden role="alert"></p>';
        $html .= '</form>';

        $this->registerScript();

        return Template::raw($html);
    }

    public function settings(string $key): mixed
    {
        $settings = Plugin::getInstance()->getSettings();

        return $settings->$key ?? null;
    }

    /**
     * @return array<string, int>
     */
    public function stats(): array
    {
        return Plugin::getInstance()->subscribers->countByStatus();
    }

    /**
     * @return CampaignRecord[]
     */
    public function campaigns(int $limit = 10): array
    {
        return array_slice(Plugin::getInstance()->campaigns->all(), 0, max(1, $limit));
    }

    /**
     * @return array{sent: int, failed: int, queued: int, total: int}
     */
    public function campaignStats(int $campaignId): array
    {
        return Plugin::getInstance()->campaigns->stats($campaignId);
    }

    private function registerScript(): void
    {
        $view = \Craft::$app->getView();

        $js = <<<'JS'
(function () {
  if (window.__heraldSignupBound) return;
  window.__heraldSignupBound = true;

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.matches || !form.matches('form[data-herald-signup]')) return;
    if (!window.fetch || !window.FormData) return;

    event.preventDefault();

    var success = form.querySelector('.herald-signup-success');
    var error = form.querySelector('.herald-signup-error');
    if (success) success.hidden = true;
    if (error) error.hidden = true;

    var button = form.querySelector('.herald-signup-submit');
    if (button) button.disabled = true;

    fetch(form.getAttribute('action'), {
      method: 'POST',
      body: new FormData(form),
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
      .then(function (response) {
        return response.json().catch(function () { return { ok: false, error: 'Something went wrong. Please try again.' }; }).then(function (data) {
          return { ok: response.ok && data.ok !== false, data: data };
        });
      })
      .then(function (result) {
        if (button) button.disabled = false;

        if (result.ok) {
          var message = result.data.message || 'Please check your inbox to confirm your subscription.';
          if (success) {
            success.textContent = message;
            success.hidden = false;
          }
          Array.prototype.forEach.call(form.querySelectorAll('input, button'), function (el) {
            if (el.type !== 'hidden') el.disabled = true;
          });
        } else if (error) {
          error.textContent = result.data.error || 'Something went wrong. Please try again.';
          error.hidden = false;
        }
      })
      .catch(function () {
        if (button) button.disabled = false;
        if (error) {
          error.textContent = 'Something went wrong. Please try again.';
          error.hidden = false;
        }
      });
  });
})();
JS;

        $view->registerJs($js, View::POS_END, 'herald-signup-js');
    }
}

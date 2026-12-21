<?php

namespace Apogee\Herald\services;

use Craft;
use craft\helpers\App;
use yii\base\Component;

/**
 * Token generation and verification.
 */
class Tokens extends Component
{
    /**
     * Creates a random single-use confirmation token.
     *
     * @return array{token: string, hash: string}
     */
    public function makeConfirmToken(): array
    {
        $token = bin2hex(random_bytes(32));

        return [
            'token' => $token,
            'hash' => $this->hashConfirmToken($token),
        ];
    }

    public function hashConfirmToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Returns the HMAC secret for unsubscribe links.
     *
     * Uses HERALD_SECRET when set, otherwise falls back to Craft's security key.
     */
    public function secret(): string
    {
        $raw = App::parseEnv('$HERALD_SECRET');
        if (is_string($raw) && $raw !== '') {
            return $raw;
        }

        return (string)Craft::$app->getConfig()->getGeneral()->securityKey;
    }

    /**
     * Builds a permanent signed unsubscribe token for a subscriber.
     *
     * $listId = 0 means "all lists" (global suppression).
     */
    public function unsubscribeToken(int $subscriberId, int $listId = 0): string
    {
        $payload = $this->b64urlEncode((string)$subscriberId) . '.' . $this->b64urlEncode((string)$listId);
        $signature = hash_hmac('sha256', $payload, $this->secret(), true);

        return $payload . '.' . $this->b64urlEncode($signature);
    }

    /**
     * @return array{subscriberId: int, listId: int}|null
     */
    public function parseUnsubscribeToken(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        [$sub, $list, $sig] = $parts;
        $payload = $sub . '.' . $list;
        $expected = $this->b64urlEncode(hash_hmac('sha256', $payload, $this->secret(), true));

        if (!hash_equals($expected, $sig)) {
            return null;
        }

        $subscriberId = $this->b64urlDecode($sub);
        $listId = $this->b64urlDecode($list);

        if (!ctype_digit($subscriberId) || !ctype_digit($listId)) {
            return null;
        }

        return [
            'subscriberId' => (int)$subscriberId,
            'listId' => (int)$listId,
        ];
    }

    public function unsubscribeUrl(int $subscriberId, int $listId = 0): string
    {
        $siteUrl = Craft::$app->getSites()->getPrimarySite()->getBaseUrl();
        $token = $this->unsubscribeToken($subscriberId, $listId);

        return rtrim($siteUrl, '/') . '/herald/unsubscribe/' . $token;
    }

    private function b64urlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function b64urlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }
}

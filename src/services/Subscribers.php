<?php

namespace Apogee\Herald\services;

use Apogee\Herald\db\Table;
use Apogee\Herald\elements\Subscriber;
use Apogee\Herald\Plugin;
use Apogee\Herald\records\ListRecord;
use Craft;
use craft\db\Query;
use RuntimeException;
use yii\base\Component;
use yii\db\IntegrityException;

/**
 * Subscriber lifecycle: signup, confirmation, unsubscribe, import/export.
 */
class Subscribers extends Component
{
    public function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    public function findByEmail(string $email): ?Subscriber
    {
        /** @var Subscriber|null $subscriber */
        $subscriber = Subscriber::find()
            ->email($this->normalizeEmail($email))
            ->one();

        return $subscriber;
    }

    public function getById(int $id): ?Subscriber
    {
        /** @var Subscriber|null $subscriber */
        $subscriber = Subscriber::find()->id($id)->one();

        return $subscriber;
    }

    /**
     * @param array{result: string, subscriber: Subscriber, list: ListRecord}
     */
    public function signup(
        string $email,
        ?string $firstName,
        ?string $lastName,
        ?string $listHandle,
        string $source = '',
        ?string $sourceDetail = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $list = $plugin->lists->resolve($listHandle);

        if (!$list) {
            throw new RuntimeException('No mailing list is configured.');
        }

        $email = $this->normalizeEmail($email);
        $existing = $this->findByEmail($email);
        $now = date('Y-m-d H:i:s');

        if ($existing && $existing->status === Subscriber::STATUS_ACTIVE) {
            // Already subscribed — make sure the list membership exists, but do not email again.
            $plugin->lists->addMembership($existing->id, $list->id, 'active');

            return ['result' => 'exists', 'subscriber' => $existing, 'list' => $list];
        }

        $subscriber = $existing ?: new Subscriber();
        $subscriber->email = $email;

        if ($firstName !== null && $firstName !== '') {
            $subscriber->firstName = $firstName;
        }
        if ($lastName !== null && $lastName !== '') {
            $subscriber->lastName = $lastName;
        }

        $subscriber->status = Subscriber::STATUS_PENDING;
        $subscriber->source = $source ?: $subscriber->source;
        $subscriber->sourceDetail = $sourceDetail ?? $subscriber->sourceDetail;
        $subscriber->ipAddress = $ipAddress ?: $subscriber->ipAddress;
        $subscriber->userAgent = $userAgent ?: $subscriber->userAgent;
        $subscriber->unsubscribedAt = null;
        $subscriber->confirmationTokenHash = null;
        $subscriber->confirmationExpiresAt = null;

        $this->saveElement($subscriber);
        $plugin->lists->addMembership($subscriber->id, $list->id, 'pending');

        if ($settings->doubleOptIn) {
            $this->issueConfirmation($subscriber, $list);

            return ['result' => 'pending', 'subscriber' => $subscriber, 'list' => $list];
        }

        $subscriber->status = Subscriber::STATUS_ACTIVE;
        $subscriber->confirmedAt = $now;
        $this->saveElement($subscriber);
        $plugin->lists->addMembership($subscriber->id, $list->id, 'active');

        return ['result' => 'active', 'subscriber' => $subscriber, 'list' => $list];
    }

    /**
     * Rotates the confirmation token and sends the double opt-in email.
     */
    public function issueConfirmation(Subscriber $subscriber, ListRecord $list): void
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $tokenData = $plugin->tokens->makeConfirmToken();
        $hours = max(1, (int)$settings->confirmationExpiryHours);

        $subscriber->confirmationTokenHash = $tokenData['hash'];
        $subscriber->confirmationExpiresAt = date('Y-m-d H:i:s', time() + $hours * 3600);
        $this->saveElement($subscriber);

        $siteUrl = rtrim(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/');
        $confirmUrl = $siteUrl . '/herald/confirm/' . $tokenData['token'];

        $plugin->mailer->sendConfirmation($subscriber, [$list->name], $confirmUrl, $hours);
    }

    /**
     * Inspects a confirmation token for rendering the confirm page (does not mutate).
     *
     * @return array{state: string, subscriber: Subscriber|null}
     */
    public function checkConfirmToken(string $token): array
    {
        $row = $this->rowByTokenHash(Plugin::getInstance()->tokens->hashConfirmToken($token));

        if (!$row) {
            return ['state' => 'invalid', 'subscriber' => null];
        }

        $subscriber = $this->getById((int)$row['id']);
        if (!$subscriber) {
            return ['state' => 'invalid', 'subscriber' => null];
        }

        if ($subscriber->status === Subscriber::STATUS_ACTIVE) {
            return ['state' => 'confirmed', 'subscriber' => $subscriber];
        }

        if ($row['confirmationExpiresAt'] && strtotime((string)$row['confirmationExpiresAt']) < time()) {
            return ['state' => 'invalid', 'subscriber' => $subscriber];
        }

        return ['state' => 'pending', 'subscriber' => $subscriber];
    }

    /**
     * Confirms a subscription from a token. Returns null when the token is invalid,
     * expired, or already used.
     */
    public function confirm(string $token): ?Subscriber
    {
        $plugin = Plugin::getInstance();
        $row = $this->rowByTokenHash($plugin->tokens->hashConfirmToken($token));

        if (!$row) {
            return null;
        }

        $subscriber = $this->getById((int)$row['id']);
        if (!$subscriber || $subscriber->status === Subscriber::STATUS_ACTIVE) {
            return null;
        }

        if ($row['confirmationExpiresAt'] && strtotime((string)$row['confirmationExpiresAt']) < time()) {
            return null;
        }

        $subscriber->status = Subscriber::STATUS_ACTIVE;
        $subscriber->confirmedAt = date('Y-m-d H:i:s');
        $subscriber->confirmationTokenHash = null;
        $subscriber->confirmationExpiresAt = null;
        $this->saveElement($subscriber);

        Craft::$app->getDb()->createCommand()
            ->update(
                Table::SUBSCRIBERS_LISTS,
                ['status' => 'active'],
                ['subscriberId' => $subscriber->id, 'status' => 'pending']
            )
            ->execute();

        return $subscriber;
    }

    /**
     * Unsubscribes using a signed token.
     */
    public function unsubscribeByToken(string $token): ?Subscriber
    {
        $parsed = Plugin::getInstance()->tokens->parseUnsubscribeToken($token);
        if (!$parsed) {
            return null;
        }

        $subscriber = $this->getById($parsed['subscriberId']);
        if (!$subscriber) {
            return null;
        }

        $this->unsubscribe($subscriber, $parsed['listId'] ?: null);

        return $subscriber;
    }

    public function unsubscribe(Subscriber $subscriber, ?int $listId = null): void
    {
        $plugin = Plugin::getInstance();

        $subscriber->status = Subscriber::STATUS_UNSUBSCRIBED;
        $subscriber->unsubscribedAt = date('Y-m-d H:i:s');
        $subscriber->confirmationTokenHash = null;
        $subscriber->confirmationExpiresAt = null;
        $this->saveElement($subscriber);

        if ($listId) {
            $plugin->lists->setMembershipStatus($subscriber->id, $listId, 'unsubscribed');
        } else {
            $plugin->lists->setAllMembershipsStatus($subscriber->id, 'unsubscribed');
        }
    }

    /**
     * @return array<string, int>
     */
    public function countByStatus(): array
    {
        $rows = (new Query())
            ->select(['status', 'count' => 'COUNT(*)'])
            ->from(Table::SUBSCRIBERS)
            ->groupBy(['status'])
            ->all();

        $counts = [
            Subscriber::STATUS_PENDING => 0,
            Subscriber::STATUS_ACTIVE => 0,
            Subscriber::STATUS_UNSUBSCRIBED => 0,
            Subscriber::STATUS_BOUNCED => 0,
            Subscriber::STATUS_COMPLAINED => 0,
        ];

        foreach ($rows as $row) {
            $counts[$row['status']] = (int)$row['count'];
        }

        return $counts;
    }

    /**
     * Imports subscribers from a CSV file (columns: email, firstName, lastName).
     *
     * @return array{created: int, updated: int, failed: int, errors: string[]}
     */
    public function importCsv(string $path, ?string $listHandle = null, string $status = 'active'): array
    {
        $plugin = Plugin::getInstance();
        $list = $plugin->lists->resolve($listHandle);
        if (!$list) {
            throw new RuntimeException('No mailing list is configured.');
        }

        $fh = fopen($path, 'r');
        if ($fh === false) {
            throw new RuntimeException("Could not open {$path}");
        }

        $result = ['created' => 0, 'updated' => 0, 'failed' => 0, 'errors' => []];
        $header = fgetcsv($fh);
        $map = null;

        if ($header && $this->looksLikeHeader($header)) {
            $map = array_map(fn($h) => strtolower(trim((string)$h)), $header);
        } else {
            rewind($fh);
        }

        $line = 1;
        while (($row = fgetcsv($fh)) !== false) {
            $line++;
            if ($row === [null] || $row === []) {
                continue;
            }

            $data = $this->mapCsvRow($row, $map);
            $email = $this->normalizeEmail((string)($data['email'] ?? ''));

            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $result['failed']++;
                $result['errors'][] = "Line {$line}: invalid email";
                continue;
            }

            try {
                $existing = $this->findByEmail($email);

                if ($existing) {
                    $changed = false;
                    $firstName = trim((string)($data['firstname'] ?? ''));
                    $lastName = trim((string)($data['lastname'] ?? ''));

                    if ($firstName !== '' && $firstName !== $existing->firstName) {
                        $existing->firstName = $firstName;
                        $changed = true;
                    }
                    if ($lastName !== '' && $lastName !== $existing->lastName) {
                        $existing->lastName = $lastName;
                        $changed = true;
                    }
                    if ($changed) {
                        $this->saveElement($existing);
                    }

                    $plugin->lists->addMembership($existing->id, $list->id, $existing->status === Subscriber::STATUS_ACTIVE ? 'active' : $existing->status);
                    $result['updated']++;
                    continue;
                }

                $subscriber = new Subscriber();
                $subscriber->email = $email;
                $subscriber->firstName = trim((string)($data['firstname'] ?? '')) ?: null;
                $subscriber->lastName = trim((string)($data['lastname'] ?? '')) ?: null;
                $subscriber->status = $this->normalizeImportStatus($status);
                $subscriber->source = 'csv-import';
                if ($subscriber->status === Subscriber::STATUS_ACTIVE) {
                    $subscriber->confirmedAt = date('Y-m-d H:i:s');
                }
                $this->saveElement($subscriber);
                $plugin->lists->addMembership(
                    $subscriber->id,
                    $list->id,
                    $subscriber->status === Subscriber::STATUS_ACTIVE ? 'active' : 'pending'
                );
                $result['created']++;
            } catch (\Throwable $e) {
                $result['failed']++;
                $result['errors'][] = "Line {$line}: " . $e->getMessage();
            }
        }

        fclose($fh);

        return $result;
    }

    /**
     * One-shot import from Dispatch (justinholtweb/craft-dispatch) tables.
     *
     * @return array{found: int, created: int, updated: int, skipped: int, dryRun: bool}
     */
    public function importDispatch(bool $dryRun = false): array
    {
        $plugin = Plugin::getInstance();
        $db = Craft::$app->getDb();

        if (!$db->getTableSchema('{{%dispatch_subscribers}}', true)) {
            throw new RuntimeException('Dispatch tables were not found in this database.');
        }

        $list = $plugin->lists->resolve('newsletter');
        if (!$list) {
            throw new RuntimeException('No mailing list is configured.');
        }

        $listMap = [];
        if ($db->getTableSchema('{{%dispatch_mailinglists}}', true)) {
            foreach ((new Query())->select(['id', 'handle', 'name'])->from('{{%dispatch_mailinglists}}')->all() as $row) {
                $listMap[(int)$row['id']] = $row;
            }
        }

        $subscriptions = [];
        if ($db->getTableSchema('{{%dispatch_subscriptions}}', true)) {
            foreach ((new Query())->select(['subscriberId', 'mailingListId'])->from('{{%dispatch_subscriptions}}')->all() as $row) {
                $subscriptions[(int)$row['subscriberId']][] = (int)$row['mailingListId'];
            }
        }

        $rows = (new Query())
            ->select(['id', 'email', 'firstName', 'lastName', 'status', 'subscribedAt', 'consentedAt'])
            ->from('{{%dispatch_subscribers}}')
            ->orderBy(['id' => SORT_ASC])
            ->all();

        $result = ['found' => count($rows), 'created' => 0, 'updated' => 0, 'skipped' => 0, 'dryRun' => $dryRun];

        foreach ($rows as $row) {
            $email = $this->normalizeEmail((string)$row['email']);
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $result['skipped']++;
                continue;
            }

            if ($this->findByEmail($email)) {
                $result['updated']++;
                continue;
            }

            $status = match (strtolower((string)$row['status'])) {
                'active', 'subscribed', 'confirmed' => Subscriber::STATUS_ACTIVE,
                'unsubscribed' => Subscriber::STATUS_UNSUBSCRIBED,
                'bounced' => Subscriber::STATUS_BOUNCED,
                'complained' => Subscriber::STATUS_COMPLAINED,
                default => Subscriber::STATUS_PENDING,
            };

            $result['created']++;
            if ($dryRun) {
                continue;
            }

            $subscriber = new Subscriber();
            $subscriber->email = $email;
            $subscriber->firstName = trim((string)($row['firstName'] ?? '')) ?: null;
            $subscriber->lastName = trim((string)($row['lastName'] ?? '')) ?: null;
            $subscriber->status = $status;
            $subscriber->source = 'dispatch-import';
            if ($status === Subscriber::STATUS_ACTIVE) {
                $subscriber->confirmedAt = $row['subscribedAt'] ?: $row['consentedAt'] ?: date('Y-m-d H:i:s');
            }
            if ($status === Subscriber::STATUS_UNSUBSCRIBED) {
                $subscriber->unsubscribedAt = date('Y-m-d H:i:s');
            }

            $this->saveElement($subscriber);

            $targetLists = $subscriptions[(int)$row['id']] ?? [];
            $handles = [];
            foreach ($targetLists as $dispatchListId) {
                if (isset($listMap[$dispatchListId])) {
                    $handles[] = $listMap[$dispatchListId]['handle'];
                }
            }
            if ($handles === []) {
                $handles[] = $list->handle;
            }

            foreach (array_unique($handles) as $handle) {
                $target = $plugin->lists->getByHandle((string)$handle) ?: $list;
                $plugin->lists->addMembership(
                    $subscriber->id,
                    $target->id,
                    $status === Subscriber::STATUS_ACTIVE ? 'active' : ($status === Subscriber::STATUS_PENDING ? 'pending' : 'unsubscribed')
                );
            }
        }

        return $result;
    }

    /**
     * @return array{csv: string, path: string|null}
     */
    public function exportCsv(?string $listHandle = null, ?string $status = null, ?string $outPath = null): array
    {
        $query = Subscriber::find()->orderBy(['id' => SORT_ASC]);

        if ($listHandle) {
            $query->listHandle($listHandle);
        }
        if ($status) {
            $query->subscriberStatus($status);
        }

        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, ['email', 'firstName', 'lastName', 'status', 'confirmedAt', 'unsubscribedAt', 'source', 'dateCreated']);

        /** @var Subscriber $subscriber */
        foreach ($query->all() as $subscriber) {
            fputcsv($fh, [
                $subscriber->email,
                $subscriber->firstName,
                $subscriber->lastName,
                $subscriber->status,
                $subscriber->confirmedAt,
                $subscriber->unsubscribedAt,
                $subscriber->source,
                $subscriber->dateCreated?->format('Y-m-d H:i:s'),
            ]);
        }

        rewind($fh);
        $csv = (string)stream_get_contents($fh);
        fclose($fh);

        if ($outPath) {
            file_put_contents($outPath, $csv);
        }

        return ['csv' => $csv, 'path' => $outPath];
    }

    private function saveElement(Subscriber $subscriber): void
    {
        if (!Craft::$app->getElements()->saveElement($subscriber, true, false)) {
            $errors = json_encode($subscriber->getErrors());
            throw new RuntimeException("Could not save subscriber: {$errors}");
        }
    }

    private function rowByTokenHash(string $hash): ?array
    {
        return (new Query())
            ->select(['id', 'status', 'confirmationExpiresAt'])
            ->from(Table::SUBSCRIBERS)
            ->where(['confirmationTokenHash' => $hash])
            ->one() ?: null;
    }

    private function normalizeImportStatus(string $status): string
    {
        return match (strtolower(trim($status))) {
            'active', 'subscribed', 'confirmed' => Subscriber::STATUS_ACTIVE,
            'unsubscribed' => Subscriber::STATUS_UNSUBSCRIBED,
            'bounced' => Subscriber::STATUS_BOUNCED,
            'complained' => Subscriber::STATUS_COMPLAINED,
            default => Subscriber::STATUS_PENDING,
        };
    }

    private function looksLikeHeader(array $row): bool
    {
        $lower = array_map(fn($h) => strtolower(trim((string)$h)), $row);

        return in_array('email', $lower, true) || in_array('e-mail', $lower, true);
    }

    private function mapCsvRow(array $row, ?array $map): array
    {
        if ($map === null) {
            return [
                'email' => $row[0] ?? '',
                'firstname' => $row[1] ?? '',
                'lastname' => $row[2] ?? '',
            ];
        }

        $data = [];
        foreach ($map as $index => $name) {
            $data[$name] = $row[$index] ?? '';
        }
        if (isset($data['e-mail']) && !isset($data['email'])) {
            $data['email'] = $data['e-mail'];
        }
        if (isset($data['first_name']) && !isset($data['firstname'])) {
            $data['firstname'] = $data['first_name'];
        }
        if (isset($data['last_name']) && !isset($data['lastname'])) {
            $data['lastname'] = $data['last_name'];
        }

        return $data;
    }
}

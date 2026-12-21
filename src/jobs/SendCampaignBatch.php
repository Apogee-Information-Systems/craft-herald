<?php

namespace Apogee\Herald\jobs;

use Apogee\Herald\Plugin;
use craft\queue\BaseJob;

/**
 * Sends a batch of queued campaign recipients.
 */
class SendCampaignBatch extends BaseJob
{
    public int $campaignId = 0;
    public int $limit = 50;
    public int $delay = 0;

    public function execute($queue): void
    {
        Plugin::getInstance()->campaigns->processBatch($this->campaignId, $this->limit);
    }

    protected function defaultDescription(): ?string
    {
        return 'Sending Herald campaign #' . $this->campaignId;
    }
}

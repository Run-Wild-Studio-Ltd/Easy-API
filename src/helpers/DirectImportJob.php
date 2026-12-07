<?php

namespace runwildstudio\easyapi\helpers;

use craft\queue\BaseJob;
use runwildstudio\easyapi\EasyApi;
use runwildstudio\easyapi\services\ImportLog;
use RuntimeException;
use yii\queue\RetryableJobInterface;

class DirectImportJob extends BaseJob implements RetryableJobInterface
{
    public int $apiId;

    public function getTtr(): int
    {
        return (int)(EasyApi::$plugin->service->getConfig('queueTtr', $this->apiId) ?? 14400);
    }

    public function canRetry($attempt, $error): bool
    {
        return false;
    }

    public function execute($queue): void
    {
        $api = EasyApi::$plugin->apis->getApiById($this->apiId);
        if (!$api) {
            throw new RuntimeException("EasyApi: API #{$this->apiId} not found.");
        }
        if (!ImportLog::direct($api)) {
            throw new RuntimeException("EasyApi: API #{$this->apiId} failed; see Easy API logs.");
        }
    }
}

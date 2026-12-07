<?php

namespace runwildstudio\easyapi\console\controllers;

use Craft;
use craft\feedme\Plugin as FeedMePlugin;
use craft\feedme\services\Feeds as FeedService;
use runwildstudio\easyapi\EasyApi;
use runwildstudio\easyapi\services\ImportLog;
use craft\helpers\Console;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * @property Plugin $module
 */
class ApisController extends Controller
{
    // Properties
    // =========================================================================

    /**
     * @var int|null The total number of api items to process.
     */
    public ?int $limit = null;

    /**
     * @var int|null The number of items to skip.
     */
    public ?int $offset = null;

    /**
     * @var bool Whether to continue processing an api (and subsequent pages) if an error occurs.
     * @since 4.3.0
     */
    public bool $continueOnError = false;

    /**
     * @var bool Whether to process all apis. If this is true, the limit and offset params are ignored.
     */
    public bool $all = false;

    /**
     * @var string|null A URL to use instead of the api's stored URL.
     */
    public ?string $url = null;

    // Public Methods
    // =========================================================================

    /**
     * @inheritDoc
     */
    public function options($actionID): array
    {
        $options = parent::options($actionID);
        $options[] = 'limit';
        $options[] = 'offset';
        $options[] = 'continueOnError';
        $options[] = 'all';
        $options[] = 'url';
        return $options;
    }

    /**
     * Queues up apis to be processed.
     *
     * @param string|null $apiId A comma-separated list of api IDs to process
     * @return int
     */
    public function actionQueue(?string $apiId = null): int
    {
        $apis = EasyApi::getInstance()->getApis();
        $tally = 0;

        if ($this->all) {
            foreach ($apis->getApis() as $api) {
                $this->queueApi($api, null, null, $this->continueOnError);
                $tally++;
            }
        } elseif ($apiId) {
            $ids = explode(',', $apiId);

            foreach ($ids as $id) {
                $api = $apis->getApiById($id);

                if (!$api) {
                    $this->stderr("Invalid api ID: $id" . PHP_EOL, Console::FG_RED);
                    continue;
                }

                $this->queueApi($api, $this->limit, $this->offset, $this->continueOnError);
                $tally++;
            }
        }

        if ($tally) {
            $this->stdout(($tally === 1 ? '1 api' : "$tally apis") . ' queued up to be processed.' . PHP_EOL, Console::FG_GREEN);
        } else {
            $this->stdout('Could not determine the apis to process.' . PHP_EOL, Console::FG_GREEN);
        }

        return ExitCode::OK;
    }

    /**
     * Runs a direct (non-Feed-Me) api import in the current process.
     * Intended to be spawned in the background by web requests so the
     * import doesn't block the page.
     *
     * @param string|null $apiId The api ID to process
     * @return int
     */
    public function actionRunDirect(?string $apiId = null): int
    {
        $api = EasyApi::getInstance()->getApis()->getApiById($apiId);

        if (!$api) {
            $this->stderr("Invalid api ID: $apiId" . PHP_EOL, Console::FG_RED);
            return ExitCode::DATAERR;
        }

        $url = $this->url ?: $api->apiUrl;

        // Handler-only feeds have no field mapping, so run them through EasyAPI
        // rather than using Feed Me merely as a transport for parent requests.
        if ($api->feedId && FeedMePlugin::$plugin !== null) {
            $feed = (new FeedService())->getFeedById($api->feedId);

            if ($feed && $feed->getElement() && !empty($feed->fieldMapping)
                && (!$api->parentElementType || FeedMePlugin::$plugin->elements->getRegisteredElement($api->parentElementType) !== null)) {
                if ($this->url) {
                    $feed->feedUrl = $url;
                }

                $key = bin2hex(random_bytes(10));
                EasyApi::info("{$api->name}: Starting Feed Me-backed fetch; see Feed Me logs for import details.", [], ['key' => $key]);
                try {
                    $response = FeedMePlugin::$plugin->data->getFeedData($feed);
                } catch (\Throwable $e) {
                    EasyApi::error("{$api->name}: Feed Me-backed fetch failed: " . $e->getMessage(), [], ['key' => $key]);
                    throw $e;
                }

                if (empty($response['success'])) {
                    $this->stderr('Feed fetch failed: ' . ($response['error'] ?? 'unknown error') . PHP_EOL, Console::FG_RED);
                    return ExitCode::UNAVAILABLE;
                }

                EasyApi::info("{$api->name}: Feed Me-backed fetch finished; see Feed Me logs for import details.", [], ['key' => $key]);
                $this->stdout('Import complete.' . PHP_EOL, Console::FG_GREEN);
                return ExitCode::OK;
            }
        }

        if (!ImportLog::direct($api, $url)) {
            $this->stderr('Direct import failed; see EasyAPI logs.' . PHP_EOL, Console::FG_RED);
            return ExitCode::UNAVAILABLE;
        }

        $this->stdout('Direct import complete; see EasyAPI logs.' . PHP_EOL, Console::FG_GREEN);
        return ExitCode::OK;
    }

    /**
     * Drain the queue under a non-blocking file lock, so concurrent "Run API"
     * requests can't spawn parallel queue drains and exhaust the server.
     * If another runner holds the lock this exits immediately — the active
     * runner keeps draining, and jobs pushed meanwhile are picked up by it
     * (or by the dedicated queue listener).
     *
     * @return int
     */
    public function actionRunQueue(): int
    {
        $lockFile = Craft::getRuntimePath() . 'easyapi-queue.lock';
        $fp = fopen($lockFile, 'c');

        if ($fp === false || !flock($fp, LOCK_EX | LOCK_NB)) {
            $this->stdout('EasyApi: a queue runner is already active — skipping.' . PHP_EOL);
            return ExitCode::OK;
        }

        try {
            Craft::$app->getQueue()->run();
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }

        return ExitCode::OK;
    }

    /**
     * Push an api to the queue to be processed.
     *
     * @param      $api
     * @param null $limit
     * @param null $offset
     * @param bool $continueOnError
     */
    protected function queueApi($api, $limit = null, $offset = null, bool $continueOnError = false): void
    {
        $this->stdout('Queuing up feed ');
        $this->stdout($api->name, Console::FG_CYAN);
        $this->stdout(' ... ');

        $feedService = new FeedService();
        $feed = $feedService->getFeedById($api->feedId);

        // pushFeedImport() pre-seeds the job's batch data so Queue::push() doesn't
        // run the whole feed fetch just to build the job description
        EasyApi::getInstance()->pushFeedImport($feed, null, $continueOnError);

        $this->stdout('done' . PHP_EOL, Console::FG_GREEN);
    }
}

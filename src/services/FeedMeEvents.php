<?php

namespace runwildstudio\easyapi\services;

use ArrayAccess;
use Cake\Utility\Hash;
use Craft;
use craft\base\Component;
use craft\feedme\events\FeedDataEvent;
use craft\feedme\Plugin as FeedMePlugin;
use craft\helpers\App;
use runwildstudio\easyapi\EasyApi;
use runwildstudio\easyapi\helpers\DataHelper;
use runwildstudio\easyapi\services\EasyApiDataTypes;
use craft\helpers\DateTimeHelper;
use DateTime;
use Exception;
use GuzzleHttp\Client;

class FeedMeEvents extends Component
{
    public function getDataForFeedMe(FeedDataEvent $event) {
        $api = EasyApi::$plugin->apis->getApiByFeedId($event->feedId);
        $apiUrl = $event->url;

        if (!$api) {
            Craft::error("EasyApi: API not found for feedId={$event->feedId}", __METHOD__);
            $event->response = [
                'success' => false,
                'error' => 'API not found for feed.',
                'data' => null,
            ];
            return;
        }

        $parentElementTypeSupported = true;
        if (!empty($api->parentElementType)) {
            $parentElementTypeSupported = $this->isFeedMeSupportedElementType($api->parentElementType);
        }

        if ($event->feedId !== null && FeedMePlugin::$plugin !== null) {
            $feed = FeedMePlugin::$plugin->feeds->getFeedById($event->feedId);
            if ($feed && (!$this->isFeedMeSupportedElementType($feed->elementType) || !$parentElementTypeSupported)) {
                Craft::info(
                    "EasyApi: FeedMe destination elementType '{$feed->elementType}' or parent elementType '{$api->parentElementType}' is not supported; skipping EasyApi processing.",
                    __METHOD__
                );
                $responseData = EasyApiDataTypes::getRawData($apiUrl, $api->id);

                if (!empty($api->postImportHandler)) {
                    [$moduleKey, $method] = explode('.', $api->postImportHandler);
                    $module = Craft::$app->getModule($moduleKey);
                    if ($module && method_exists($module, $method)) {
                        $module->$method($responseData['data'] ?? null, $apiUrl, $api->id);
                    } else {
                        Craft::warning("EasyApi: Handler not callable: {$api->postImportHandler}", __METHOD__);
                    }
                }

                $event->response = $responseData;
                return;
            }
        }

        $responseData = null;

        try {
            // Handle parent elements if defined
            if ($api->parentElementType) {
                $originalUrl = $apiUrl;

                $parents = ParentElements::find($api);

                // Feed Me's setup wizard (primary element + mapping steps) fetches
                // the feed only to enumerate data structure - a small sample of
                // parents is representative, so don't loop the whole parent set
                // inside those CP requests.
                if ($this->_isFeedMeSetupRequest() && count($parents) > 5) {
                    Craft::info(
                        "EasyApi: Feed Me setup request - sampling first 5 parents only (" . count($parents) . " available).",
                        __METHOD__
                    );
                    $parents = array_slice($parents, 0, 5);
                }

                Craft::info(
                    "EasyApi: Parent fetch. type={$api->parentElementType}, parents=" . count($parents),
                    __METHOD__
                );

                // Pre-check field handle existence
                $handle = $api->parentElementIdField;
                $field = $handle ? Craft::$app->fields->getFieldByHandle($handle) : null;

                if (!$field) {
                    Craft::warning("EasyApi: parentElementIdField '{$handle}' not found as a Craft field.", __METHOD__);
                }

                // Parent mode can fire thousands of sequential requests - lift PHP limits
                App::maxPowerCaptain();

                $mergedData = [];

                foreach ($parents as $parent) {
                    try {
                        $dynamicValue = $parent->getFieldValue($api->parentElementIdField);
                    } catch (\Throwable $e) {
                        Craft::error(
                            "EasyApi: FAILED getFieldValue('{$api->parentElementIdField}') on " . get_class($parent) . " id={$parent->id}: " . $e->getMessage(),
                            __METHOD__
                        );
                        throw $e;
                    }

                    if ($dynamicValue === null || $dynamicValue === '') {
                        Craft::warning(
                            "EasyApi: Empty dynamic value for '{$api->parentElementIdField}' on " . get_class($parent) . " id={$parent->id}",
                            __METHOD__
                        );
                        continue;
                    }

                    $modifiedUrl = str_replace('{{ Id }}', (string)$dynamicValue, $originalUrl);
                    $apiData = EasyApiDataTypes::getRawData($modifiedUrl, $api->id);

                    if (!empty($api->postImportHandler)) {
                        [$moduleKey, $method] = explode('.', $api->postImportHandler);

                        $module = Craft::$app->getModule($moduleKey);
                        if ($module && method_exists($module, $method)) {
                            $module->$method($apiData['data'], $modifiedUrl, $api->id);
                            // The handler owns the import - hand Feed Me empty data so no elements are created
                            $apiData['data'] = json_encode(['value' => []]);
                        } else {
                            Craft::warning("EasyApi: Handler not callable: {$api->postImportHandler}", __METHOD__);
                        }

                        $responseData = $apiData; // last response wins
                        continue;
                    }

                    $responseData = $responseData ?? $apiData;

                    if (!empty($apiData['success'])) {
                        $decoded = json_decode($apiData['data'] ?? '', true);
                        if (is_array($decoded)) {
                            $mergedData[] = $decoded;
                        }
                    } else {
                        Craft::warning(
                            "EasyApi: parent request failed for {$api->parentElementIdField}=" . $dynamicValue . " ({$modifiedUrl}): " . ($apiData['error'] ?? 'unknown error'),
                            __METHOD__
                        );
                    }
                }

                // Merge all parent responses once, rather than re-decoding/re-encoding the
                // accumulated payload on every iteration (O(n^2) with many parents)
                if (!empty($mergedData)) {
                    $responseData['success'] = true;
                    $responseData['data'] = json_encode(array_merge_recursive(...$mergedData));
                }

                $apiUrl = $originalUrl;

                // If we got here but never set responseData (e.g. all parents had empty dynamicValue), return a clear error.
                if ($responseData === null) {
                    $event->response = [
                        'success' => false,
                        'error' => 'EasyApi: No parent requests executed (dynamic value empty for all parents).',
                        'data' => null,
                    ];
                    return;
                }

            } else {
                // No parent element, fetch directly
                $responseData = EasyApiDataTypes::getRawData($apiUrl, $api->id);

                if (!empty($api->postImportHandler)) {
                    [$moduleKey, $method] = explode('.', $api->postImportHandler);

                    $module = Craft::$app->getModule($moduleKey);
                    if ($module && method_exists($module, $method)) {
                        $module->$method($responseData['data'], $apiUrl, $api->id);
                        // The handler owns the import - hand Feed Me empty data so no elements are created
                        $responseData['data'] = json_encode(['value' => []]);
                    } else {
                        Craft::warning("EasyApi: Handler not callable: {$api->postImportHandler}", __METHOD__);
                    }
                }
            }

            // Handle success / pagination
            if (!empty($responseData['success'])) {
                $tempArray = json_decode($responseData['data'], true) ?? [];
                $this->updatePaginationNode($api, $tempArray);
                $responseData['data'] = json_encode($tempArray);
            } else {
                $responseData = [
                    'success' => false,
                    'error' => $responseData['error'] ?? 'Unknown error',
                    'data' => null,
                ];
            }

            $event->response = $responseData;

        } catch (\Throwable $e) {
            EasyApi::error('`{e} - {f}: {l}`.', [
                'e' => $e->getMessage(),
                'f' => basename($e->getFile()),
                'l' => $e->getLine()
            ]);
            Craft::$app->getErrorHandler()->logException($e);

            $event->response = [
                'success' => false,
                'error' => $e->getMessage(),
                'data' => null,
            ];
        }
    }

    public function updatePaginationNode($api, &$data) {
        if ($api) {
            if ($api->offsetField != null && $api->offsetField != "") {
                DataHelper::updateOffsetValue($api, $data);
            }
        }
    }

    public function isFeedMeSupportedElementType(?string $elementType): bool
    {
        if (!$elementType) {
            return false;
        }

        if (FeedMePlugin::$plugin === null) {
            return false;
        }

        return FeedMePlugin::$plugin->elements->getRegisteredElement($elementType) !== null;
    }

    private function _isFeedMeSetupRequest(): bool
    {
        $request = Craft::$app->getRequest();

        if ($request->getIsConsoleRequest() || !$request->getIsCpRequest()) {
            return false;
        }

        $action = Craft::$app->requestedAction;

        return $action !== null && in_array($action->uniqueId, [
            'feed-me/feeds/element-feed',
            'feed-me/feeds/map-feed',
        ], true);
    }

}

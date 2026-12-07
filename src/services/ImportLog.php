<?php

namespace runwildstudio\easyapi\services;

use Craft;
use craft\events\ElementEvent;
use craft\helpers\App;
use craft\services\Elements;
use runwildstudio\easyapi\EasyApi;
use runwildstudio\easyapi\models\ApiModel;
use RuntimeException;
use Throwable;

class ImportLog
{
    public static function direct(ApiModel $api, ?string $url = null, ?int $parentLimit = null): bool
    {
        $url ??= $api->apiUrl;
        $key = bin2hex(random_bytes(10));
        $started = microtime(true);
        $created = 0;
        $updated = 0;
        $processed = 0;
        $skipped = 0;
        $failed = 0;
        $success = false;
        $previousName = EasyApi::$apiName;
        EasyApi::$apiName = $api->name;

        $log = static function(string $message, bool $error = false) use ($key): void {
            if ($error) {
                EasyApi::error($message, [], ['key' => $key]);
            } else {
                EasyApi::info($message, [], ['key' => $key]);
            }
        };

        $onSave = static function(ElementEvent $event) use (&$created, &$updated, $log): void {
            $element = $event->element;
            // Craft may save a revision or draft alongside the canonical element.
            if ($element->getIsRevision() || $element->getIsDraft()) {
                return;
            }
            if ($event->isNew) {
                $created++;
            } else {
                $updated++;
            }
            $log(sprintf('%s %s #%s (%s).', $event->isNew ? 'Created' : 'Updated', $element::displayName(), $element->id, (string)$element));
        };

        try {
            $log("Starting direct import (API #{$api->id}).");
            Craft::$app->getElements()->on(Elements::EVENT_AFTER_SAVE_ELEMENT, $onSave);

            if ($api->parentElementType) {
                if (!$api->parentElementIdField || !str_contains((string)$url, '{{ Id }}')) {
                    throw new RuntimeException('Parent import requires a parent ID field and a {{ Id }} URL placeholder.');
                }
                $parents = ParentElements::find($api, $parentLimit);
                $log('Found ' . count($parents) . " parent elements ({$api->parentElementType}).");
                App::maxPowerCaptain();
            } else {
                $parents = [null];
            }

            $handler = null;
            if ($api->postImportHandler) {
                $parts = explode('.', $api->postImportHandler, 2);
                $module = count($parts) === 2 ? Craft::$app->getModule($parts[0]) : null;
                if (!$module || !is_callable([$module, $parts[1] ?? ''])) {
                    throw new RuntimeException("Handler not callable: {$api->postImportHandler}.");
                }
                $handler = [$module, $parts[1]];
            } else {
                $log('No post-import handler configured; data fetched only.');
            }

            foreach ($parents as $parent) {
                $requestUrl = $url;
                $label = $parent ? "Parent #{$parent->id}" : 'API';

                try {
                    if ($parent) {
                        $value = $parent->getFieldValue($api->parentElementIdField);
                        if ($value === null || $value === '') {
                            $skipped++;
                            $log("{$label}: skipped; {$api->parentElementIdField} is empty.");
                            continue;
                        }
                        if (!is_scalar($value) && !$value instanceof \Stringable) {
                            throw new RuntimeException("{$api->parentElementIdField} is not a scalar value.");
                        }
                        if ((string)$value === '') {
                            $skipped++;
                            $log("{$label}: skipped; {$api->parentElementIdField} is empty.");
                            continue;
                        }
                        $requestUrl = str_replace('{{ Id }}', rawurlencode((string)$value), $url);
                    }

                    $log("{$label}: fetching API data.");
                    $response = EasyApiDataTypes::getRawData($requestUrl, $api->id);
                    if (!is_array($response) || empty($response['success'])) {
                        $error = $response['error'] ?? 'unknown error';
                        $message = $error instanceof Throwable ? $error->getMessage() : (is_scalar($error) ? (string)$error : 'unknown error');
                        $log("{$label}: API fetch failed: {$message}", true);
                        $failed++;
                        continue;
                    }

                    $payload = $response['data'] ?? null;
                    $log("{$label}: API fetch succeeded (" . (is_string($payload) ? strlen($payload) . ' bytes' : 'non-string payload') . ').');
                    if (is_string($payload)) {
                        $decoded = json_decode($payload, true);
                        $records = is_array($decoded) ? ($decoded['value'] ?? $decoded) : null;
                        if (is_array($records) && array_is_list($records)) {
                            $log("{$label}: received " . count($records) . ' records.');
                        }
                    }

                    if ($handler) {
                        $log("{$label}: running handler {$api->postImportHandler}.");
                        if ($handler($payload, $requestUrl, $api->id) === false) {
                            $log("{$label}: handler {$api->postImportHandler} reported failure.", true);
                            $failed++;
                            continue;
                        }
                        $log("{$label}: handler {$api->postImportHandler} completed.");
                    }
                    $processed++;
                } catch (Throwable $e) {
                    $failed++;
                    $log("{$label}: failed: " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ').', true);
                    Craft::$app->getErrorHandler()->logException($e);
                }
            }

            $success = $processed > 0 && $failed === 0;
            return $success;
        } catch (Throwable $e) {
            $failed++;
            $log('Import failed: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ').', true);
            Craft::$app->getErrorHandler()->logException($e);
            return false;
        } finally {
            Craft::$app->getElements()->off(Elements::EVENT_AFTER_SAVE_ELEMENT, $onSave);
            $log(sprintf('Direct import %s in %.2fs: %d processed, %d skipped, %d failed; %d created, %d updated.', $success ? 'finished' : 'failed', microtime(true) - $started, $processed, $skipped, $failed, $created, $updated), !$success);
            EasyApi::$apiName = $previousName;
        }
    }
}

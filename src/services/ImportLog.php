<?php

namespace runwildstudio\easyapi\services;

use Craft;
use craft\events\ElementEvent;
use craft\services\Elements;
use runwildstudio\easyapi\EasyApi;
use runwildstudio\easyapi\models\ApiModel;
use Throwable;

class ImportLog
{
    public static function direct(ApiModel $api, ?string $url = null): bool
    {
        $url ??= $api->apiUrl;
        $key = bin2hex(random_bytes(10));
        $started = microtime(true);
        $created = 0;
        $updated = 0;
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
            $log('Fetching API data.');
            $response = EasyApiDataTypes::getRawData($url, $api->id);
            if (empty($response['success'])) {
                $error = $response['error'] ?? 'unknown error';
                $log('API fetch failed: ' . ($error instanceof Throwable ? $error->getMessage() : (is_scalar($error) ? (string)$error : 'unknown error')), true);
                return false;
            }

            $payload = $response['data'] ?? null;
            $log('API fetch succeeded (' . (is_string($payload) ? strlen($payload) . ' bytes' : 'non-string payload') . ').');
            if (is_string($payload)) {
                $decoded = json_decode($payload, true);
                $records = is_array($decoded) ? ($decoded['value'] ?? $decoded) : null;
                if (is_array($records) && array_is_list($records)) {
                    $log('Received ' . count($records) . ' records.');
                }
            }

            if (!$api->postImportHandler) {
                $log('No post-import handler configured; data fetched only.');
                $success = true;
                return true;
            }

            $parts = explode('.', $api->postImportHandler, 2);
            $module = count($parts) === 2 ? Craft::$app->getModule($parts[0]) : null;
            if (!$module || !is_callable([$module, $parts[1] ?? ''])) {
                $log("Handler not callable: {$api->postImportHandler}.", true);
                return false;
            }

            $log("Running handler {$api->postImportHandler}.");
            $result = $module->{$parts[1]}($payload, $url, $api->id);
            if ($result === false) {
                $log("Handler {$api->postImportHandler} reported failure.", true);
                return false;
            }
            $log("Handler {$api->postImportHandler} completed.");
            $success = true;
            return true;
        } catch (Throwable $e) {
            $log('Import failed: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ').', true);
            Craft::$app->getErrorHandler()->logException($e);
            return false;
        } finally {
            Craft::$app->getElements()->off(Elements::EVENT_AFTER_SAVE_ELEMENT, $onSave);
            $log(sprintf('Direct import %s in %.2fs: %d created, %d updated.', $success ? 'finished' : 'failed', microtime(true) - $started, $created, $updated), !$success);
            EasyApi::$apiName = $previousName;
        }
    }
}

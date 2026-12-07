<?php

namespace runwildstudio\easyapi\services;

use Craft;
use craft\commerce\elements\Product;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\elements\Tag;
use runwildstudio\easyapi\models\ApiModel;
use RuntimeException;

class ParentElements
{
    public static function find(ApiModel $api, ?int $limit = null): array
    {
        if ($limit !== null && $limit < 1) {
            throw new RuntimeException('Parent import limit must be positive.');
        }
        $type = $api->parentElementType;
        $siteId = $api->siteId ?: Craft::$app->sites->getCurrentSite()->id;

        switch ($type) {
            case Asset::class:
                $parents = Asset::find()
                    ->siteId($siteId)
                    ->assetId($api->parentElementGroup[$type] ?? null)
                    ->all();
                break;

            case Category::class:
                $parents = Category::find()
                    ->siteId($siteId)
                    ->groupId($api->parentElementGroup[$type] ?? null)
                    ->all();
                break;

            case Entry::class:
                $parents = self::findEntries($api);
                break;

            case Tag::class:
                $parents = Tag::find()
                    ->siteId($siteId)
                    ->tagId($api->parentElementGroup[$type] ?? null)
                    ->all();
                break;

            case Product::class:
                $productTypeId = $api->parentElementGroup[$type]['productType'] ?? null;
                $query = Product::find()->siteId($siteId);
                if ($productTypeId) {
                    $query->typeId($productTypeId);
                }
                $parents = $query->status(null)->all();
                break;

            case GlobalSet::class:
                $group = $api->parentElementGroup[$type] ?? null;
                $globalSetId = is_array($group) ? ($group['globalSet'] ?? null) : ($group->globalSet ?? null);
                $parents = GlobalSet::find()
                    ->siteId($siteId)
                    ->globalSetId($globalSetId)
                    ->all();
                break;

            default:
                throw new RuntimeException("Unknown parent element type: {$type}.");
        }

        if (!$parents) {
            throw new RuntimeException("EasyApi: Parent fetch returned 0 elements for {$type}. Check section/entryType + site context.");
        }

        return $limit === null ? $parents : array_slice($parents, 0, $limit);
    }

    private static function findEntries(ApiModel $api): array
    {
        $type = $api->parentElementType;
        $decodeIfJson = static function($value) {
            if (is_string($value) && $value !== '') {
                $decoded = json_decode($value, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    return $decoded;
                }
            }
            return $value;
        };

        $findGroup = static function($groups) use ($type) {
            if (!is_array($groups)) {
                return null;
            }
            if (isset($groups[$type])) {
                return $groups[$type];
            }
            $normalized = trim(str_replace('\\\\', '\\', $type));
            foreach ($groups as $key => $value) {
                if (trim(str_replace('\\\\', '\\', (string)$key)) === $normalized) {
                    return $value;
                }
            }
            return $groups['Entry'] ?? null;
        };

        $group = $findGroup($decodeIfJson($api->parentElementGroup));
        $group ??= $findGroup($decodeIfJson($api->elementGroup));
        $sectionId = is_array($group) ? ($group['section'] ?? null) : ($group->section ?? null);
        $entryTypeId = is_array($group) ? ($group['entryType'] ?? null) : ($group->entryType ?? null);
        if (!$sectionId || !$entryTypeId) {
            throw new RuntimeException('EasyApi config error: Entry parent group missing section + entryType (check EasyApi save/keys).');
        }

        if (!is_numeric($sectionId)) {
            $section = Craft::$app->entries->getSectionByHandle((string)$sectionId);
            $sectionId = $section->id ?? $sectionId;
        }

        $query = Entry::find()
            ->sectionId($sectionId)
            ->status(null)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->siteId($api->siteId ?: '*');

        $parents = (clone $query)->typeId($entryTypeId)->all();
        if (!$parents) {
            $parents = $query->all();
            if ($parents) {
                Craft::warning(
                    "EasyApi: Entry parent fetch returned 0 for sectionId={$sectionId} + typeId={$entryTypeId}; falling back to section-only parents (" . count($parents) . "). Check configured entryType for section.",
                    __METHOD__
                );
            }
        }
        return $parents;
    }
}

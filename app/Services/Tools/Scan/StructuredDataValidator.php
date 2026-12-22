<?php

declare(strict_types=1);

namespace App\Services\Tools\Scan;

/**
 * Checks schema.org items for the properties Google requires for its rich results.
 * Not a full validator: only the common rich result types are covered.
 */
final class StructuredDataValidator
{
    /**
     * Required properties per type. A list inside the list means "at least one of".
     *
     * @var array<string, list<string|list<string>>>
     */
    private const REQUIRED = [
        'Article' => ['headline', 'image', 'datePublished', 'author'],
        'NewsArticle' => ['headline', 'image', 'datePublished', 'author'],
        'BlogPosting' => ['headline', 'image', 'datePublished', 'author'],
        'Product' => ['name', ['offers', 'review', 'aggregateRating']],
        'BreadcrumbList' => ['itemListElement'],
        'FAQPage' => ['mainEntity'],
        'Organization' => ['name', 'url'],
        'LocalBusiness' => ['name', 'address'],
        'Recipe' => ['name', 'image'],
        'Event' => ['name', 'startDate', 'location'],
        'Review' => ['itemReviewed', 'reviewRating', 'author'],
        'VideoObject' => ['name', 'thumbnailUrl', 'uploadDate'],
        'JobPosting' => ['title', 'description', 'datePosted', 'hiringOrganization'],
        'SoftwareApplication' => ['name', ['offers', 'aggregateRating', 'review']],
    ];

    /**
     * Problems for a decoded JSON-LD payload (handles @graph and lists).
     *
     * @return list<string>
     */
    public function validateJsonLd(mixed $decoded): array
    {
        if (! is_array($decoded)) {
            return [];
        }

        $items = $decoded['@graph'] ?? $decoded;

        if (! is_array($items)) {
            return [];
        }

        if (! array_is_list($items)) {
            $items = [$items];
        }

        $problems = [];

        foreach ($items as $item) {
            if (is_array($item)) {
                $problems = array_merge($problems, $this->validateItem($item['@type'] ?? null, array_keys($item)));
            }
        }

        return $problems;
    }

    /**
     * Problems for a microdata item, given its itemtype URL and property names.
     *
     * @param  list<string>  $properties
     * @return list<string>
     */
    public function validateMicrodata(string $itemType, array $properties): array
    {
        return $this->validateItem(basename(mb_rtrim($itemType, '/')), $properties);
    }

    /**
     * @param  list<int|string>  $properties
     * @return list<string>
     */
    private function validateItem(mixed $types, array $properties): array
    {
        $problems = [];

        foreach (array_filter((array) $types, is_string(...)) as $type) {
            $type = basename(mb_rtrim($type, '/'));

            foreach (self::REQUIRED[$type] ?? [] as $required) {
                $options = (array) $required;

                if (array_intersect($options, $properties) === []) {
                    $problems[] = $type . ': missing ' . implode(' or ', $options);
                }
            }
        }

        return $problems;
    }
}

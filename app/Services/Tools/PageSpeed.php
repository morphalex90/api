<?php

declare(strict_types=1);

namespace App\Services\Tools;

use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;

/**
 * Google PageSpeed Insights: real-user Core Web Vitals (Chrome UX Report) and a
 * Lighthouse lab test, for mobile. Works without an API key, with a low daily quota.
 */
final class PageSpeed
{
    public const ENDPOINT = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

    public const TIMEOUT_SECONDS = 75;

    private const FIELD_METRICS = [
        'LARGEST_CONTENTFUL_PAINT_MS' => 'Largest Contentful Paint',
        'INTERACTION_TO_NEXT_PAINT' => 'Interaction to Next Paint',
        'CUMULATIVE_LAYOUT_SHIFT_SCORE' => 'Cumulative Layout Shift',
    ];

    private const LAB_AUDITS = [
        'first-contentful-paint' => 'First Contentful Paint',
        'largest-contentful-paint' => 'Largest Contentful Paint',
        'total-blocking-time' => 'Total Blocking Time',
        'cumulative-layout-shift' => 'Cumulative Layout Shift',
        'speed-index' => 'Speed Index',
    ];

    /**
     * @return array<string, mixed>|null null when the test could not be run
     */
    public function run(string $url): ?array
    {
        $key = config('services.pagespeed.key');

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)->get(self::ENDPOINT, array_filter([
                'url' => $url,
                'strategy' => 'mobile',
                'category' => 'performance',
                'key' => is_string($key) && $key !== '' ? $key : null,
            ]));
        } catch (HttpClientException) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $field = [];
        foreach (self::FIELD_METRICS as $id => $label) {
            $metric = $response->json("loadingExperience.metrics.{$id}");

            if (is_array($metric) && isset($metric['percentile'])) {
                $value = (int) $metric['percentile'];
                $field[] = [
                    'label' => $label,
                    // CLS is reported multiplied by 100.
                    'value' => match ($id) {
                        'CUMULATIVE_LAYOUT_SHIFT_SCORE' => number_format($value / 100, 2),
                        default => number_format($value / 1000, 1) . ' s',
                    },
                    'rating' => $this->rating((string) ($metric['category'] ?? '')),
                ];
            }
        }

        $lab = [];
        foreach (self::LAB_AUDITS as $id => $label) {
            $audit = $response->json("lighthouseResult.audits.{$id}");

            if (is_array($audit)) {
                $lab[] = [
                    'label' => $label,
                    'value' => (string) ($audit['displayValue'] ?? ''),
                    'rating' => $this->scoreRating(is_numeric($audit['score'] ?? null) ? (float) $audit['score'] : null),
                ];
            }
        }

        $score = $response->json('lighthouseResult.categories.performance.score');

        return [
            'strategy' => 'mobile',
            'tested_at' => now()->toIso8601String(),
            'score' => is_numeric($score) ? (int) round((float) $score * 100) : null,
            'field' => $field,
            'lab' => $lab,
        ];
    }

    private function rating(string $category): string
    {
        return match ($category) {
            'FAST' => 'good',
            'AVERAGE' => 'needs_improvement',
            'SLOW' => 'poor',
            default => '',
        };
    }

    private function scoreRating(?float $score): string
    {
        return match (true) {
            $score === null => '',
            $score >= 0.9 => 'good',
            $score >= 0.5 => 'needs_improvement',
            default => 'poor',
        };
    }
}

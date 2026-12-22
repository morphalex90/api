<?php

declare(strict_types=1);

namespace App\Services\Tools\Scan;

/**
 * Minimal robots.txt parser following Google's rules: the most specific user-agent
 * group applies (falling back to "*"), and within it the longest matching rule wins,
 * with Allow winning ties. Supports the "*" and "$" wildcards.
 */
final class RobotsTxt
{
    /**
     * @param  list<array{agents: list<string>, rules: list<array{allow: bool, path: string}>}>  $groups
     * @param  list<string>  $sitemaps
     */
    private function __construct(
        private readonly array $groups,
        public readonly array $sitemaps,
    ) {}

    public static function parse(string $content): self
    {
        $groups = [];
        $sitemaps = [];
        $current = null;
        $lastWasAgent = false;

        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            $line = mb_trim((string) preg_replace('/#.*$/', '', $line));

            if (! str_contains($line, ':')) {
                continue;
            }

            [$field, $value] = array_map(mb_trim(...), explode(':', $line, 2));
            $field = mb_strtolower($field);

            if ($field === 'sitemap') {
                if ($value !== '') {
                    $sitemaps[] = $value;
                }

                continue;
            }

            if ($field === 'user-agent') {
                // Consecutive user-agent lines share one group.
                if ($current === null || ! $lastWasAgent) {
                    $groups[] = ['agents' => [], 'rules' => []];
                    $current = array_key_last($groups);
                }

                $groups[$current]['agents'][] = mb_strtolower($value);
                $lastWasAgent = true;

                continue;
            }

            $lastWasAgent = false;

            if ($current !== null && ($field === 'allow' || $field === 'disallow') && $value !== '') {
                $groups[$current]['rules'][] = ['allow' => $field === 'allow', 'path' => $value];
            }
        }

        return new self(array_values($groups), $sitemaps);
    }

    /**
     * Whether a crawler (e.g. "googlebot") may fetch the path (path + query of a URL).
     */
    public function isAllowed(string $crawler, string $path): bool
    {
        $rules = $this->rulesFor(mb_strtolower($crawler));
        $best = null;

        foreach ($rules as $rule) {
            if (! $this->matches($rule['path'], $path)) {
                continue;
            }

            $length = mb_strlen($rule['path']);

            if ($best === null || $length > $best['length'] || ($length === $best['length'] && $rule['allow'])) {
                $best = ['length' => $length, 'allow' => $rule['allow']];
            }
        }

        return $best === null || $best['allow'];
    }

    /**
     * @return list<array{allow: bool, path: string}>
     */
    private function rulesFor(string $crawler): array
    {
        $specific = [];
        $wildcard = [];
        $matchedLength = 0;

        foreach ($this->groups as $group) {
            foreach ($group['agents'] as $agent) {
                if ($agent === '*') {
                    $wildcard = array_merge($wildcard, $group['rules']);
                } elseif (str_starts_with($crawler, $agent) && mb_strlen($agent) >= $matchedLength) {
                    $specific = mb_strlen($agent) > $matchedLength ? $group['rules'] : array_merge($specific, $group['rules']);
                    $matchedLength = mb_strlen($agent);
                }
            }
        }

        return $matchedLength > 0 ? $specific : $wildcard;
    }

    private function matches(string $pattern, string $path): bool
    {
        $anchored = str_ends_with($pattern, '$');
        $pattern = $anchored ? mb_substr($pattern, 0, -1) : $pattern;
        $regex = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . ($anchored ? '$' : '') . '#';

        return preg_match($regex, $path) === 1;
    }
}

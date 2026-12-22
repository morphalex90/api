<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tools\StoreScanRequest;
use App\Models\Tools\Scan;
use App\Services\Tools\PageFetcher;
use App\Services\Tools\PageSpeed;
use App\Services\Tools\ScanRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * SEO scanner. All checks run once, when the scan is created, and the results are
 * stored: viewing a scan never contacts the scanned site again.
 */
final class ScanController extends Controller
{
    /** Page, robots.txt, sitemap and image checks run one after another. */
    private const MAX_EXECUTION_SECONDS = 90;

    public function __construct(private readonly ScanRunner $runner) {}

    /**
     * Run the scan and store its results. Credentials are used for the requests only, never stored.
     */
    public function store(StoreScanRequest $request): JsonResponse
    {
        set_time_limit(self::MAX_EXECUTION_SECONDS);

        $url = $request->string('url')->toString();
        $userAgent = $request->userAgent();
        $results = $this->runner->run($url, $request->basicAuth(), $userAgent);

        if ($results === null) {
            return response()->json(['message' => 'Page is not reachable'], 404);
        }

        $scan = Scan::create([
            'uuid' => (string) Str::uuid(),
            'url' => $url,
            'user_agent' => $userAgent,
            'ip_address' => $request->ip(),
            'results' => $results,
        ]);

        return response()->json(['uuid' => $scan->uuid]);
    }

    /**
     * The scan with all its results.
     */
    public function show(string $scan_uuid): JsonResponse
    {
        $scan = Scan::where('uuid', $scan_uuid)->first();

        if ($scan === null) {
            return response()->json(['message' => 'Scan not found'], 404);
        }

        // Scans created before results were stored (or stored in an older format):
        // scan once more and keep the results.
        if ($scan->results === null || ! isset($scan->results['checks'])) {
            set_time_limit(self::MAX_EXECUTION_SECONDS);

            $userAgent = array_key_exists($scan->user_agent, PageFetcher::USER_AGENTS) ? $scan->user_agent : 'default';
            $results = $this->runner->run($scan->url, null, $userAgent);

            if ($results !== null) {
                $scan->update(['results' => $results]);
            }
        }

        return $this->scanResponse($scan);
    }

    /**
     * Run Google PageSpeed Insights once for the scanned page and store the result.
     */
    public function pageSpeed(string $scan_uuid, PageSpeed $pageSpeed): JsonResponse
    {
        $scan = Scan::where('uuid', $scan_uuid)->first();

        if ($scan === null || $scan->results === null) {
            return response()->json(['message' => 'Scan not found'], 404);
        }

        if (! isset($scan->results['pagespeed'])) {
            set_time_limit(self::MAX_EXECUTION_SECONDS);

            $page = $scan->results['page'] ?? null;
            $url = is_array($page) && is_string($page['url'] ?? null) ? $page['url'] : $scan->url;
            $result = $pageSpeed->run($url);

            if ($result === null) {
                return response()->json(['message' => 'The speed test could not be run. Please try again later.'], 502);
            }

            $scan->update(['results' => [...$scan->results, 'pagespeed' => $result]]);
        }

        return $this->scanResponse($scan);
    }

    private function scanResponse(Scan $scan): JsonResponse
    {
        return response()->json([
            'scan' => [
                'url' => $scan->url,
                'user_agent' => $scan->user_agent,
                'created_at' => $scan->created_at,
            ],
            'results' => $scan->results,
        ]);
    }
}

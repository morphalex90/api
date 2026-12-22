<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tools\StoreScanRequest;
use App\Models\Tools\Scan;
use App\Services\Tools\PageFetcher;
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

        // Scans created before results were stored: scan once more and keep the results.
        if ($scan->results === null) {
            set_time_limit(self::MAX_EXECUTION_SECONDS);

            $userAgent = array_key_exists($scan->user_agent, PageFetcher::USER_AGENTS) ? $scan->user_agent : 'default';
            $results = $this->runner->run($scan->url, null, $userAgent);

            if ($results !== null) {
                $scan->update(['results' => $results]);
            }
        }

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

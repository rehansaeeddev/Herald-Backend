<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Serves the HTML shell Shopify admin loads inside its iframe. The React frontend
 * lives in the separate Herald repo; its Vite build is copied into public/frontend
 * (build output, gitignored — never source here). This controller reads that
 * build's own manifest and injects its entry chunk. Stateless: no shop data, the
 * page fetches that from /api/herald/*.
 */
class EmbeddedAppController extends Controller
{
    /** The frontend's Vite entry — must match the Herald repo's build input. */
    private const ENTRY = 'app/main.tsx';

    /**
     * Public URL prefix the build is served from — a static path, never /app.
     * Matches the default build directory (public/frontend); if you move the
     * build via herald.frontend_path, keep the static-serving path in step.
     */
    private const ASSET_BASE = '/frontend/';

    public function __invoke(): Response
    {
        $chunk = $this->manifestEntry();

        if ($chunk === null) {
            return $this->buildUnavailable();
        }

        return response()
            ->view('embedded', [
                'apiKey' => (string) config('shopify.api_key'),
                'js' => self::ASSET_BASE.$chunk['file'],
                'css' => array_map(fn (string $href): string => self::ASSET_BASE.$href, $chunk['css'] ?? []),
                // Two repos → support always asks "which pair is live?".
                'frontendSha' => $this->frontendSha(),
                'backendSha' => $this->backendSha(),
            ])
            // The shell HTML must never be cached: a new frontend build changes
            // the hashed asset names, and stale script tags would 404. The assets
            // themselves are content-hashed, so they cache forever.
            ->header('Cache-Control', 'no-store');
    }

    /** Absolute path to a file inside the frontend build directory. */
    private function buildFile(string $name): string
    {
        $dir = (string) config('herald.frontend_path', public_path('frontend'));

        return rtrim($dir, '/').'/'.$name;
    }

    /** The manifest entry chunk (file + css), or null when the build is absent. */
    private function manifestEntry(): ?array
    {
        $path = $this->buildFile('manifest.json');
        if (! is_file($path)) {
            return null;
        }

        $manifest = json_decode((string) file_get_contents($path), true);

        return is_array($manifest) && isset($manifest[self::ENTRY]) ? $manifest[self::ENTRY] : null;
    }

    private function buildUnavailable(): Response
    {
        Log::error('Embedded shell: frontend build missing.', [
            'manifest' => $this->buildFile('manifest.json'),
        ]);

        // A merchant must never be told to run npm; that message is for local dev.
        $message = app()->isProduction()
            ? 'This app is temporarily unavailable, please try again shortly.'
            : 'Frontend build not found — run npm run build in the Herald repo.';

        return response()
            ->view('embedded-unavailable', ['message' => $message], 503)
            ->header('Cache-Control', 'no-store');
    }

    private function frontendSha(): string
    {
        $path = $this->buildFile('build-info.json');
        if (! is_file($path)) {
            return 'unknown';
        }

        $info = json_decode((string) file_get_contents($path), true);

        return is_array($info) ? substr((string) ($info['sha'] ?? 'unknown'), 0, 12) : 'unknown';
    }

    /** This backend's own commit — from APP_COMMIT (deploy), else the local .git. */
    private function backendSha(): string
    {
        if (($sha = (string) config('app.commit', '')) !== '') {
            return substr($sha, 0, 12);
        }

        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $cached = 'unknown';
        $head = trim((string) @file_get_contents(base_path('.git/HEAD')));
        if (str_starts_with($head, 'ref: ')) {
            $head = trim((string) @file_get_contents(base_path('.git/'.trim(substr($head, 5)))));
        }
        if ($head !== '') {
            $cached = substr($head, 0, 12);
        }

        return $cached;
    }
}

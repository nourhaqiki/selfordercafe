<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class DetectBotTraffic
{
    private const BOT_SIGNATURES = [
        'curl/', 'wget/', 'python-requests', 'python-urllib', 'scrapy',
        'go-http-client', 'java/', 'postmanruntime', 'libwww-perl',
        'headlesschrome', 'phantomjs', 'selenium', 'puppeteer',
        'playwright', 'crawler', 'spider', 'bot/', 'slurp',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $ua = strtolower(trim((string) $request->userAgent()));
        if ($ua === '' || $this->isBotUserAgent($ua)) {
            return $this->reject($request, 'bot_user_agent');
        }

        // Honeypot field must always remain empty
        if ($request->filled('_hp_contact')) {
            return $this->reject($request, 'honeypot_triggered');
        }

        // Strong signed challenge + human interaction + timing check on order submission
        if ($request->routeIs('customer.storeOrder')) {
            $idempotencyKey = (string) $request->input('_idempotency_key', '');
            $isIdempotentRetry = $idempotencyKey !== ''
                && \App\Models\Order::where('idempotency_key', $idempotencyKey)->exists();

            if (!$isIdempotentRetry) {
                $challenge = $request->session()->get('_tx_challenge');
                if (!is_array($challenge) || empty($challenge['nonce']) || empty($challenge['ts'])) {
                    return $this->reject($request, 'missing_tx_challenge');
                }

                $expectedSig = hash_hmac(
                    'sha256',
                    $challenge['nonce'],
                    (string) config('app.key')
                );
                $providedSig = (string) $request->input('_tx_sig', '');
                if ($providedSig === '' || !hash_equals($expectedSig, $providedSig)) {
                    return $this->reject($request, 'invalid_tx_signature');
                }

                $expectedHuman = hash_hmac('sha256', 'human|' . $expectedSig, (string) config('app.key'));
                $providedHuman = (string) $request->input('_tx_human', '');
                if ($providedHuman === '' || !hash_equals($expectedHuman, $providedHuman)) {
                    return $this->reject($request, 'missing_human_proof');
                }

                $elapsedMs = now()->getTimestampMs() - (int) $challenge['ts'];
                if ($elapsedMs < 1000) {
                    return $this->reject($request, 'subhuman_submit_speed');
                }
            }
        }

        return $next($request);
    }

    private function isBotUserAgent(string $ua): bool
    {
        foreach (self::BOT_SIGNATURES as $sig) {
            if (str_contains($ua, $sig)) {
                return true;
            }
        }
        return false;
    }

    private function reject(Request $request, string $reason): Response
    {
        Log::warning('Blocked suspected bot/spam transaction', [
            'reason' => $reason,
            'ip' => $request->ip(),
            'route' => $request->route()?->getName(),
            'ua' => substr((string) $request->userAgent(), 0, 120),
        ]);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Permintaan ditolak oleh sistem keamanan.'], 403);
        }

        abort(403, 'Akses ditolak: aktivitas otomatis atau tidak valid terdeteksi.');
    }
}

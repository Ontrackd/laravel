<?php

namespace Ontrackd\Feedback\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Ontrackd\Feedback\Sidecar;

/**
 * `/__feedback/*` and `/__fb/*`, passed to the sidecar: the widget's own files and its API, on this
 * app's origin, as a Vite dev server serves them, with the same guards. Local development only.
 */
final class SidecarProxy
{
    public function __invoke(Request $request)
    {
        $port = Sidecar::port();
        if ($port === null) {
            return response(
                "The ontrackd sidecar is not running for this project.\n"
                . "Start your Vite dev server (npm run dev) with ontrackd() in vite.config.js: it starts the sidecar.\n",
                502,
                ['content-type' => 'text/plain; charset=utf-8'],
            );
        }

        $path = ltrim($request->path(), '/');
        $headers = array_filter([
            'content-type' => $request->header('content-type'),
            'accept' => $request->header('accept'),
        ]);
        // The sidecar resolves dot segments and treats a backslash as a slash, and Laravel matches
        // routes on the decoded path: judge every proxied path in both spellings, before any gate.
        $decoded = strtolower(rawurldecode($path));
        // The HTTP client expands URI templates in the URL it sends (a literal {x} is deleted), so a
        // brace or a control character would make the sent path differ from the checked one: refused.
        foreach ([strtolower($path), $decoded] as $spelling) {
            if (preg_match('/[{}\x00-\x1f\x7f]|%7b|%7d/', $spelling)) {
                return response("Feedback request refused\n", 403, ['content-type' => 'text/plain; charset=utf-8', 'cache-control' => 'no-store']);
            }
        }
        foreach ([strtolower($path), $decoded] as $spelling) {
            if (str_contains($spelling, '\\') || str_contains($spelling, '%5c') || preg_match('#(^|/)\.\.?(/|$)#', $spelling)) {
                return response("Feedback request refused\n", 403, ['content-type' => 'text/plain; charset=utf-8', 'cache-control' => 'no-store']);
            }
        }
        if ($decoded === '__fb' || str_starts_with($decoded, '__fb/')) {
            $refusal = self::guard($request, $decoded, $port, $headers);
            if ($refusal !== null) return response($refusal, 403, ['content-type' => 'text/plain; charset=utf-8', 'cache-control' => 'no-store']);
        }

        $target = "http://127.0.0.1:$port/" . $path;
        if ($request->getQueryString()) $target .= '?' . $request->getQueryString();

        $forwarded = Http::withHeaders($headers)->withOptions(['allow_redirects' => false])->withBody($request->getContent(), $request->header('content-type') ?? 'application/octet-stream')
            ->send($request->method(), $target);

        $passed = ['content-type' => $forwarded->header('content-type'), 'cache-control' => $forwarded->header('cache-control') ?: 'no-store'];
        foreach (self::PASSED_HEADERS as $name) $passed[$name] = $forwarded->header($name);
        return response($forwarded->body(), $forwarded->status(), array_filter($passed));
    }

    /**
     * What the sidecar says about a response that must reach the browser as it said it: a file is
     * served private, inert and (a document) as a download.
     */
    private const PASSED_HEADERS = ['content-disposition', 'x-content-type-options', 'content-security-policy', 'cross-origin-resource-policy'];

    /**
     * Top-level names public DNS never delegates. The machine's resolver can still answer for them (rogue
     * Wi-Fi, a corporate `.internal` zone, a router under `.home.arpa`), so one counts for the connect routes
     * and the encrypted mode only as the APP_URL host. `.local` (mDNS) and every public TLD never do.
     */
    private const RESERVED_LOCAL_SUFFIXES = ['.test', '.internal', '.home.arpa'];

    /** What a refused connect request is told: how to connect anyway. Never the Host it was sent. */
    private const CONNECT_REFUSAL = "Connect from the app on this computer at http://localhost, or add ONTRACKD_SECRET to your env file by hand.\n";

    /**
     * The checks the package's dev middleware makes, or why the request is refused.
     *
     * Refuses other sites and DNS-rebinding Hosts, and in remote (encrypted) mode attaches the
     * sidecar's per-listener bearer only for the developer's own browser: a loopback connection
     * naming a loopback Host, same-origin. Everyone else gets health and nothing more.
     */
    private static function guard(Request $request, string $path, int $port, array &$headers): ?string
    {
        // No preflight is ever granted: the widget only makes same-origin requests.
        if ($request->isMethod('OPTIONS')) return "Feedback API preflight refused\n";
        $host = strtolower((string) $request->headers->get('host'));
        $hostname = preg_replace('/:\d+$/', '', $host);
        $origin = $request->headers->get('origin');
        $site = $request->headers->get('sec-fetch-site');
        // This machine's own names: loopback, *.localhost, and the app's configured host (Herd and
        // Valet serve apps at http://<app>.test and set APP_URL to it). A DNS-rebinding page
        // arrives under some other name, which is refused like any other.
        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $localName = in_array($hostname, ['localhost', '127.0.0.1', '[::1]'], true)
            || str_ends_with($hostname, '.localhost') || ($appHost !== '' && $hostname === $appHost);
        if (!$localName && !filter_var($hostname, FILTER_VALIDATE_IP) && !str_starts_with($hostname, '[')) {
            return "Feedback requests need this app's host, a loopback or an IP Host\n";
        }
        $sameOrigin = is_string($origin) && strtolower((string) preg_replace('#^https?://#i', '', $origin)) === $host;
        if ($site === 'cross-site' || ($origin !== null && !$sameOrigin)) return "Cross-origin feedback request refused\n";

        // The developer's own names: loopback and *.localhost, or the APP_URL host under a reserved local
        // TLD (Herd and Valet serve http://<app>.test). Any other APP_URL host widens only the Host check.
        $developerName = in_array($hostname, ['localhost', '127.0.0.1', '[::1]'], true) || str_ends_with($hostname, '.localhost');
        foreach (self::RESERVED_LOCAL_SUFFIXES as $suffix) {
            if ($appHost !== '' && $hostname === $appHost && strlen($hostname) > strlen($suffix) && str_ends_with($hostname, $suffix)) $developerName = true;
        }

        // The connect routes hand out a project secret and write .env: the developer's own browser only,
        // with or without remote mode (the sidecar sees every request from here as loopback).
        if (str_starts_with($path, '__fb/connect') && !self::developer($request, $developerName, $site)) {
            return self::CONNECT_REFUSAL;
        }
        // The sidecar wants a capability on the connect routes, and serves agents' fixes and team-only
        // notes only with it (the fix check): attached on every request from the developer's own
        // browser, never for anyone else. No client header is ever forwarded (only content-type and
        // accept are), so a forged copy cannot arrive, and the token is never written to a response or a log.
        if (self::developer($request, $developerName, $site)) {
            $capability = base_path(".feedback/private/connect-$port.json");
            $saved = is_file($capability) ? json_decode((string) @file_get_contents($capability), true) : null;
            if (is_array($saved) && ($saved['port'] ?? null) === $port && is_string($saved['token'] ?? null) && preg_match('/^[a-f0-9]{64}$/', $saved['token'])) {
                $headers['x-feedback-connect'] = $saved['token'];
            }
        }

        $access = base_path(".feedback/sidecar-access-$port.json");
        if (!is_file($access)) return null;
        $developer = self::developer($request, $developerName, $site);
        if (!$developer) return $path === '__fb/health' ? null : "Encrypted feedback is only available from the developer's own browser on this machine\n";
        $saved = json_decode((string) @file_get_contents($access), true);
        if (is_array($saved) && ($saved['port'] ?? null) === $port && is_string($saved['token'] ?? null) && preg_match('/^[a-f0-9]{64}$/', $saved['token'])) {
            $headers['authorization'] = 'Bearer ' . $saved['token'];
        }
        return null;
    }

    /**
     * The developer: a loopback connection under a loopback name or a reserved local APP_URL host, not relayed by a tunnel or proxy
     * that names another client. Under Sail/Docker the connection is the container gateway,
     * so remote mode does not recognise the developer there (local-only mode is unaffected).
     * Every client-address header is judged by its value, as in requestGuards.ts: a local TLS
     * proxy (nginx: X-Real-IP and X-Forwarded-For) names loopback; another address, `unknown`,
     * an empty value or a Forwarded element without for= is relayed.
     */
    private static function developer(Request $request, bool $developerName, ?string $site): bool
    {
        $relayed = false;
        foreach (['x-forwarded-for', 'x-real-ip', 'cf-connecting-ip', 'true-client-ip', 'x-client-ip', 'fly-client-ip', 'forwarded', 'x-feedback-tunnel'] as $name) {
            foreach ($request->headers->all($name) as $value) {
                foreach (explode(',', (string) $value) as $element) {
                    $addresses = [$element];
                    if ($name === 'forwarded') {
                        $addresses = [];
                        foreach (explode(';', $element) as $pair) {
                            $pair = trim($pair);
                            if (stripos($pair, 'for=') === 0) $addresses[] = substr($pair, 4);
                        }
                        if ($addresses === []) $addresses = [''];
                    }
                    foreach ($addresses as $address) {
                        if (!self::loopbackAddress($address)) $relayed = true;
                    }
                }
            }
        }
        return $developerName && !$relayed
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true)
            && ($site === null || $site === 'same-origin' || $site === 'none');
    }

    /** One client address as a header carries it (quotes, brackets and a port removed), on loopback. */
    private static function loopbackAddress(string $value): bool
    {
        $address = trim($value);
        // Only a matching pair of quotes is removed, as in requestGuards.ts.
        if (preg_match('/^"(.*)"$/', $address, $match)) $address = trim($match[1]);
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $address, $match)) $address = $match[1];
        elseif (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $address, $match)) $address = $match[1];
        if (str_starts_with($address, '::ffff:')) $address = substr($address, 7);
        return $address === '::1' || (bool) preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $address);
    }
}

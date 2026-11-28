<?php

/**
 * A fake wire under the module's two HTTP clients, for tests/run.php.
 *
 * Both clients call curl unqualified from inside AssuredMails\Whmcs, and PHP
 * looks for a function in the calling namespace before the global one — so
 * these stand in for curl in the module's code and nowhere else, with no
 * change to the module. Loaded before anything is sent: PHP remembers which
 * function a call reached the first time it ran.
 *
 * Nothing reaches a network. A request no route answers fails the way an
 * unreachable host does, so a test that forgets a route fails loudly rather
 * than passing on a made-up answer.
 */

declare(strict_types=1);

namespace AssuredMails\Whmcs;

final class Wire
{
    /** @var list<array{0: string, 1: string, 2: \Closure}> */
    private static array $routes = [];

    /**
     * Every request sent, and every localAPI call made, in the order they
     * happened — so a test can tell what came before what.
     *
     * @var list<array<string, mixed>>
     */
    public static array $sent = [];

    /** @var list<array{action: string, request: mixed, response: mixed, replace: array}> what reached WHMCS's module log, and what it was told to scrub */
    public static array $log = [];

    /** What localAPI answers. */
    public static array $whmcs = ['result' => 'success'];

    /** Whatever the scripted servers keep between requests, such as their accounts. */
    public static array $state = [];

    public static function reset(): void
    {
        self::$routes = [];
        self::$sent = [];
        self::$log = [];
        self::$whmcs = ['result' => 'success'];
        self::$state = [];
    }

    /**
     * Answer METHOD PATH. The newest route for a request wins, so a test can
     * replace one a helper set up.
     *
     * An answer is [status, body] — an array body goes out as JSON — or a
     * string, which fails as a lost connection with that text. A closure is
     * given the request and returns either.
     */
    public static function on(string $method, string $path, \Closure|array|string $answer): void
    {
        array_unshift(self::$routes, [$method, $path, $answer instanceof \Closure ? $answer : static fn () => $answer]);
    }

    /**
     * What was sent to METHOD PATH, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function requests(string $method, string $path): array
    {
        return array_values(array_filter(
            self::$sent,
            static fn (array $r) => $r['method'] === $method && $r['path'] === $path,
        ));
    }

    /** @internal for the curl stand-ins below */
    public static function exchange(\stdClass $handle): void
    {
        $o = $handle->options;
        $parts = parse_url($handle->url);
        parse_str($parts['query'] ?? '', $query);

        $raw = $o[CURLOPT_POSTFIELDS] ?? null;
        $body = [];

        if (is_string($raw)) {
            if (in_array('Content-Type: application/json', $o[CURLOPT_HTTPHEADER] ?? [], true)) {
                $body = json_decode($raw, true) ?? [];
            } else {
                parse_str($raw, $body);
            }
        }

        $request = [
            'method' => $o[CURLOPT_CUSTOMREQUEST] ?? 'GET',
            // In full, so a test can see the scheme and the port.
            'url' => $handle->url,
            'host' => $parts['host'] ?? '',
            'path' => $parts['path'] ?? '/',
            'query' => $query,
            'body' => $body,
            // Who the request signed in as; never the password.
            'as' => explode(':', (string) ($o[CURLOPT_USERPWD] ?? ''), 2)[0],
            'cainfo' => $o[CURLOPT_CAINFO] ?? null,
            // How long the client would have waited for an answer.
            'timeout' => $o[CURLOPT_TIMEOUT] ?? null,
            // As sent, so a signature can be checked over the exact bytes.
            'headers' => $o[CURLOPT_HTTPHEADER] ?? [],
            'raw' => $raw,
        ];

        self::$sent[] = $request;

        $reply = 'Could not resolve host: '.$request['host'];

        foreach (self::$routes as [$method, $path, $answer]) {
            if ($method === $request['method'] && $path === $request['path']) {
                $reply = $answer($request);

                break;
            }
        }

        if (is_string($reply)) {
            $handle->error = $reply;

            return;
        }

        [$handle->status, $out] = $reply;
        $handle->response = is_array($out) ? json_encode($out, JSON_THROW_ON_ERROR) : (string) $out;
    }
}

function curl_init(string $url): \stdClass
{
    $handle = new \stdClass();
    $handle->url = $url;
    $handle->options = [];
    $handle->status = 0;
    $handle->response = false;
    $handle->error = '';

    return $handle;
}

function curl_setopt_array(\stdClass $handle, array $options): bool
{
    $handle->options = $options + $handle->options;

    return true;
}

function curl_exec(\stdClass $handle): string|false
{
    Wire::exchange($handle);

    return $handle->error !== '' ? false : $handle->response;
}

function curl_getinfo(\stdClass $handle, int $option): int
{
    return $option === CURLINFO_HTTP_CODE ? $handle->status : 0;
}

function curl_error(\stdClass $handle): string
{
    return $handle->error;
}

function curl_close(\stdClass $handle): void
{
}

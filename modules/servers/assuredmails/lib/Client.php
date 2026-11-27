<?php

declare(strict_types=1);

namespace AssuredMails\Whmcs;

/**
 * The AssuredMails API, as WHMCS sees it.
 *
 * Two uses. A reseller's server entry holds an API key, and a key belongs to
 * exactly one reseller on one mail server — so nothing here needs to know
 * which node it is talking to; the key decides. In direct mode the server
 * entry holds the mail server's ADMIN login instead, which must never be sent
 * here: that mode uses forHandoff(), which carries no key at all and reaches
 * only the endpoints that take a customer's own sign-in key as proof.
 *
 * Those endpoints also need to know the request is from this WHMCS, because a
 * customer's password opens the same check a sign-in key does. So every POST
 * forHandoff() sends is signed with ASSUREDMAILS_HANDOFF_SECRET, defined in
 * WHMCS's configuration.php with the same value as the API's
 * MAILBOX_HANDOFF_SECRET.
 *
 * Always HTTPS, always verified. The key can create, change and delete every
 * account its reseller owns, so it is never sent anywhere a proxy could read
 * it, and there is deliberately no switch to turn verification off: a switch
 * like that gets flipped while debugging and left flipped in production. For
 * an API behind a private CA, define ASSUREDMAILS_CA_BUNDLE in WHMCS's
 * configuration.php with the path to the CA certificate instead. It is for
 * the API only; a mail server in direct mode has ASSUREDMAILS_DA_CA_BUNDLE.
 */
final class Client
{
    private const PREFIX = '/email-hosting';

    private function __construct(
        private readonly string $base,
        private readonly string $apiKey,
        private readonly ?string $caBundle,
        private readonly int $timeout = 90,
        // Null for a reseller's client, which never signs. The handoff
        // client's secret otherwise, empty when it is not defined.
        private readonly ?string $handoffSecret = null,
    ) {
    }

    /**
     * Build a client from the parameters WHMCS hands every module function.
     *
     * The server's Hostname is where the API lives; its Password is the API
     * key. Username and Access Hash are not used — the key alone identifies
     * the reseller and the mail server.
     */
    public static function fromParams(array $params): self
    {
        $host = trim((string) ($params['serverhostname'] ?? ''));
        if ($host === '') {
            $host = trim((string) ($params['serverip'] ?? ''));
        }

        $host = self::bare($host);

        if ($host === '') {
            throw new ApiException('This server has no Hostname. Enter the AssuredMails API hostname.');
        }

        $port = (int) ($params['serverport'] ?? 0);
        if ($port > 0 && $port !== 443 && ! str_contains($host, ':')) {
            $host .= ':'.$port;
        }

        $key = trim((string) ($params['serverpassword'] ?? ''));
        if ($key === '') {
            throw new ApiException('This server has no API key. Paste the key into the Password field.');
        }

        return new self('https://'.$host.self::PREFIX, $key, self::caBundle());
    }

    /**
     * The API's one-click sign-in endpoints, for direct mode.
     *
     * The API host is in the server's Access Hash field, because Hostname is
     * the mail server there. No key is sent: those endpoints are proven to by
     * a customer's own sign-in key in the request body, and this server
     * entry's Password is the mail server's admin login, which must never
     * leave for anywhere else. Short timeouts — a customer is waiting.
     *
     * Its POSTs are signed with ASSUREDMAILS_HANDOFF_SECRET. A missing
     * constant does not stop the client being built, so the scope can still
     * be asked for; it stops each POST, with a message saying where to define
     * it.
     */
    public static function forHandoff(array $params): self
    {
        $host = self::bare(trim((string) ($params['serveraccesshash'] ?? '')));

        if ($host === '') {
            throw new ApiException("This server has no AssuredMails API host. Enter it in the server's Access Hash field.");
        }

        return new self('https://'.$host.self::PREFIX, '', self::caBundle(), 20, self::handoffSecret());
    }

    /**
     * Refuse now, rather than at the POST, when the handoff secret is missing.
     *
     * For callers that would otherwise do work first that the POST then wastes,
     * such as minting a sign-in key on the mail server. A reseller's client
     * never signs, so it always passes.
     *
     * @throws ApiException when this client must sign and has no secret
     */
    public function requireHandoffSecret(): void
    {
        if ($this->handoffSecret === '') {
            throw new ApiException(
                "One-click sign-in needs a shared secret. Define ASSUREDMAILS_HANDOFF_SECRET in WHMCS's configuration.php, with the same value as MAILBOX_HANDOFF_SECRET on the AssuredMails API."
            );
        }
    }

    /** A pasted URL as well as a bare hostname: scheme and API path dropped. */
    private static function bare(string $host): string
    {
        $host = (string) preg_replace('#^https?://#i', '', $host);

        return rtrim((string) preg_replace('#/email-hosting.*$#i', '', $host), '/');
    }

    private static function caBundle(): ?string
    {
        $ca = \defined('ASSUREDMAILS_CA_BUNDLE') ? (string) \constant('ASSUREDMAILS_CA_BUNDLE') : null;

        return $ca !== '' ? $ca : null;
    }

    private static function handoffSecret(): string
    {
        return \defined('ASSUREDMAILS_HANDOFF_SECRET') ? (string) \constant('ASSUREDMAILS_HANDOFF_SECRET') : '';
    }

    public function get(string $path): array
    {
        return $this->send('GET', $path);
    }

    public function post(string $path, array $body = []): array
    {
        return $this->send('POST', $path, $body);
    }

    public function patch(string $path, array $body = []): array
    {
        return $this->send('PATCH', $path, $body);
    }

    public function delete(string $path, array $body = []): array
    {
        return $this->send('DELETE', $path, $body);
    }

    private function send(string $method, string $path, ?array $body = null): array
    {
        // Before anything is sent, so a missing secret costs no round trip.
        [$headers, $payload] = $this->prepare($method, $body);

        $ch = curl_init($this->base.$path);

        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            // Creating an account is several round trips to the mail server
            // on the far side. Cutting it off early is worse than waiting: the
            // account may well exist while WHMCS records a failure.
            CURLOPT_TIMEOUT => $this->timeout,
            // Never follow. A redirect from the API means it is misconfigured,
            // and following one with the key attached would hand it to
            // wherever the redirect pointed.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ];

        if ($this->caBundle !== null) {
            $options[CURLOPT_CAINFO] = $this->caBundle;
        }

        if ($payload !== null) {
            $options[CURLOPT_POSTFIELDS] = $payload;
        }

        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $transportError = curl_error($ch);
        curl_close($ch);

        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        $this->log($method.' '.$path, $body ?? [], is_string($raw) ? $raw : '', $decoded);

        if ($raw === false || $transportError !== '') {
            throw ApiException::transport('Could not reach the AssuredMails API: '.$transportError);
        }

        if ($status >= 300 && $status < 400) {
            throw new ApiException(
                "The AssuredMails API answered with a redirect (HTTP {$status}). Check the server Hostname.",
                $status,
            );
        }

        if ($status >= 400) {
            throw ApiException::fromResponse($status, is_array($decoded) ? $decoded : []);
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * What one request carries: its headers, and its body as the exact bytes
     * that go on the wire.
     *
     * Built together because a handoff client signs everything but a GET: an
     * HMAC-SHA256 over the timestamp, a newline and those same bytes, keyed by
     * the shared secret. Encoding the body a second time for sending could
     * produce different bytes, and the API would refuse the signature. The
     * API also refuses a timestamp more than a minute from its own clock, and
     * the same signature twice.
     *
     * @return array{0: list<string>, 1: ?string} the headers, and the body or null
     *
     * @throws ApiException when the request must be signed and there is no secret
     */
    private function prepare(string $method, ?array $body): array
    {
        $payload = $body !== null && $method !== 'GET' ? json_encode($body, JSON_THROW_ON_ERROR) : null;

        $headers = ['Accept: application/json', 'User-Agent: AssuredMails-WHMCS/1.0'];

        if ($this->apiKey !== '') {
            $headers[] = 'X-API-Key: '.$this->apiKey;
        }

        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
        }

        if ($this->handoffSecret !== null && $method !== 'GET') {
            $this->requireHandoffSecret();

            $timestamp = (string) time();
            $headers[] = 'X-Handoff-Timestamp: '.$timestamp;
            $headers[] = 'X-Handoff-Signature: '.hash_hmac('sha256', $timestamp."\n".($payload ?? ''), $this->handoffSecret);
        }

        return [$headers, $payload];
    }

    /**
     * Into WHMCS's module log, with every secret scrubbed.
     *
     * logModuleCall replaces each string in its last argument wherever it
     * appears — request, response or both — so the API key, any password and
     * any customer sign-in key in the body never reach tblmodulelog. Logging
     * the body as it was sent, secrets included, is the easy mistake here.
     */
    private function log(string $action, array $request, string $raw, mixed $decoded): void
    {
        if (! function_exists('logModuleCall')) {
            return;
        }

        $secrets = $this->apiKey !== '' ? [$this->apiKey] : [];
        foreach (['password', 'confirm_password', 'password_confirmation', 'key'] as $field) {
            if (isset($request[$field]) && is_string($request[$field]) && $request[$field] !== '') {
                $secrets[] = $request[$field];
            }
        }

        // A sign-in link's code opens the customer's panel until it is spent,
        // so it is scrubbed from the logged answer as well.
        if (is_array($decoded) && is_string($decoded['url'] ?? null)) {
            parse_str((string) parse_url($decoded['url'], PHP_URL_QUERY), $query);

            if (is_string($query['code'] ?? null) && $query['code'] !== '') {
                $secrets[] = $query['code'];
            }
        }

        logModuleCall('assuredmails', $action, $request, $raw, $decoded, $secrets);
    }
}

<?php

declare(strict_types=1);

namespace AssuredMails\Whmcs;

/**
 * A mail server, reached directly with its administrator login.
 *
 * Only for direct mode — the mail-server operator's own WHMCS, whose server
 * entry holds the mail server's admin login exactly as WHMCS holds every other
 * panel's. Resellers never get here: their server entry holds an API key, and
 * their module talks to the AssuredMails API instead.
 *
 * What this absorbs, each measured against a live server:
 *   - errors arrive as HTTP 200 with `error=1` in the body, so the status
 *     code decides nothing;
 *   - a 302 means "no such command", not a redirect worth following;
 *   - a refused create says only "Cannot Create Account" — the reason, when
 *     there is one, is in `details`.
 *
 * Always HTTPS and always verified, like the API client. For a mail server
 * whose certificate is self-signed or from a private CA, define
 * ASSUREDMAILS_DA_CA_BUNDLE in configuration.php with the path to that CA's
 * certificate. Its own constant, not the API's ASSUREDMAILS_CA_BUNDLE: the
 * file replaces the system's trusted CAs for the connection rather than adding
 * to them, so one file shared by both would cut off whichever of the two it
 * does not cover.
 */
final class DirectAdmin
{
    /** WHMCS supplies the module's default port (443) when none is set. */
    private const PORT = 2222;

    /**
     * How long an administrator's sign-in link lives. It is followed the
     * moment it is made, so minutes are plenty; the mail server spends it on
     * first use either way.
     */
    public const LOGIN_URL_SECONDS = 300;

    /** The longest one read may wait, unless a budget says less (withBudget()). */
    private int $readSeconds = 30;

    /** When the reads of a budget must be done by, as a Unix time; null for no budget. */
    private ?float $deadline = null;

    private function __construct(
        private readonly string $base,
        private readonly string $admin,
        private readonly string $password,
        private readonly ?string $caBundle,
    ) {
    }

    /**
     * A copy whose reads each wait at most $perRead seconds and stop once
     * $total seconds have passed, for a caller that stops waiting itself.
     * Writes keep their own timeouts: a write cut off can still be carried out.
     */
    public function withBudget(int $perRead, int $total): self
    {
        $copy = clone $this;
        $copy->readSeconds = max(1, $perRead);
        $copy->deadline = microtime(true) + max(0, $total);

        return $copy;
    }

    /**
     * The mail server named by a WHMCS server entry in direct mode.
     *
     * Hostname (or IP Address) is the mail server; Username and Password are
     * its administrator login. Port is the mail server's own, 2222 unless the
     * entry overrides it.
     */
    public static function fromParams(array $params): self
    {
        $host = self::host($params);

        if ($host === '') {
            throw new ApiException("This server has no Hostname. Enter the mail server's hostname.");
        }

        if (! str_contains($host, ':')) {
            $port = (int) ($params['serverport'] ?? 0);
            $host .= ':'.($port > 0 && $port !== 443 ? $port : self::PORT);
        }

        $admin = trim((string) ($params['serverusername'] ?? ''));
        $password = (string) ($params['serverpassword'] ?? '');

        if ($admin === '' || $password === '') {
            throw new ApiException("Enter the mail server's administrator username and password on this server.");
        }

        // Never falls back to ASSUREDMAILS_CA_BUNDLE, which is the API's.
        $ca = \defined('ASSUREDMAILS_DA_CA_BUNDLE') ? (string) \constant('ASSUREDMAILS_DA_CA_BUNDLE') : null;

        return new self('https://'.$host, $admin, $password, $ca !== '' ? $ca : null);
    }

    /**
     * The mail server's name as the WHMCS server entry gives it, scheme, port
     * and path removed. Also what the AssuredMails API is told, so it can
     * work out which of its mail servers this is.
     */
    public static function host(array $params): string
    {
        $host = trim((string) ($params['serverhostname'] ?? ''));

        if ($host === '') {
            $host = trim((string) ($params['serverip'] ?? ''));
        }

        $host = (string) preg_replace('#^https?://#i', '', $host);

        return strtolower(explode('/', $host, 2)[0]);
    }

    /** The administrator this entry signs in as. */
    public function admin(): string
    {
        return $this->admin;
    }

    /**
     * A CMD_API_* read.
     *
     * @return array<mixed>
     */
    public function read(string $command, array $query = []): array
    {
        [$status, $raw] = $this->send(
            'GET', '/'.$command.'?'.http_build_query($query + ['json' => 'yes']), null, $this->admin, $this->readTimeout(), $command,
        );

        $this->assertStatus($status, $command);

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            // Some commands ignore json=yes and answer form-encoded regardless.
            parse_str($raw, $decoded);
        }

        $this->assertNoError($decoded, $command);

        return $decoded;
    }

    /**
     * A CMD_API_* write: form-encoded, answered form-encoded.
     *
     * Never retried. A write whose reply was lost may well have been carried
     * out, so the caller decides what a transport failure means — see
     * ApiException::isTransport().
     */
    public function write(string $command, array $fields, int $timeout = 90): void
    {
        [$status, $raw] = $this->send('POST', '/'.$command, ['form' => $fields], $this->admin, $timeout, $command);

        $this->assertStatus($status, $command);

        parse_str($raw, $decoded);
        $this->assertNoError($decoded, $command);
    }

    /**
     * Who this login is, from the mail server's own account record.
     *
     * @return array<mixed>
     */
    public function whoami(): array
    {
        [$status, $raw] = $this->send('GET', '/api/session/user-config', null, $this->admin, 20, 'user-config');

        $this->assertStatus($status, 'user-config');

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Mint a sign-in key for one account: the account's own, acting as it and
     * as nobody else, that cannot open the mail server's own interface.
     *
     * The administrator asks on the account's behalf (`admin|account`) with
     * the administrator's password — the only way to mint for an account
     * without its password. The key that comes back is the ACCOUNT's: it
     * authenticates as `account:<key>` and as nothing else.
     *
     * @param  list<string>  $commands  never empty — see below
     * @return array{id: string, key: string, expires_at: string}
     */
    public function mintKeyFor(string $account, array $commands, int $lifetimeSeconds): array
    {
        // An empty allow-list is not "nothing": the mail server reads it as no
        // restriction at all (measured on astra, 2026-10-06 — a key minted
        // with [] ran a command it was never given). Refused outright.
        if ($commands === []) {
            throw new \LogicException('A sign-in key must name the commands it may run.');
        }

        // Letters and digits only: the mail server rejects the whole mint for
        // a hyphen or an underscore in the id.
        $id = 'whmcs'.bin2hex(random_bytes(6));
        $secret = bin2hex(random_bytes(24));
        $expires = gmdate('Y-m-d\TH:i:s\Z', time() + $lifetimeSeconds);

        [$status, $raw] = $this->send('POST', '/api/login-keys/keys', ['json' => [
            'id' => $id,
            'currentPassword' => $this->password,
            'password' => $secret,
            'hasExpiry' => true,
            'expires' => $expires,
            'autoRemove' => true,
            'allowLogin' => false,
            'allowCommands' => array_values($commands),
            'denyCommands' => [],
            'allowNetworks' => [],
        ]], "{$this->admin}|{$account}", 20, 'login-keys', [$secret]);

        if ($status !== 200 && $status !== 201) {
            $decoded = json_decode($raw, true);
            $reason = is_array($decoded) && is_string($decoded['message'] ?? null) ? ': '.$decoded['message'] : '';

            throw new ApiException("The mail server would not issue a sign-in key for {$account} (HTTP {$status}){$reason}.", $status);
        }

        return ['id' => $id, 'key' => $secret, 'expires_at' => $expires];
    }

    /**
     * A link that signs whoever follows it in to the mail server's own
     * interface as this administrator: once, within LOGIN_URL_SECONDS.
     *
     * Asked for as the administrator itself, never `admin|account`: it is
     * the login WHMCS already holds, so the link opens nothing WHMCS could
     * not. Not bound to an address (allowNetworks is empty): the address
     * WHMCS sees the administrator at — through a proxy, or over IPv6 where
     * the mail server is reached over IPv4 — is often not the one the browser
     * reaches the mail server from, and a mismatch only bounces to the login
     * form. The short life and single use bound it instead.
     *
     * @throws ApiException when the mail server refuses, or answers with
     *                      anything but an https link
     */
    public function loginUrl(): string
    {
        [$status, $raw] = $this->send('POST', '/api/login-keys/urls', ['json' => [
            'allowNetworks' => [],
            // Required, even though the request signs in with the same password.
            'currentPassword' => $this->password,
            'expires' => gmdate('Y-m-d\TH:i:s\Z', time() + self::LOGIN_URL_SECONDS),
        ]], $this->admin, 20, 'login-url');

        $decoded = json_decode($raw, true);

        if ($status !== 200 && $status !== 201) {
            $type = is_array($decoded) && is_string($decoded['type'] ?? null) ? ' '.$decoded['type'] : '';
            $reason = is_array($decoded) && is_string($decoded['message'] ?? null) && $decoded['message'] !== ''
                // The mail server's words, which should never hold the
                // password; scrubbed all the same, as this reaches the screen.
                ? ': '.str_replace($this->password, '********', $decoded['message'])
                : '';
            $hint = $status === 401 ? " Check the server's Username and Password." : '';

            throw new ApiException("The mail server would not issue a sign-in link for {$this->admin} (HTTP {$status}{$type}){$reason}.{$hint}", $status);
        }

        $url = is_array($decoded) && is_string($decoded['url'] ?? null) ? trim($decoded['url']) : '';

        if ($url === '') {
            throw new ApiException('The mail server answered without a sign-in link.', $status);
        }

        // Parsed, not prefix-matched. The link itself stays out of the
        // message: until it is spent, it is the administrator's login.
        $parts = parse_url($url);

        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
            throw new ApiException('The mail server answered with a sign-in link that is not https, so it was not followed.', $status);
        }

        return $url;
    }

    /**
     * @param  array{form?: array, json?: array}|null  $body
     * @param  list<string>  $secrets  values to scrub from the module log, beyond the admin password
     * @return array{0: int, 1: string}
     */
    private function send(
        string $method,
        string $path,
        ?array $body,
        string $as,
        int $timeout,
        string $action,
        array $secrets = [],
    ): array {
        $ch = curl_init($this->base.$path);

        $headers = ['Accept: application/json', 'User-Agent: AssuredMails-WHMCS/1.0'];

        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD => $as.':'.$this->password,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_CONNECTTIMEOUT => 10,
            // Creating an account takes the mail server several seconds, and
            // cutting it off early is worse than waiting: the account may well
            // exist while WHMCS records a failure.
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ];

        if ($this->caBundle !== null) {
            $options[CURLOPT_CAINFO] = $this->caBundle;
        }

        $sent = [];

        if (isset($body['form'])) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $options[CURLOPT_POSTFIELDS] = http_build_query($body['form']);
            $sent = $body['form'];
        } elseif (isset($body['json'])) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode($body['json'], JSON_THROW_ON_ERROR);
            $sent = $body['json'];
        }

        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $transportError = curl_error($ch);
        curl_close($ch);

        $this->log($method.' '.$action, $sent, is_string($raw) ? $raw : '', $secrets);

        if ($raw === false || $transportError !== '') {
            throw ApiException::transport('Could not reach the mail server: '.$transportError);
        }

        return [$status, (string) $raw];
    }

    /**
     * How long the next read may wait: the per-read limit, or less when a
     * budget is nearly spent. A spent budget sends nothing at all.
     *
     * @throws ApiException when the budget has run out
     */
    private function readTimeout(): int
    {
        if ($this->deadline === null) {
            return $this->readSeconds;
        }

        $left = (int) floor($this->deadline - microtime(true));

        if ($left < 1) {
            throw ApiException::transport('The mail server did not answer in time.');
        }

        return min($this->readSeconds, $left);
    }

    private function assertStatus(int $status, string $command): void
    {
        if ($status === 302) {
            // An unknown command answers with a redirect to the login page.
            throw new ApiException("The mail server has no command {$command}. Check the server's Hostname and Port.", 302);
        }

        if ($status === 401) {
            throw new ApiException("The mail server did not accept the administrator login on this server.", 401);
        }

        if ($status === 403) {
            throw new ApiException("The mail server refused {$command} for this login.", 403);
        }

        if ($status >= 400 || $status === 0) {
            throw new ApiException("The mail server could not complete {$command} (HTTP {$status}).", $status);
        }
    }

    /** @param array<mixed> $body */
    private function assertNoError(array $body, string $command): void
    {
        if ((string) ($body['error'] ?? '0') !== '1') {
            return;
        }

        $text = trim((string) ($body['text'] ?? 'The mail server reported an error'));
        $details = trim(strip_tags(str_replace(['<br>', '<br/>', '<br />'], ' ', (string) ($body['details'] ?? ''))));

        throw new ApiException($details !== '' && ! str_contains($text, $details) ? "{$text}: {$details}" : $text, 200, 'MAIL_SERVER_ERROR');
    }

    /**
     * Into WHMCS's module log, every secret scrubbed: the administrator's
     * password wherever it appears, every password or key in the request,
     * and a sign-in link in the answer.
     *
     * @param  list<string>  $extra
     */
    private function log(string $action, array $request, string $raw, array $extra): void
    {
        if (! function_exists('logModuleCall')) {
            return;
        }

        $secrets = array_merge([$this->password], $extra);

        foreach (['passwd', 'passwd2', 'password', 'currentPassword'] as $field) {
            if (isset($request[$field]) && is_string($request[$field]) && $request[$field] !== '') {
                $secrets[] = $request[$field];
            }
        }

        // A sign-in link opens the mail server as the administrator until it
        // is spent, so it is scrubbed from the logged answer: whole, and its
        // key on its own in case the answer escapes the link differently.
        // Decoded only when it could hold one, not for every listing.
        $decoded = str_contains($raw, '"url"') ? json_decode($raw, true) : null;

        if (is_array($decoded) && is_string($decoded['url'] ?? null) && trim($decoded['url']) !== '') {
            $secrets[] = trim($decoded['url']);
            parse_str((string) parse_url(trim($decoded['url']), PHP_URL_QUERY), $query);

            if (is_string($query['key'] ?? null) && $query['key'] !== '') {
                $secrets[] = $query['key'];
            }
        }

        logModuleCall('assuredmails', $action, $request, $raw, null, array_values(array_unique($secrets)));
    }
}

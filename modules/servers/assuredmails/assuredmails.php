<?php

/**
 * AssuredMails — WHMCS provisioning module.
 *
 * Sells AssuredMails email hosting from WHMCS: creates, suspends and deletes
 * accounts, changes their password and package, keeps WHMCS's storage figures
 * current, and signs customers straight into the email panel. Two modes,
 * decided by what the WHMCS server entry holds:
 *
 * RESELLER MODE — a reseller's WHMCS. The server entry holds an API key, and
 * the module talks only to the AssuredMails reseller API, so the rules that
 * API enforces — usernames unique across every server, accounts created
 * without a domain until the customer proves they own one, an audit record of
 * every change — apply to orders from WHMCS exactly as they do to accounts
 * made in the reseller panel.
 *   Hostname  the AssuredMails API host
 *   Password  an API key from the reseller panel (Reseller → API keys)
 * A key belongs to one reseller on one mail server, so add one WHMCS server
 * per key; WHMCS's server groups then decide where each order lands.
 *
 * DIRECT MODE — the mail-server operator's own WHMCS. The server entry holds
 * the mail server's administrator login, kept in WHMCS like every other
 * panel's, and the module talks to the mail server itself. It sells email
 * accounts and reseller accounts. See lib/Direct.php.
 *   Hostname, IP Address  the mail server; new accounts are given the IP Address
 *   Username, Password    the mail server's administrator login
 *   Access Hash           the AssuredMails API host, for one-click sign-in
 *
 * A Password beginning `hmk_` is an API key, and means reseller mode.
 */

declare(strict_types=1);

if (! defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__.'/lib/ApiException.php';
require_once __DIR__.'/lib/Client.php';
require_once __DIR__.'/lib/Accounts.php';
require_once __DIR__.'/lib/DirectAdmin.php';
require_once __DIR__.'/lib/Direct.php';

use AssuredMails\Whmcs\Accounts;
use AssuredMails\Whmcs\ApiException;
use AssuredMails\Whmcs\Client;
use AssuredMails\Whmcs\Direct;
use AssuredMails\Whmcs\DirectAdmin;
use WHMCS\Database\Capsule;

/**
 * Whether this server entry is the mail server itself (direct mode) rather
 * than a reseller's API key. API keys always begin `hmk_`.
 */
function assuredmails_isDirect(array $params): bool
{
    return ! str_starts_with(trim((string) ($params['serverpassword'] ?? '')), 'hmk_');
}

function assuredmails_MetaData(): array
{
    return [
        'DisplayName' => 'AssuredMails',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'DefaultSSLPort' => '443',
        // Server Sync: accounts are matched to services by username, and to
        // products by the package each one is on.
        'ListAccountsUniqueIdentifierDisplayName' => 'Username',
        'ListAccountsUniqueIdentifierField' => 'username',
        'ListAccountsProductField' => 'configoption1',
        // The server's sign-in link under System Settings → Servers. Direct
        // mode only; see assuredmails_AdminSingleSignOn(). Neutral, because
        // every reseller's WHMCS shows it too (owner, 2026-11-28).
        'AdminSingleSignOnLabel' => 'Log in to the mail server',
    ];
}

function assuredmails_ConfigOptions(): array
{
    return [
        // configoption1
        'Package' => [
            'Type' => 'text',
            'Size' => '25',
            'Loader' => 'assuredmails_LoadPackages',
            'SimpleMode' => true,
            'Description' => 'The package new accounts are created on. On your own mail server, choosing a reseller package makes this product sell reseller accounts.',
        ],
        // configoption2
        'Storage Override (MB)' => [
            'Type' => 'text',
            'Size' => '8',
            'SimpleMode' => true,
            'Description' => "Optional, email accounts only. Leave blank to use the package's own storage.",
        ],
        // configoption3
        'Username Prefix' => [
            'Type' => 'text',
            'Size' => '4',
            'SimpleMode' => true,
            'Description' => 'Optional, up to 4 letters, put in front of generated usernames.',
        ],
    ];
}

/**
 * The packages this server's reseller has, for the Package dropdown.
 *
 * Asked of the server the product is set to, through the key on it — not of
 * "any server using this module", which picks the wrong reseller as soon as
 * there are two.
 *
 * @throws Exception which WHMCS shows in place of the dropdown
 */
function assuredmails_LoadPackages(array $params): array
{
    if (assuredmails_isDirect($params)) {
        try {
            $list = Direct::fromParams($params)->packages();
        } catch (ApiException $e) {
            throw new Exception('Could not load packages: '.$e->getMessage());
        }

        if ($list === []) {
            throw new Exception('The mail server has no packages yet. Create the packages you sell on the mail server first.');
        }

        return $list;
    }

    try {
        $packages = Client::fromParams($params)->get('/reseller/packages')['data'] ?? [];
    } catch (ApiException $e) {
        throw new Exception('Could not load packages: '.$e->getMessage());
    }

    if ($packages === []) {
        throw new Exception('This reseller has no packages yet. Create one in the AssuredMails reseller panel first.');
    }

    $list = [];
    foreach ($packages as $package) {
        if (isset($package['name']) && is_string($package['name'])) {
            $list[$package['name']] = Accounts::describePackage($package);
        }
    }

    return $list;
}

function assuredmails_TestConnection(array $params): array
{
    if (assuredmails_isDirect($params)) {
        try {
            return Direct::fromParams($params)->testConnection();
        } catch (ApiException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    try {
        // Packages rather than accounts: it proves the key works AND that it
        // belongs to a reseller, and it is the cheaper of the two to answer.
        Client::fromParams($params)->get('/reseller/packages');

        return ['success' => true, 'error' => ''];
    } catch (ApiException $e) {
        $hint = match ($e->status) {
            401 => ' The API key was not accepted — check it was pasted into the Password field in full.',
            403 => ' The key works, but its account does not resell.',
            default => '',
        };

        return ['success' => false, 'error' => $e->getMessage().$hint];
    }
}

/**
 * Create the account.
 *
 * Reseller mode creates it without a domain: the customer adds theirs in the
 * panel, which only puts it on the mail server once a DNS record proves they
 * own it. Direct mode creates it with the ordered domain, and the panel keeps
 * mail off that domain until the same record is published.
 */
function assuredmails_CreateAccount(array $params): string
{
    if (assuredmails_isDirect($params)) {
        return assuredmails_direct($params, fn (Direct $d) => $d->create());
    }

    try {
        $package = trim((string) ($params['configoption1'] ?? ''));
        if ($package === '') {
            return 'This product has no package selected. Choose one under Module Settings.';
        }

        $quota = Accounts::quota($params);
        $password = Accounts::password($params);
        $client = Client::fromParams($params);

        $username = null;

        // The API refuses a name taken anywhere on the fleet, which WHMCS
        // cannot see, so a clash is expected now and then rather than an error.
        for ($attempt = 0; $attempt < 4 && $username === null; $attempt++) {
            $candidate = Accounts::username($params, fresh: $attempt > 0);

            try {
                // No email, on purpose: the API then gives the account the
                // reseller's own, so the mail server's own notices about it,
                // which carry the vendor's name, reach the reseller and never
                // their customer. The customer's address stays in WHMCS.
                // Owner's call, 2026-11-28.
                $client->post('/reseller/users', array_filter([
                    'username' => $candidate,
                    'password' => $password,
                    'package' => $package,
                    'quota_mb' => $quota,
                ], static fn ($v) => $v !== null));

                $username = $candidate;
            } catch (ApiException $e) {
                if (! $e->isConflict()) {
                    throw $e;
                }
            }
        }

        if ($username === null) {
            return 'Could not find a free username after several attempts. Set one on the service and try again.';
        }

        // What was actually used, which may not be what WHMCS generated: a
        // renamed account or a replaced password left unrecorded would leave
        // the customer holding credentials that do not work.
        $saved = localAPI('UpdateClientProduct', [
            'serviceid' => $params['serviceid'],
            'serviceusername' => $username,
            'servicepassword' => $password,
        ]);

        if (($saved['result'] ?? '') !== 'success') {
            return "The account {$username} was created, but WHMCS could not record it: "
                .($saved['message'] ?? 'unknown error').'. Set the username and password on the service by hand.';
        }

        return 'success';
    } catch (ApiException $e) {
        return $e->getMessage();
    } catch (Throwable $e) {
        return 'Unexpected error: '.$e->getMessage();
    }
}

function assuredmails_SuspendAccount(array $params): string
{
    if (assuredmails_isDirect($params)) {
        return assuredmails_direct($params, fn (Direct $d) => $d->suspend());
    }

    return assuredmails_act($params, fn (Client $c, string $u) => $c->post('/reseller/users/'.rawurlencode($u).'/suspend'));
}

function assuredmails_UnsuspendAccount(array $params): string
{
    if (assuredmails_isDirect($params)) {
        return assuredmails_direct($params, fn (Direct $d) => $d->unsuspend());
    }

    return assuredmails_act($params, fn (Client $c, string $u) => $c->post('/reseller/users/'.rawurlencode($u).'/unsuspend'));
}

/**
 * Delete the account and all of its mail.
 *
 * An account the reseller does not have is reported, not waved through. It
 * usually means the service points at the wrong server, and treating that as
 * done would mark the service terminated while the real account carries on —
 * unbilled.
 */
function assuredmails_TerminateAccount(array $params): string
{
    if (assuredmails_isDirect($params)) {
        return assuredmails_direct($params, fn (Direct $d) => $d->terminate());
    }

    return assuredmails_act(
        $params,
        // The API asks for the name a second time, so a request built with the
        // wrong variable cannot delete a different account by accident.
        fn (Client $c, string $u) => $c->delete('/reseller/users/'.rawurlencode($u), ['confirm' => $u]),
        notFound: 'There is no account named %s on this server. If it has already been deleted, mark the service Terminated by hand; if not, check the service is on the right server.',
    );
}

function assuredmails_ChangePassword(array $params): string
{
    if (assuredmails_isDirect($params)) {
        return assuredmails_direct($params, fn (Direct $d) => $d->changePassword());
    }

    $password = (string) ($params['password'] ?? '');

    // The email service's rule, said here before the API is asked, which
    // would refuse the same password in its own words.
    $weak = Accounts::passwordProblem($password, [(string) ($params['username'] ?? ''), (string) ($params['domain'] ?? '')]);
    if ($weak !== null) {
        return $weak;
    }

    return assuredmails_act($params, fn (Client $c, string $u) => $c->patch('/reseller/users/'.rawurlencode($u), ['password' => $password]));
}

/**
 * Move the account to the product's package.
 *
 * Sent together: the API applies the package first because doing so resets
 * storage to the package's own, so an override sent with it is not undone. No
 * override on the new product means the package's figure applies.
 */
function assuredmails_ChangePackage(array $params): string
{
    if (assuredmails_isDirect($params)) {
        return assuredmails_direct($params, fn (Direct $d) => $d->changePackage());
    }

    try {
        $package = trim((string) ($params['configoption1'] ?? ''));
        if ($package === '') {
            return 'The new product has no package selected. Choose one under Module Settings.';
        }

        $quota = Accounts::quota($params);
    } catch (ApiException $e) {
        return $e->getMessage();
    }

    return assuredmails_act($params, fn (Client $c, string $u) => $c->patch(
        '/reseller/users/'.rawurlencode($u),
        array_filter(['package' => $package, 'quota_mb' => $quota], static fn ($v) => $v !== null),
    ));
}

/**
 * Storage figures for every service on this server, from one request.
 *
 * The API describes the whole reseller in a single answer, so this costs one
 * call however many accounts there are — rather than a call per account.
 * Figures can trail a change made in the last few minutes; WHMCS only shows
 * them, and the next run catches up.
 */
function assuredmails_UsageUpdate(array $params): string
{
    if (assuredmails_isDirect($params)) {
        return assuredmails_direct($params, fn (Direct $d) => $d->usageUpdate());
    }

    try {
        $accounts = Client::fromParams($params)->get('/reseller/users')['data'] ?? [];

        foreach ($accounts as $account) {
            if (! isset($account['username'])) {
                continue;
            }

            Capsule::table('tblhosting')
                ->where('server', $params['serverid'])
                ->where('username', (string) $account['username'])
                // As in direct mode: only services that still have the account.
                ->whereIn('domainstatus', ['Active', 'Suspended'])
                ->update([
                    'diskusage' => (int) round((float) ($account['disk_used_mb'] ?? 0)),
                    // WHMCS reads 0 as unlimited.
                    'disklimit' => (int) ($account['disk_limit_mb'] ?? 0),
                    'lastupdate' => Capsule::raw('now()'),
                ]);
        }

        return 'success';
    } catch (ApiException $e) {
        return $e->getMessage();
    } catch (Throwable $e) {
        return 'Unexpected error: '.$e->getMessage();
    }
}

/**
 * Live usage for the customer's dashboard, read from the mail server now:
 * storage and the counts the plan limits. Not a WHMCS hook — the storefront
 * addon calls it for the service page, with the parameters WHMCS builds for
 * every module call.
 *
 * Direct mode only: it reads the mail server with the server entry's own
 * administrator login. A reseller's WHMCS has no dashboard of ours to show it
 * in, and WHMCS's daily figure (UsageUpdate) already covers its client area.
 *
 * @return array{stats: list<array<string, mixed>>, error: ?string}
 */
function assuredmails_AccountStats(array $params): array
{
    if (! assuredmails_isDirect($params)) {
        return ['stats' => [], 'error' => 'Live usage is only read from your own mail servers (direct mode).'];
    }

    try {
        return Direct::fromParams($params)->accountStats();
    } catch (Throwable $e) {
        return ['stats' => [], 'error' => $e->getMessage()];
    }
}

/** For WHMCS's Server Sync: every account this server's reseller has. */
function assuredmails_ListAccounts(array $params): array
{
    if (assuredmails_isDirect($params)) {
        try {
            return Direct::fromParams($params)->listAccounts();
        } catch (Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    try {
        $accounts = Client::fromParams($params)->get('/reseller/users')['data'] ?? [];
        $out = [];

        foreach ($accounts as $account) {
            $out[] = [
                // The bulk listing carries no contact address; Server Sync
                // matches on the username, so none is needed.
                'email' => '',
                'username' => (string) $account['username'],
                // Domains are added by the customer after proving they own
                // them, so an account has no single domain to report.
                'domain' => '',
                'uniqueIdentifier' => (string) $account['username'],
                'product' => (string) ($account['package'] ?? ''),
                'primaryip' => '',
                'created' => Accounts::created($account['created_at'] ?? null),
                'status' => ! empty($account['suspended'])
                    ? WHMCS\Service\Status::SUSPENDED
                    : WHMCS\Service\Status::ACTIVE,
            ];
        }

        return ['success' => true, 'accounts' => $out];
    } catch (Throwable $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/** What the mail server says about this account, on the admin service page. */
function assuredmails_AdminServicesTabFields(array $params): array
{
    if (assuredmails_isDirect($params)) {
        try {
            return Direct::fromParams($params)->adminFields();
        } catch (ApiException $e) {
            return ['AssuredMails' => htmlspecialchars($e->getMessage())];
        }
    }

    $username = trim((string) ($params['username'] ?? ''));

    if ($username === '') {
        return [];
    }

    try {
        $account = Client::fromParams($params)->get('/reseller/users/'.rawurlencode($username))['data'] ?? [];
    } catch (ApiException $e) {
        // Never break the service page because the API is unreachable: the
        // administrator still needs everything else on it.
        return [
            'AssuredMails' => $e->isNotFound()
                ? '<strong>No account named '.htmlspecialchars($username).' on this server.</strong>'
                : 'Could not reach the mail server: '.htmlspecialchars($e->getMessage()),
        ];
    }

    $limit = $account['disk_limit_mb'] ?? null;
    $used = (float) ($account['disk_used_mb'] ?? 0);

    return [
        'Package on mail server' => htmlspecialchars((string) ($account['package'] ?? '—')),
        'Storage' => htmlspecialchars(Accounts::size((int) round($used))
            .($limit === null ? ' of unlimited' : ' of '.Accounts::size((int) $limit))),
        'Mailboxes' => (string) (int) ($account['mailboxes'] ?? 0),
        'Forwarders' => (string) (int) ($account['forwarders'] ?? 0),
        'Mail server status' => ! empty($account['suspended'])
            ? '<span class="label label-danger">Suspended</span>'
            : '<span class="label label-success">Active</span>',
    ];
}

/**
 * One-click sign-in to the AssuredMails panel, from the client area.
 *
 * WHMCS calls this for the "Manage email" button only after confirming the
 * signed-in client owns the service. The API answers with a link that works
 * once and for a minute, so it is followed straight away and is worthless
 * afterwards. The panel's own two-factor prompt does not apply: it guards a
 * password typed into the panel, and here WHMCS has already signed the
 * customer in.
 *
 * Only for an Active service, in both modes: see Accounts::signInRefusal().
 *
 * A failure is shown to the CUSTOMER, so they get a plain message; the
 * reason — an old API key, an unreachable server — is in the module log for
 * the administrator.
 */
function assuredmails_ServiceSingleSignOn(array $params): array
{
    if (assuredmails_isDirect($params)) {
        try {
            return Direct::fromParams($params)->singleSignOn();
        } catch (Throwable $e) {
            return [
                'success' => false,
                'errorMsg' => 'The email panel could not be opened just now. Please try again in a moment, or contact support.',
            ];
        }
    }

    $username = trim((string) ($params['username'] ?? ''));

    if ($username === '') {
        return ['success' => false, 'errorMsg' => 'This service has no email account yet.'];
    }

    $refusal = Accounts::signInRefusal((string) ($params['status'] ?? ''));

    if ($refusal !== null) {
        return ['success' => false, 'errorMsg' => $refusal];
    }

    try {
        $link = Client::fromParams($params)->post('/reseller/users/'.rawurlencode($username).'/sso');
    } catch (Throwable $e) {
        return [
            'success' => false,
            'errorMsg' => 'The email panel could not be opened just now. Please try again in a moment, or contact support.',
        ];
    }

    $url = (string) ($link['url'] ?? '');

    if (! assuredmails_isSafeRedirect($url)) {
        return ['success' => false, 'errorMsg' => 'The email panel could not be opened just now. Please contact support.'];
    }

    return ['success' => true, 'redirectTo' => $url];
}

/**
 * Sign a WHMCS administrator in to the mail server, from the server's sign-in
 * link under System Settings → Servers.
 *
 * Direct mode only. The server entry is the mail server's administrator
 * login, and the mail server is asked for a link that signs in as that same
 * administrator — once, within a few minutes (DirectAdmin::loginUrl()). A
 * reseller's entry holds an API key, which has no mail-server login behind
 * it, so nothing is sent at all.
 *
 * Only an administrator sees the answer, so unlike the customer's sign-in a
 * failure says what went wrong. Never the password, and never the link.
 */
function assuredmails_AdminSingleSignOn(array $params): array
{
    if (! assuredmails_isDirect($params)) {
        return [
            'success' => false,
            'errorMsg' => 'Signing in from here is only for your own mail servers (direct mode). This server holds an AssuredMails API key, '
                .'which has no mail-server login behind it; use the AssuredMails reseller panel instead.',
        ];
    }

    try {
        return ['success' => true, 'redirectTo' => DirectAdmin::fromParams($params)->loginUrl()];
    } catch (ApiException $e) {
        return ['success' => false, 'errorMsg' => $e->getMessage()];
    } catch (Throwable $e) {
        return ['success' => false, 'errorMsg' => 'Unexpected error: '.$e->getMessage()];
    }
}

/**
 * Only ever send a customer somewhere secure.
 *
 * HTTPS, or plain HTTP to this machine for a panel running locally in
 * development. Parsed rather than prefix-matched: "http://localhost" as a
 * prefix would also let through http://localhost.example.com.
 */
function assuredmails_isSafeRedirect(string $url): bool
{
    $parts = parse_url($url);

    if (! is_array($parts) || empty($parts['host'])) {
        return false;
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) $parts['host']);

    return $scheme === 'https'
        || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true));
}

function assuredmails_ClientArea(array $params): array
{
    $refusal = Accounts::signInRefusal((string) ($params['status'] ?? ''));

    return [
        // Added beneath WHMCS's own overview rather than replacing it, so the
        // billing details a customer expects on this page stay.
        'tabOverviewModuleOutputTemplate' => 'templates/overview.tpl',
        'templateVariables' => [
            'assuredmailsServiceId' => (int) ($params['serviceid'] ?? 0),
            'assuredmailsUsername' => (string) ($params['username'] ?? ''),
            'assuredmailsDomain' => (string) ($params['domain'] ?? ''),
            // The button only where following it would be allowed, and the
            // reason in its place otherwise.
            'assuredmailsActive' => $refusal === null,
            'assuredmailsInactive' => (string) $refusal,
        ],
    ];
}

/**
 * Run one direct-mode action, turning failures into the string WHMCS shows.
 *
 * @param  callable(Direct): string  $action
 */
function assuredmails_direct(array $params, callable $action): string
{
    try {
        return $action(Direct::fromParams($params));
    } catch (ApiException $e) {
        return $e->getMessage();
    } catch (Throwable $e) {
        return 'Unexpected error: '.$e->getMessage();
    }
}

/**
 * Run one call against this service's account, turning failures into the
 * string WHMCS shows.
 *
 * @param  callable(Client, string): mixed  $call
 */
function assuredmails_act(array $params, callable $call, ?string $notFound = null): string
{
    $username = trim((string) ($params['username'] ?? ''));

    if ($username === '') {
        return 'This service has no username, so there is no account to act on.';
    }

    try {
        $call(Client::fromParams($params), $username);

        return 'success';
    } catch (ApiException $e) {
        if ($e->isNotFound()) {
            return sprintf($notFound ?? 'There is no account named %s on this server.', $username);
        }

        return $e->getMessage();
    } catch (Throwable $e) {
        return 'Unexpected error: '.$e->getMessage();
    }
}

<?php

declare(strict_types=1);

namespace AssuredMails\Whmcs;

use WHMCS\Database\Capsule;

/**
 * Direct mode: the mail-server operator's own WHMCS.
 *
 * The server entry holds a mail server's administrator login, kept in WHMCS
 * like every other panel's, and every action goes straight to that server.
 * Accounts are created under the administrator WITH the domain the customer
 * ordered; the email panel will not let mail onto that domain until a DNS
 * record proves the customer owns it.
 *
 * The AssuredMails API never sees the administrator login. One-click sign-in
 * mints the CUSTOMER a key and hands that over; the API checks the key opens
 * the account and turns it into a panel session.
 *
 * Server entry:
 *   Hostname, IP Address  the mail server; new accounts are given the IP Address
 *   Port                  blank for the mail server's own, 2222
 *   Username, Password    the mail server's administrator login
 *   Access Hash           the AssuredMails API host, for one-click sign-in
 */
final class Direct
{
    public const NOT_FOUND = 'There is no account named %s on this server.';

    public const TERMINATE_NOT_FOUND = 'There is no account named %s on this server. If it has already been deleted, '
        .'mark the service Terminated by hand; if not, check the service is on the right server.';

    /** For a customer: the panel's side is not set up for one-click sign-in yet. */
    public const SIGN_IN_NOT_SET_UP = 'One-click sign-in to the email panel is not set up yet. Please contact support.';

    private const EMAIL = 'user';

    private const RESELLER = 'reseller';

    /**
     * Commands a sign-in key must never hold: with any of them, whoever holds
     * the key can rewrite its own limits — its command list, its expiry, that
     * it cannot open the mail server's own interface — and scoping it stops
     * meaning anything. The API's own configuration says never to ask for
     * them, so a scope that does is not the API as it should be: a mistyped
     * Access Hash, say. Compared without case.
     */
    private const SELF_WIDENING = ['all_user', 'all_reseller', 'all_admin', 'cmd_login_keys', 'cmd_api_login_keys', 'login-keys'];

    /**
     * The longest a sign-in key may live: a day, which no panel session
     * outlasts (they are twelve hours), plus the link's own minute and slack.
     */
    private const LONGEST_KEY_SECONDS = 86400 + 300;

    /** The longest one mail-server read may wait for the dashboard's live usage. */
    public const STATS_READ_SECONDS = 5;

    /** All of live usage's reads together: inside the dashboard's own 20 s wait. */
    public const STATS_TOTAL_SECONDS = 18;

    private function __construct(
        private readonly array $params,
        private readonly DirectAdmin $da,
    ) {
    }

    public static function fromParams(array $params): self
    {
        return new self($params, DirectAdmin::fromParams($params));
    }

    public function testConnection(): array
    {
        try {
            $me = $this->da->whoami();
        } catch (ApiException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $problems = [];

        if (($me['userType'] ?? null) !== 'admin') {
            $problems[] = "The login works, but it is not the mail server's administrator.";
        }

        if (trim((string) ($this->params['serverip'] ?? '')) === '') {
            $problems[] = "Set the server's IP Address: new accounts on the mail server are given it.";
        }

        try {
            $api = Client::forHandoff($this->params);
            $api->get('/auth/handoff/scope');
            // The scope answers unsigned, so it says nothing about the secret
            // the sign-in itself needs.
            $api->requireHandoffSecret();
            $refused = self::signatureRefused($api);

            if ($refused !== null) {
                $problems[] = 'One-click sign-in will not work: '.$refused;
            }
        } catch (ApiException $e) {
            $problems[] = 'One-click sign-in will not work: '.$e->getMessage();
        }

        return $problems === []
            ? ['success' => true, 'error' => '']
            : ['success' => false, 'error' => implode(' ', $problems)];
    }

    /**
     * Every package on the mail server, email accounts' and resellers'
     * together, for the product's Package dropdown. Which kind a package is
     * decides which kind of account the product sells.
     *
     * @return array<string, string>
     */
    public function packages(): array
    {
        $list = [];

        foreach ($this->da->read('CMD_API_PACKAGES_USER') as $name) {
            $p = $this->da->read('CMD_API_PACKAGES_USER', ['package' => (string) $name]);

            $list[(string) $name] = Accounts::describePackage([
                'name' => (string) $name,
                'disk_mb' => Accounts::limit($p['quota'] ?? null),
                'mailboxes' => Accounts::mailboxLimit($p['nemails'] ?? null),
                'domains' => Accounts::limit($p['vdomains'] ?? null),
            ]);
        }

        foreach ($this->da->read('CMD_API_PACKAGES_RESELLER') as $name) {
            $name = (string) $name;

            if (isset($list[$name])) {
                $list[$name] .= ' — ALSO a reseller package; rename one';

                continue;
            }

            $p = $this->da->read('CMD_API_PACKAGES_RESELLER', ['package' => $name]);

            $list[$name] = Accounts::describeResellerPackage([
                'name' => $name,
                'disk_mb' => Accounts::limit($p['quota'] ?? null),
                'accounts' => Accounts::limit($p['nusers'] ?? null),
            ]);
        }

        return $list;
    }

    /**
     * Create the account, with the domain the customer ordered.
     *
     * The domain goes on the mail server now, but the email panel keeps mail
     * off it until the customer publishes the DNS record that proves it is
     * theirs — so an order for somebody else's domain gets the customer
     * nothing.
     */
    public function create(): string
    {
        $package = trim((string) ($this->params['configoption1'] ?? ''));
        if ($package === '') {
            return 'This product has no package selected. Choose one under Module Settings.';
        }

        $domain = strtolower(trim((string) ($this->params['domain'] ?? '')));
        if ($domain === '') {
            return 'The account is created with the domain the customer ordered, and this order has none. '
                .'Tick "Require Domain" on the product.';
        }

        $ip = trim((string) ($this->params['serverip'] ?? ''));
        if ($ip === '') {
            return "Set the server's IP Address: new accounts on the mail server are given it.";
        }

        $kind = $this->kindOf($package);
        // A reseller package is a pool the reseller sells from, so a storage
        // override is for email accounts only.
        $quota = $kind === self::EMAIL ? Accounts::quota($this->params) : null;
        $password = Accounts::password($this->params);
        $email = trim((string) ($this->params['clientsdetails']['email'] ?? ''));

        $taken = $this->accountNames();

        // Already made, by an earlier attempt that stopped part-way: the
        // service names its account before the account is made, so this is
        // one whose reply was lost, or that stopped before the storage
        // override or the route. Creating again would make a second account
        // and leave this one unbilled. Matched on the domain too, so an
        // unrelated account that happens to share the name still just gets
        // the service a new one.
        $saved = strtolower(trim((string) ($this->params['username'] ?? '')));

        if ($saved !== '' && in_array($saved, $taken, true)) {
            try {
                $existing = $this->da->read('CMD_API_SHOW_USER_CONFIG', ['user' => $saved]);
            } catch (ApiException $e) {
                // It is there, so it may well be this service's own. Read as
                // a stranger's, the service would be given a new name and its
                // account left behind, unbilled, where no retry looks again.
                return "Could not check the existing account {$saved} on the mail server ({$e->getMessage()}); try Create again. "
                    ."Nothing was created, and the service still names {$saved}.";
            }

            // A 200 with nothing usable in it (an empty body, a login page, a
            // bare result) is as unreadable as an error, and read as a
            // stranger's it would leave the same account behind.
            if (trim((string) ($existing['domain'] ?? '')) === '' || trim((string) ($existing['usertype'] ?? '')) === '') {
                return "Could not check the existing account {$saved} on the mail server (its record came back without a domain or an account type); "
                    ."try Create again. Nothing was created, and the service still names {$saved}.";
            }

            if (strtolower((string) ($existing['domain'] ?? '')) === $domain) {
                // Only an account every other action would touch: never the
                // administrator or a reseller's customer, and only the kind
                // this product sells, made by this login. A reseller taken
                // over by an email-account service would be deleted, with
                // every account it made, by that service's Terminate.
                try {
                    $this->refuseUnmanaged($saved, $existing);
                    $this->refuseOtherKind($saved, $existing, $kind);
                } catch (ApiException $e) {
                    return $e->getMessage().' Nothing was created.';
                }

                // An earlier attempt's cleanup may not have finished: its
                // name is on another mail server too, and the panel's sign-in
                // would go there. Not one to activate.
                if ($this->recordRoute($saved) === false) {
                    return "The account {$saved} for {$domain} is on the mail server, but the AssuredMails API has its name on another mail server, "
                        ."so the panel could not sign in to it. Delete {$saved} on the mail server, then run Create again.";
                }

                return "The account {$saved} for {$domain} already exists on the mail server, so it was not created again. "
                    .'If an earlier attempt stopped part-way, run Change Package to apply the storage override, then set the service Active.';
            }
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $username = Accounts::username($this->params, fresh: $attempt > 0);

            if (in_array($username, $taken, true)) {
                continue;
            }

            // What is about to be used, which may not be what WHMCS generated
            // — recorded BEFORE the account is made. The service may until now
            // hold a name that belongs to somebody else's account (skipped
            // above as taken); a create that then fails must leave it naming
            // this one, which does not exist, so a Terminate pressed to clean
            // up finds nothing rather than deleting a stranger's mail. A retry
            // starts from this name.
            $recorded = localAPI('UpdateClientProduct', [
                'serviceid' => $this->params['serviceid'],
                'serviceusername' => $username,
                'servicepassword' => $password,
            ]);

            if (($recorded['result'] ?? '') !== 'success') {
                return "WHMCS could not record the username {$username} on the service: "
                    .($recorded['message'] ?? 'unknown error').'. Nothing was created.';
            }

            $this->createAccount($kind, $username, $email, $password, $domain, $package, $ip);

            if ($this->recordRoute($username) === false) {
                // The name belongs to an account on another mail server, and
                // the panel's sign-in could not tell the two apart. This one
                // was made a moment ago and holds nothing yet: remove it and
                // use another name.
                $left = $this->removeUnrouted($username);

                if ($left !== null) {
                    return $left;
                }

                $taken[] = $username;

                continue;
            }

            if ($quota !== null) {
                try {
                    $this->da->write('CMD_API_MODIFY_USER', ['action' => 'single', 'user' => $username, 'quota' => (string) $quota]);
                } catch (ApiException $e) {
                    return "The account {$username} was created and recorded, but its storage override could not be set ("
                        .$e->getMessage().'). Run Change Package to apply it.';
                }
            }

            return 'success';
        }

        return 'Could not find a free username after several attempts. Set one on the service and try again.';
    }

    /**
     * Suspend the account, unless it already is.
     *
     * The mail server's plain `suspend` toggles, whatever value it is sent —
     * sent to an account already suspended, it brings it back (DirectAdmin
     * 1.31.0, feature 807). So the definitive form is used, and an account
     * already in the state asked for is left as it is: one suspended by hand
     * for abuse, or by a suspend whose reply was lost, stays suspended.
     */
    public function suspend(): string
    {
        return $this->act(function (string $u, array $account): void {
            if (! self::isSuspended($account)) {
                $this->select($u, ['dosuspend' => 'yes']);
            }
        });
    }

    /** Unsuspend the account, unless it already is active. See suspend(). */
    public function unsuspend(): string
    {
        return $this->act(function (string $u, array $account): void {
            if (self::isSuspended($account)) {
                $this->select($u, ['dounsuspend' => 'yes']);
            }
        });
    }

    /**
     * Delete the account and all of its mail — and, for a reseller, every
     * account the reseller made, which is how the mail server deletes one.
     */
    public function terminate(): string
    {
        return $this->act(function (string $u): void {
            try {
                $this->select($u, ['delete' => 'yes', 'confirmed' => 'Confirm']);
            } catch (ApiException $e) {
                // A lost reply: gone is what was asked for.
                if (! $e->isTransport() || in_array($u, $this->accountNames(), true)) {
                    throw $e;
                }
            }
        }, self::TERMINATE_NOT_FOUND);
    }

    public function changePassword(): string
    {
        $password = (string) ($this->params['password'] ?? '');

        $weak = Accounts::passwordProblem($password, [(string) ($this->params['username'] ?? ''), (string) ($this->params['domain'] ?? '')]);
        if ($weak !== null) {
            return $weak;
        }

        return $this->act(fn (string $u) => $this->da->write('CMD_API_USER_PASSWD', [
            'username' => $u, 'passwd' => $password, 'passwd2' => $password,
        ]));
    }

    /**
     * Move the account to the product's package. The package is applied first
     * because doing so resets storage to the package's own, so an override
     * goes after it.
     */
    public function changePackage(): string
    {
        $package = trim((string) ($this->params['configoption1'] ?? ''));
        if ($package === '') {
            return 'The new product has no package selected. Choose one under Module Settings.';
        }

        // act() has already refused an account of the other kind than the
        // new package's: one cannot become the other.
        return $this->act(function (string $u, array $account, string $kind) use ($package): void {
            if ($kind === self::RESELLER) {
                $this->da->write('CMD_API_MODIFY_RESELLER', ['action' => 'package', 'user' => $u, 'package' => $package]);

                return;
            }

            // Checked before anything is changed: a bad override found only
            // after the package was applied would report a failure for an
            // account already moved, its storage already reset.
            $quota = Accounts::quota($this->params);

            $this->da->write('CMD_API_MODIFY_USER', ['action' => 'package', 'user' => $u, 'package' => $package]);

            if ($quota !== null) {
                $this->da->write('CMD_API_MODIFY_USER', ['action' => 'single', 'user' => $u, 'quota' => (string) $quota]);
            }
        });
    }

    /**
     * Storage for every service on this server, from one request.
     *
     * A reseller's figure is the whole pool it sells from: its own mail and
     * every customer's, which the mail server reports apart (see pools()).
     *
     * Figures can trail a change made in the last few minutes: the mail
     * server answers from a snapshot it refreshes on its own schedule (seen
     * on astra: a quota changed seconds earlier still read the old figure).
     * WHMCS only shows them, and the next run catches up.
     */
    public function usageUpdate(): string
    {
        foreach ($this->accounts() as $account) {
            Capsule::table('tblhosting')
                ->where('server', $this->params['serverid'])
                ->where('username', $account['username'])
                // Only services that still have the account: a terminated
                // one's name can belong to somebody's new account later.
                ->whereIn('domainstatus', ['Active', 'Suspended'])
                ->update([
                    'diskusage' => (int) round($account['disk_used_mb']),
                    // WHMCS reads 0 as unlimited.
                    'disklimit' => (int) ($account['disk_limit_mb'] ?? 0),
                    'lastupdate' => Capsule::raw('now()'),
                ]);
        }

        return 'success';
    }

    /** For WHMCS's Server Sync: the administrators' customers, and every reseller. */
    public function listAccounts(): array
    {
        $out = [];

        foreach ($this->accounts() as $account) {
            $out[] = [
                'email' => '',
                'username' => $account['username'],
                'domain' => $account['domain'],
                'uniqueIdentifier' => $account['username'],
                'product' => $account['package'],
                'primaryip' => $account['ip'],
                'created' => Accounts::created($account['created']),
                'status' => $account['suspended']
                    ? \WHMCS\Service\Status::SUSPENDED
                    : \WHMCS\Service\Status::ACTIVE,
            ];
        }

        return ['success' => true, 'accounts' => $out];
    }

    /** What the mail server says about the account, on the admin service page. */
    public function adminFields(): array
    {
        $username = trim((string) ($this->params['username'] ?? ''));

        if ($username === '') {
            return [];
        }

        try {
            $config = $this->account($username);
            $usage = $this->da->read('CMD_API_SHOW_USER_USAGE', ['user' => $username]);
            $reseller = ($config['usertype'] ?? '') === 'reseller';
            $pool = $reseller ? $this->poolOf($username) : null;
        } catch (ApiException $e) {
            // Never break the service page: the administrator still needs
            // everything else on it.
            return ['AssuredMails' => '<strong>'.htmlspecialchars($e->getMessage()).'</strong>'];
        }

        $limit = Accounts::limit($config['quota'] ?? null);
        $used = (int) round((float) ($usage['quota'] ?? 0) + ($pool['used_mb'] ?? 0.0));

        return [
            'Account type' => $reseller ? 'Reseller account' : 'Email account',
            'Package on mail server' => htmlspecialchars((string) ($config['package'] ?? '—')),
            'Domain' => htmlspecialchars((string) ($config['domain'] ?? '—')),
            // A reseller's is the pool: its own mail and its customers'.
            'Storage' => htmlspecialchars(Accounts::size($used).($limit === null ? ' of unlimited' : ' of '.Accounts::size($limit))),
        ] + ($reseller ? ['Customer accounts' => (string) $pool['accounts']] : []) + [
            'Mailboxes' => (string) Accounts::mailboxesMade($usage['nemails'] ?? 0),
            'Forwarders' => (string) (int) ($usage['nemailf'] ?? 0),
            'Mail server status' => ($config['suspended'] ?? 'no') === 'yes'
                ? '<span class="label label-danger">Suspended</span>'
                : '<span class="label label-success">Active</span>',
        ];
    }

    /**
     * Live usage for the customer's own dashboard: storage, and the counts
     * the plan limits, read from the mail server now.
     *
     * Behind the same account guards as one-click sign-in: an account of the
     * kind this product sells, made by this login. The figures are shown to
     * the service's client, and a wrong username on a service must not show
     * them somebody else's. Only for an Active or Suspended service, which
     * still has its account: names come from the domain, so a terminated
     * service's can belong to somebody's new account later. Suspended still
     * shows — the account is the client's, only paused — where sign-in does
     * not. Nothing here changes the account.
     *
     * A failure comes back as `error` with no stats, never as an exception,
     * so the dashboard falls back to WHMCS's daily figure; the reason is in
     * the module log. A null limit is unlimited.
     *
     * Read within a budget: the dashboard stops waiting after 20 s, and with
     * the mail server's own 30 s per read, five or six reads would keep
     * WHMCS (and the mail server) busy for minutes after nobody is waiting.
     * So each read here waits at most STATS_READ_SECONDS, and all of them
     * STATS_TOTAL_SECONDS.
     *
     * @return array{stats: list<array{id: string, label: string, used: float|int, limit: ?int, unit: string, percent: null}>, error: ?string}
     */
    public function accountStats(): array
    {
        $username = trim((string) ($this->params['username'] ?? ''));

        if ($username === '') {
            return ['stats' => [], 'error' => 'This service has no email account yet.'];
        }

        $status = trim((string) ($this->params['status'] ?? ''));

        if (strcasecmp($status, 'Active') !== 0 && strcasecmp($status, 'Suspended') !== 0) {
            return ['stats' => [], 'error' => 'This service is not active, so there is no live usage to show.'];
        }

        return (new self($this->params, $this->da->withBudget(self::STATS_READ_SECONDS, self::STATS_TOTAL_SECONDS)))
            ->readStats($username);
    }

    /** accountStats(), on a mail server whose reads are within its budget. */
    private function readStats(string $username): array
    {
        try {
            $account = $this->account($username);
            $kind = $this->productKind();
            $this->refuseOtherKind($username, $account, $kind);

            $usage = $this->da->read('CMD_API_SHOW_USER_USAGE', ['user' => $username]);

            if ($kind === self::RESELLER) {
                $pool = $this->poolOf($username);

                return ['stats' => [
                    self::stat('disk_usage', 'Storage pool', (float) ($usage['quota'] ?? 0) + $pool['used_mb'], Accounts::limit($account['quota'] ?? null), 'MB'),
                    self::stat('customer_accounts', 'Customer accounts', $pool['accounts'], Accounts::limit($account['nusers'] ?? null)),
                    self::stat('domains', 'Domains', (int) ($usage['vdomains'] ?? 0) + $pool['domains'], Accounts::limit($account['vdomains'] ?? null)),
                ], 'error' => null];
            }

            return ['stats' => [
                self::stat('disk_usage', 'Storage', (float) ($usage['quota'] ?? 0), Accounts::limit($account['quota'] ?? null), 'MB'),
                self::stat('domains', 'Domains', (int) ($usage['vdomains'] ?? 0), Accounts::limit($account['vdomains'] ?? null)),
                self::stat('mailboxes', 'Mailboxes', Accounts::mailboxesMade($usage['nemails'] ?? 0), Accounts::mailboxLimit($account['nemails'] ?? null)),
                // Not `forwarders`: the dashboard hides that id, which is
                // cPanel's, for a row few hosting customers look at.
                self::stat('mail_forwarders', 'Forwarders', (int) ($usage['nemailf'] ?? 0), Accounts::limit($account['nemailf'] ?? null)),
            ], 'error' => null];
        } catch (\Throwable $e) {
            self::note('AccountStats', $username, $e);

            return ['stats' => [], 'error' => $e instanceof ApiException ? $e->getMessage() : 'Unexpected error: '.$e->getMessage()];
        }
    }

    /**
     * One row of the dashboard's usage panel, in the shape the storefront
     * addon passes on: sizes in MB, counts with no unit. The dashboard works
     * out the percentage itself.
     *
     * @return array{id: string, label: string, used: float|int, limit: ?int, unit: string, percent: null}
     */
    private static function stat(string $id, string $label, float|int $used, ?int $limit, string $unit = ''): array
    {
        return ['id' => $id, 'label' => $label, 'used' => $used, 'limit' => $limit, 'unit' => $unit, 'percent' => null];
    }

    /**
     * One-click sign-in: mint the customer a key and trade it for a link.
     *
     * The key is the customer's own, scoped to what a panel session needs —
     * the API says what that is, so the two cannot drift — and it lives as
     * long as the session will. The administrator login stays here.
     *
     * Only for an Active service, and only for an account every other action
     * would agree to touch: a wrong username on a service must not sign its
     * client in to somebody else's mail.
     */
    public function singleSignOn(): array
    {
        $username = trim((string) ($this->params['username'] ?? ''));

        if ($username === '') {
            return ['success' => false, 'errorMsg' => 'This service has no email account yet.'];
        }

        $refusal = Accounts::signInRefusal((string) ($this->params['status'] ?? ''));

        if ($refusal !== null) {
            return ['success' => false, 'errorMsg' => $refusal];
        }

        try {
            $api = Client::forHandoff($this->params);
            // Before a key is minted that the signed POST could not hand over.
            $api->requireHandoffSecret();

            // The same guards as every other action: never the administrator,
            // never a reseller's customer, and only the kind of account this
            // product sells, made by this login. An email-account service
            // must not sign its client in to a reseller and every account
            // the reseller made.
            $account = $this->account($username);
            $this->refuseOtherKind($username, $account, $this->productKind());

            if (self::isSuspended($account)) {
                // On the mail server, by hand: WHMCS still says Active.
                self::note('SingleSignOn', $username, new ApiException("{$username} is suspended on the mail server."));

                return ['success' => false, 'errorMsg' => (string) Accounts::signInRefusal('Suspended')];
            }

            $scope = $api->get('/auth/handoff/scope');

            $commands = array_values(array_filter((array) ($scope['commands'] ?? []), 'is_string'));
            // As long as the panel session it becomes, plus the link's own
            // minute, plus slack for two clocks that disagree.
            $lifetime = (int) ($scope['session_minutes'] ?? 0) * 60 + (int) ($scope['code_seconds'] ?? 0) + 120;

            if ($commands === [] || $lifetime <= 120) {
                throw new ApiException('The AssuredMails API did not say what a sign-in key needs.');
            }

            self::refuseUnsafeScope($commands, $lifetime);

            $key = $this->da->mintKeyFor($username, $commands, $lifetime);

            $link = $api->post('/auth/handoff', [
                'host' => DirectAdmin::host($this->params),
                'username' => $username,
                'key_id' => $key['id'],
                'key' => $key['key'],
                'expires_at' => $key['expires_at'],
            ]);
        } catch (\Throwable $e) {
            if ($e instanceof ApiException && $e->isNotConfigured()) {
                // Not worth a retry, and nothing this side can fix. A key
                // minted for it removes itself when it expires.
                self::note('SingleSignOn', $username, 'The AssuredMails API is not set up for one-click sign-in from WHMCS: MAILBOX_HANDOFF_SECRET '
                    .'(the same value as ASSUREDMAILS_HANDOFF_SECRET here) or MAILBOX_PANEL_URL is not set there. Nothing needs changing in WHMCS. '
                    .'The API said: '.$e->getMessage());

                return ['success' => false, 'errorMsg' => self::SIGN_IN_NOT_SET_UP];
            }

            // The customer gets a plain sentence; the reason is for the log.
            self::note('SingleSignOn', $username, $e);

            return [
                'success' => false,
                'errorMsg' => 'The email panel could not be opened just now. Please try again in a moment, or contact support.',
            ];
        }

        $url = (string) ($link['url'] ?? '');

        if (! \assuredmails_isSafeRedirect($url)) {
            return ['success' => false, 'errorMsg' => 'The email panel could not be opened just now. Please contact support.'];
        }

        return ['success' => true, 'redirectTo' => $url];
    }

    // --- the pieces ---------------------------------------------------------

    /**
     * Whether the API takes this WHMCS's signature, from a signed sign-in
     * request with nothing in it.
     *
     * The API checks the signature before anything else, so its answer to an
     * empty one says which side to fix. 422, the empty body refused, comes
     * only after the signature held. 401 is the signature refused: the two
     * secrets differ, or (the API's words say which) the clock here is out.
     * 403 NOT_CONFIGURED is an API with no secret of its own to check
     * against. No account is named, so no mail server is asked anything,
     * and nothing is minted.
     *
     * @return string|null what to fix, and on which side; null when the signature was accepted
     */
    private static function signatureRefused(Client $api): ?string
    {
        try {
            // A field of its own each time, so the signature is never the
            // same twice: a second press within the same second would
            // otherwise be refused as a replay and read as a wrong secret. The
            // API still refuses the body itself (422), after the signature.
            $api->post('/auth/handoff', ['probe' => bin2hex(random_bytes(8))]);
        } catch (ApiException $e) {
            return match (true) {
                $e->status === 422 => null,
                // The same 401 for a wrong secret, a clock that is out and a
                // request sent twice; only the API's words tell them apart.
                $e->status === 401 => "the AssuredMails API refused this WHMCS's signature. Unless its words below are about the timestamp "
                    ."(then set WHMCS's clock right), ASSUREDMAILS_HANDOFF_SECRET in WHMCS's configuration.php differs from MAILBOX_HANDOFF_SECRET "
                    ."on the API: set it here to the API's value. The API said: ".$e->getMessage(),
                $e->isNotConfigured() => 'the AssuredMails API has no MAILBOX_HANDOFF_SECRET of its own. Set it on the API, to the same value as '
                    ."ASSUREDMAILS_HANDOFF_SECRET in WHMCS's configuration.php; nothing needs changing in WHMCS. The API said: ".$e->getMessage(),
                $e->isTransport() => $e->getMessage(),
                default => "the AssuredMails API answered a signed test request with HTTP {$e->status}, so whether it takes this WHMCS's signature "
                    .'is not known. It said: '.$e->getMessage(),
            };
        }

        return "the AssuredMails API accepted a signed sign-in request with nothing in it, which it should refuse. Check the server's Access Hash is the AssuredMails API host.";
    }

    /**
     * Refuse a sign-in scope that asks for more than a panel session needs.
     *
     * Refused rather than trimmed, so a scope like that shows up in the module
     * log instead of quietly working — the same as an empty allow-list, which
     * mintKeyFor() refuses outright.
     *
     * @param  list<string>  $commands
     *
     * @throws ApiException
     */
    private static function refuseUnsafeScope(array $commands, int $lifetimeSeconds): void
    {
        $widening = array_intersect(array_map('strtolower', $commands), self::SELF_WIDENING);

        if ($widening !== []) {
            throw new ApiException('The AssuredMails API asked for a sign-in key that could change its own limits ('
                .implode(', ', array_unique($widening)).'). Check the server\'s Access Hash.');
        }

        if ($lifetimeSeconds > self::LONGEST_KEY_SECONDS) {
            throw new ApiException("The AssuredMails API asked for a sign-in key that would outlive any panel session ({$lifetimeSeconds} seconds). Check the server's Access Hash.");
        }
    }

    /** Whether the mail server has the account suspended: "yes" or "no", in either case. */
    private static function isSuspended(array $account): bool
    {
        return strcasecmp((string) ($account['suspended'] ?? 'no'), 'yes') === 0;
    }

    /**
     * Which kind of account a package makes, from the list it is on.
     *
     * @throws ApiException when it is on neither, or on both
     */
    private function kindOf(string $package): string
    {
        if ($package === '') {
            throw new ApiException('This product has no package selected. Choose one under Module Settings.');
        }

        $email = in_array($package, array_map('strval', $this->da->read('CMD_API_PACKAGES_USER')), true);
        $reseller = in_array($package, array_map('strval', $this->da->read('CMD_API_PACKAGES_RESELLER')), true);

        if ($email && $reseller) {
            throw new ApiException("The mail server has both an email-account package and a reseller package named {$package}. Rename one so it is clear which this product sells.");
        }

        if (! $email && ! $reseller) {
            throw new ApiException("The mail server has no package named {$package}. Choose one under Module Settings.");
        }

        return $email ? self::EMAIL : self::RESELLER;
    }

    /**
     * Which kind of account this service's product sells, from its package.
     *
     * Read from the mail server each time, as at Create. A package renamed or
     * removed there stops every action for the product's services until its
     * Package is set again, rather than guessing: a wrong guess is how a
     * reseller gets deleted by an email account's Terminate.
     *
     * @throws ApiException
     */
    private function productKind(): string
    {
        return $this->kindOf(trim((string) ($this->params['configoption1'] ?? '')));
    }

    /**
     * Every account name on the mail server.
     *
     * Three sources, because the user list leaves out resellers and the
     * administrator (measured on astra, 2026-10-06). These lists are read
     * live, unlike the bulk usage call.
     *
     * @return list<string>
     */
    private function accountNames(): array
    {
        return array_values(array_unique(array_merge(
            array_map('strval', $this->da->read('CMD_API_SHOW_ALL_USERS')),
            array_map('strval', $this->da->read('CMD_API_SHOW_RESELLERS')),
            [$this->da->admin()],
        )));
    }

    private function createAccount(
        string $kind,
        string $username,
        string $email,
        string $password,
        string $domain,
        string $package,
        string $ip,
    ): void {
        try {
            $this->da->write($kind === self::RESELLER ? 'CMD_API_ACCOUNT_RESELLER' : 'CMD_API_ACCOUNT_USER', [
                'action' => 'create',
                'add' => 'Submit',
                'username' => $username,
                'email' => $email,
                'passwd' => $password,
                'passwd2' => $password,
                'domain' => $domain,
                'package' => $package,
                // A customer is given the server's address; a reseller shares it.
                'ip' => $kind === self::RESELLER ? 'shared' : $ip,
                // WHMCS sends the welcome email. The mail server's own would
                // name the mail server, which customers are never sent to.
                'notify' => 'no',
            ]);
        } catch (ApiException $e) {
            // A lost reply is not a failed create: look before saying so.
            if (! $e->isTransport() || ! in_array($username, $this->accountNames(), true)) {
                throw $e;
            }
        }
    }

    /**
     * Remove an account just made whose name the API has on another mail
     * server.
     *
     * @return string|null why it is still there, for the administrator; null
     *                     once it is gone — including when the reply to the
     *                     delete was lost but the account went anyway
     */
    private function removeUnrouted(string $username): ?string
    {
        try {
            $this->select($username, ['delete' => 'yes', 'confirmed' => 'Confirm']);

            return null;
        } catch (ApiException $e) {
            $gone = false;

            if ($e->isTransport()) {
                try {
                    $gone = ! in_array($username, $this->accountNames(), true);
                } catch (ApiException) {
                    // Cannot tell, so it is treated as still there.
                }
            }

            return $gone ? null
                : "The account {$username} was created, but the AssuredMails API has its name on another mail server, "
                    ."and it could not be removed ({$e->getMessage()}). Delete {$username} on the mail server by hand, then run Create again.";
        }
    }

    /**
     * Tell the AssuredMails API which mail server the account is on, so the
     * customer's password also works at the panel's own sign-in.
     *
     * The proof is a two-minute key for the new account that can do nothing
     * but list its domains.
     *
     * @return bool|null false when the name belongs to an account on another
     *                   mail server; null when the API could not be asked —
     *                   logged, and not fatal: the account is fine, and its
     *                   first one-click sign-in records it anyway
     */
    private function recordRoute(string $username): ?bool
    {
        try {
            $api = Client::forHandoff($this->params);
            $api->requireHandoffSecret();
            $key = $this->da->mintKeyFor($username, ['CMD_API_SHOW_DOMAINS'], 120);

            $api->post('/auth/handoff/route', [
                'host' => DirectAdmin::host($this->params),
                'username' => $username,
                'key' => $key['key'],
            ]);

            return true;
        } catch (ApiException $e) {
            if ($e->isConflict()) {
                return false;
            }

            self::note('record route', $username, $e->isNotConfigured()
                ? "Not recorded: the AssuredMails API has no MAILBOX_HANDOFF_SECRET, so it takes nothing from WHMCS. Set it on the API, with the same value "
                    ."as ASSUREDMAILS_HANDOFF_SECRET here; {$username} works meanwhile, and its first one-click sign-in records where it is. "
                    .'The API said: '.$e->getMessage()
                : $e);

            return null;
        }
    }

    /**
     * The account a service names, once it is safe to act on.
     *
     * The administrator can reach every account on the mail server, resellers'
     * customers included, so a service holding the wrong username must not be
     * able to suspend or delete somebody else's customer. Acts only on
     * resellers, and on customers no reseller made.
     *
     * @return array<mixed> the account's record
     */
    private function account(string $username, string $notFound = self::NOT_FOUND): array
    {
        try {
            $config = $this->da->read('CMD_API_SHOW_USER_CONFIG', ['user' => $username]);
        } catch (ApiException $e) {
            // An unknown name answers HTTP 500 rather than saying so.
            if (! $e->isTransport() && ! in_array($username, $this->accountNames(), true)) {
                throw new ApiException(sprintf($notFound, $username), 404);
            }

            throw $e;
        }

        $this->refuseUnmanaged($username, $config);

        return $config;
    }

    /**
     * account()'s guard, for a record already read.
     *
     * @param  array<mixed>  $config
     *
     * @throws ApiException
     */
    private function refuseUnmanaged(string $username, array $config): void
    {
        $type = (string) ($config['usertype'] ?? '');

        if ($type !== 'user' && $type !== 'reseller') {
            throw new ApiException("{$username} is not a customer or reseller account, so this module will not manage it.", 403);
        }

        $creator = (string) ($config['creator'] ?? '');

        if ($type === 'user' && in_array($creator, array_map('strval', $this->da->read('CMD_API_SHOW_RESELLERS')), true)) {
            throw new ApiException("{$username} belongs to the reseller {$creator}, so this service cannot manage it. Check the service's username.", 403);
        }
    }

    /**
     * Refuse an account of another kind than the product sells, or one this
     * server's administrator login did not make.
     *
     * account() keeps out the administrator and resellers' customers. That
     * still lets through a reseller under an email-account product — and
     * deleting a reseller deletes every account it made, signing in to one
     * opens them all — an email account under a reseller product, and
     * anything another administrator made. This service could have created
     * none of them: every account this module makes is made by this login,
     * on the product's package, so both agree for each of those.
     *
     * For every action that changes the account or signs in to it, and for
     * Create's account left by an earlier attempt. The product's kind is the
     * NEW product's on Change Package, so this is also what keeps an email
     * account from becoming a reseller, or the other way round.
     *
     * @param  array<mixed>  $account
     *
     * @throws ApiException
     */
    private function refuseOtherKind(string $username, array $account, string $kind): void
    {
        $type = (string) ($account['usertype'] ?? '');

        if ($type !== $kind) {
            $is = $type === self::RESELLER ? 'a reseller account' : ($type === self::EMAIL ? 'an email account' : 'not an email or reseller account');
            $sells = $kind === self::RESELLER ? 'reseller accounts' : 'email accounts';

            throw new ApiException(
                "{$username} on the mail server is {$is}, but this product sells {$sells}, so this service will not touch it. "
                    ."Check the service's username and product: one kind of account cannot become the other.",
                403,
            );
        }

        if (strcasecmp((string) ($account['creator'] ?? ''), $this->da->admin()) !== 0) {
            // The creator stays out of the message, which can reach a customer.
            throw new ApiException(
                "{$username} on the mail server was not made by this server's administrator login, so this service will not touch it. "
                    ."Check the service's username, and that the server has the login its accounts were made with.",
                403,
            );
        }
    }

    /**
     * Refuse to change an account made for a different domain than the
     * service's.
     *
     * account() and refuseOtherKind() keep out every account this login did
     * not make, or of the wrong kind, but any other of this login's accounts
     * of the right kind passes them, and nothing else ties the account to
     * this service: a wrong username would suspend or delete somebody else's.
     * Accounts are created with the ordered domain, so the two agree for
     * every service this module made.
     *
     * For the actions that change the account only. Sign-in leaves it out: an
     * account's primary domain can change on the mail server, and its
     * customer must still get in — but an action refused here waits until the
     * service's domain is corrected. A service with no domain has nothing to
     * compare. The account's own domain stays out of the message, which can
     * reach a customer.
     *
     * @param  array<mixed>  $account
     *
     * @throws ApiException
     */
    private function refuseOtherDomain(string $username, array $account): void
    {
        $want = strtolower(trim((string) ($this->params['domain'] ?? '')));

        if ($want === '' || strtolower(trim((string) ($account['domain'] ?? ''))) === $want) {
            return;
        }

        throw new ApiException(
            "{$username} on the mail server is for a different domain than this service's {$want}, so this service will not change it. "
                ."Check the service's username and domain.",
            403,
        );
    }

    /**
     * Customers the administrators made, and every reseller, with what the
     * mail server says about each.
     *
     * One request answers for all of them — but from a snapshot, so an
     * account made moments ago can be missing from it (seen on astra with a
     * reseller made seconds before). Any reseller missing is asked for
     * directly; a customer that new has no usage worth reporting yet.
     *
     * @return list<array{username: string, package: string, suspended: bool, disk_used_mb: float, disk_limit_mb: ?int, domain: string, ip: string, created: mixed}>
     */
    private function accounts(): array
    {
        $resellers = array_map('strval', $this->da->read('CMD_API_SHOW_RESELLERS'));
        $all = $this->da->read('CMD_API_ALL_USER_USAGE');
        $pools = self::pools($all);

        // Keyed by name, so an account is never listed twice.
        $out = [];

        foreach ((array) ($all['users'] ?? []) as $name => $row) {
            $name = (string) $name;

            if (! is_array($row) || $name === $this->da->admin() || ($row['type'] ?? '') === 'admin') {
                continue;
            }

            // A reseller's customer is the reseller's to bill, not ours.
            if (in_array((string) ($row['creator'] ?? ''), $resellers, true)) {
                continue;
            }

            $quota = is_array($row['quota'] ?? null) ? $row['quota'] : [];
            // A reseller's pool: its own mail and its customers'.
            $customers = in_array($name, $resellers, true) ? ($pools[$name]['used_mb'] ?? 0.0) : 0.0;

            $out[$name] = [
                'username' => $name,
                'package' => (string) ($row['package'] ?? ''),
                // "No" here, "no" elsewhere.
                'suspended' => strcasecmp((string) ($row['suspended'] ?? 'no'), 'yes') === 0,
                'disk_used_mb' => (float) ($quota['usage'] ?? 0) + $customers,
                'disk_limit_mb' => Accounts::limit($quota['limit'] ?? null),
                'domain' => (string) ($row['default'] ?? ''),
                'ip' => (string) ($row['ip'] ?? ''),
                'created' => $row['date_created'] ?? null,
            ];
        }

        foreach ($resellers as $name) {
            if (isset($out[$name])) {
                continue;
            }

            $config = $this->da->read('CMD_API_SHOW_USER_CONFIG', ['user' => $name]);
            $usage = $this->da->read('CMD_API_SHOW_USER_USAGE', ['user' => $name]);

            $out[$name] = [
                'username' => $name,
                'package' => (string) ($config['package'] ?? ''),
                'suspended' => strcasecmp((string) ($config['suspended'] ?? 'no'), 'yes') === 0,
                // The pool, against the plan they sell from.
                'disk_used_mb' => (float) ($usage['quota'] ?? 0) + ($pools[$name]['used_mb'] ?? 0.0),
                'disk_limit_mb' => Accounts::limit($config['quota'] ?? null),
                'domain' => (string) ($config['domain'] ?? ''),
                'ip' => (string) ($config['ip'] ?? ''),
                'created' => $config['date_created'] ?? null,
            ];
        }

        return array_values($out);
    }

    /** What one reseller's customers use between them; see pools(). */
    private function poolOf(string $reseller): array
    {
        return self::pools($this->da->read('CMD_API_ALL_USER_USAGE'))[$reseller]
            ?? ['used_mb' => 0.0, 'accounts' => 0, 'domains' => 0];
    }

    /**
     * What each reseller's customers use between them, from the mail
     * server's snapshot of every account: one request however many there are.
     *
     * The reseller's own figure is not in it. The mail server counts each
     * account's own files only (measured 2026-09-29: 17,449 MB for the
     * reseller against 59,562 MB across its ten customers), so the pool a
     * reseller sells from is its own usage plus this.
     *
     * Keyed by creator, so it also holds the administrators' customers; only
     * a reseller's name is ever looked up.
     *
     * @param  array<mixed>  $all  CMD_API_ALL_USER_USAGE's answer
     * @return array<string, array{used_mb: float, accounts: int, domains: int}>
     */
    private static function pools(array $all): array
    {
        $pools = [];

        foreach ((array) ($all['users'] ?? []) as $row) {
            if (! is_array($row) || ($row['type'] ?? '') !== 'user' || (string) ($row['creator'] ?? '') === '') {
                continue;
            }

            $creator = (string) $row['creator'];
            $quota = is_array($row['quota'] ?? null) ? $row['quota'] : [];
            $domains = is_array($row['vdomains'] ?? null) ? $row['vdomains'] : [];

            $pools[$creator] ??= ['used_mb' => 0.0, 'accounts' => 0, 'domains' => 0];
            $pools[$creator]['used_mb'] += (float) ($quota['usage'] ?? 0);
            $pools[$creator]['accounts']++;
            $pools[$creator]['domains'] += (int) ($domains['usage'] ?? 0);
        }

        return $pools;
    }

    /**
     * Run one action on the service's account, once every guard agrees.
     *
     * @param  callable(string, array, string): mixed  $call  given the name, its record and the product's kind
     */
    private function act(callable $call, string $notFound = self::NOT_FOUND): string
    {
        $username = trim((string) ($this->params['username'] ?? ''));

        if ($username === '') {
            return 'This service has no username, so there is no account to act on.';
        }

        try {
            $account = $this->account($username, $notFound);
            $kind = $this->productKind();
            $this->refuseOtherKind($username, $account, $kind);
            $this->refuseOtherDomain($username, $account);

            $call($username, $account, $kind);

            return 'success';
        } catch (ApiException $e) {
            return $e->getMessage();
        } catch (\Throwable $e) {
            return 'Unexpected error: '.$e->getMessage();
        }
    }

    /** @param array<string, string> $action */
    private function select(string $username, array $action): void
    {
        $this->da->write('CMD_API_SELECT_USERS', $action + [
            'location' => 'CMD_SELECT_USERS',
            'select0' => $username,
        ]);
    }

    /** Why something did not happen, for the administrator reading the module log. */
    private static function note(string $action, string $username, \Throwable|string $why): void
    {
        if (function_exists('logModuleCall')) {
            logModuleCall('assuredmails', $action, ['username' => $username], is_string($why) ? $why : $why->getMessage(), null, []);
        }
    }
}

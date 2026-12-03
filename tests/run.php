<?php

/**
 * Tests for the parts of the module that do not need WHMCS.
 *
 *   php tests/run.php
 *
 * No framework, on purpose: this repo is a WHMCS module that resellers copy
 * into their own installs, and a vendor directory would only be something for
 * them to delete. Direct mode's actions are run end to end through the
 * module's own entry points, against a mail server and an API scripted on a
 * fake wire (tests/wire.php); a real WHMCS, a real API and a real mail server
 * are still the final word — see README.
 */

declare(strict_types=1);

require __DIR__.'/../modules/servers/assuredmails/lib/ApiException.php';
require __DIR__.'/../modules/servers/assuredmails/lib/Client.php';
require __DIR__.'/../modules/servers/assuredmails/lib/Accounts.php';
require __DIR__.'/../modules/servers/assuredmails/lib/DirectAdmin.php';
require __DIR__.'/../modules/servers/assuredmails/lib/Direct.php';
require __DIR__.'/wire.php';

// The module file itself, for its few WHMCS-free helpers. It refuses to load
// outside WHMCS unless this is defined; nothing here calls into WHMCS.
const WHMCS = true;
require __DIR__.'/../modules/servers/assuredmails/assuredmails.php';

use AssuredMails\Whmcs\Accounts;
use AssuredMails\Whmcs\ApiException;
use AssuredMails\Whmcs\Client;
use AssuredMails\Whmcs\DirectAdmin;
use AssuredMails\Whmcs\Wire;

$passed = 0;
$failed = [];

function check(string $name, callable $test): void
{
    global $passed, $failed;

    try {
        $test();
        $passed++;
    } catch (Throwable $e) {
        $failed[] = "{$name}\n    ".$e->getMessage();
    }
}

function same(mixed $expected, mixed $actual, string $what = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($what !== '' ? "{$what}: " : '').'expected '.var_export($expected, true).', got '.var_export($actual, true));
    }
}

function truthy(bool $condition, string $what): void
{
    if (! $condition) {
        throw new RuntimeException($what);
    }
}

function throws(callable $fn, string $contains = ''): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($contains !== '' && ! str_contains($e->getMessage(), $contains)) {
            throw new RuntimeException("threw, but the message \"{$e->getMessage()}\" lacks \"{$contains}\"");
        }

        return;
    }

    throw new RuntimeException('expected an exception, none was thrown');
}

function base(Client|DirectAdmin $client): string
{
    return (new ReflectionProperty($client, 'base'))->getValue($client);
}

function prop(object $object, string $name): mixed
{
    return (new ReflectionProperty($object, $name))->getValue($object);
}

/**
 * WHMCS's internal API, as far as the module uses it: recorded in the same
 * list as the wire's requests, so the order of the two can be checked.
 */
function localAPI($command, $values = [], $adminUser = null)
{
    Wire::$sent[] = ['method' => 'localAPI', 'path' => (string) $command, 'body' => (array) $values];

    return Wire::$whmcs;
}

/**
 * WHMCS's module log: kept, so a test can see why something was refused. The
 * scrubbing is WHMCS's, so what it was asked to scrub is kept as given.
 */
function logModuleCall($module, $action, $request, $response, $processed = null, $replace = [])
{
    Wire::$log[] = ['action' => (string) $action, 'request' => $request, 'response' => $response, 'replace' => (array) $replace];
}

/** Everything that reached the module log, as one string to search. */
function logged(): string
{
    return implode("\n", array_map(static fn (array $l) => $l['action'].': '.(is_string($l['response']) ? $l['response'] : ''), Wire::$log));
}

// --- usernames --------------------------------------------------------------

check('keeps the name WHMCS generated when it fits', function () {
    same('acmecorp', Accounts::username(['username' => 'acmecorp'], fresh: false));
});

check('lower-cases a name WHMCS generated in capitals', function () {
    same('acmecorp', Accounts::username(['username' => 'AcmeCorp'], fresh: false));
});

check('keeps a name of four to eight characters', function () {
    same('acme', Accounts::username(['username' => 'acme'], fresh: false));
    same('acmecorp', Accounts::username(['username' => 'acmecorp'], fresh: false));
});

check('replaces a name the mail server might refuse', function () {
    foreach (['acme_corp', '1acme', 'ab', 'abc', 'abcdefghi', 'abcdefghijk', ''] as $bad) {
        $made = Accounts::username(['username' => $bad, 'domain' => 'acme.com'], fresh: false);
        truthy($made !== strtolower($bad), "kept the unsuitable \"{$bad}\"");
        truthy(preg_match(Accounts::USERNAME, $made) === 1, "made \"{$made}\" from \"{$bad}\", which does not fit");
    }
});

check('ignores the generated name on a retry, since it was just refused', function () {
    $made = Accounts::username(['username' => 'acmecorp', 'domain' => 'acme.com'], fresh: true);
    truthy($made !== 'acmecorp', 'retried the name that was refused');
});

check('builds from the first label of the domain', function () {
    $made = Accounts::username(['domain' => 'acme.co.uk'], fresh: true);
    truthy(str_starts_with($made, 'acme'), "\"{$made}\" does not start with acme");
    same(8, strlen($made), 'length');
});

check('never starts with a digit', function () {
    $made = Accounts::username(['domain' => '123shop.com'], fresh: true);
    truthy(preg_match(Accounts::USERNAME, $made) === 1, "\"{$made}\" does not fit");
});

check('puts the product prefix first, letters only and at most four', function () {
    $made = Accounts::username(['domain' => 'acme.com', 'configoption3' => 'Am-9xyzq'], fresh: true);
    truthy(str_starts_with($made, 'amxy'), "\"{$made}\" lacks the prefix");
});

check('falls back to the client name, then to nothing at all', function () {
    $named = Accounts::username(['clientsdetails' => ['firstname' => 'Priya', 'lastname' => 'Shah']], fresh: true);
    truthy(str_starts_with($named, 'priyas'), "\"{$named}\"");

    $bare = Accounts::username([], fresh: true);
    truthy(preg_match(Accounts::USERNAME, $bare) === 1, "\"{$bare}\" does not fit");
});

check('two accounts for one domain get different names', function () {
    $seen = [];
    for ($i = 0; $i < 50; $i++) {
        $seen[Accounts::username(['domain' => 'acme.com'], fresh: true)] = true;
    }
    truthy(count($seen) > 45, 'names repeat too often: '.count($seen).' distinct of 50');
});

check('never keeps a reserved name WHMCS generated, and never makes one', function () {
    foreach (['admin', 'root', 'support', 'mailnull', 'chrony', 'wheel', 'users'] as $reserved) {
        $made = Accounts::username(['username' => $reserved, 'domain' => 'acme.com'], fresh: false);
        truthy($made !== $reserved, "kept the reserved \"{$reserved}\"");
        truthy(preg_match(Accounts::USERNAME, $made) === 1, "made \"{$made}\", which does not fit");
    }
});

check('passes over reserved names however they were made, without relying on chance', function () {
    $offers = ['admin', 'mailnull', 'acmexy12'];

    same('acmexy12', Accounts::unreserved(static function () use (&$offers): string {
        return array_shift($offers);
    }));
});

check('makes a fresh name only through that guarantee', function () {
    // mailnull.com gives the stem "mailnu"; a tail of "ll" makes the
    // reserved "mailnull", which must be passed over for the next, "12".
    $tail = ['l', 'l', '1', '2'];

    same('mailnu12', Accounts::username(['domain' => 'mailnull.com'], fresh: true, random: static function () use (&$tail): string {
        return array_shift($tail);
    }));
});

// --- passwords --------------------------------------------------------------

check("keeps WHMCS's password when it is strong enough", function () {
    same('A-perfectly-fine-1', Accounts::password(['password' => 'A-perfectly-fine-1']));
});

check('replaces a short password', function () {
    truthy(Accounts::password(['password' => 'short1']) !== 'short1', 'kept a short password');
});

check('replaces one with characters that have caused trouble', function () {
    foreach (["has'quote12345", 'has"dquote1234', 'has\\backslash12', 'has space 12345'] as $risky) {
        truthy(Accounts::password(['password' => $risky]) !== $risky, "kept \"{$risky}\"");
    }
});

check("replaces WHMCS's password when it lacks a capital, a lower-case letter or a digit", function () {
    foreach (['all-lowercase-no-digits', 'ALL-CAPITALS-NO-DIGITS', 'no-capitals-here-123', 'NO-LOWER-CASE-HERE-123', 'Long-But-No-Digits'] as $weak) {
        truthy(Accounts::password(['password' => $weak]) !== $weak, "kept \"{$weak}\"");
    }
});

check("replaces WHMCS's password when the mail service's rule refuses it", function () {
    // Twelve characters, a capital, a lower-case letter and a digit, and still common.
    truthy(Accounts::password(['password' => 'Password1234']) !== 'Password1234', 'kept Password1234');
    // Or it holds the account or domain name.
    $named = Accounts::password(['password' => 'Custone-2026-xyz', 'username' => 'custone']);
    truthy($named !== 'Custone-2026-xyz', 'kept a password holding the account name');
});

check("the mail service's password rule, the same as dash-api's", function () {
    same(null, Accounts::passwordProblem('Tq7-mazurka-Lp', ['custone', 'acme.co.in']));
    same(null, Accounts::passwordProblem('Coin-flip-77Q', ['x', 'acme.co.in']));
    foreach ([
        'Ab1!xyz' => 'at least 10',
        'alllowercase123' => 'three of',
        'Password123!' => 'too easy',
        'Admin@12345' => 'too easy',
        'Custone-2026-xyz' => 'account or domain',
        'Acme-2026-xyz!' => 'account or domain',
    ] as $weak => $says) {
        $problem = (string) Accounts::passwordProblem($weak, ['custone', 'acme.co.in']);
        truthy(str_contains($problem, $says), "\"{$weak}\" gave \"{$problem}\"");
    }
});

check('a made password always has a capital, a lower-case letter, a digit and a symbol', function () {
    // Drawn without a guarantee, about one in fourteen has no digit, which a
    // mail server enforcing difficult passwords refuses.
    for ($i = 0; $i < 2000; $i++) {
        $p = Accounts::generatePassword();

        foreach (['/[a-z]/' => 'lower-case', '/[A-Z]/' => 'capital', '/[2-9]/' => 'digit', '/[!@#%^*_\-+=]/' => 'symbol'] as $class => $what) {
            truthy(preg_match($class, $p) === 1, "made \"{$p}\" with no {$what}");
        }
    }

    // And from WHMCS's own path.
    for ($i = 0; $i < 200; $i++) {
        truthy(preg_match('/[0-9]/', Accounts::password(['password' => 'short'])) === 1, 'a replacement with no digit');
    }
});

check('the guaranteed characters are not always in the same places', function () {
    $digitsFirst = 0;
    for ($i = 0; $i < 200; $i++) {
        $digitsFirst += ctype_digit(Accounts::generatePassword()[2]) ? 1 : 0;
    }

    truthy($digitsFirst < 150, "the third character was a digit {$digitsFirst} times in 200");
});

check('a made password avoids those characters and lookalikes', function () {
    for ($i = 0; $i < 200; $i++) {
        $p = Accounts::generatePassword();
        same(20, strlen($p), 'length');
        truthy(preg_match('/[\\\\\'"\s0O1lI]/', $p) !== 1, "made \"{$p}\"");
    }
});

// --- storage override -------------------------------------------------------

check('blank storage means the package decides', function () {
    same(null, Accounts::quota(['configoption2' => '']));
    same(null, Accounts::quota([]));
});

check('a whole number of MB is taken as given', function () {
    same(2048, Accounts::quota(['configoption2' => ' 2048 ']));
});

check('anything else is refused with the value named', function () {
    foreach (['0', '-5', '1.5', 'unlimited', '2GB'] as $bad) {
        throws(fn () => Accounts::quota(['configoption2' => $bad]), $bad);
    }
});

// --- formatting -------------------------------------------------------------

check("reads DirectAdmin's Unix timestamp", function () {
    same(date('Y-m-d H:i:s', 1594207404), Accounts::created('1594207404'));
    same('', Accounts::created(null));
    same('', Accounts::created('not a date'));
});

check('describes a package in one line', function () {
    same('Basic — 1 GB, unlimited mailboxes, 5 domains',
        Accounts::describePackage(['name' => 'Basic', 'disk_mb' => 1024, 'mailboxes' => null, 'domains' => 5]));
    same('Big — unlimited storage, 25 mailboxes, unlimited domains',
        Accounts::describePackage(['name' => 'Big', 'disk_mb' => null, 'mailboxes' => 25, 'domains' => null]));
});

check('sizes read naturally', function () {
    same('500 MB', Accounts::size(500));
    same('15 GB', Accounts::size(15360));
    same('1.5 GB', Accounts::size(1536));
});

// --- errors -----------------------------------------------------------------

check("names the first field the API objected to", function () {
    $e = ApiException::fromResponse(422, [
        'message' => 'The given data was invalid.',
        'code' => 'VALIDATION_ERROR',
        'errors' => ['username' => ['The username format is invalid.'], 'email' => ['nope']],
    ]);

    same('The given data was invalid. (username: The username format is invalid.)', $e->getMessage());
    same('VALIDATION_ERROR', $e->errorCode);
});

check('does not repeat a message that already says it', function () {
    $e = ApiException::fromResponse(422, ['message' => 'The password is too short.', 'errors' => ['password' => ['The password is too short.']]]);
    same('The password is too short.', $e->getMessage());
});

check('says something useful when the API says nothing', function () {
    same('The AssuredMails API refused the request (HTTP 502).', ApiException::fromResponse(502, [])->getMessage());
});

check('tells a missing account and a taken name apart', function () {
    truthy(ApiException::fromResponse(404, [])->isNotFound(), '404');
    truthy(ApiException::fromResponse(409, ['code' => 'CONFLICT'])->isConflict(), '409 CONFLICT');
    truthy(! ApiException::fromResponse(422, [])->isConflict(), '422 read as a conflict');
});

check('only a 409 the API calls CONFLICT is a taken name', function () {
    // Direct mode deletes the account it has just made on a taken name, so
    // nothing else may pass for one.
    truthy(! ApiException::fromResponse(409, [])->isConflict(), 'a bare 409, as a proxy might send');
    truthy(! ApiException::fromResponse(409, ['code' => 'NOT_CONFIGURED'])->isConflict(), '409 NOT_CONFIGURED');
    truthy(! ApiException::fromResponse(403, ['code' => 'CONFLICT'])->isConflict(), '403 CONFLICT');
});

check('tells an API not set up for one-click sign-in from every other refusal', function () {
    truthy(ApiException::fromResponse(403, ['code' => 'NOT_CONFIGURED'])->isNotConfigured(), '403 NOT_CONFIGURED');
    truthy(! ApiException::fromResponse(403, ['code' => 'FORBIDDEN'])->isNotConfigured(), '403 FORBIDDEN');
    truthy(! ApiException::fromResponse(403, [])->isNotConfigured(), 'a bare 403, as a firewall might send');
    truthy(! ApiException::fromResponse(409, ['code' => 'NOT_CONFIGURED'])->isNotConfigured(), '409 NOT_CONFIGURED');
});

// --- the client's address ---------------------------------------------------

check('always HTTPS, with the API prefix added', function () {
    same('https://api.example.com/email-hosting', base(Client::fromParams(['serverhostname' => 'api.example.com', 'serverpassword' => 'k'])));
});

check('accepts a pasted URL, scheme and path included', function () {
    foreach (['http://api.example.com', 'https://api.example.com/', 'https://api.example.com/email-hosting/reseller'] as $pasted) {
        same('https://api.example.com/email-hosting', base(Client::fromParams(['serverhostname' => $pasted, 'serverpassword' => 'k'])), $pasted);
    }
});

check('adds a port only when it is not 443', function () {
    same('https://api.example.com:8443/email-hosting', base(Client::fromParams(['serverhostname' => 'api.example.com', 'serverport' => '8443', 'serverpassword' => 'k'])));
    same('https://api.example.com/email-hosting', base(Client::fromParams(['serverhostname' => 'api.example.com', 'serverport' => '443', 'serverpassword' => 'k'])));
});

check('falls back to the IP when there is no hostname', function () {
    same('https://203.0.113.9/email-hosting', base(Client::fromParams(['serverip' => '203.0.113.9', 'serverpassword' => 'k'])));
});

check('refuses to run without a host or a key', function () {
    throws(fn () => Client::fromParams(['serverpassword' => 'k']), 'Hostname');
    throws(fn () => Client::fromParams(['serverhostname' => 'api.example.com']), 'API key');
});

// --- where one-click sign-in may send a customer ---------------------------

check('sends a customer only somewhere secure', function () {
    foreach ([
        'https://panel.assuredmails.com/sso?code=abc' => true,
        'http://localhost:3003/sso?code=abc' => true,
        'http://127.0.0.1/sso' => true,
        // A prefix match on "http://localhost" would have let this through.
        'http://localhost.example.com/sso' => false,
        'http://panel.assuredmails.com/sso' => false,
        'javascript:alert(1)' => false,
        '//example.com/sso' => false,
        '' => false,
    ] as $url => $allowed) {
        same($allowed, assuredmails_isSafeRedirect($url), $url === '' ? '(empty)' : $url);
    }
});

// --- limits as the mail server writes them ---------------------------------

check('reads a limit, with unlimited as null', function () {
    same(null, Accounts::limit('unlimited'));
    same(null, Accounts::limit('UNLIMITED'));
    same(null, Accounts::limit(''));
    same(null, Accounts::limit(null));
    same(512, Accounts::limit('512'));
    same(0, Accounts::limit('0.0'));
    same(13, Accounts::limit('12.6'));
});

check('describes a reseller package as a pool', function () {
    same('Starter — reseller, 10 GB to share, up to 25 accounts',
        Accounts::describeResellerPackage(['name' => 'Starter', 'disk_mb' => 10240, 'accounts' => 25]));
    same('Big — reseller, unlimited storage, unlimited accounts',
        Accounts::describeResellerPackage(['name' => 'Big', 'disk_mb' => null, 'accounts' => null]));
});

// --- which mode a server entry is in ----------------------------------------

check('an API key means reseller mode; anything else is the mail server itself', function () {
    same(false, assuredmails_isDirect(['serverpassword' => 'hmk_abc123']));
    same(false, assuredmails_isDirect(['serverpassword' => '  hmk_abc123 ']));
    same(true, assuredmails_isDirect(['serverpassword' => 'an-admin-password']));
    same(true, assuredmails_isDirect([]));
});

// --- the mail server, in direct mode ----------------------------------------

check("talks to the mail server's own port unless told otherwise", function () {
    $params = ['serverhostname' => 'astra.example.com', 'serverusername' => 'admin', 'serverpassword' => 'pw'];

    // WHMCS hands over the module's default port, 443, when none is set.
    same('https://astra.example.com:2222', base(DirectAdmin::fromParams($params)));
    same('https://astra.example.com:2222', base(DirectAdmin::fromParams($params + ['serverport' => '443'])));
    same('https://astra.example.com:2223', base(DirectAdmin::fromParams($params + ['serverport' => '2223'])));
});

check('takes the mail server however it is written', function () {
    $login = ['serverusername' => 'admin', 'serverpassword' => 'pw'];

    same('https://astra.example.com:2222', base(DirectAdmin::fromParams($login + ['serverhostname' => 'https://Astra.example.com/'])));
    same('https://astra.example.com:2224', base(DirectAdmin::fromParams($login + ['serverhostname' => 'astra.example.com:2224'])));
    same('https://203.0.113.9:2222', base(DirectAdmin::fromParams($login + ['serverip' => '203.0.113.9'])));
    same('astra.example.com', DirectAdmin::host(['serverhostname' => 'HTTPS://astra.example.com/CMD_API_X']));
});

check('will not run without the administrator login', function () {
    throws(fn () => DirectAdmin::fromParams(['serverhostname' => 'astra.example.com', 'serverpassword' => 'pw']), 'administrator');
    throws(fn () => DirectAdmin::fromParams(['serverhostname' => 'astra.example.com', 'serverusername' => 'admin']), 'administrator');
    throws(fn () => DirectAdmin::fromParams(['serverusername' => 'admin', 'serverpassword' => 'pw']), 'Hostname');
});

check('never mints a key with no command list, which the mail server reads as unrestricted', function () {
    $da = DirectAdmin::fromParams(['serverhostname' => 'mail.invalid', 'serverusername' => 'admin', 'serverpassword' => 'pw']);

    // Refused before anything is sent: mail.invalid could not be reached anyway.
    throws(fn () => $da->mintKeyFor('custone', [], 600), 'must name the commands');
});

check("puts the mail server's reason after its headline", function () {
    $da = DirectAdmin::fromParams(['serverhostname' => 'mail.invalid', 'serverusername' => 'admin', 'serverpassword' => 'pw']);
    $assert = new ReflectionMethod($da, 'assertNoError');

    try {
        $assert->invoke($da, ['error' => '1', 'text' => 'Cannot Create Account', 'details' => 'That domain already exists<br>'], 'CMD_API_ACCOUNT_USER');
        throw new RuntimeException('no exception');
    } catch (ApiException $e) {
        same('Cannot Create Account: That domain already exists', $e->getMessage());
    }

    $assert->invoke($da, ['error' => '0', 'text' => 'Created'], 'CMD_API_ACCOUNT_USER');
});

check('a lost reply is told apart from a refusal', function () {
    truthy(ApiException::transport('timed out')->isTransport(), 'transport');
    truthy(! ApiException::fromResponse(500, [])->isTransport(), '500 read as transport');
});

// --- the API's sign-in endpoints, in direct mode ----------------------------

check('finds the API in Access Hash, and sends it no key at all', function () {
    $params = [
        'serverhostname' => 'astra.example.com',
        // The mail server's admin login: must never reach the API.
        'serverpassword' => 'the-admin-password',
        'serveraccesshash' => " https://api.example.com/email-hosting \n",
    ];

    $client = Client::forHandoff($params);

    same('https://api.example.com/email-hosting', base($client));
    same('', prop($client, 'apiKey'));
});

check('says where the API host goes when it is missing', function () {
    throws(fn () => Client::forHandoff(['serverhostname' => 'astra.example.com', 'serverpassword' => 'pw']), 'Access Hash');
});

// --- a fake mail server and API, for the end-to-end checks ------------------
// Ahead of the checks run before the shared secret is defined, which use
// them too: a const exists only once its line has run.

/** A service on a direct-mode server entry, as WHMCS hands it to the module. */
const SERVICE = [
    'serverhostname' => 'mail.invalid',
    'serverip' => '203.0.113.9',
    'serverusername' => 'admin',
    'serverpassword' => 'the-admin-password',
    'serveraccesshash' => 'api.invalid',
    'serviceid' => 7,
    'status' => 'Active',
    'username' => 'custone',
    'password' => 'Service-password-1',
    'domain' => 'acme.com',
    'configoption1' => 'basic',
    'clientsdetails' => ['email' => 'owner@acme.com'],
];

/** A direct-mode server entry, as WHMCS hands it to AdminSingleSignOn: the server's fields and no service. */
const SERVER = [
    'serverhostname' => 'mail.invalid',
    'serverip' => '203.0.113.9',
    'serverusername' => 'admin',
    'serverpassword' => 'the-admin-password',
    'serveraccesshash' => 'api.invalid',
    // WHMCS's default for the module when the entry leaves Port blank.
    'serverport' => '443',
    'serversecure' => 'on',
];

/** The sign-in scope the API asks for: a few of its real commands. */
const SCOPE = ['commands' => ['CMD_API_POP', 'CMD_WEBMAIL_LOGIN', 'change-password'], 'session_minutes' => 720, 'code_seconds' => 60];

const PANEL_LINK = 'https://panel.example.com/sso?code=one-use';

/** The mail server's one-time link into its own interface, as /api/login-keys/urls gives it. */
const ADMIN_LINK = 'https://mail.invalid:2222/api/login/url?key=OneUseAdminKey123';

/** An account record as CMD_API_SHOW_USER_CONFIG gives it. */
function account(string $domain = 'acme.com', string $usertype = 'user', string $creator = 'admin', string $suspended = 'no'): array
{
    return ['usertype' => $usertype, 'creator' => $creator, 'domain' => $domain, 'suspended' => $suspended, 'package' => 'basic'];
}

/** The scripted mail server's answer to CMD_API_SHOW_USER_CONFIG. An unknown name answers HTTP 500, as the real one does. */
function userConfig(array $request): array
{
    $name = (string) ($request['query']['user'] ?? '');

    return isset(Wire::$state['accounts'][$name]) ? [200, Wire::$state['accounts'][$name]] : [500, 'error'];
}

/**
 * A mail server holding these accounts, and the AssuredMails API beside it,
 * on a freshly reset wire. The mail server keeps its accounts in
 * Wire::$state['accounts'] and changes them as the module does: created,
 * deleted, suspended.
 *
 * Its plain `suspend` toggles, as DirectAdmin's does: sent to an account
 * already suspended, it brings it back.
 *
 * @param  array<string, array<string, string>>  $accounts  name => its record
 */
function servers(array $accounts = []): void
{
    Wire::reset();
    Wire::$state['accounts'] = $accounts;

    $ok = [200, 'error=0&text=Done'];
    $ofType = static fn (string $type): array => array_keys(array_filter(
        Wire::$state['accounts'],
        static fn (array $a) => $a['usertype'] === $type,
    ));

    Wire::on('GET', '/api/session/user-config', [200, ['userType' => 'admin']]);
    Wire::on('GET', '/CMD_API_SHOW_ALL_USERS', static fn () => [200, $ofType('user')]);
    Wire::on('GET', '/CMD_API_SHOW_RESELLERS', static fn () => [200, $ofType('reseller')]);
    Wire::on('GET', '/CMD_API_PACKAGES_USER', [200, ['basic']]);
    Wire::on('GET', '/CMD_API_PACKAGES_RESELLER', [200, ['resell']]);

    Wire::on('GET', '/CMD_API_SHOW_USER_CONFIG', static fn (array $r) => userConfig($r));

    Wire::on('POST', '/CMD_API_ACCOUNT_USER', static function (array $r) use ($ok): array {
        Wire::$state['accounts'][$r['body']['username']] = account($r['body']['domain']);

        return $ok;
    });

    Wire::on('POST', '/CMD_API_SELECT_USERS', static function (array $r) use ($ok): array {
        $name = $r['body']['select0'];
        $accounts = &Wire::$state['accounts'];

        if (isset($r['body']['delete'])) {
            unset($accounts[$name]);
        } elseif (isset($r['body']['dosuspend'])) {
            $accounts[$name]['suspended'] = 'yes';
        } elseif (isset($r['body']['dounsuspend'])) {
            $accounts[$name]['suspended'] = 'no';
        } elseif (isset($r['body']['suspend'])) {
            $accounts[$name]['suspended'] = $accounts[$name]['suspended'] === 'yes' ? 'no' : 'yes';
        }

        return $ok;
    });

    Wire::on('POST', '/CMD_API_MODIFY_USER', $ok);
    Wire::on('POST', '/CMD_API_USER_PASSWD', $ok);
    Wire::on('POST', '/api/login-keys/keys', [200, []]);
    Wire::on('POST', '/api/login-keys/urls', static fn (array $r) => [200, [
        'id' => 'abc123', 'url' => ADMIN_LINK, 'created' => gmdate('Y-m-d\TH:i:s\Z'), 'createdBy' => $r['as'], 'expires' => $r['body']['expires'] ?? '',
    ]]);

    Wire::on('GET', '/email-hosting/auth/handoff/scope', [200, SCOPE]);
    Wire::on('POST', '/email-hosting/auth/handoff', [200, ['url' => PANEL_LINK]]);
    Wire::on('POST', '/email-hosting/auth/handoff/route', [200, ['recorded' => true]]);
}

/** Whether anything was sent that could hand an account over: a minted key, or a sign-in. */
function nothingMinted(): void
{
    same([], Wire::requests('POST', '/api/login-keys/keys'), 'keys minted');
    same([], Wire::requests('POST', '/email-hosting/auth/handoff'), 'sign-ins asked for');
}

// --- signing the sign-in requests -------------------------------------------

/**
 * What a client would put on the wire: its headers and the body bytes.
 *
 * @return array{0: list<string>, 1: ?string}
 */
function prepared(Client $client, string $method, ?array $body): array
{
    return (new ReflectionMethod($client, 'prepare'))->invoke($client, $method, $body);
}

/** One header's value, or null when it is not there. */
function headerValue(array $headers, string $name): ?string
{
    foreach ($headers as $line) {
        [$key, $value] = explode(':', $line, 2) + [1 => ''];

        if (strcasecmp(trim($key), $name) === 0) {
            return trim($value);
        }
    }

    return null;
}

// mail.invalid and api.invalid can never resolve, so nothing here reaches a
// network even if a check goes wrong.
const HANDOFF_PARAMS = [
    'serverhostname' => 'mail.invalid',
    'serverpassword' => 'the-admin-password',
    'serveraccesshash' => 'api.invalid',
];

// Must come before ASSUREDMAILS_HANDOFF_SECRET is defined below: a constant
// cannot be undefined again within the run.
check('a sign-in POST without the shared secret says where to define it, before sending anything', function () {
    truthy(! defined('ASSUREDMAILS_HANDOFF_SECRET'), 'the secret is already defined, so this check proves nothing');

    $client = Client::forHandoff(HANDOFF_PARAMS);
    $where = "Define ASSUREDMAILS_HANDOFF_SECRET in WHMCS's configuration.php";

    // Had it got as far as sending, the message would be about reaching
    // api.invalid instead.
    throws(fn () => $client->post('/auth/handoff', ['username' => 'custone', 'key' => 'k']), $where);
    throws(fn () => $client->post('/auth/handoff/route', ['username' => 'custone', 'key' => 'k']), $where);
    throws(fn () => $client->requireHandoffSecret(), $where);

    // The scope is asked for unsigned, so it is not refused.
    [$headers] = prepared($client, 'GET', null);
    same(null, headerValue($headers, 'X-Handoff-Signature'), 'a GET signed');
});

check('without the shared secret, one-click sign-in mints no key and sends nothing at all', function () {
    truthy(! defined('ASSUREDMAILS_HANDOFF_SECRET'), 'the secret is already defined, so this check proves nothing');

    servers(['custone' => account()]);

    same(false, assuredmails_ServiceSingleSignOn(SERVICE)['success']);
    // Not even the account is read: the key the POST could not hand over
    // is never minted.
    same([], Wire::$sent, 'sent');
    truthy(str_contains(logged(), "SingleSignOn: One-click sign-in needs a shared secret. Define ASSUREDMAILS_HANDOFF_SECRET in WHMCS's configuration.php"),
        'the log does not say where to define it: '.logged());
});

check('without the shared secret, Create makes the account but mints no route key and sends the API nothing', function () {
    truthy(! defined('ASSUREDMAILS_HANDOFF_SECRET'), 'the secret is already defined, so this check proves nothing');

    servers();

    same('success', assuredmails_CreateAccount(['username' => 'acmecorp'] + SERVICE));
    same(1, count(Wire::requests('POST', '/CMD_API_ACCOUNT_USER')), 'creates');
    same([], Wire::requests('POST', '/api/login-keys/keys'), 'keys minted');
    same([], array_values(array_filter(Wire::$sent, static fn (array $r) => ($r['host'] ?? '') === 'api.invalid')), 'sent to the API');
    truthy(str_contains(logged(), 'record route: One-click sign-in needs a shared secret. Define ASSUREDMAILS_HANDOFF_SECRET'),
        'the log does not say where to define it: '.logged());
});

check('without the shared secret, Test Connection says where to define it and sends no signed request', function () {
    truthy(! defined('ASSUREDMAILS_HANDOFF_SECRET'), 'the secret is already defined, so this check proves nothing');

    servers();

    $result = assuredmails_TestConnection(SERVICE);

    same(false, $result['success']);
    truthy(str_contains($result['error'], "One-click sign-in will not work: One-click sign-in needs a shared secret. Define ASSUREDMAILS_HANDOFF_SECRET in WHMCS's configuration.php"),
        "said \"{$result['error']}\"");
    same([], Wire::requests('POST', '/email-hosting/auth/handoff'), 'a signed request sent');
});

check("without the shared secret, the administrator's sign-in still works, and sends the API nothing", function () {
    truthy(! defined('ASSUREDMAILS_HANDOFF_SECRET'), 'the secret is already defined, so this check proves nothing');

    servers();

    // The secret is for the API's sign-in endpoints; this only asks the mail server.
    same(['success' => true, 'redirectTo' => ADMIN_LINK], assuredmails_AdminSingleSignOn(SERVER));
    same(['mail.invalid'], array_values(array_unique(array_map(static fn (array $r) => $r['host'], Wire::$sent))), 'hosts reached');
});

define('ASSUREDMAILS_HANDOFF_SECRET', 'the-secret-shared-with-the-api');

check('signs a sign-in POST over exactly the bytes it sends', function () {
    $client = Client::forHandoff(HANDOFF_PARAMS);
    $body = [
        'host' => 'mail.invalid',
        'username' => 'custone',
        'key_id' => 'whmcsabc123',
        'key' => 'a/key+with "characters" json escapes',
        'expires_at' => '2026-10-19T12:00:00Z',
    ];

    [$headers, $payload] = prepared($client, 'POST', $body);

    same(json_encode($body), $payload, 'the body sent');

    $timestamp = (string) headerValue($headers, 'X-Handoff-Timestamp');
    truthy(ctype_digit($timestamp), "timestamp \"{$timestamp}\" is not unix seconds");
    truthy(abs(time() - (int) $timestamp) <= 2, "timestamp {$timestamp} is not now");

    // Worked out here independently, the way the API checks it.
    same(
        hash_hmac('sha256', $timestamp."\n".$payload, 'the-secret-shared-with-the-api'),
        headerValue($headers, 'X-Handoff-Signature'),
        'signature',
    );

    // Still no key of any kind: only the signature proves the caller.
    same(null, headerValue($headers, 'X-API-Key'), 'an API key');
});

check('signs an empty POST body as the bytes it is', function () {
    [$headers, $payload] = prepared(Client::forHandoff(HANDOFF_PARAMS), 'POST', []);

    same('[]', $payload);
    same(
        hash_hmac('sha256', headerValue($headers, 'X-Handoff-Timestamp')."\n[]", 'the-secret-shared-with-the-api'),
        headerValue($headers, 'X-Handoff-Signature'),
    );
});

check('asks for the scope without signing it', function () {
    [$headers, $payload] = prepared(Client::forHandoff(HANDOFF_PARAMS), 'GET', null);

    same(null, $payload);
    same(null, headerValue($headers, 'X-Handoff-Timestamp'), 'timestamp on a GET');
    same(null, headerValue($headers, 'X-Handoff-Signature'), 'signature on a GET');
});

check("a reseller's client never signs, secret or not", function () {
    $client = Client::fromParams(['serverhostname' => 'api.invalid', 'serverpassword' => 'hmk_abc123']);
    [$headers] = prepared($client, 'POST', ['username' => 'custone']);

    same('hmk_abc123', headerValue($headers, 'X-API-Key'));
    same(null, headerValue($headers, 'X-Handoff-Signature'), 'a reseller request signed');

    // Nothing to require of a client that does not sign.
    $client->requireHandoffSecret();
});

check('with the secret defined, the sign-in client is ready', function () {
    Client::forHandoff(HANDOFF_PARAMS)->requireHandoffSecret();
});

check("creates a reseller's customer without the client's email, so the mail server's notices reach the reseller", function () {
    Wire::reset();
    Wire::on('POST', '/email-hosting/reseller/users', [201, ['message' => 'Account created.', 'username' => 'acmecorp']]);

    same('success', assuredmails_CreateAccount([
        'serverhostname' => 'api.invalid', 'serverpassword' => 'hmk_abc123',
        'serviceid' => 7, 'username' => 'acmecorp', 'password' => 'Service-password-1',
        'domain' => 'acme.com', 'configoption1' => 'basic',
        'clientsdetails' => ['email' => 'owner@acme.com'],
    ]));

    $created = Wire::requests('POST', '/email-hosting/reseller/users');
    same(1, count($created));
    same('acmecorp', $created[0]['body']['username'] ?? null);
    same(false, array_key_exists('email', $created[0]['body']), 'sent an email');
    truthy(! str_contains((string) $created[0]['raw'], 'owner@acme.com'), "the client's address went out");
});

// --- direct mode, end to end over the fake wire -----------------------------

check("one-click sign-in mints the customer's own key and hands only that to the API", function () {
    servers(['custone' => account()]);

    same(['success' => true, 'redirectTo' => PANEL_LINK], assuredmails_ServiceSingleSignOn(SERVICE));

    $minted = Wire::requests('POST', '/api/login-keys/keys');
    same(1, count($minted), 'keys minted');
    same('admin|custone', $minted[0]['as'], 'minted as');
    same(SCOPE['commands'], $minted[0]['body']['allowCommands'], 'commands');
    same(false, $minted[0]['body']['allowLogin'], 'allowLogin');

    $handoff = Wire::requests('POST', '/email-hosting/auth/handoff');
    same(1, count($handoff), 'sign-ins asked for');
    same('custone', $handoff[0]['body']['username']);
    same($minted[0]['body']['password'], $handoff[0]['body']['key'], 'the key handed over');

    // Nothing the API is sent signs in with the administrator's login.
    foreach (Wire::$sent as $request) {
        if (($request['host'] ?? '') === 'api.invalid') {
            same('', $request['as'], 'a login sent to the API');
        }
    }
});

check('creates the account with the ordered domain, and records the name on the service', function () {
    servers();

    same('success', assuredmails_CreateAccount(['username' => 'acmecorp', 'configoption2' => '2048'] + SERVICE));

    $created = Wire::requests('POST', '/CMD_API_ACCOUNT_USER');
    same(1, count($created), 'accounts created');
    same('acmecorp', $created[0]['body']['username']);
    same('acme.com', $created[0]['body']['domain']);
    same('203.0.113.9', $created[0]['body']['ip']);
    same('no', $created[0]['body']['notify']);

    same(1, count(Wire::requests('POST', '/email-hosting/auth/handoff/route')), 'routes recorded');
    same('2048', Wire::requests('POST', '/CMD_API_MODIFY_USER')[0]['body']['quota'] ?? null, 'storage override');

    $recorded = Wire::requests('localAPI', 'UpdateClientProduct');
    same(1, count($recorded), 'service updates');
    same('acmecorp', $recorded[0]['body']['serviceusername']);
});

check('suspends, unsuspends, and changes the password of the right account', function () {
    servers(['custone' => account()]);

    same('success', assuredmails_SuspendAccount(SERVICE));
    same('success', assuredmails_UnsuspendAccount(SERVICE));
    same('success', assuredmails_ChangePassword(SERVICE));

    foreach (Wire::$sent as $request) {
        if (isset($request['body']['select0'])) {
            same('custone', $request['body']['select0']);
        }
    }

    same('custone', Wire::requests('POST', '/CMD_API_USER_PASSWD')[0]['body']['username'] ?? null);
});

check('a password change the rule refuses is answered before anything is sent', function () {
    servers(['custone' => account()]);
    $said = assuredmails_ChangePassword(['password' => 'Password123!'] + SERVICE);
    truthy(str_contains($said, 'too easy'), "said \"{$said}\"");
    same([], Wire::requests('POST', '/CMD_API_USER_PASSWD'));

    // A reseller's WHMCS, through the API: refused the same way, nothing sent.
    servers();
    $reseller = ['serverhostname' => 'api.invalid', 'serverpassword' => 'hmk_abc123', 'username' => 'custone', 'password' => 'weakpass1'];
    truthy(str_contains(assuredmails_ChangePassword($reseller), 'at least 10'), 'reseller path not refused');
    same([], Wire::$sent);
});

check('one-click sign-in sends nothing at all for a service that is not Active', function () {
    foreach (['Pending', 'Suspended', 'Terminated', 'Cancelled', 'Fraud', ''] as $status) {
        servers(['custone' => account()]);

        $result = assuredmails_ServiceSingleSignOn(['status' => $status] + SERVICE);

        same(false, $result['success'], "signed in a {$status} service");
        same([], Wire::$sent, "sent for a {$status} service");
    }

    truthy(str_contains(assuredmails_ServiceSingleSignOn(['status' => 'Suspended'] + SERVICE)['errorMsg'], 'suspended'), 'not told it is suspended');

    // A reseller's WHMCS, too.
    servers();
    $reseller = ['serverhostname' => 'api.invalid', 'serverpassword' => 'hmk_abc123', 'username' => 'custone', 'status' => 'Terminated'];
    same(false, assuredmails_ServiceSingleSignOn($reseller)['success']);
    same([], Wire::$sent, 'sent for a terminated reseller-mode service');
});

check('the client area offers Manage email only for an Active service', function () {
    same(true, assuredmails_ClientArea(SERVICE)['templateVariables']['assuredmailsActive'] ?? null, 'Active');

    $suspended = assuredmails_ClientArea(['status' => 'Suspended'] + SERVICE)['templateVariables'];
    same(false, $suspended['assuredmailsActive'] ?? null, 'Suspended');
    truthy(str_contains((string) ($suspended['assuredmailsInactive'] ?? ''), 'suspended'), 'no note in place of the button');

    // The link sits inside a block only an Active service opens.
    $template = (string) file_get_contents(__DIR__.'/../modules/servers/assuredmails/templates/overview.tpl');
    $link = (int) strpos($template, 'dosinglesignon=1');
    $open = (int) strrpos(substr($template, 0, $link), '{if ');
    $condition = substr($template, $open, (int) strpos($template, '}', $open) - $open + 1);
    $between = substr($template, $open, $link - $open);

    truthy(str_contains($condition, '$assuredmailsActive'), "the link is under {$condition}");
    truthy(! str_contains($between, '{/if}') && ! str_contains($between, '{else}'), 'that block closes before the link');
});

check("one-click sign-in mints nothing for an account the module would not manage", function () {
    foreach ([
        "a reseller's customer" => [['custone' => account(creator: 'resone'), 'resone' => account('res.com', 'reseller')], 'belongs to the reseller resone'],
        'an administrator' => [['custone' => account(usertype: 'admin')], 'not a customer or reseller'],
        'a name not on the server' => [[], 'no account named custone'],
    ] as $what => [$accounts, $reason]) {
        servers($accounts);

        $result = assuredmails_ServiceSingleSignOn(SERVICE);

        same(false, $result['success'], "signed in to {$what}");
        nothingMinted();
        truthy(str_contains(logged(), $reason), "the log does not say why for {$what}: ".logged());
    }
});

check('one-click sign-in mints nothing for an account suspended on the mail server', function () {
    servers(['custone' => account(suspended: 'yes')]);

    $result = assuredmails_ServiceSingleSignOn(SERVICE);

    same(false, $result['success']);
    truthy(str_contains($result['errorMsg'], 'suspended'), "told \"{$result['errorMsg']}\"");
    nothingMinted();
});

check('refuses a sign-in scope whose key could rewrite its own limits', function () {
    foreach (['CMD_API_LOGIN_KEYS', 'cmd_login_keys', 'login-keys', 'ALL_USER', 'ALL_RESELLER'] as $widening) {
        servers(['custone' => account()]);
        Wire::on('GET', '/email-hosting/auth/handoff/scope', [200, ['commands' => [...SCOPE['commands'], $widening]] + SCOPE]);

        same(false, assuredmails_ServiceSingleSignOn(SERVICE)['success'], "signed in with {$widening}");
        nothingMinted();
        truthy(str_contains(logged(), 'change its own limits'), "the log does not say why for {$widening}");
    }
});

check('refuses a sign-in key that would outlive any panel session', function () {
    servers(['custone' => account()]);
    // About a hundred years.
    Wire::on('GET', '/email-hosting/auth/handoff/scope', [200, ['session_minutes' => 52560000] + SCOPE]);

    same(false, assuredmails_ServiceSingleSignOn(SERVICE)['success']);
    nothingMinted();
    truthy(str_contains(logged(), 'outlive'), 'the log does not say why');
});

/** What the mail server now says about an account, or null when it has none by that name. */
function onServer(string $name): ?array
{
    try {
        return DirectAdmin::fromParams(SERVICE)->read('CMD_API_SHOW_USER_CONFIG', ['user' => $name]);
    } catch (ApiException) {
        return null;
    }
}

check('suspends with the definitive form, never the toggle', function () {
    servers(['custone' => account()]);

    same('success', assuredmails_SuspendAccount(SERVICE));

    $sent = Wire::requests('POST', '/CMD_API_SELECT_USERS');
    same(1, count($sent), 'requests');
    same('yes', $sent[0]['body']['dosuspend'] ?? null, 'dosuspend');
    truthy(! array_key_exists('suspend', $sent[0]['body']), 'sent the toggle');
    same('yes', onServer('custone')['suspended'] ?? null, 'suspended');

    same('success', assuredmails_UnsuspendAccount(SERVICE));

    $sent = Wire::requests('POST', '/CMD_API_SELECT_USERS');
    same('yes', $sent[1]['body']['dounsuspend'] ?? null, 'dounsuspend');
    truthy(! array_key_exists('suspend', $sent[1]['body']), 'sent the toggle');
    same('no', onServer('custone')['suspended'] ?? null, 'active again');
});

check('suspending twice leaves it suspended, and unsuspending twice leaves it active', function () {
    // Suspended by hand on the mail server, or by a suspend whose reply was
    // lost: the next one must not bring it back.
    servers(['custone' => account(suspended: 'yes')]);

    same('success', assuredmails_SuspendAccount(SERVICE));
    same('yes', onServer('custone')['suspended'] ?? null, 'a second suspend brought it back');
    same([], Wire::requests('POST', '/CMD_API_SELECT_USERS'), 'sent to an account already suspended');

    // Restored by hand before the customer paid: the payment must not
    // suspend it again.
    servers(['custone' => account(suspended: 'no')]);

    same('success', assuredmails_UnsuspendAccount(SERVICE));
    same('no', onServer('custone')['suspended'] ?? null, 'a second unsuspend suspended it');
    same([], Wire::requests('POST', '/CMD_API_SELECT_USERS'), 'sent to an account already active');
});

/** Where in the run something happened: the first request or localAPI call to PATH. */
function when(string $path): int
{
    foreach (Wire::$sent as $i => $request) {
        if ($request['path'] === $path) {
            return $i;
        }
    }

    throw new RuntimeException("nothing was sent to {$path}");
}

/** The API's answer when the name is recorded on another mail server, as dash-api sends it. */
const ROUTE_TAKEN = [409, ['message' => 'That name belongs to an account on another mail server.', 'code' => 'CONFLICT', 'status' => 409]];

check("records the new name on the service before creating it, so a failed create never leaves a stranger's there", function () {
    // WHMCS generated acmecorp, and an unrelated account already has it.
    servers(['acmecorp' => account('other.com')]);
    Wire::on('POST', '/CMD_API_ACCOUNT_USER', [200, 'error=1&text=Cannot Create Account&details=That domain already exists']);

    same('Cannot Create Account: That domain already exists', assuredmails_CreateAccount(['username' => 'acmecorp'] + SERVICE));

    $created = Wire::requests('POST', '/CMD_API_ACCOUNT_USER');
    same(1, count($created), 'creates tried');
    $name = $created[0]['body']['username'];
    truthy($name !== 'acmecorp', 'tried to create the name already taken');

    // The service now names the account that failed to be made — which does
    // not exist, so Terminate finds nothing — not the stranger's.
    $recorded = Wire::requests('localAPI', 'UpdateClientProduct');
    same(1, count($recorded), 'service updates');
    same($name, $recorded[0]['body']['serviceusername'], 'the name on the service');
    same($created[0]['body']['passwd'], $recorded[0]['body']['servicepassword'], 'the password on the service');
    truthy(when('UpdateClientProduct') < when('/CMD_API_ACCOUNT_USER'), 'recorded only after the create');
});

check('creates nothing when WHMCS cannot record the name', function () {
    servers();
    Wire::$whmcs = ['result' => 'error', 'message' => 'Service ID Not Found'];

    $result = assuredmails_CreateAccount(['username' => 'acmecorp'] + SERVICE);

    truthy(str_contains($result, 'Service ID Not Found') && str_contains($result, 'Nothing was created'), "said \"{$result}\"");
    same([], Wire::requests('POST', '/CMD_API_ACCOUNT_USER'), 'created');
});

check('an account left behind by a route conflict is not passed off as ready to activate', function () {
    // Made by an earlier attempt for this order, whose name the API has on
    // another mail server, and whose cleanup never finished.
    servers(['custone' => account()]);
    Wire::on('POST', '/email-hosting/auth/handoff/route', ROUTE_TAKEN);

    $result = assuredmails_CreateAccount(SERVICE);

    truthy(str_contains($result, 'another mail server') && str_contains($result, 'Delete custone'), "said \"{$result}\"");
    truthy(! str_contains($result, 'set the service Active'), "told to activate it: \"{$result}\"");
    same([], Wire::requests('POST', '/CMD_API_ACCOUNT_USER'), 'created again');

    // Routed here, the earlier attempt's account is still the one to keep.
    servers(['custone' => account()]);
    truthy(str_contains(assuredmails_CreateAccount(SERVICE), 'set the service Active'), 'no longer told to activate it');
    same([], Wire::requests('POST', '/CMD_API_ACCOUNT_USER'), 'created again');
});

check("an earlier attempt's account is checked with the same guard as every action", function () {
    servers(['custone' => account(creator: 'resone'), 'resone' => account('res.com', 'reseller')]);

    truthy(str_contains(assuredmails_CreateAccount(SERVICE), 'belongs to the reseller resone'), 'not refused');
    same([], Wire::requests('POST', '/email-hosting/auth/handoff/route'), 'routed');
});

check("a service's own account that cannot be read is neither renamed nor made again", function () {
    // An earlier attempt made acmecorp for this order; reading it now fails.
    foreach ([
        'a timeout' => 'Operation timed out after 30001 milliseconds',
        'a mail-server error' => [200, 'error=1&text=Unable to read the user configuration'],
        // A 200 with nothing usable in it is as unreadable.
        'an empty body' => [200, ''],
        'a login page' => [200, '<html>Login</html>'],
        'a bare result' => [200, ['result' => 'ok']],
    ] as $what => $failure) {
        servers(['acmecorp' => account()]);
        $reads = 0;
        Wire::on('GET', '/CMD_API_SHOW_USER_CONFIG', static function (array $r) use (&$reads, $failure): array|string {
            return ++$reads === 1 ? $failure : userConfig($r);
        });

        $result = assuredmails_CreateAccount(['username' => 'acmecorp'] + SERVICE);

        truthy(str_contains($result, 'Could not check the existing account acmecorp on the mail server')
            && str_contains($result, 'try Create again'), "{$what}: said \"{$result}\"");
        same([], Wire::requests('localAPI', 'UpdateClientProduct'), "{$what}: the service renamed");
        same([], Wire::requests('POST', '/CMD_API_ACCOUNT_USER'), "{$what}: created");

        // The retry finds it, and keeps it.
        $retry = assuredmails_CreateAccount(['username' => 'acmecorp'] + SERVICE);

        truthy(str_contains($retry, 'acmecorp for acme.com already exists'), "{$what}: the retry said \"{$retry}\"");
        same([], Wire::requests('localAPI', 'UpdateClientProduct'), "{$what}: the retry renamed the service");
        same([], Wire::requests('POST', '/CMD_API_ACCOUNT_USER'), "{$what}: the retry created");
    }
});

check('a route conflict whose cleanup fails names the account to delete by hand', function () {
    servers();
    Wire::on('POST', '/email-hosting/auth/handoff/route', ROUTE_TAKEN);
    Wire::on('POST', '/CMD_API_SELECT_USERS', [200, 'error=1&text=Cannot delete the account']);

    $result = assuredmails_CreateAccount(['username' => 'acmecorp'] + SERVICE);

    truthy(str_contains($result, 'acmecorp') && str_contains($result, 'by hand') && str_contains($result, 'Cannot delete the account'), "said \"{$result}\"");
    same(1, count(Wire::requests('POST', '/CMD_API_ACCOUNT_USER')), 'went on to create another');
    same('acmecorp', Wire::requests('localAPI', 'UpdateClientProduct')[0]['body']['serviceusername'] ?? null, 'the service names the account left behind');
});

check('a route conflict whose cleanup reply was lost, but which did delete, moves on to another name', function () {
    servers();
    $routes = 0;
    Wire::on('POST', '/email-hosting/auth/handoff/route', static function () use (&$routes): array {
        return ++$routes === 1 ? ROUTE_TAKEN : [200, ['recorded' => true]];
    });
    Wire::on('POST', '/CMD_API_SELECT_USERS', static function (array $r): string {
        unset(Wire::$state['accounts'][$r['body']['select0']]);

        return 'Operation timed out after 90001 milliseconds';
    });

    same('success', assuredmails_CreateAccount(['username' => 'acmecorp'] + SERVICE));

    $created = Wire::requests('POST', '/CMD_API_ACCOUNT_USER');
    same(2, count($created), 'creates');
    same(null, onServer('acmecorp'), 'the conflicting account');

    $recorded = Wire::requests('localAPI', 'UpdateClientProduct');
    same($created[1]['body']['username'], end($recorded)['body']['serviceusername'], 'the name on the service');
});

check('a 409 the API does not call CONFLICT never deletes the account just made', function () {
    // A proxy can answer 409 for anything, and any other code is some other
    // refusal. Neither says the name is on another mail server.
    foreach ([
        'no code, as a proxy might send' => [409, ['message' => 'Conflict']],
        'another code' => [409, ['message' => 'Something else is in the way.', 'code' => 'NOT_CONFIGURED']],
    ] as $what => $answer) {
        servers();
        Wire::on('POST', '/email-hosting/auth/handoff/route', $answer);

        same('success', assuredmails_CreateAccount(['username' => 'acmecorp'] + SERVICE), $what);
        same(1, count(Wire::requests('POST', '/CMD_API_ACCOUNT_USER')), "{$what}: creates");
        same([], Wire::requests('POST', '/CMD_API_SELECT_USERS'), "{$what}: deleted");
        truthy(onServer('acmecorp') !== null, "{$what}: the account is gone");
    }
});

/** dash-api's answer on both sign-in POSTs while it has no MAILBOX_HANDOFF_SECRET. */
const NOT_CONFIGURED = [403, ['message' => 'One-click sign-in from WHMCS is not configured on this server.', 'code' => 'NOT_CONFIGURED', 'status' => 403]];

check('an API not set up for one-click sign-in is never a taken name, and says what to set', function () {
    servers();
    Wire::on('POST', '/email-hosting/auth/handoff/route', NOT_CONFIGURED);

    // The account is fine; only the route waits.
    same('success', assuredmails_CreateAccount(['username' => 'acmecorp'] + SERVICE));
    same(1, count(Wire::requests('POST', '/CMD_API_ACCOUNT_USER')), 'creates');
    same([], Wire::requests('POST', '/CMD_API_SELECT_USERS'), 'deleted');
    truthy(str_contains(logged(), 'record route: Not recorded: the AssuredMails API has no MAILBOX_HANDOFF_SECRET'), 'the log does not say what to set: '.logged());

    // An earlier attempt's account is still one to activate, not one to delete.
    servers(['custone' => account()]);
    Wire::on('POST', '/email-hosting/auth/handoff/route', NOT_CONFIGURED);

    $result = assuredmails_CreateAccount(SERVICE);

    truthy(str_contains($result, 'set the service Active') && ! str_contains($result, 'another mail server'), "said \"{$result}\"");
});

check('one-click sign-in tells the customer it is not set up when the API says so', function () {
    foreach ([
        'no secret' => NOT_CONFIGURED,
        'no panel URL' => [403, ['message' => 'One-click sign-in is not configured on this server.', 'code' => 'NOT_CONFIGURED', 'status' => 403]],
    ] as $what => $answer) {
        servers(['custone' => account()]);
        Wire::on('POST', '/email-hosting/auth/handoff', $answer);

        $result = assuredmails_ServiceSingleSignOn(SERVICE);

        same(false, $result['success'], $what);
        // Asking again changes nothing, so the customer is not told to.
        truthy(str_contains($result['errorMsg'], 'not set up') && ! str_contains($result['errorMsg'], 'try again'), "{$what}: told \"{$result['errorMsg']}\"");
        truthy(str_contains(logged(), 'MAILBOX_HANDOFF_SECRET') && str_contains(logged(), 'MAILBOX_PANEL_URL')
            && str_contains(logged(), $answer[1]['message']), "{$what}: the log does not say what to set: ".logged());
    }

    // Any other refusal is still the usual try-again.
    servers(['custone' => account()]);
    Wire::on('POST', '/email-hosting/auth/handoff', [403, ['message' => 'Forbidden']]);
    truthy(str_contains(assuredmails_ServiceSingleSignOn(SERVICE)['errorMsg'], 'try again'), 'a bare 403 read as not set up');
});

/** Test Connection on a direct-mode server whose API answers the signed test request so. */
function testConnection(array|string $answer): array
{
    servers();
    Wire::on('POST', '/email-hosting/auth/handoff', $answer);

    return assuredmails_TestConnection(SERVICE);
}

check('Test Connection proves the shared secret with a signed sign-in request that holds nothing', function () {
    // What the API gives an empty body once the signature has held.
    $invalid = [422, ['message' => 'The host field is required.', 'code' => 'VALIDATION_ERROR', 'errors' => ['host' => ['The host field is required.']]]];

    same(['success' => true, 'error' => ''], testConnection($invalid));

    $sent = Wire::requests('POST', '/email-hosting/auth/handoff');
    same(1, count($sent), 'test requests');
    truthy(preg_match('/^\{"probe":"[0-9a-f]{16}"\}$/', $sent[0]['raw']) === 1, 'the body is a probe field: '.$sent[0]['raw']);

    $timestamp = (string) headerValue($sent[0]['headers'], 'X-Handoff-Timestamp');
    same(
        hash_hmac('sha256', $timestamp."\n".$sent[0]['raw'], 'the-secret-shared-with-the-api'),
        headerValue($sent[0]['headers'], 'X-Handoff-Signature'),
        'the signature on the wire',
    );

    // Pressed again at once: a different body, so a different signature, and
    // the API's replay check cannot mistake it for the first.
    testConnection($invalid);
    $again = Wire::requests('POST', '/email-hosting/auth/handoff');
    truthy($again[count($again) - 1]['raw'] !== $sent[0]['raw'], 'the second press signed the same body');

    // No account named, so nothing minted and no mail-server account read.
    same([], Wire::requests('POST', '/api/login-keys/keys'), 'keys minted');
    same([], Wire::requests('GET', '/CMD_API_SHOW_USER_CONFIG'), 'accounts read');
});

check('Test Connection says which side to fix when the signature is not taken', function () {
    foreach ([
        'the secrets differ' => [
            [401, ['message' => 'The request is not signed by a billing system this server trusts.', 'code' => 'UNAUTHORIZED', 'status' => 401]],
            ["ASSUREDMAILS_HANDOFF_SECRET in WHMCS's configuration.php differs from MAILBOX_HANDOFF_SECRET on the API", "set it here to the API's value", 'not signed by a billing system'],
        ],
        "this side's clock is out" => [
            [401, ['message' => "The request's timestamp is more than 60 seconds from this server's clock.", 'code' => 'UNAUTHORIZED', 'status' => 401]],
            ["refused this WHMCS's signature", "Unless its words below are about the timestamp (then set WHMCS's clock right)", 'more than 60 seconds'],
        ],
        'the API has no secret' => [
            NOT_CONFIGURED,
            ['the AssuredMails API has no MAILBOX_HANDOFF_SECRET', "to the same value as ASSUREDMAILS_HANDOFF_SECRET in WHMCS's configuration.php", 'nothing needs changing in WHMCS'],
        ],
        'a firewall in the way' => [[403, '<html>Forbidden</html>'], ['HTTP 403']],
        'a limiter' => [[429, ['message' => 'Too Many Attempts.', 'code' => 'RATE_LIMITED']], ['HTTP 429', 'Too Many Attempts.']],
        'an answer that is not the API' => [[200, ['ok' => true]], ['accepted a signed sign-in request with nothing in it', 'Access Hash']],
    ] as $what => [$answer, $says]) {
        $result = testConnection($answer);

        same(false, $result['success'], "passed with {$what}");

        foreach ($says as $part) {
            truthy(str_contains($result['error'], 'One-click sign-in will not work: ') && str_contains($result['error'], $part), "{$what}: said \"{$result['error']}\"");
        }
    }

    // Only a 403 the API calls NOT_CONFIGURED says the API has no secret.
    truthy(! str_contains(testConnection([403, ['message' => 'Forbidden', 'code' => 'FORBIDDEN']])['error'], 'has no MAILBOX_HANDOFF_SECRET'), 'a 403 FORBIDDEN read as no secret');
});

check('will not change an account made for a different domain than the service', function () {
    servers(['custone' => account('other.com')]);

    foreach ([
        'Suspend' => fn () => assuredmails_SuspendAccount(SERVICE),
        'Unsuspend' => fn () => assuredmails_UnsuspendAccount(SERVICE),
        'Terminate' => fn () => assuredmails_TerminateAccount(SERVICE),
        'ChangePassword' => fn () => assuredmails_ChangePassword(SERVICE),
        'ChangePackage' => fn () => assuredmails_ChangePackage(SERVICE),
    ] as $what => $run) {
        $result = $run();

        truthy(str_contains($result, 'acme.com') && str_contains($result, "Check the service's username"), "{$what} said \"{$result}\"");
        // The message can reach a customer, so the other account's domain stays out of it.
        truthy(! str_contains($result, 'other.com'), "{$what} named the other account's domain");
    }

    foreach (['/CMD_API_SELECT_USERS', '/CMD_API_USER_PASSWD', '/CMD_API_MODIFY_USER'] as $write) {
        same([], Wire::requests('POST', $write), "sent {$write}");
    }

    // Case and spacing aside, a match is a match.
    servers(['custone' => account('Acme.COM')]);
    same('success', assuredmails_SuspendAccount(['domain' => ' ACME.com '] + SERVICE));

    // A service with no domain recorded has nothing to compare.
    servers(['custone' => account('other.com')]);
    same('success', assuredmails_SuspendAccount(['domain' => ''] + SERVICE));

    // Sign-in is left out: an account's primary domain can change on the
    // mail server, and the customer must still get in.
    servers(['custone' => account('other.com')]);
    same(true, assuredmails_ServiceSingleSignOn(SERVICE)['success'], 'sign-in refused over the domain');
});

check('a bad storage override is refused before the package is changed', function () {
    servers(['custone' => account()]);

    $result = assuredmails_ChangePackage(['configoption2' => '2GB'] + SERVICE);

    truthy(str_contains($result, '"2GB"'), "said \"{$result}\"");
    same([], Wire::requests('POST', '/CMD_API_MODIFY_USER'), 'changed the package anyway');

    // A good one goes after the package, since applying a package resets storage.
    servers(['custone' => account()]);
    same('success', assuredmails_ChangePackage(['configoption2' => '4096'] + SERVICE));

    $writes = Wire::requests('POST', '/CMD_API_MODIFY_USER');
    same('package', $writes[0]['body']['action'] ?? null, 'first');
    same('4096', $writes[1]['body']['quota'] ?? null, 'then');

    // A reseller package has no override, so the field is not read for one.
    servers(['custone' => account(usertype: 'reseller')]);
    Wire::on('POST', '/CMD_API_MODIFY_RESELLER', [200, 'error=0&text=Done']);
    same('success', assuredmails_ChangePackage(['configoption1' => 'resell', 'configoption2' => '2GB'] + SERVICE));
});

check("will not act on a reseller's customer, or on the administrator", function () {
    servers(['custone' => account(creator: 'resone'), 'resone' => account('res.com', 'reseller'), 'boss' => account('boss.com', 'admin')]);

    truthy(str_contains(assuredmails_TerminateAccount(SERVICE), 'belongs to the reseller resone'), 'terminated a reseller\'s customer');
    truthy(str_contains(assuredmails_SuspendAccount(['username' => 'boss'] + SERVICE), 'not a customer or reseller'), 'suspended an administrator');
    same([], Wire::requests('POST', '/CMD_API_SELECT_USERS'), 'selected');
});

/**
 * Accounts no service of the product could have made, each with what the
 * refusal says: the wrong kind for the product, or another login's.
 *
 * @return array<string, array{0: array<string, array<string, string>>, 1: array<string, mixed>, 2: string}>
 */
function otherKinds(): array
{
    return [
        'a reseller, under an email-account product' => [['custone' => account(usertype: 'reseller')], [], 'is a reseller account, but this product sells email accounts'],
        'an email account, under a reseller product' => [['custone' => account()], ['configoption1' => 'resell'], 'is an email account, but this product sells reseller accounts'],
        'an email account another administrator made' => [['custone' => account(creator: 'otheradmin')], [], "not made by this server's administrator login"],
        'a reseller another administrator made' => [['custone' => account(usertype: 'reseller', creator: 'otheradmin')], ['configoption1' => 'resell'], "not made by this server's administrator login"],
    ];
}

check('changes only the kind of account the product sells, made by this login', function () {
    foreach (otherKinds() as $what => [$accounts, $product, $reason]) {
        foreach ([
            'Suspend' => fn () => assuredmails_SuspendAccount($product + SERVICE),
            'Unsuspend' => fn () => assuredmails_UnsuspendAccount($product + SERVICE),
            // A reseller's Terminate deletes every account the reseller made.
            'Terminate' => fn () => assuredmails_TerminateAccount($product + SERVICE),
            'ChangePassword' => fn () => assuredmails_ChangePassword($product + SERVICE),
            'ChangePackage' => fn () => assuredmails_ChangePackage($product + SERVICE),
        ] as $action => $run) {
            servers($accounts);
            Wire::on('POST', '/CMD_API_MODIFY_RESELLER', [200, 'error=0&text=Done']);

            $result = $run();

            truthy(str_contains($result, $reason), "{$action} on {$what} said \"{$result}\"");
            truthy(! str_contains($result, 'otheradmin'), "{$action} on {$what} named the other login");

            foreach (['/CMD_API_SELECT_USERS', '/CMD_API_USER_PASSWD', '/CMD_API_MODIFY_USER', '/CMD_API_MODIFY_RESELLER'] as $write) {
                same([], Wire::requests('POST', $write), "{$action} on {$what} sent {$write}");
            }
        }
    }

    // The right kind, made by this login, is changed as before.
    servers(['custone' => account(usertype: 'reseller')]);
    same('success', assuredmails_SuspendAccount(['configoption1' => 'resell'] + SERVICE));
    same('success', assuredmails_TerminateAccount(['configoption1' => 'resell'] + SERVICE));
    same(null, onServer('custone'), "the reseller product's own Terminate left it");
});

check('Terminate on an email-account service whose account is a reseller deletes nothing', function () {
    servers(['custone' => account(usertype: 'reseller'), 'custtwo' => account('two.com', creator: 'custone')]);

    truthy(str_contains(assuredmails_TerminateAccount(SERVICE), 'is a reseller account'), 'not refused');
    same([], Wire::requests('POST', '/CMD_API_SELECT_USERS'), 'sent a delete');
    truthy(onServer('custone') !== null, 'the reseller is gone');
});

check('a product with no package acts on nothing', function () {
    servers(['custone' => account()]);

    same('This product has no package selected. Choose one under Module Settings.', assuredmails_SuspendAccount(['configoption1' => ''] + SERVICE));
    same([], Wire::requests('POST', '/CMD_API_SELECT_USERS'), 'selected');
});

check("Create never takes over an earlier account of another kind, or another login's", function () {
    foreach (otherKinds() as $what => [$accounts, $product, $reason]) {
        servers($accounts);

        $result = assuredmails_CreateAccount($product + SERVICE);

        truthy(str_contains($result, $reason) && str_contains($result, 'Nothing was created'), "{$what}: said \"{$result}\"");
        truthy(! str_contains($result, 'set the service Active'), "{$what}: told to activate it");
        same([], Wire::requests('POST', '/email-hosting/auth/handoff/route'), "{$what}: routed");
        same([], Wire::requests('POST', '/api/login-keys/keys'), "{$what}: minted");
        same([], Wire::requests('POST', '/CMD_API_ACCOUNT_USER'), "{$what}: created");
        same([], Wire::requests('POST', '/CMD_API_ACCOUNT_RESELLER'), "{$what}: created a reseller");
        same([], Wire::requests('localAPI', 'UpdateClientProduct'), "{$what}: renamed the service");
    }

    // A reseller product's own earlier reseller is still the one to keep.
    servers(['custone' => account(usertype: 'reseller')]);
    truthy(str_contains(assuredmails_CreateAccount(['configoption1' => 'resell'] + SERVICE), 'set the service Active'), 'its own reseller refused');
});

check('one-click sign-in mints nothing for an account of another kind than the product, or made by another login', function () {
    foreach (otherKinds() as $what => [$accounts, $product, $reason]) {
        servers($accounts);

        same(false, assuredmails_ServiceSingleSignOn($product + SERVICE)['success'], "signed in to {$what}");
        nothingMinted();
        truthy(str_contains(logged(), $reason), "the log does not say why for {$what}: ".logged());
    }

    // A reseller product signs in to its own reseller.
    servers(['custone' => account(usertype: 'reseller')]);
    same(true, assuredmails_ServiceSingleSignOn(['configoption1' => 'resell'] + SERVICE)['success'], 'refused its own reseller');
});

// --- the administrator's sign-in, from System Settings → Servers -----------
// SERVER is defined with the fake servers above, for the check run before
// the shared secret is.

check("signs a WHMCS administrator in to the mail server as its own administrator, with a link that lasts minutes", function () {
    servers();

    same(['success' => true, 'redirectTo' => ADMIN_LINK], assuredmails_AdminSingleSignOn(SERVER));

    // One request, to the mail server's own port, and nothing anywhere else:
    // no API, no key minted for an account.
    same(1, count(Wire::$sent), 'requests sent');
    $sent = Wire::requests('POST', '/api/login-keys/urls');
    same(1, count($sent), 'links asked for');
    same('https://mail.invalid:2222/api/login-keys/urls', $sent[0]['url']);

    // As the administrator itself: no admin|account impersonation.
    same('admin', $sent[0]['as'], 'signed in as');

    $body = $sent[0]['body'];
    $keys = array_keys($body);
    sort($keys);
    same(['allowNetworks', 'currentPassword', 'expires'], $keys, 'fields sent');
    same([], $body['allowNetworks']);
    same('the-admin-password', $body['currentPassword']);

    truthy(preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $body['expires']) === 1, "expires \"{$body['expires']}\" is not ISO 8601 UTC");
    $expires = (int) strtotime((string) $body['expires']);
    truthy(abs($expires - (time() + DirectAdmin::LOGIN_URL_SECONDS)) <= 5, "expires {$body['expires']} is not ".DirectAdmin::LOGIN_URL_SECONDS.' seconds from now');
    truthy(DirectAdmin::LOGIN_URL_SECONDS <= 600, 'the link lives longer than a few minutes');

    truthy(in_array('Accept: application/json', $sent[0]['headers'], true), 'no Accept: application/json');
    truthy(in_array('Content-Type: application/json', $sent[0]['headers'], true), 'no Content-Type: application/json');

    // Nothing in the address but the endpoint: the login rides in Basic auth.
    truthy(! str_contains($sent[0]['url'], 'the-admin-password') && ! str_contains($sent[0]['url'], '?'), 'something in the address: '.$sent[0]['url']);
});

check("the administrator's sign-in link and password are scrubbed from the module log", function () {
    servers();

    assuredmails_AdminSingleSignOn(SERVER);

    $entries = array_values(array_filter(Wire::$log, static fn (array $l) => $l['action'] === 'POST login-url'));
    same(1, count($entries), 'log entries');

    // The link opens the mail server as the administrator until it is spent.
    foreach (['the-admin-password', ADMIN_LINK, 'OneUseAdminKey123'] as $secret) {
        truthy(in_array($secret, $entries[0]['replace'], true), "{$secret} is not scrubbed");
    }
});

check('refuses a sign-in link that is not https, or no link at all', function () {
    foreach ([
        'plain http' => [200, ['url' => 'http://mail.invalid:2222/api/login/url?key=k']],
        'an empty link' => [200, ['url' => '']],
        'no link' => [200, ['id' => 'abc123']],
        'not JSON' => [200, '<html>Login</html>'],
        'no host' => [200, ['url' => 'https:///api/login/url?key=k']],
        'a script' => [200, ['url' => 'javascript:alert(1)']],
    ] as $what => $answer) {
        servers();
        Wire::on('POST', '/api/login-keys/urls', $answer);

        $result = assuredmails_AdminSingleSignOn(SERVER);

        same(false, $result['success'], "followed {$what}");
        truthy(! isset($result['redirectTo']), "{$what}: still handed a link to follow");
        truthy(str_contains($result['errorMsg'], 'sign-in link'), "{$what}: said \"{$result['errorMsg']}\"");
        truthy(! str_contains($result['errorMsg'], 'key=k'), "{$what}: repeated the link");
    }
});

check("a refusal from the mail server says its status and type, and never the password", function () {
    foreach ([
        'a wrong current password' => [[430, ['type' => 'LOGIN_KEY_BAD_CURRENT_PASSWORD', 'message' => 'currentPassword: incorrect']], ['HTTP 430 LOGIN_KEY_BAD_CURRENT_PASSWORD', 'currentPassword: incorrect']],
        'a login not accepted' => [[401, ['type' => 'UNAUTHORIZED', 'message' => 'Unauthorized']], ['HTTP 401 UNAUTHORIZED', "Check the server's Username and Password"]],
        'a message that echoes the password' => [[400, ['type' => 'BAD_REQUEST', 'message' => 'currentPassword "the-admin-password" is not valid']], ['HTTP 400 BAD_REQUEST', 'is not valid']],
        'no JSON at all' => [[502, '<html>Bad Gateway</html>'], ['HTTP 502']],
        'an unknown endpoint' => [[302, ''], ['HTTP 302']],
        'no answer' => ['Operation timed out after 20001 milliseconds', ['Could not reach the mail server']],
    ] as $what => [$answer, $says]) {
        servers();
        Wire::on('POST', '/api/login-keys/urls', $answer);

        $result = assuredmails_AdminSingleSignOn(SERVER);

        same(false, $result['success'], "signed in with {$what}");
        truthy(! str_contains($result['errorMsg'], 'the-admin-password'), "{$what}: the password is in \"{$result['errorMsg']}\"");

        foreach ($says as $part) {
            truthy(str_contains($result['errorMsg'], $part), "{$what}: said \"{$result['errorMsg']}\"");
        }
    }
});

check("a reseller's server entry is refused without a word sent, and so is one with no login", function () {
    servers();

    $result = assuredmails_AdminSingleSignOn(['serverhostname' => 'api.invalid', 'serverusername' => '', 'serverpassword' => 'hmk_abc123']);

    same(false, $result['success']);
    truthy(str_contains($result['errorMsg'], 'only for your own mail servers (direct mode)'), "said \"{$result['errorMsg']}\"");
    truthy(! str_contains($result['errorMsg'], 'hmk_abc123'), 'repeated the API key');
    same([], Wire::$sent, 'sent for a reseller entry');

    // Direct mode with no administrator login: the same, and it says what is missing.
    $result = assuredmails_AdminSingleSignOn(['serverusername' => ''] + SERVER);

    same(false, $result['success']);
    truthy(str_contains($result['errorMsg'], 'administrator username and password'), "said \"{$result['errorMsg']}\"");
    same([], Wire::$sent, 'sent with no login');
});

check('names the button for what it opens', function () {
    same('Log in to the mail server', assuredmails_MetaData()['AdminSingleSignOnLabel'] ?? null);
});

// --- certificate authorities ------------------------------------------------
// Last of all: a constant cannot be undefined again within the run.

/** The CA file each host was reached with, from what the last run sent. */
function caFiles(): array
{
    $seen = [];

    foreach (Wire::$sent as $request) {
        if (isset($request['host'])) {
            $seen[$request['host']][] = $request['cainfo'];
        }
    }

    return array_map(static fn (array $files) => array_values(array_unique($files, SORT_REGULAR)), $seen);
}

check("the mail server's CA bundle is its own, and the API's is left to the API", function () {
    truthy(! defined('ASSUREDMAILS_CA_BUNDLE') && ! defined('ASSUREDMAILS_DA_CA_BUNDLE'), 'already defined, so this proves nothing');

    // A file in CURLOPT_CAINFO replaces the system's trusted CAs rather than
    // adding to them, so the API's private CA must not reach the mail server.
    define('ASSUREDMAILS_CA_BUNDLE', '/etc/ssl/api-ca.pem');

    servers(['custone' => account()]);
    same(true, assuredmails_ServiceSingleSignOn(SERVICE)['success']);
    same(['mail.invalid' => [null], 'api.invalid' => ['/etc/ssl/api-ca.pem']], caFiles());

    // And the mail server's own, for a self-signed certificate on 2222, does
    // not reach the API.
    define('ASSUREDMAILS_DA_CA_BUNDLE', '/etc/ssl/mail-ca.pem');

    servers(['custone' => account()]);
    same(true, assuredmails_ServiceSingleSignOn(SERVICE)['success']);
    same(['mail.invalid' => ['/etc/ssl/mail-ca.pem'], 'api.invalid' => ['/etc/ssl/api-ca.pem']], caFiles());

    // The administrator's sign-in goes the same way, and only to the mail server.
    servers();
    same(true, assuredmails_AdminSingleSignOn(SERVER)['success']);
    same(['mail.invalid' => ['/etc/ssl/mail-ca.pem']], caFiles());
});

// --- live usage for the dashboard, and the reseller's pool ------------------

/** What CMD_API_SHOW_USER_USAGE answers for these names; anyone else gets HTTP 500, as on the real one. */
function usageOf(array $byName): void
{
    Wire::on('GET', '/CMD_API_SHOW_USER_USAGE', static function (array $r) use ($byName): array {
        $name = (string) ($r['query']['user'] ?? '');

        return isset($byName[$name]) ? [200, $byName[$name]] : [500, 'error'];
    });
}

/** The mail server's snapshot of every account, as CMD_API_ALL_USER_USAGE gives it. */
function snapshot(array $users): void
{
    Wire::on('GET', '/CMD_API_ALL_USER_USAGE', [200, ['users' => $users]]);
}

/** One account's row in that snapshot: figures as strings, as the mail server writes them. */
function snapshotRow(string $type, string $creator, float $usedMb, int $domains = 1): array
{
    return [
        'type' => $type,
        'creator' => $creator,
        'quota' => ['usage' => (string) $usedMb, 'limit' => 'unlimited'],
        'vdomains' => ['usage' => (string) $domains, 'limit' => 'unlimited'],
    ];
}

/** A reseller-plan service on the direct-mode server entry. */
function resellerService(): array
{
    return ['username' => 'resone', 'domain' => 'resone.com', 'configoption1' => 'resell'] + SERVICE;
}

/** Whether anything was written to the mail server. */
function nothingWritten(string $what): void
{
    same([], array_values(array_filter(Wire::$sent, static fn (array $r) => $r['method'] === 'POST')), "{$what}: written");
}

check('mailbox limits and counts leave out the system mailbox the mail server counts', function () {
    // A limit of L allows L - 1 once any mailbox exists; 1 still allows one.
    same(10, Accounts::mailboxLimit('11'));
    same(1, Accounts::mailboxLimit('2'));
    same(1, Accounts::mailboxLimit('1'));
    same(0, Accounts::mailboxLimit('0'));
    same(null, Accounts::mailboxLimit('unlimited'));
    same(null, Accounts::mailboxLimit(null));
    // The count is 0 with no mailboxes and the made count plus one after.
    same(0, Accounts::mailboxesMade('0'));
    same(1, Accounts::mailboxesMade('2'));
    same(7, Accounts::mailboxesMade(8));
    same(0, Accounts::mailboxesMade('junk'));
});

check('live usage for an email account: storage in MB, and the counts its plan limits', function () {
    // The mail server's figures include the account's own system mailbox: a cap of 25 is
    // stored as 26, and 7 mailboxes made read 8 (Accounts::mailboxLimit, mailboxesMade).
    servers(['custone' => account() + ['quota' => '10240', 'vdomains' => 'unlimited', 'nemails' => '26', 'nemailf' => 'unlimited']]);
    usageOf(['custone' => ['quota' => '512.5', 'vdomains' => '3', 'nemails' => '8', 'nemailf' => '2']]);

    $out = assuredmails_AccountStats(SERVICE);

    same(null, $out['error']);
    same([
        ['id' => 'disk_usage', 'label' => 'Storage', 'used' => 512.5, 'limit' => 10240, 'unit' => 'MB', 'percent' => null],
        ['id' => 'domains', 'label' => 'Domains', 'used' => 3, 'limit' => null, 'unit' => '', 'percent' => null],
        ['id' => 'mailboxes', 'label' => 'Mailboxes', 'used' => 7, 'limit' => 25, 'unit' => '', 'percent' => null],
        // Not `forwarders`, which the dashboard hides.
        ['id' => 'mail_forwarders', 'label' => 'Forwarders', 'used' => 2, 'limit' => null, 'unit' => '', 'percent' => null],
    ], $out['stats']);
    nothingWritten('email account');
});

check("a reseller's live usage is the whole pool: its own mail and every customer's", function () {
    servers([
        'resone' => account('resone.com', 'reseller') + ['quota' => '153600', 'vdomains' => 'unlimited'],
        'restwo' => account('restwo.com', 'reseller'),
    ]);
    usageOf(['resone' => ['quota' => '100.25', 'vdomains' => '1']]);
    snapshot([
        // The reseller's own row is its own mail only; the live figure above is used instead.
        'resone' => snapshotRow('reseller', 'admin', 100.25),
        'cust1' => snapshotRow('user', 'resone', 2048.0, 2),
        'cust2' => snapshotRow('user', 'resone', 1024.5, 1),
        // Another reseller's customer, and the administrator's own: neither is in this pool.
        'other' => snapshotRow('user', 'restwo', 9999.0, 5),
        'custone' => snapshotRow('user', 'admin', 777.0, 1),
    ]);

    $out = assuredmails_AccountStats(resellerService());

    same(null, $out['error']);
    same([
        ['id' => 'disk_usage', 'label' => 'Storage pool', 'used' => 3172.75, 'limit' => 153600, 'unit' => 'MB', 'percent' => null],
        ['id' => 'customer_accounts', 'label' => 'Customer accounts', 'used' => 2, 'limit' => null, 'unit' => '', 'percent' => null],
        ['id' => 'domains', 'label' => 'Domains', 'used' => 4, 'limit' => null, 'unit' => '', 'percent' => null],
    ], $out['stats']);
    nothingWritten('reseller');
});

check('live usage shows nothing for an account the service could not sign in to', function () {
    foreach ([
        'a reseller under an email-account product' => account('acme.com', 'reseller'),
        "another login's account" => account('acme.com', 'user', 'someone'),
    ] as $what => $record) {
        servers(['custone' => $record]);
        usageOf(['custone' => ['quota' => '1', 'vdomains' => '1', 'nemails' => '1', 'nemailf' => '1']]);

        $out = assuredmails_AccountStats(SERVICE);

        same([], $out['stats'], $what);
        truthy(is_string($out['error']) && $out['error'] !== '', "{$what}: no reason given");
        same([], Wire::requests('GET', '/CMD_API_SHOW_USER_USAGE'), "{$what}: usage read anyway");
    }

    servers(['resone' => account('resone.com', 'reseller'), 'custone' => account('acme.com', 'user', 'resone')]);
    $out = assuredmails_AccountStats(SERVICE);

    same([], $out['stats'], "a reseller's customer");
    truthy(str_contains((string) $out['error'], 'belongs to the reseller'), "a reseller's customer: ".$out['error']);
});

check('live usage only for a service that still has its account: Active or Suspended', function () {
    foreach (['Terminated', 'Cancelled', 'Pending', 'Fraud', 'Completed', ''] as $status) {
        servers(['custone' => account()]);
        usageOf(['custone' => ['quota' => '1', 'vdomains' => '1', 'nemails' => '1', 'nemailf' => '1']]);

        $out = assuredmails_AccountStats(['status' => $status] + SERVICE);

        same([], $out['stats'], "status '{$status}'");
        // Not a word to the mail server: the name may be somebody else's by now.
        same([], Wire::$sent, "status '{$status}': sent");
    }

    servers(['custone' => account()]);
    usageOf(['custone' => ['quota' => '1', 'vdomains' => '1', 'nemails' => '1', 'nemailf' => '1']]);
    same(4, count(assuredmails_AccountStats(['status' => 'Suspended'] + SERVICE)['stats']), 'a suspended service');
});

check('live usage keeps inside the dashboard\'s wait: each read at most 5 s, and other actions keep 30 s', function () {
    servers(['custone' => account() + ['quota' => '10240']]);
    usageOf(['custone' => ['quota' => '1', 'vdomains' => '1', 'nemails' => '1', 'nemailf' => '1']]);

    same(4, count(assuredmails_AccountStats(SERVICE)['stats']));

    $reads = array_values(array_filter(Wire::$sent, static fn (array $r) => $r['method'] === 'GET'));
    truthy($reads !== [], 'nothing read');
    foreach ($reads as $r) {
        truthy(is_int($r['timeout']) && $r['timeout'] >= 1 && $r['timeout'] <= \AssuredMails\Whmcs\Direct::STATS_READ_SECONDS, "{$r['path']} waits {$r['timeout']} s");
    }

    // The admin service page is not the dashboard: its reads keep the mail server's own 30 s.
    servers(['custone' => account() + ['quota' => '10240']]);
    usageOf(['custone' => ['quota' => '1', 'nemails' => '1', 'nemailf' => '1']]);
    assuredmails_AdminServicesTabFields(SERVICE);
    same([30], array_values(array_unique(array_column(Wire::requests('GET', '/CMD_API_SHOW_USER_USAGE'), 'timeout'))));
});

check('a spent budget sends nothing at all, and says the mail server did not answer in time', function () {
    servers();
    $da = DirectAdmin::fromParams(SERVER)->withBudget(5, 0);

    throws(fn () => $da->read('CMD_API_SHOW_RESELLERS'), 'did not answer in time');
    same([], Wire::$sent, 'sent');
    // A budget is the copy's own: the original keeps its 30 s.
    DirectAdmin::fromParams(SERVER)->read('CMD_API_SHOW_RESELLERS');
    same([30], array_column(Wire::$sent, 'timeout'));
});

check('a mail server that cannot be read gives no stats and a reason, never an exception, and logs it', function () {
    servers(['custone' => account()]);
    // The module's reads are allowed 30 s each.
    Wire::on('GET', '/CMD_API_SHOW_USER_USAGE', 'Operation timed out after 30001 milliseconds');

    $out = assuredmails_AccountStats(SERVICE);

    same([], $out['stats']);
    truthy(str_contains((string) $out['error'], 'Could not reach the mail server'), 'reason: '.$out['error']);
    truthy(str_contains(logged(), 'AccountStats'), 'nothing in the module log');
});

check('live usage needs an account, and is never read through a reseller\'s API key', function () {
    servers();
    same(['stats' => [], 'error' => 'This service has no email account yet.'], assuredmails_AccountStats(['username' => ''] + SERVICE));
    same([], assuredmails_AccountStats(['serverpassword' => 'hmk_abc123'] + SERVICE)['stats']);
    same([], Wire::$sent, 'sent');
});

check("WHMCS's daily figure for a reseller is the whole pool, and its customers are not listed as ours", function () {
    servers(['resone' => account('resone.com', 'reseller'), 'custone' => account()]);
    snapshot([
        'resone' => snapshotRow('reseller', 'admin', 100.0),
        'cust1' => snapshotRow('user', 'resone', 2048.0),
        'custone' => snapshotRow('user', 'admin', 50.0),
    ]);

    $direct = \AssuredMails\Whmcs\Direct::fromParams(SERVICE);
    $accounts = (new ReflectionMethod($direct, 'accounts'))->invoke($direct);

    same(['resone' => 2148.0, 'custone' => 50.0], array_column($accounts, 'disk_used_mb', 'username'));
});

check("the admin service page shows a reseller's whole pool and its customers, and an email account as before", function () {
    servers(['resone' => account('resone.com', 'reseller') + ['quota' => '153600'], 'custone' => account() + ['quota' => '10240']]);
    usageOf(['resone' => ['quota' => '1024', 'nemails' => '1', 'nemailf' => '0'], 'custone' => ['quota' => '2048', 'nemails' => '3', 'nemailf' => '1']]);
    snapshot(['cust1' => snapshotRow('user', 'resone', 1024.0), 'cust2' => snapshotRow('user', 'resone', 1024.0)]);

    $reseller = assuredmails_AdminServicesTabFields(resellerService());

    same('Reseller account', $reseller['Account type']);
    same('3 GB of 150 GB', $reseller['Storage']);
    same('2', $reseller['Customer accounts']);

    $email = assuredmails_AdminServicesTabFields(SERVICE);

    same('2 GB of 10 GB', $email['Storage']);
    truthy(! isset($email['Customer accounts']), 'an email account given customers');
});

// ----------------------------------------------------------------------------

foreach ($failed as $failure) {
    echo "FAIL  {$failure}\n";
}

echo ($failed === [] ? 'OK' : 'FAILED').": {$passed} passed, ".count($failed)." failed\n";

exit($failed === [] ? 0 : 1);

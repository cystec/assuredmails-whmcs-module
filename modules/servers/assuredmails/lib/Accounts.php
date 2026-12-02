<?php

declare(strict_types=1);

namespace AssuredMails\Whmcs;

/**
 * The rules an account has to satisfy, separate from WHMCS so they can be
 * tested without it.
 */
final class Accounts
{
    /**
     * What the mail server accepts as an account name.
     *
     * Four to eight characters, a leading letter, letters and digits only:
     * the mail server's documented range, and the same rule the AssuredMails
     * API enforces. `\z` rather than `$`, which also matches before a final
     * newline.
     */
    public const USERNAME = '/^[a-z][a-z0-9]{3,7}\z/';

    /**
     * Names nobody may create: the mail server's own system accounts, and
     * names that would read as the operator. The AssuredMails API refuses
     * the same list (as taken), so a name from here would only cost a retry;
     * it is kept here too so that one is never generated or kept.
     */
    public const RESERVED = [
        'admin', 'root', 'diradmin', 'sysadmin', 'system', 'operator', 'server',
        'support', 'billing', 'security', 'abuse', 'mailer',
        'mail', 'mailnull', 'exim', 'dovecot', 'dovenull', 'clamav',
        'daemon', 'nobody', 'apache', 'nginx', 'httpd', 'webapps',
        'mysql', 'mariadb', 'postgres', 'named', 'sshd', 'systemd',
        'backup', 'proxy', 'news', 'uucp', 'games', 'sync', 'halt', 'shutdown',

        // The rest of astra's own users and groups of 4 to 8 characters
        // (getent passwd and group, 2026-11-28): the mail server refuses a
        // name either already holds, with only "Cannot Create Account".
        'access', 'audio', 'cdrom', 'chrony', 'clamscan', 'clock', 'dbus', 'dhcpcd',
        'dialout', 'disk', 'floppy', 'input', 'kmem', 'lock', 'lsadm', 'polkitd',
        'redis', 'render', 'rpcuser', 'saslauth', 'sssd', 'tape', 'tcpdump', 'unbound',
        'users', 'utempter', 'utmp', 'video', 'wheel',
    ];

    private const ALPHANUMERIC = 'abcdefghijklmnopqrstuvwxyz0123456789';

    /**
     * A name for a new account.
     *
     * The first attempt keeps the name WHMCS already generated for the
     * service, when it fits, so what the customer sees in WHMCS and on the
     * mail server agree. Every later attempt is built fresh: the API answers
     * 409 when a name is taken anywhere on the fleet, not just on this node,
     * and retrying the same name would only be told no again.
     *
     * Always ends in random characters, so two orders for the same domain or
     * the same person do not collide.
     *
     * @param  (callable(): string)|null  $random  one character of that tail at a
     *     time; for tests, so a reserved name can be made on purpose
     */
    public static function username(array $params, bool $fresh, ?callable $random = null): string
    {
        $given = strtolower(trim((string) ($params['username'] ?? '')));

        if (! $fresh && preg_match(self::USERNAME, $given) === 1 && ! in_array($given, self::RESERVED, true)) {
            return $given;
        }

        $prefix = substr((string) preg_replace('/[^a-z]/', '', strtolower((string) ($params['configoption3'] ?? ''))), 0, 4);

        $source = (string) ($params['domain'] ?? '');
        if ($source === '') {
            $client = $params['clientsdetails'] ?? [];
            $source = ($client['firstname'] ?? '').($client['lastname'] ?? '');
        }

        // The first label of a domain is what people recognise: acme from
        // acme.co.uk, not acmecouk.
        $stem = (string) preg_replace('/[^a-z0-9]/', '', strtolower(explode('.', $source)[0]));

        $base = $prefix.$stem;
        if ($base === '' || ! ctype_alpha($base[0])) {
            $base = 'm'.$base;
        }

        $base = substr($base, 0, 6);

        $random ??= static fn (): string => self::ALPHANUMERIC[random_int(0, strlen(self::ALPHANUMERIC) - 1)];

        return self::unreserved(static function () use ($base, $random): string {
            $name = $base;

            while (strlen($name) < 8) {
                $name .= $random();
            }

            return $name;
        });
    }

    /**
     * The first name $make offers that is not reserved.
     *
     * The random tail makes a reserved name all but impossible; this makes it
     * impossible. Separate from username() so the guarantee can be tested
     * without relying on chance.
     *
     * @param  callable(): string  $make
     */
    public static function unreserved(callable $make): string
    {
        do {
            $name = $make();
        } while (in_array($name, self::RESERVED, true));

        return $name;
    }

    /**
     * The password to create the account with.
     *
     * WHMCS's own when it is long enough, has a lower-case letter, a capital
     * and a digit, and is free of the characters that have caused trouble
     * when the mail server writes a password into a shell context; otherwise
     * a fresh one. Either way it is the one stored on the WHMCS service
     * afterwards, so the two never disagree.
     *
     * The mixed case and the digit are what a mail server enforcing difficult
     * passwords requires. Without them, WHMCS's password would be refused on
     * every retry, since it stays the same until a create succeeds.
     */
    public static function password(array $params): string
    {
        $given = (string) ($params['password'] ?? '');

        if (strlen($given) >= 12
            && preg_match('/[\\\\\'"\s]/', $given) !== 1
            && preg_match('/[a-z]/', $given) === 1
            && preg_match('/[A-Z]/', $given) === 1
            && preg_match('/[0-9]/', $given) === 1
        ) {
            return $given;
        }

        return self::generatePassword();
    }

    /**
     * A fresh password, with at least one lower-case letter, one capital, one
     * digit and one symbol.
     *
     * Drawn freely, about one in fourteen would have no digit, and a mail
     * server enforcing difficult passwords would refuse the create. So one of
     * each comes first, the rest is drawn from all of them, and the whole is
     * shuffled so those four are not always in the same places.
     */
    public static function generatePassword(int $length = 20): string
    {
        // No quote, backslash or space; no 0/O or 1/l/I, since people read
        // these out to each other over the phone.
        $sets = ['abcdefghjkmnpqrstuvwxyz', 'ABCDEFGHJKLMNPQRSTUVWXYZ', '23456789', '!@#%^*_-+='];
        $alphabet = implode('', $sets);

        $chars = [];

        foreach ($sets as $set) {
            $chars[] = $set[random_int(0, strlen($set) - 1)];
        }

        while (count($chars) < $length) {
            $chars[] = $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        // Fisher-Yates, with the same source of randomness.
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    /**
     * The product's storage override, in MB.
     *
     * Blank means use the package's own figure, which is not the same as
     * unlimited — an override can only narrow or widen a package, never
     * remove the limit, because the API has no way to say "unlimited" for one
     * account.
     *
     * @throws ApiException for anything that is not a whole number of MB
     */
    public static function quota(array $params): ?int
    {
        $raw = trim((string) ($params['configoption2'] ?? ''));

        if ($raw === '') {
            return null;
        }

        if (! ctype_digit($raw) || (int) $raw < 1) {
            throw new ApiException(
                "The product's Storage Override must be a whole number of MB, or blank to use the package's storage. It is \"{$raw}\"."
            );
        }

        return (int) $raw;
    }

    /**
     * Why one-click sign-in is not offered for a service in this WHMCS
     * status, or null when it is.
     *
     * Only an Active service signs in. A suspended one is suspended for a
     * reason. A pending one can name an account its create never made — or
     * one that belongs to somebody else. A terminated one's account is gone,
     * and its name is free for a later order to be given. WHMCS shows the
     * module's client-area output, and so the button, whatever the status,
     * and the sign-in link can be typed by hand; so this is checked both
     * where the button is drawn and where the link is followed.
     */
    public static function signInRefusal(string $status): ?string
    {
        $status = trim($status);

        if (strcasecmp($status, 'Active') === 0) {
            return null;
        }

        return strcasecmp($status, 'Suspended') === 0
            ? 'This service is suspended, so the email panel cannot be opened. Please contact support.'
            : 'This service is not active, so the email panel cannot be opened.';
    }

    /** DirectAdmin's creation time is a Unix timestamp held as a string. */
    public static function created(mixed $value): string
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return date('Y-m-d H:i:s', (int) $value);
        }

        $time = is_string($value) ? strtotime($value) : false;

        return $time === false ? '' : date('Y-m-d H:i:s', $time);
    }

    /** One line a WHMCS administrator can choose a package from. */
    public static function describePackage(array $package): string
    {
        $parts = [];

        $disk = $package['disk_mb'] ?? null;
        $parts[] = $disk === null ? 'unlimited storage' : self::size((int) $disk);

        $mailboxes = $package['mailboxes'] ?? null;
        $parts[] = $mailboxes === null ? 'unlimited mailboxes' : "{$mailboxes} mailboxes";

        $domains = $package['domains'] ?? null;
        $parts[] = $domains === null ? 'unlimited domains' : "{$domains} domains";

        return $package['name'].' — '.implode(', ', $parts);
    }

    /**
     * One line for a reseller package, which is a pool the reseller sells
     * from rather than a single account's limits.
     */
    public static function describeResellerPackage(array $package): string
    {
        $disk = $package['disk_mb'] ?? null;
        $accounts = $package['accounts'] ?? null;

        return $package['name'].' — reseller, '
            .($disk === null ? 'unlimited storage' : self::size((int) $disk).' to share').', '
            .($accounts === null ? 'unlimited accounts' : "up to {$accounts} accounts");
    }

    /**
     * A limit as the mail server writes it: a number, or "unlimited".
     * Null means unlimited.
     */
    public static function limit(mixed $value): ?int
    {
        if ($value === null || $value === '' || (is_string($value) && strcasecmp($value, 'unlimited') === 0)) {
            return null;
        }

        return is_numeric($value) && (float) $value >= 0 ? (int) round((float) $value) : null;
    }

    /**
     * How many mailboxes a mail-server limit really lets the customer make.
     *
     * DirectAdmin counts the account's own system mailbox against the limit
     * once any mailbox exists, once per account (measured on astra
     * 2026-12-02), so a limit of L allows L - 1. A limit of 1 still allows one:
     * the first mailbox is checked against a count of 0.
     */
    public static function mailboxLimit(mixed $value): ?int
    {
        $limit = self::limit($value);

        return $limit !== null && $limit >= 2 ? $limit - 1 : $limit;
    }

    /** The mailboxes made, from the mail server's count, which includes the system mailbox. */
    public static function mailboxesMade(mixed $count): int
    {
        $n = is_numeric($count) ? (int) $count : 0;

        return $n > 0 ? $n - 1 : 0;
    }

    public static function size(int $mb): string
    {
        if ($mb < 1024) {
            return "{$mb} MB";
        }

        $gb = $mb / 1024;

        return (fmod($gb, 1.0) === 0.0 ? (string) (int) $gb : number_format($gb, 1)).' GB';
    }
}

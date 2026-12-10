# AssuredMails reseller API

Sell AssuredMails email hosting from any billing system: Blesta, HostBill,
ClientExec, or your own code. Using WHMCS? You don't need this page. Install
the [module](../README.md) instead; it makes these requests for you.

- [Start here](#start-here)
- [Which request for which event](#which-request-for-which-event)
- [Requests](#requests)
- [Usernames](#usernames) and [passwords](#passwords)
- [Errors](#errors) and [limits](#limits)
- [PHP example](#php-example)
- [Before you go live](#before-you-go-live)

## Start here

**Base address**

```
https://api.hostmycode.com/email-hosting/reseller
```

Every request below adds a path to it, such as `/packages`. The base address
itself is not a page: opening it in a browser answers *"The route … could not
be found"*, which is normal.

**API key.** In the AssuredMails panel, open **Reseller → API keys** and
create one. It is shown once. Send it with every request in the `X-API-Key`
header:

```
X-API-Key: hmk_your_key
Accept: application/json
Content-Type: application/json
```

Keep the key on your server. Never put it in a web page, a mobile app or
anything your customers can open.

**Try it.** This lists your packages:

```sh
curl https://api.hostmycode.com/email-hosting/reseller/packages \
  -H "X-API-Key: hmk_your_key" \
  -H "Accept: application/json"
```

Your packages come back as JSON. If you see `401`, the key is wrong, has been
deleted or no longer works.

## Which request for which event

| In your billing system | Send |
|---|---|
| Show plans to choose from | `GET /packages` |
| Order paid: make the account | `POST /users` |
| Invoice overdue: stop access | `POST /users/{username}/suspend` |
| Paid again: restore access | `POST /users/{username}/unsuspend` |
| Upgrade or downgrade | `PATCH /users/{username}` with the new `package` |
| Cancelled: remove the account | `DELETE /users/{username}` (deletes all mail) |
| "Open my email" button | `POST /users/{username}/sso`, then send the customer to the `url` |
| Publish a customer's DNS records for them | `GET /users/{username}/domains` |
| Daily usage figures | `GET /users`, or `GET /users?include=mailboxes` to count mailboxes too |

Keep the username you created each customer with: every later request uses it.

## Requests

### List packages

```
GET /packages
```

```json
{
    "data": [
        {
            "name": "Business-50GB",
            "disk_mb": 51200,
            "mailboxes": null,
            "forwarders": null,
            "domains": 5,
            "emails_per_hour": 100,
            "catch_all": true
        }
    ]
}
```

| field | |
|---|---|
| `name` | Use this exact name when you create a customer |
| `disk_mb` | Storage in MB; `null` is unlimited |
| `mailboxes`, `forwarders`, `domains` | How many the customer can create; `null` is unlimited |
| `emails_per_hour` | How many emails **each mailbox** can send in an hour, at most 200. Every mailbox has its own count; it is not shared between them |
| `catch_all` | Whether customers may collect mail sent to addresses they have not created |

`emails_per_hour` is a running count, not a fresh start each hour:

- At 100, a mailbox can send 100 emails at once and then one more every 36
  seconds. One email to several people counts once.
- Emails over that are refused, not kept to go later.
- Refused emails still count as tries. A mailbox that tries more than 200 times
  an hour sends nothing until it slows down, so spread a large batch out instead
  of sending it all and retrying.
- Daily sending limits apply as well.

Packages are made and changed in the panel under **Reseller → Packages**, not
through the API. A new hourly number applies within a minute to every mailbox on
the package.

### Create a customer

```
POST /users
```

```sh
curl -X POST https://api.hostmycode.com/email-hosting/reseller/users \
  -H "X-API-Key: hmk_your_key" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"username":"orchid4x","password":"Tq7-mazurka-Lp","package":"Business-50GB","email":"owner@orchid.example"}'
```

| field | | |
|---|---|---|
| `username` | required | The account's name, and what the customer signs in to the panel with. See [usernames](#usernames). |
| `password` | required | The customer's panel password. See [passwords](#passwords). |
| `package` | required | A `name` from `GET /packages` |
| `email` | optional | Where the mail server sends its own notices about the account. Left out, they go to you. |
| `quota_mb` | optional | Storage in MB, instead of the package's own. See [storage of its own](#a-customer-with-storage-of-its-own). |

Answer, `201`:

```json
{
    "message": "Account created.",
    "username": "orchid4x"
}
```

- **Domains are not part of this request.** The customer adds their own domain
  in the panel, which first checks they own it.
- **`409`** means the username is taken or reserved: pick another and send the
  request again.
- **Allow at least 60 seconds** for the answer. If your request times out, do
  not simply send it again: the account may have been made. Ask
  `GET /users/{username}` first.

#### A customer with storage of its own

Once `quota_mb` is set, the customer's package shows as `custom`. Later changes
to the package's storage, mailboxes, forwarders, domains and catch-all no longer
reach this customer; only emails per hour still does. To apply the others, send
`package` and `quota_mb` together in a `PATCH`. `package` alone puts the
package's own storage back.

### Suspend and restore

```
POST /users/{username}/suspend
POST /users/{username}/unsuspend
```

No body. Suspending stops the customer signing in and keeps all their mail.

```json
{
    "message": "Account suspended. Mail is kept; signing in is refused."
}
```

### Change a customer

```
PATCH /users/{username}
```

Send only what changes:

| field | |
|---|---|
| `package` | Moves the customer to this package and its storage |
| `quota_mb` | Storage in MB. With `package`, it is applied after the move. |
| `password` | A new panel password, by the same [rule](#passwords) |

```sh
curl -X PATCH https://api.hostmycode.com/email-hosting/reseller/users/orchid4x \
  -H "X-API-Key: hmk_your_key" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"package":"Starter-10GB"}'
```

```json
{
    "message": "Account updated."
}
```

### One-click sign-in

```
POST /users/{username}/sso
```

No body. The answer, `201`, holds a link that opens the customer's panel
without a password:

```json
{
    "url": "https://admin.assuredmails.com/sso?code=…",
    "expires_in": 60
}
```

- The link works **once, for 60 seconds**. Ask for it when the customer clicks
  your button, then redirect them straight to `url`. Do not email it or save it.
- Check in your own system first that the signed-in customer owns the service.
- Only offer it for active services.

### Get one customer

```
GET /users/{username}
```

```json
{
    "data": {
        "username": "orchid4x",
        "package": "Business-50GB",
        "suspended": false,
        "email": "owner@orchid.example",
        "disk_limit_mb": 51200,
        "disk_used_mb": 1843.2,
        "mailboxes": 3,
        "forwarders": 1,
        "created_at": "2026-11-02"
    }
}
```

`mailboxes` and `forwarders` are how many the customer has made. `created_at`
is the date as the mail server writes it.

### Get a customer's domains and DNS records

```
GET /users/{username}/domains
```

Every domain the customer has added, with the DNS records to publish for each:
the same ones their panel shows. Use it when your system manages the
customer's DNS, so nobody has to copy records by hand.

```json
{
    "data": [
        {
            "domain": "orchid.example",
            "dns": {
                "mx": [
                    {"type": "MX", "name": "@", "priority": 10, "value": "server1.assuredmails.com"},
                    {"type": "MX", "name": "@", "priority": 20, "value": "server1-relay.assuredmails.com"}
                ],
                "spf": {"type": "TXT", "name": "@", "value": "v=spf1 include:assuredmails.com ~all"},
                "dmarc": {"type": "TXT", "name": "_dmarc", "value": "v=DMARC1; p=none; sp=none; aspf=r; adkim=r"},
                "dkim": {"type": "TXT", "name": "x._domainkey", "value": "v=DKIM1; k=rsa; p=MIIBIjANBgkqhkiG…"}
            }
        }
    ]
}
```

- **Publish the values from the answer**, not the ones shown here. They depend
  on the mail server your account is on, and every domain has its own DKIM key.
- `name` is relative to the domain: `@` is the domain itself, and
  `x._domainkey` is `x._domainkey.orchid.example`. An MX `value` is a complete
  host name; if your DNS system wants a dot at the end, add one.
- **MX decides where the domain's mail arrives.** If it gets mail somewhere else
  today, change MX only when the customer's mailboxes are ready, and then
  replace the old MX records instead of adding ours beside them.
- **DKIM is about 410 characters long**, and one DNS text string holds at most
  255. Most DNS services split a long value for you. If yours doesn't, publish
  it as two quoted strings in the same record.
- **A domain must have only one SPF record.** If it already has one, do not
  publish a second: put the `include:` part of our value into it, right after
  `v=spf1`, unless it is already there. Anything after the record's `all` is
  ignored.
- If the domain already has a DMARC record, keep that one and leave ours out.
  With two, neither is used.
- `data` is empty until the customer adds a domain in their panel. Nothing
  tells your system when they do, so ask when the customer opens their DNS page
  with you, or once a day.
- `dkim` is `null` if the domain's key is not ready yet. Ask again a minute
  later.
- On any error, leave the customer's published records as they are and try
  again later. A `409` here means your API key is too old for this request:
  create a new one.

### Get all customers

```
GET /users
```

Everyone in one answer, so one request a day covers your usage report:

```json
{
    "data": [
        {
            "username": "orchid4x",
            "package": "Business-50GB",
            "suspended": false,
            "disk_used_mb": 1843.2,
            "disk_limit_mb": 51200,
            "domains": 2,
            "created_at": "2026-11-02"
        }
    ],
    "meta": {
        "plan": {
            "package": "Reseller-500GB",
            "disk_limit_mb": 512000,
            "disk_used_mb": 1240
        }
    }
}
```

`meta.plan` is your own reseller plan and the storage your own account uses.
Storage figures can trail a change by a few minutes.

To count mailboxes too, send `GET /users?include=mailboxes`. Each customer then
also has `mailboxes`, the number they have made:

```json
{
    "username": "orchid4x",
    "mailboxes": 3
}
```

Counts can be up to 10 minutes old. `mailboxes` is `null` when a customer's
count could not be read: keep your last figure and ask again later.

### Delete a customer

```
DELETE /users/{username}
```

**This deletes the account and all its mail, and cannot be undone.** Send the
username again as `confirm`, so a mistake in your code cannot delete the
wrong account:

```sh
curl -X DELETE https://api.hostmycode.com/email-hosting/reseller/users/orchid4x \
  -H "X-API-Key: hmk_your_key" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"confirm":"orchid4x"}'
```

```json
{
    "message": "Account deleted."
}
```

## Usernames

- 4 to 8 characters: lowercase letters and numbers, starting with a letter.
- Unique across the whole service, not only among your customers, so a short
  word is often taken. Add a few random characters: `orchid4x` rather than
  `orchid`.
- Some names are reserved, such as `admin` and `support`.

A taken or reserved name answers `409`. Try another.

## Passwords

Every password you set must have:

- at least 10 characters;
- at least three of: lowercase letters, capital letters, numbers, symbols;
- nothing common, such as `Password123!`;
- not the username inside it;
- not a password known from a data leak.

The simplest way is to generate a random one of 16 characters or more.

## Errors

Every refusal has the same shape. `message` is worth showing to you or your
staff; `code` is for your program.

```json
{
    "message": "That username is already taken.",
    "code": "CONFLICT",
    "status": 409
}
```

| status | `code` | What to do |
|---|---|---|
| 401 | `UNAUTHORIZED` | The key is missing, wrong, deleted or no longer works. Check the `X-API-Key` header. If it is right, create a new key in the panel, or contact support if you can't sign in. Trying again does not help. |
| 403 | `FORBIDDEN` | Not allowed through the API, such as deleting a package. Do it in the panel. |
| 404 | `NOT_FOUND` | You have no customer with that username, or the path is wrong. |
| 409 | `CONFLICT` | The username is taken or reserved: try another. For one-click sign-in or a customer's domains, the key is too old: create a new key. |
| 422 | `VALIDATION_ERROR` | A field is wrong. `errors` names each one; see below. |
| 424 | `MAIL_SERVER_UNAVAILABLE` | The mail server could not finish. Wait a minute and try again. After a create, check `GET /users/{username}` first. |
| 429 | `RATE_LIMITED` | Too many requests. Wait a minute. |

A `422` lists the problem under each field:

```json
{
    "message": "Use 4 to 8 lowercase letters or digits, starting with a letter. (and 1 more error)",
    "code": "VALIDATION_ERROR",
    "errors": {
        "username": ["Use 4 to 8 lowercase letters or digits, starting with a letter."],
        "password": ["Use at least three of these: lowercase letters, capital letters, numbers, symbols."]
    },
    "status": 422
}
```

## Limits

Per reseller account, each minute: **100** reads (`GET`) and **20** changes
(`POST`, `PATCH`, `DELETE`). Use one `GET /users` for a usage report rather
than one request per customer.

Allow at least 60 seconds for any answer. Most take a few seconds, but a
customer with many domains, or counting every customer's mailboxes, takes
longer.

## PHP example

```php
<?php

function assuredmails(string $method, string $path, array $body = []): array
{
    $ch = curl_init('https://api.hostmycode.com/email-hosting/reseller' . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => [
            'X-API-Key: ' . getenv('ASSUREDMAILS_API_KEY'),
            'Accept: application/json',
            'Content-Type: application/json',
        ],
    ]);

    if ($body !== []) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }

    $answer = curl_exec($ch);

    if ($answer === false) {
        throw new RuntimeException('No answer: ' . curl_error($ch));
    }

    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $data = json_decode($answer, true) ?? [];

    if ($status >= 400) {
        throw new RuntimeException(($data['message'] ?? 'Request failed') . " ({$status})", $status);
    }

    return $data;
}

// An order was paid: make the account.
$username = 'orchid' . bin2hex(random_bytes(1)); // 4 to 8 characters
assuredmails('POST', '/users', [
    'username' => $username,
    'password' => bin2hex(random_bytes(8)) . 'Q-', // 18 characters, three kinds
    'package' => 'Business-50GB',
    'email' => 'owner@orchid.example',
]);

// The customer clicked "Open my email".
$link = assuredmails('POST', "/users/{$username}/sso");
header('Location: ' . $link['url']);
```

## Before you go live

Run through a whole customer's life with a test username, then delete it:

1. `GET /packages` answers with your packages.
2. `POST /users` creates the account.
3. `POST /users/{username}/sso` opens its panel.
4. `POST …/suspend`, then `POST …/unsuspend`.
5. `PATCH /users/{username}` moves it to another package.
6. `DELETE /users/{username}` removes it.

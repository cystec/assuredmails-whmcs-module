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

Your packages come back as JSON. If you see `401`, the key is wrong or has
been deleted.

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
| Daily storage figures | `GET /users` |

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
| `catch_all` | Whether customers may collect mail sent to addresses they have not created |

Packages are made and changed in the panel under **Reseller → Packages**, not
through the API.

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
| `quota_mb` | optional | Storage in MB, instead of the package's own. The package then shows as `custom`. |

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
| 401 | `UNAUTHORIZED` | The key is missing, wrong or deleted. Check the `X-API-Key` header. |
| 403 | `FORBIDDEN` | Not allowed through the API, such as deleting a package. Do it in the panel. |
| 404 | `NOT_FOUND` | You have no customer with that username, or the path is wrong. |
| 409 | `CONFLICT` | The username is taken or reserved: try another. For one-click sign-in, the key is too old to use it: create a new key. |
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

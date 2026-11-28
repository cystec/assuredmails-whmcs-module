# AssuredMails — WHMCS module

Sell AssuredMails email hosting from your own WHMCS. Orders create email
accounts, suspensions and cancellations follow billing, upgrades change the
package, WHMCS's storage figures stay current, and your customers open their
email panel in one click.

Provided for AssuredMails resellers.

**Download:** [assuredmails-whmcs.zip](https://github.com/cystec/assuredmails-whmcs-module/releases/latest/download/assuredmails-whmcs.zip)
(the latest release).

## Requirements

- WHMCS 8.11 or later (tested on 9.0)
- PHP 8.1 or later, with cURL
- An AssuredMails reseller account

## Install

1. **Unzip** the download in your WHMCS folder, so that
   `modules/servers/assuredmails/assuredmails.php` exists.

2. **Create an API key.** Sign in to the AssuredMails panel with your reseller
   account, open **Reseller → API keys**, and create one. Copy it: it is shown
   once.

3. **Add a server** in WHMCS (*System Settings → Servers → Add New Server*):

   | field | value |
   |---|---|
   | Module | AssuredMails |
   | Hostname | `api.hostmycode.com` |
   | Password | the API key |
   | Username, Access Hash | leave blank |

   Click **Test Connection**.

4. **Create a product** (*System Settings → Products/Services*), set its module
   to **AssuredMails**, and on **Module Settings**:

   | setting | |
   |---|---|
   | Package | chosen from your packages, loaded live |
   | Storage Override (MB) | optional; blank uses the package's own storage |
   | Username Prefix | optional, up to 4 letters in front of generated usernames |

Packages are made in the AssuredMails panel under **Reseller → Packages**.

### One server per key

An API key belongs to one reseller account on one mail server. If you resell on
more than one, add one WHMCS server per key and let WHMCS's server groups decide
where each order lands, as you would for any other module.

## What each action does

| WHMCS action | effect |
|---|---|
| Create | Creates the account on the product's package, with your own email as its contact, so the mail server's own notices about the account reach you rather than your customer. The username WHMCS generated is kept if it suits the mail server; otherwise one is made. If a name is already taken anywhere on the network, another is tried. Whatever was used is written back to the service. |
| Suspend / Unsuspend | Suspends or restores sign-in. Mail is kept while suspended. |
| Terminate | Deletes the account **and all of its mail**. |
| Change Password | Sets the account's password to the service's. |
| Change Package | Moves the account to the new product's package, applying its storage override if it has one. |
| Usage Update (cron) | Updates disk usage and limits for every service on the server in one request. |
| Server Sync | Lists every account you have, for importing or reconciling services. |
| **Manage email** (client area) | Signs the customer straight into the AssuredMails panel; see below. |

The admin service page shows what the mail server reports for the account:
package, storage, mailboxes, forwarders and status.

### Domains are added by the customer

The module never puts a domain on the mail server. The customer adds theirs in
the panel, which only does so once a DNS record proves they own it; otherwise
anyone could claim any domain by buying a package. When the order carries a
domain, the client area tells the customer to add it in the panel.

### Usernames

Account names are 4 to 8 lowercase letters or numbers, starting with a letter.
Reserved names such as `admin`, `root` and `support` are never used. A name
already taken anywhere on the network is answered as a conflict, and the module
simply tries another.

## One-click sign-in

The client area shows a **Manage email** button. WHMCS first checks the
signed-in client owns the service; the module then asks AssuredMails for a link
that works **once, for one minute**, and sends the customer to it. They land in
their own panel without typing a password.

- **Only an Active service** gets the button. A suspended, pending or terminated
  one shows a short note in its place.
- The panel's **two-factor prompt does not apply** to this route: it guards a
  password typed into the panel, and WHMCS has already signed the customer in.
  Two-factor settings themselves can only be changed after a password sign-in.
- **API keys created before one-click sign-in existed cannot do this**: a key
  keeps the permissions it was created with. If customers see "The email panel
  could not be opened", check WHMCS's module log; if it says the key predates
  one-click sign-in, create a new key in the panel and paste it into the
  server's Password field.
- Every sign-in link a key issues is recorded in your audit trail.
- There is no admin-area login-as-customer button. Use **Sign in as** on the
  customer list in the reseller panel, which is recorded as your own visit.

## Things to know

**Terminating an account that does not exist reports an error** rather than
succeeding. It usually means the service points at the wrong server, and
treating it as done would mark the service terminated while the real account
carried on, unbilled. If the account really is already gone, mark the service
*Terminated* by hand.

**A storage override makes the mail server report the package as `custom`.**
The account keeps working; but Server Sync matches accounts to products by
package, so accounts with an override show up as unmatched there and need
assigning by hand.

**Storage figures can trail a change by a few minutes.** The mail server
refreshes its usage summary on its own schedule. Usage Update runs daily, so it
catches up on the next run.

**Secrets never reach the module log.** The API key and every password are
scrubbed from WHMCS's module debug log before it is written.

**HTTPS is always used and always verified.** There is no switch to turn
verification off.

## Other billing systems: the API

The module is a client of the AssuredMails reseller API, which any billing
system can call directly. Send your API key in an `X-API-Key` header; answers
are JSON.

Base address: `https://api.hostmycode.com/email-hosting/reseller`

| method | path | does |
|---|---|---|
| GET | `/users` | Your customers, with storage used (`data`), and your plan (`meta.plan`) |
| GET | `/users/{username}` | One customer |
| POST | `/users` | Create a customer: `username`, `password` (8+ characters), `package`; `email` and `quota_mb` optional. A blank `email` uses your own contact address. |
| PATCH | `/users/{username}` | Change `package`, `quota_mb` or `password` |
| POST | `/users/{username}/suspend` | Suspend; mail is kept |
| POST | `/users/{username}/unsuspend` | Restore sign-in |
| DELETE | `/users/{username}` | Delete the account and all its mail; send `confirm` set to the username |
| POST | `/users/{username}/sso` | A single-use sign-in link for the customer, valid for one minute (`url`) |
| GET | `/packages` | Your packages |

Packages are created and changed in the panel, not through a key.

A refusal carries a `message` worth showing and a `code`:

- **409** `CONFLICT`: the username is taken or reserved. Try another.
- **422** `VALIDATION_ERROR`: a field needs changing; `errors` names it.
- **429**: too many requests. Wait a moment and try again.

## The module's other mode

The module also contains a direct mode, used by the operator of the mail
servers. Resellers do not need it: a server whose Password is an API key
(`hmk_…`) always runs in reseller mode.

## Development

```
php tests/run.php
```

covers everything that does not need WHMCS: usernames, passwords, storage
overrides, error messages and how the API address is built. Nothing in the tests
reaches a network.

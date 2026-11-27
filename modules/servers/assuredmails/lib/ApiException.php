<?php

declare(strict_types=1);

namespace AssuredMails\Whmcs;

/**
 * Something the API refused, or could not be asked at all.
 *
 * The message is what WHMCS shows an administrator, so it carries the API's
 * own words and, for a validation failure, the first field it objected to —
 * "The given data was invalid." on its own sends nobody anywhere useful.
 */
final class ApiException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly ?string $errorCode = null,
    ) {
        parent::__construct($message);
    }

    public static function fromResponse(int $status, array $body): self
    {
        $message = is_string($body['message'] ?? null) && $body['message'] !== ''
            ? $body['message']
            : "The AssuredMails API refused the request (HTTP {$status}).";

        if (is_array($body['errors'] ?? null)) {
            foreach ($body['errors'] as $field => $problems) {
                $first = is_array($problems) ? ($problems[0] ?? null) : $problems;
                if (is_string($first) && $first !== '' && ! str_contains($message, $first)) {
                    $message .= " ({$field}: {$first})";
                }
                break;
            }
        }

        $code = is_string($body['code'] ?? null) ? $body['code'] : null;

        return new self($message, $status, $code);
    }

    /**
     * Nothing came back — which, for a write, is not the same as nothing
     * happening: the request may have been carried out with only its reply
     * lost. Callers that write check before calling it a failure.
     */
    public static function transport(string $message): self
    {
        return new self($message, 0, 'TRANSPORT');
    }

    public function isTransport(): bool
    {
        return $this->errorCode === 'TRANSPORT';
    }

    /** The account the call named is not one this reseller has. */
    public function isNotFound(): bool
    {
        return $this->status === 404;
    }

    /**
     * The username is taken — on this reseller or anywhere on the fleet.
     *
     * The status AND the API's code, which it sends with exactly that answer:
     * direct mode's Create deletes the account it has just made on one of
     * these, so a 409 from anything else, such as a proxy, must never pass
     * for it. This cannot tell an API from before 403 NOT_CONFIGURED apart:
     * that one answered 409 CONFLICT when it had no secret, and only an API
     * that no longer does keeps Create from deleting and retrying then.
     */
    public function isConflict(): bool
    {
        return $this->status === 409 && $this->errorCode === 'CONFLICT';
    }

    /**
     * The API is not set up to take one-click sign-in requests from WHMCS: it
     * has no MAILBOX_HANDOFF_SECRET, or (for a sign-in) no MAILBOX_PANEL_URL.
     * Fixed on the API's side; asking again changes nothing.
     */
    public function isNotConfigured(): bool
    {
        return $this->status === 403 && $this->errorCode === 'NOT_CONFIGURED';
    }
}

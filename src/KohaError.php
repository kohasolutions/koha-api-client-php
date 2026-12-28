<?php

declare(strict_types=1);

namespace KohaSolutions\ApiClient;

/** A request Koha refused or could not answer. `getMessage()` has the reason, and the fix when there is one. */
final class KohaError extends \RuntimeException
{
    private const PREFS = 'Koha administration > System preferences';

    /**
     * @param string $reason Why, in one sentence.
     * @param string $fix What to change, or an empty text.
     * @param int|null $status The HTTP status, or null when there was no answer.
     * @param mixed $body What Koha sent, when it was JSON.
     */
    public function __construct(
        public readonly string $reason,
        public readonly string $fix = '',
        public readonly ?int $status = null,
        public readonly mixed $body = null,
    ) {
        parent::__construct($fix === '' ? $reason : "$reason\n$fix", $status ?? 0);
    }

    /** The error for a refused request. Every text matched here was captured from a live Koha. */
    public static function fromResponse(int $status, mixed $body, string $method, string $path): self
    {
        [$reason, $fix] = self::explain($status, $body, "$method $path", $path);

        return new self($reason, $fix, $status, $body);
    }

    /** @return array{string, string} */
    private static function explain(int $status, mixed $body, string $where, string $path): array
    {
        $text = rtrim(self::kohaText($body), '.');
        $said = $text === '' ? '' : ": $text";
        $permissions = self::permissionNames($body);

        return match (true) {
            $text === 'Unimplemented grant type' => [
                'Koha does not accept API keys yet.',
                'Switch on RESTOAuth2ClientCredentials in ' . self::PREFS . '.',
            ],
            // an unknown or revoked ID; a wrong secret
            $text === 'unauthorized_client', $text === 'access_denied' => [
                'Koha does not know this client ID and secret.',
                'Check both for a missing character. The secret is shown only once, so if it is lost, make a new key: '
                    . 'patron record > More > Manage API keys. A revoked key gives the same answer.',
            ],
            $text === 'Basic authentication disabled' => [
                'Koha does not accept a user name and password here.',
                'Switch on RESTBasicAuth in ' . self::PREFS . ', or use an API key instead (safer).',
            ],
            in_array($text, ['Invalid password', 'Password has expired', 'Account has been locked'], true) => [
                'Koha refused the user name and password: ' . strtolower($text) . '.',
                '',
            ],
            $text === 'Configuration prevents the usage of this endpoint by unprivileged users' => [
                "Koha's public API is switched off.",
                'Switch on RESTPublicAPI in ' . self::PREFS . '.',
            ],
            $status === 401 && str_starts_with($path, '/public') => [
                "Koha's public API wants a sign-in for this.",
                'For requests without a sign-in, switch on RESTPublicAnonymousRequests in ' . self::PREFS . '.',
            ],
            $status === 401 => ['Koha did not accept the sign-in.', 'Give a client ID and secret of this Koha.'],
            $status === 403 && $permissions !== '' => [
                "The key works, but its patron may not do this ($where).",
                "The patron who owns the API key needs the permission: $permissions. "
                    . 'Set it on the patron record > More > Set permissions.',
            ],
            $status === 404 && $text === '' => [
                "This Koha has no $where.",
                'Check the path, and that your Koha version has it: https://api.koha-community.org',
            ],
            $status === 404 => ["$text ($path).", ''],
            $status === 406 => [
                "Koha cannot answer $where in the format asked for.",
                $text === '' ? '' : 'It offers: ' . str_replace('; ', ', ', $text) . '.',
            ],
            $status === 503 => [
                "Koha is not available right now$said.",
                'It may be in maintenance or restarting. Try again in a few minutes.',
            ],
            $status >= 500 => [
                "Koha failed while answering $where ($status)$said.",
                "The reason is in the server's log: /var/log/koha/<instance>/plack-api-error.log",
            ],
            default => ["Koha refused $where ($status)$said", ''],
        };
    }

    /** The words Koha used, from any of the shapes it answers with. */
    private static function kohaText(mixed $body): string
    {
        if (is_array($body) && isset($body['error']) && is_string($body['error'])) {
            return $body['error'];
        }
        $list = is_array($body) && !array_is_list($body) ? ($body['errors'] ?? null) : $body;
        if (!is_array($list)) {
            return '';
        }
        $parts = [];
        foreach ($list as $entry) {
            if (is_array($entry)) {
                $path = explode('/', self::word($entry['path'] ?? ''));
                $where = end($path);
                $parts[] = ($where === '' ? '' : "$where: ") . self::word($entry['message'] ?? '');
            } else {
                $parts[] = self::word($entry);
            }
        }

        return implode('; ', $parts);
    }

    /** `[{"borrowers":"list_borrowers"}]` as `borrowers (list_borrowers)`. Koha sends a list, an object or null. */
    private static function permissionNames(mixed $body): string
    {
        $needed = is_array($body) ? ($body['required_permissions'] ?? null) : null;
        if (!is_array($needed)) {
            return '';
        }
        $names = [];
        foreach (array_is_list($needed) ? $needed : [$needed] as $entry) {
            foreach (is_array($entry) ? $entry : [] as $module => $sub) {
                $detail = match (true) {
                    $sub === 1, $sub === '1' => '',
                    is_string($sub) => $sub,
                    is_array($sub) && array_is_list($sub) => implode(' or ', array_map(self::word(...), $sub)),
                    default => (string) json_encode($sub),
                };
                $names[] = $detail === '' ? (string) $module : "$module ($detail)";
            }
        }

        return implode(' or ', $names);
    }

    private static function word(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}

<?php

namespace App\Support\QuickBooks;

use App\Models\QuickBooksConnection;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Backoffice's side of QuickBooks Online (docs/slice-28-quickbooks-plan.md,
 * step 28a; decision 189, questions 3 and 8): the sign-in that lets the
 * Owner approve a Location's company on QuickBooks' own page, renewing its
 * keys, and reading from it. It asks for accounting access only, and this
 * slice only reads. Keys are never logged or shown.
 */
final class QuickBooksClient
{
    public const string AUTHORIZE_URL = 'https://appcenter.intuit.com/connect/oauth2';

    public const string TOKEN_URL = 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer';

    public const string REVOKE_URL = 'https://developer.api.intuit.com/v2/oauth2/tokens/revoke';

    public const string SCOPE = 'com.intuit.quickbooks.accounting';

    /** QuickBooks' API version Backoffice reads with. */
    public const int MINOR_VERSION = 75;

    /** Keys are renewed when they have less than this long left. */
    private const int RENEW_SECONDS = 300;

    /**
     * Whether this server has the app's keys, so connecting is switched on.
     */
    public static function isConfigured(): bool
    {
        return filled(config('services.quickbooks.client_id')) && filled(config('services.quickbooks.client_secret'));
    }

    public static function isSandbox(): bool
    {
        return config('services.quickbooks.environment') !== 'production';
    }

    public function redirectUri(): string
    {
        return route('quickbooks.callback');
    }

    public function authorizeUrl(string $state): string
    {
        return self::AUTHORIZE_URL.'?'.http_build_query([
            'client_id' => (string) config('services.quickbooks.client_id'),
            'response_type' => 'code',
            'scope' => self::SCOPE,
            'redirect_uri' => $this->redirectUri(),
            'state' => $state,
        ]);
    }

    /**
     * Trade the code QuickBooks sent back for the company's keys.
     *
     * @return array{access_token: string, refresh_token: string, access_expires_in: int, refresh_expires_in: int|null}
     *
     * @throws QuickBooksUnavailable
     */
    public function exchange(string $code): array
    {
        return $this->tokens(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $this->redirectUri()]);
    }

    /**
     * Renew a connection's keys. QuickBooks may give a new renewal key each
     * time; it is always kept. When QuickBooks refuses, the connection is
     * marked as needing to be connected again.
     *
     * @throws QuickBooksUnavailable
     */
    public function renew(QuickBooksConnection $connection): void
    {
        try {
            $tokens = $this->tokens(['grant_type' => 'refresh_token', 'refresh_token' => $connection->refresh_token]);
        } catch (QuickBooksRefused $refused) {
            $connection->forceFill(['failed_at' => now()])->save();

            throw $refused;
        }

        $connection->forceFill([
            ...self::stored($tokens),
            'failed_at' => null,
        ])->save();
    }

    /**
     * Read from a connection's company: "reports/ProfitAndLoss",
     * "companyinfo/{realm}".
     *
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     *
     * @throws QuickBooksUnavailable
     */
    public function get(QuickBooksConnection $connection, string $path, array $query = []): array
    {
        $reply = $this->send($connection, 'get', $path, $query);
        if (preg_match('#^(invoice|estimate|payment)/([^/]+)$#', $path, $parts) === 1
            && (string) ($reply[ucfirst($parts[1])]['Id'] ?? '') !== $parts[2]) {
            throw new QuickBooksUnavailable(__('QuickBooks did not return the requested transaction. Check it in QuickBooks before continuing.'));
        }

        return $reply;
    }

    /**
     * Rows of one kind from a connection's company, asked for in QuickBooks'
     * own query language: "select * from Item where Active = true".
     *
     * @return list<array<string, mixed>>
     *
     * @throws QuickBooksUnavailable
     */
    public function query(QuickBooksConnection $connection, string $entity, string $query): array
    {
        $rows = $this->send($connection, 'get', 'query', ['query' => $query])['QueryResponse'][$entity] ?? [];

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * Make or change something in a connection's company (slice 38): a
     * customer, an estimate. Returns it as QuickBooks keeps it.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     *
     * @throws QuickBooksUnavailable
     */
    public function post(QuickBooksConnection $connection, string $path, array $body, array $query = [], ?string $intent = null): array
    {
        // A write retry, including the repeat after token renewal, keeps the
        // original request ID. Identical estimates on different options are distinct.
        $identity = [$connection->realm_id, $path, $query, $intent ?? $body];
        $query['requestid'] = substr(hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)), 0, 48);

        $confirmedId = $this->reserve($connection, $path, $query['requestid'], $body, $intent);
        $reply = $confirmedId !== null && $path === 'invoice' && $intent !== null
            ? $this->get($connection, 'invoice/'.$confirmedId)
            : $this->send($connection, 'post', $path, $query, $body);
        $remoteId = $reply[ucfirst($path)]['Id'] ?? null;
        if ((! is_string($remoteId) && ! is_int($remoteId)) || blank($remoteId)
            || (isset($body['Id']) && (string) $remoteId !== (string) $body['Id'])) {
            throw new QuickBooksUnavailable(__('QuickBooks did not confirm the change to this transaction.'));
        }

        if (isset($body['Line'], $body['CustomerRef']) && in_array($path, ['invoice', 'estimate', 'payment'], true)) {
            $this->verifyTransaction($body, $reply[ucfirst($path)] ?? []);
        }

        $operation = DB::table('quickbooks_operations')->where('request_id', $query['requestid']);
        $confirmed = (clone $operation)->whereNull('remote_id')->update([
            'remote_id' => (string) $remoteId,
            'outcome' => 'confirmed',
            'updated_at' => now(),
        ]);
        if (! $confirmed && $operation->value('remote_id') !== (string) $remoteId) {
            throw new QuickBooksUnavailable(__('QuickBooks returned a different record for the same request. Check it in QuickBooks before continuing.'));
        }

        return $reply;
    }

    /**
     * Keep the original intent even when the answer is lost. A new attempt
     * on another day recalculates the invoice due date from that day.
     *
     * @param  array<string, mixed>  $body
     */
    private function reserve(QuickBooksConnection $connection, string $kind, string $requestId, array $body, ?string $intent): ?string
    {
        if ($kind === 'invoice' && $intent !== null) {
            unset($body['DueDate']);
        }
        $payloadHash = hash('sha256', json_encode($body, JSON_THROW_ON_ERROR));
        $realmHash = hash('sha256', $connection->realm_id);
        $subjectId = preg_match('/^(?:job|payment|option|lead):(\d+)(?:$|:)/', $intent ?? '', $match) === 1
            ? (int) $match[1] : null;
        DB::table('quickbooks_operations')->insertOrIgnore([
            'kind' => $kind,
            'request_id' => $requestId,
            'realm_hash' => $realmHash,
            'payload_hash' => $payloadHash,
            'subject_id' => $subjectId,
            'outcome' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $receipt = DB::table('quickbooks_operations')->where('request_id', $requestId)->first();
        if ($receipt === null || $receipt->kind !== $kind || $receipt->realm_hash !== $realmHash || $receipt->payload_hash !== $payloadHash) {
            throw new QuickBooksUnavailable(__('The original QuickBooks request has changed. Check it in QuickBooks before continuing.'));
        }

        return $receipt->remote_id;
    }

    /**
     * A replay can return the earlier result after someone edited the job.
     * Compare pre-tax cents because QuickBooks calculates the tax itself.
     *
     * @param  array<string, mixed>  $sent
     */
    private function verifyTransaction(array $sent, mixed $kept): void
    {
        $net = (int) round(array_sum(array_column($sent['Line'], 'Amount')) * 100);
        $total = $kept['TotalAmt'] ?? null;
        $tax = $kept['TxnTaxDetail']['TotalTax'] ?? 0;

        if ((isset($sent['DepartmentRef']) && ($kept['DepartmentRef']['value'] ?? null) !== $sent['DepartmentRef']['value']) || ! is_numeric($total) || ! is_numeric($tax)
            || (string) ($kept['CustomerRef']['value'] ?? '') !== (string) $sent['CustomerRef']['value']
            || (int) round((float) $total * 100) - (int) round((float) $tax * 100) !== $net) {
            throw new QuickBooksUnavailable(__('The QuickBooks customer or amount could not be confirmed. Check the transaction in QuickBooks before continuing.'));
        }
    }

    /**
     * Have QuickBooks email an invoice or an estimate to the customer, from
     * the company's own address (slice 38, step 38c): "invoice/12".
     *
     * @return array<string, mixed>
     *
     * @throws QuickBooksUnavailable
     */
    public function email(QuickBooksConnection $connection, string $path, string $to): array
    {
        $reply = $this->send($connection, 'email', $path.'/send', ['sendTo' => $to]);
        [$kind, $id] = explode('/', $path, 2);
        $transaction = $reply[ucfirst($kind)] ?? null;
        if ((string) ($transaction['Id'] ?? '') !== $id || ($transaction['EmailStatus'] ?? null) !== 'EmailSent') {
            throw new QuickBooksUnavailable(__('QuickBooks did not confirm delivery of this transaction. Check it in QuickBooks before sending again.'));
        }

        return $reply;
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     *
     * @throws QuickBooksUnavailable
     */
    private function send(QuickBooksConnection $connection, string $method, string $path, array $query = [], ?array $body = null): array
    {
        if ($connection->failed_at !== null) {
            throw new QuickBooksUnavailable(__('QuickBooks needs connecting again for :location.', ['location' => $connection->location->name]));
        }

        if ($connection->access_token_expires_at->lessThanOrEqualTo(now()->addSeconds(self::RENEW_SECONDS))) {
            $this->renew($connection);
        }

        $response = $this->read($connection, $method, $path, $query, $body);

        if ($response->status() === 401) {
            $this->renew($connection);
            $response = $this->read($connection, $method, $path, $query, $body);
        }

        $code = (string) $response->json('Fault.Error.0.code');
        if ($method === 'get' && ($response->status() === 404 || ($response->status() === 400
            && ($code === '610' || $response->json('Fault.Error.0.Message') === 'Object Not Found')))) {
            throw new QuickBooksNotFound(__('QuickBooks no longer has that for :location.', ['location' => $connection->location->name]));
        }

        if (! $response->successful() || ! is_array($response->json())) {
            $detail = $response->json('Fault.Error.0.Detail') ?? $response->json('Fault.Error.0.Message');

            throw new QuickBooksUnavailable(is_string($detail) && $method !== 'get'
                ? __('QuickBooks refused that for :location: :detail', ['location' => $connection->location->name, 'detail' => $detail])
                : __('QuickBooks did not answer for :location (:status).', ['location' => $connection->location->name, 'status' => $response->status()]),
                $response->status() === 400 && $code === '6240' ? 6240 : 0);
        }

        return $response->json();
    }

    /**
     * The company's name, read with keys just given.
     */
    public function companyName(string $realmId, string $accessToken): ?string
    {
        try {
            $response = $this->api()->withToken($accessToken)->get($this->apiBase()."/v3/company/{$realmId}/companyinfo/{$realmId}", ['minorversion' => self::MINOR_VERSION]);
        } catch (ConnectionException) {
            return null;
        }

        $name = $response->successful() ? $response->json('CompanyInfo.CompanyName') : null;

        return is_string($name) && $name !== '' ? mb_substr($name, 0, 250) : null;
    }

    /**
     * Tell QuickBooks to forget a connection's keys. Best effort: they are
     * removed from Backoffice whatever QuickBooks answers.
     */
    public function revoke(QuickBooksConnection $connection): void
    {
        try {
            $this->app()->asJson()->post(self::REVOKE_URL, ['token' => $connection->refresh_token]);
        } catch (ConnectionException) {
            // Removed from Backoffice all the same.
        }
    }

    /**
     * What a connection keeps from a set of keys.
     *
     * @param  array{access_token: string, refresh_token: string, access_expires_in: int, refresh_expires_in: int|null}  $tokens
     * @return array{access_token: string, refresh_token: string, access_token_expires_at: CarbonImmutable, refresh_token_expires_at: CarbonImmutable|null}
     */
    public static function stored(array $tokens): array
    {
        return [
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
            'access_token_expires_at' => now()->addSeconds($tokens['access_expires_in']),
            'refresh_token_expires_at' => $tokens['refresh_expires_in'] === null ? null : now()->addSeconds($tokens['refresh_expires_in']),
        ];
    }

    /**
     * @param  array<string, string>  $form
     * @return array{access_token: string, refresh_token: string, access_expires_in: int, refresh_expires_in: int|null}
     *
     * @throws QuickBooksUnavailable
     */
    private function tokens(array $form): array
    {
        try {
            $response = $this->app()->asForm()->post(self::TOKEN_URL, $form);
        } catch (ConnectionException) {
            throw new QuickBooksUnavailable(__('QuickBooks could not be reached. Try again in a moment.'));
        }

        $access = $response->json('access_token');
        $refresh = $response->json('refresh_token');

        if (! $response->successful() || ! is_string($access) || ! is_string($refresh)) {
            throw new QuickBooksRefused(__('QuickBooks did not approve the connection. Connect it again.'));
        }

        $refreshExpires = $response->json('x_refresh_token_expires_in');

        return [
            'access_token' => $access,
            'refresh_token' => $refresh,
            'access_expires_in' => (int) ($response->json('expires_in') ?? 3600),
            'refresh_expires_in' => is_numeric($refreshExpires) ? (int) $refreshExpires : null,
        ];
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, mixed>|null  $body
     *
     * @throws QuickBooksUnavailable
     */
    private function read(QuickBooksConnection $connection, string $method, string $path, array $query, ?array $body = null): Response
    {
        $url = $this->apiBase().'/v3/company/'.$connection->realm_id.'/'.$path;
        $query = [...$query, 'minorversion' => (string) self::MINOR_VERSION];

        try {
            return match ($method) {
                'post' => $this->api()->withToken($connection->access_token)->asJson()->post($url.'?'.http_build_query($query), $body ?? []),
                // Sending takes no body at all, and QuickBooks refuses an empty JSON one.
                'email' => $this->api()->withToken($connection->access_token)->withBody('', 'application/octet-stream')->post($url.'?'.http_build_query($query)),
                default => $this->api()->withToken($connection->access_token)->get($url, $query),
            };
        } catch (ConnectionException) {
            throw new QuickBooksUnavailable(__('QuickBooks could not be reached for :location. Try again in a moment.', ['location' => $connection->location->name]));
        }
    }

    /**
     * Requests signed with the app's own keys.
     */
    private function app(): PendingRequest
    {
        return Http::withBasicAuth((string) config('services.quickbooks.client_id'), (string) config('services.quickbooks.client_secret'))
            ->acceptJson()
            ->timeout(20);
    }

    private function api(): PendingRequest
    {
        return Http::acceptJson()->timeout(30);
    }

    private function apiBase(): string
    {
        return self::isSandbox() ? 'https://sandbox-quickbooks.api.intuit.com' : 'https://quickbooks.api.intuit.com';
    }
}

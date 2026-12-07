<?php

declare(strict_types=1);

namespace AirsoftDefence\WooCommerce\Connector;

use AirsoftDefence\WooCommerce\Connector\Exception\ApiException;
use AirsoftDefence\WooCommerce\Connector\Exception\TransportException;
use InvalidArgumentException;
use JsonException;
use SensitiveParameter;
use stdClass;

/**
 * Client for the Airsoft Defence JSON API.
 *
 * Attach a bearer token with withToken() for authorised calls. Login and OAuth
 * token requests manage their own credentials and never send that bearer token.
 */
final class Client
{
    /** Production API base URL. */
    public const BASE_URL = 'https://airsoft-defence.co.uk/api';

    /** Demo API base URL. */
    public const DEMO_BASE_URL = 'https://demo.airsoft-defence.co.uk/api';

    private readonly string $baseUrl;

    /**
     * Configure an API client and optionally attach a bearer token.
     *
     * @param string|null $token API login token or OAuth access token.
     * @param string|null $baseUrl Custom API URL. Overrides environment selection.
     * @param int $timeoutSeconds Total timeout per request.
     * @param string|null $environment 'demo' or 'production'. See config.php for the default.
     * @throws InvalidArgumentException If the configuration is invalid.
     */
    public function __construct(
        #[SensitiveParameter] private readonly ?string $token = null,
        ?string $baseUrl = null,
        private readonly int $timeoutSeconds = 30,
        ?string $environment = null,
    ) {
        if ($baseUrl === null) {
            if ($environment === null) {
                $environment = getenv('AIRSOFT_DEFENCE_ENV');
                if ($environment === false || $environment === '') {
                    $settings = require dirname(__DIR__) . '/config.php';
                    $environment = $settings['environment'] ?? null;
                }
            }

            $baseUrl = match ($environment) {
                'production' => self::BASE_URL,
                'demo' => self::DEMO_BASE_URL,
                default => throw new InvalidArgumentException('Airsoft Defence environment must be production or demo.'),
            };
        }

        $parts = wp_parse_url($baseUrl);
        if (
            $parts === false
            || filter_var($baseUrl, FILTER_VALIDATE_URL) === false
            || !isset($parts['scheme'], $parts['host'])
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts)) !== []
        ) {
            throw new InvalidArgumentException(
                'Provide an absolute API base URL without credentials, a query, or a fragment.',
            );
        }

        // Plain HTTP is available for local development and test fixtures.
        $loopback = in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true);
        if ($parts['scheme'] !== 'https' && !($parts['scheme'] === 'http' && $loopback)) {
            throw new InvalidArgumentException('The API base URL must use HTTPS, except for loopback addresses.');
        }

        if ($token !== null && preg_match('/\A[!-~]+\z/', $token) !== 1) {
            throw new InvalidArgumentException(
                'A bearer token must be non-empty and contain no whitespace or controls.',
            );
        }

        if ($timeoutSeconds < 1) {
            throw new InvalidArgumentException('The timeout must be at least one second.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * Start a Sanctum sign-in or return a pending two-factor challenge.
     *
     * @return array{status: 'two_factor_required', tempToken: string}|array{
     *     status: 'authenticated', token: string, user: array|null, client: self
     * }
     * @throws ApiException If sign-in is rejected.
     * @throws JsonException If the request cannot be encoded.
     * @throws TransportException If the exchange fails or the response is unexpected.
     */
    public function sanctumLogin(string $email, #[SensitiveParameter] string $password): array
    {
        return $this->sanctumResult($this->login($email, $password), true);
    }

    /**
     * Complete a Sanctum sign-in with the current six-digit authenticator code.
     *
     * @return array{status: 'authenticated', token: string, user: array|null, client: self}
     * @throws ApiException If verification is rejected.
     * @throws JsonException If the request cannot be encoded.
     * @throws TransportException If the exchange fails or the response is unexpected.
     */
    public function sanctumVerifyTwoFactor(
        #[SensitiveParameter] string $tempToken,
        #[SensitiveParameter] string $code,
    ): array {
        return $this->sanctumResult($this->verifyTwoFactor($tempToken, $code), false);
    }

    /**
     * Complete a Sanctum sign-in with a one-time recovery code.
     *
     * @return array{status: 'authenticated', token: string, user: array|null, client: self}
     * @throws ApiException If recovery is rejected.
     * @throws JsonException If the request cannot be encoded.
     * @throws TransportException If the exchange fails or the response is unexpected.
     */
    public function sanctumRecoverTwoFactor(
        #[SensitiveParameter] string $tempToken,
        #[SensitiveParameter] string $recoveryCode,
    ): array {
        return $this->sanctumResult($this->recoverTwoFactor($tempToken, $recoveryCode), false);
    }

    /**
     * Normalize a Sanctum response. A temporary token never becomes a bearer token.
     *
     * @param array<string, mixed> $response Decoded API sign-in response.
     * @return array<string, mixed> Pending challenge or authenticated session.
     * @throws TransportException If the response is unexpected.
     */
    private function sanctumResult(#[SensitiveParameter] array $response, bool $allowChallenge): array
    {
        if (($response['requires_2fa'] ?? false) === true) {
            $tempToken = $response['temp_token'] ?? null;
            if ($allowChallenge && is_string($tempToken) && preg_match('/\A[!-~]+\z/', $tempToken) === 1) {
                return ['status' => 'two_factor_required', 'tempToken' => $tempToken];
            }
            throw new TransportException('Airsoft Defence returned an invalid two-factor challenge.');
        }

        $token = $response['token'] ?? null;
        if (!is_string($token) || preg_match('/\A[!-~]+\z/', $token) !== 1) {
            throw new TransportException('Airsoft Defence did not return a valid Sanctum bearer token.');
        }

        return [
            'status' => 'authenticated',
            'token' => $token,
            'user' => is_array($response['user'] ?? null) ? $response['user'] : null,
            'client' => $this->withToken($token),
        ];
    }

    /**
     * Return a new client with the supplied bearer token and the same settings.
     *
     * @throws InvalidArgumentException If the bearer token is empty or invalid.
     */
    public function withToken(#[SensitiveParameter] string $token): self
    {
        return new self($token, $this->baseUrl, $this->timeoutSeconds);
    }

    /**
     * Check connectivity using the public GET /ping route.
     *
     * @return array<string, mixed> The API health response.
     * @throws ApiException If the API returns a non-success status.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function ping(): array
    {
        return $this->send('GET', '/ping', authenticated: false) ?? [];
    }

    /**
     * Obtain an API login token or start a two-factor challenge.
     *
     * @return array<string, mixed> Contains token on success, or requires_2fa and temp_token for a challenge.
     * @throws ApiException If sign-in is rejected.
     * @throws TransportException If the response cannot be obtained or decoded.
     * @throws JsonException If the credentials cannot be encoded as JSON.
     */
    public function login(string $email, #[SensitiveParameter] string $password): array
    {
        return $this->send('POST', '/login', body: [
            'email' => $email,
            'password' => $password,
        ], authenticated: false) ?? [];
    }

    /**
     * Complete a sign-in challenge using a current authenticator code.
     *
     * @param string $temporaryToken The temp_token returned by login().
     * @param string $code The authenticator code as text to preserve leading zeroes.
     * @return array<string, mixed> The API login response containing token.
     * @throws ApiException If the challenge or code is invalid.
     * @throws TransportException If the response cannot be obtained or decoded.
     * @throws JsonException If the request cannot be encoded as JSON.
     */
    public function verifyTwoFactor(
        #[SensitiveParameter] string $temporaryToken,
        #[SensitiveParameter] string $code,
    ): array {
        return $this->send('POST', '/two-factor/verify', body: [
            'temp_token' => $temporaryToken,
            'code' => $code,
        ], authenticated: false) ?? [];
    }

    /**
     * Complete a sign-in challenge using an unused recovery code.
     *
     * @param string $temporaryToken The temp_token returned by login().
     * @param string $recoveryCode An unused account recovery code.
     * @return array<string, mixed> The API login response containing token.
     * @throws ApiException If the challenge or recovery code is invalid.
     * @throws TransportException If the response cannot be obtained or decoded.
     * @throws JsonException If the request cannot be encoded as JSON.
     */
    public function recoverTwoFactor(
        #[SensitiveParameter] string $temporaryToken,
        #[SensitiveParameter] string $recoveryCode,
    ): array {
        return $this->send('POST', '/two-factor/recovery', body: [
            'temp_token' => $temporaryToken,
            'recovery_code' => $recoveryCode,
        ], authenticated: false) ?? [];
    }

    /**
     * Register an OAuth client using the owner account's API login token.
     *
     * Register once per integration and keep the issued client secret server-side.
     *
     * @param string $redirectUri The exact absolute URL that will receive OAuth callbacks.
     * @return array<string, mixed> Includes data.client_id, data.client_secret, and data.scopes.
     * @throws InvalidArgumentException If the client has no bearer token.
     * @throws ApiException If the account lacks permission or registration fails.
     * @throws TransportException If the response cannot be obtained or decoded.
     * @throws JsonException If the registration cannot be encoded as JSON.
     */
    public function registerOAuthClient(string $name, string $redirectUri, ?string $description = null): array
    {
        if ($this->token === null) {
            throw new InvalidArgumentException(
                'OAuth client registration requires an Airsoft Defence API login token.',
            );
        }

        $fields = ['name' => $name, 'redirect_uri' => $redirectUri];
        if ($description !== null) {
            $fields['description'] = $description;
        }

        return $this->request('POST', '/oauth/clients', json: $fields) ?? [];
    }

    /**
     * Request an OAuth access token for unattended, server-to-server use.
     *
     * @param string|null $scope Space-separated scopes granted to the registered client.
     * @return array<string, mixed> OAuth token response, including access_token and expiry metadata.
     * @throws ApiException If the client credentials or scopes are rejected.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function clientCredentials(
        string $clientId,
        #[SensitiveParameter] string $clientSecret,
        ?string $scope = null,
    ): array {
        $fields = [
            'grant_type' => 'client_credentials',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
        ];
        if ($scope !== null) {
            $fields['scope'] = $scope;
        }

        return $this->send('POST', '/oauth/token', body: $fields, authenticated: false, form: true) ?? [];
    }

    /**
     * Build the URL where the user signs in and grants access in a browser.
     *
     * @param string $redirectUri The exact registered callback URL.
     * @param string $state The single-use value your application will validate in the callback.
     * @param string|null $scope Space-separated scopes requested for this user connection.
     * @param string|null $codeVerifier RFC 7636 verifier for an S256 challenge.
     * @throws InvalidArgumentException If state is empty or the PKCE verifier is malformed.
     */
    public function authorizationUrl(
        string $clientId,
        string $redirectUri,
        string $state,
        ?string $scope = null,
        #[SensitiveParameter] ?string $codeVerifier = null,
    ): string {
        if ($state === '') {
            throw new InvalidArgumentException('Provide a non-empty OAuth state value.');
        }

        $fields = [
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'scope' => $scope,
        ];
        if ($codeVerifier !== null) {
            if (preg_match('~\A[A-Za-z0-9._\x7E-]{43,128}\z~', $codeVerifier) !== 1) {
                throw new InvalidArgumentException('Provide a valid OAuth PKCE code verifier.');
            }

            $verifierHash = hash('sha256', $codeVerifier, true);
            $fields['code_challenge'] = rtrim(strtr(base64_encode($verifierHash), '+/', '-_'), '=');
            $fields['code_challenge_method'] = 'S256';
        }
        $query = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);

        $webUrl = str_ends_with($this->baseUrl, '/api') ? substr($this->baseUrl, 0, -4) : $this->baseUrl;

        return $webUrl . '/oauth/authorize?' . $query;
    }

    /**
     * Exchange a code for tokens after validating the callback state.
     *
     * @param string $redirectUri The same callback URL used to request authorisation.
     * @param string $code The single-use code received in the callback.
     * @param string|null $codeVerifier The verifier used when building the authorisation URL.
     * @return array<string, mixed> OAuth token response, including refresh_token if issued.
     * @throws ApiException If the code exchange is rejected.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function exchangeAuthorizationCode(
        string $clientId,
        #[SensitiveParameter] string $clientSecret,
        string $redirectUri,
        #[SensitiveParameter] string $code,
        #[SensitiveParameter] ?string $codeVerifier = null,
    ): array {
        $fields = [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => $redirectUri,
            'code' => $code,
        ];
        if ($codeVerifier !== null) {
            $fields['code_verifier'] = $codeVerifier;
        }

        return $this->send('POST', '/oauth/token', body: $fields, authenticated: false, form: true) ?? [];
    }

    /**
     * Renew access using a refresh token issued for the same OAuth client.
     *
     * @return array<string, mixed> OAuth token response, including a replacement refresh token if issued.
     * @throws ApiException If the token is expired, revoked, or otherwise rejected.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function refreshOAuthToken(
        string $clientId,
        #[SensitiveParameter] string $clientSecret,
        #[SensitiveParameter] string $refreshToken,
    ): array {
        return $this->send('POST', '/oauth/token', body: [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'refresh_token' => $refreshToken,
        ], authenticated: false, form: true) ?? [];
    }

    /**
     * Read the current API session state.
     *
     * @return array<array-key, mixed>|null The API response, or null for an empty body.
     * @throws ApiException If the API returns a non-success status.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function sessionCheck(): ?array
    {
        return $this->request('GET', '/session-check');
    }

    /**
     * Read the user associated with the active bearer token.
     *
     * @return array<array-key, mixed>|null The API response, or null for an empty body.
     * @throws ApiException If the API returns a non-success status.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function currentUser(): ?array
    {
        return $this->request('GET', '/user');
    }

    /**
     * Read the signed-in user's API details.
     *
     * @return array<array-key, mixed>|null The API response, or null for an empty body.
     * @throws ApiException If the API returns a non-success status.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function userDetails(): ?array
    {
        return $this->request('GET', '/users/details');
    }

    /**
     * List sites visible to the active account.
     *
     * @param array<string, mixed> $query Filters documented for GET /sites.
     * @return array<array-key, mixed>|null The API response, or null for an empty body.
     * @throws ApiException If the API returns a non-success status.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function listSites(array $query = []): ?array
    {
        return $this->request('GET', '/sites', $query);
    }

    /**
     * Fetch a site by its numeric site ID.
     *
     * @return array<array-key, mixed>|null The API response, or null for an empty body.
     * @throws ApiException If the API returns a non-success status.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function getSite(int $siteId): ?array
    {
        return $this->request('GET', "/sites/{$siteId}");
    }

    /**
     * List stores visible to the active account.
     *
     * @param array<string, mixed> $query Filters documented for GET /stores.
     * @return array<array-key, mixed>|null The API response, or null for an empty body.
     * @throws ApiException If the API returns a non-success status.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function listStores(array $query = []): ?array
    {
        return $this->request('GET', '/stores', $query);
    }

    /**
     * Fetch a store by its numeric store ID.
     *
     * @return array<array-key, mixed>|null The API response, or null for an empty body.
     * @throws ApiException If the API returns a non-success status.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function getStore(int $storeId): ?array
    {
        return $this->request('GET', "/stores/{$storeId}");
    }

    /**
     * List one page of games visible to the active account.
     *
     * @param int $page Page number, starting at 1.
     * @param int $perPage Requested page size.
     * @return array<array-key, mixed>|null The API response, or null for an empty body.
     * @throws ApiException If the API returns a non-success status.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function listGames(int $page = 1, int $perPage = 25): ?array
    {
        return $this->request('GET', '/games', ['page' => $page, 'per_page' => $perPage]);
    }

    /**
     * Fetch a game by its numeric game ID.
     *
     * @return array<array-key, mixed>|null The API response, or null for an empty body.
     * @throws ApiException If the API returns a non-success status.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function getGame(int $gameId): ?array
    {
        return $this->request('GET', "/games/{$gameId}");
    }

    /**
     * Read the API's defence status for a player the account is authorised to check.
     *
     * @param int $playerId The numeric player ID accepted by the player status endpoint.
     * @return array<array-key, mixed>|null The API response, or null for an empty body.
     * @throws ApiException If the API returns a non-success status.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function playerStatus(int $playerId): ?array
    {
        return $this->request('GET', "/players/{$playerId}/status");
    }

    /**
     * Record a player's attendance at a site as an authorised account.
     *
     * @param int $siteId The numeric site ID.
     * @param int $userId The attendee's numeric user ID.
     * @return array<array-key, mixed>|null The API response, or null for an empty body.
     * @throws ApiException If check-in is rejected, including a conflict for an existing check-in.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function checkInPlayer(int $siteId, int $userId): ?array
    {
        return $this->request('POST', "/games/checkin/{$siteId}/{$userId}");
    }

    /**
     * Record the active user's attendance at the specified site.
     *
     * @return array<array-key, mixed>|null The API response, or null for an empty body.
     * @throws ApiException If check-in is rejected, including a conflict for an existing check-in.
     * @throws TransportException If the response cannot be obtained or decoded.
     */
    public function selfCheckIn(int $siteId): ?array
    {
        return $this->request('POST', "/games/self-checkin/{$siteId}");
    }

    /**
     * Call a documented JSON route relative to the API base URL.
     *
     * @param string $method HTTP verb, such as GET, POST, or DELETE.
     * @param string $path API-relative route, such as /legal/versions.
     * @param array<string, mixed> $query Query parameters to encode separately from the route.
     * @param array<array-key, mixed>|null $json Request data to encode as JSON, or null to omit the body.
     * @return array<array-key, mixed>|null Decoded JSON object or list, or null for an empty body.
     * @throws InvalidArgumentException If the verb or route format is invalid.
     * @throws ApiException If the API returns a non-success status.
     * @throws TransportException If the response cannot be obtained or decoded.
     * @throws JsonException If the supplied request body cannot be encoded.
     */
    public function request(
        string $method,
        string $path,
        array $query = [],
        #[SensitiveParameter] ?array $json = null,
    ): ?array {
        return $this->send($method, $path, $query, $json);
    }

    /**
     * Send a request and decode the response or raise the appropriate exception.
     *
     * @param array<string, mixed> $query Parameters to encode in the URL.
     * @param array<array-key, mixed>|null $body Request body fields, if present.
     * @param bool $authenticated Whether the request may carry the client's bearer token.
     * @param bool $form Whether to encode the body as OAuth form data instead of JSON.
     * @return array<array-key, mixed>|null Decoded JSON object or list, or null for an empty body.
     * @throws InvalidArgumentException If the verb or route format is invalid.
     * @throws ApiException If the API returns a non-success status.
     * @throws TransportException If the response cannot be obtained or decoded.
     * @throws JsonException If the supplied request body cannot be encoded.
     */
    private function send(
        string $method,
        string $path,
        array $query = [],
        #[SensitiveParameter] ?array $body = null,
        bool $authenticated = true,
        bool $form = false,
    ): ?array {
        $method = strtoupper($method);
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'], true)) {
            throw new InvalidArgumentException('Unsupported HTTP method.');
        }
        if (preg_match('~\A(?:/[a-zA-Z0-9_-][a-zA-Z0-9._-]*)+\z~', $path) !== 1) {
            throw new InvalidArgumentException('Provide an API-relative path with no query or fragment.');
        }

        $url = $this->baseUrl . $path;
        $queryString = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        if ($queryString !== '') {
            $url .= '?' . $queryString;
        }

        $headers = ['Accept' => 'application/json'];
        if ($authenticated && $this->token !== null) {
            $headers['Authorization'] = 'Bearer ' . $this->token;
        }

        // Keep credentials on the configured origin and use the host site's HTTP transport.
        $options = [
            'method' => $method,
            'timeout' => $this->timeoutSeconds,
            'redirection' => 0,
        ];
        if ($body !== null) {
            $headers['Content-Type'] = $form ? 'application/x-www-form-urlencoded' : 'application/json';
            $options['body'] = $form
                ? http_build_query($body, '', '&', PHP_QUERY_RFC3986)
                : json_encode($body === [] ? new stdClass() : $body, JSON_THROW_ON_ERROR);
        }
        $options['headers'] = $headers;

        $response = wp_safe_remote_request($url, $options);
        if (is_wp_error($response)) {
            throw new TransportException('Could not connect to Airsoft Defence through the WordPress HTTP API.');
        }

        $raw = wp_remote_retrieve_body($response);
        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status < 100) {
            throw new TransportException('Airsoft Defence did not return an HTTP status.');
        }
        $retryHeader = wp_remote_retrieve_header($response, 'retry-after');
        $retryAfter = is_string($retryHeader) && trim($retryHeader) !== '' ? trim($retryHeader) : null;

        $success = $status >= 200 && $status < 300;
        $decoded = null;
        if ($raw !== '') {
            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (JsonException $exception) {
                // A proxy can return an HTML error page. Keep its HTTP status available.
                if ($success) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Keep the previous exception for diagnostics; only a fixed message is displayed.
                    throw new TransportException('Airsoft Defence returned invalid JSON.', previous: $exception);
                }
            }
        }

        if (!$success) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The response metadata is structured exception data and is never printed.
            throw new ApiException($status, is_array($decoded) ? $decoded : null, $retryAfter);
        }
        if ($raw !== '' && !is_array($decoded)) {
            throw new TransportException('Airsoft Defence returned an unexpected JSON response.');
        }

        return $decoded;
    }
}

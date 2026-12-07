<?php

declare(strict_types=1);

namespace AirsoftDefence\WooCommerce;

use AirsoftDefence\WooCommerce\Connector\Client;
use AirsoftDefence\WooCommerce\Connector\Exception\ApiException;
use AirsoftDefence\WooCommerce\Connector\Exception\TransportException;
use RuntimeException;

defined('ABSPATH') || exit;

/** Display-safe diagnostics recognised by the WooCommerce integration. */
final class IntegrationError extends RuntimeException
{
}

/** Serialize token rotation and concurrent order writes using the shared WordPress database. */
function locked(string $resource, callable $callback): mixed
{
    global $wpdb;
    $lock = 'adwc:' . substr(hash('sha256', DB_NAME . ':' . $wpdb->prefix . ':' . $resource), 0, 55);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory locks are atomic and specific to this database connection.
    $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock));
    if ((string) $acquired !== '1') {
        throw new IntegrationError('Another request is in progress. Try again shortly.');
    }

    try {
        return $callback();
    } finally {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the live lock on the same database connection.
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

/** Keep Demo and Production credentials separate and use the PHP SDK for all API requests. */
final class Connection
{
    private const LEGACY_OPTION = 'adwc_connection';
    private const CONNECTION_PREFIX = 'adwc_connection_';
    public const ENVIRONMENTS = ['production', 'demo'];
    private const SETTINGS = 'adwc_settings';
    private const INSTALLATIONS = 'adwc_installations';
    private const HOSTED_ATTEMPT = 'adwc_hosted_attempt';
    private const SCOPES = ['user:limited', 'user:full'];

    /** Validate a store, installation or member ID before using it in a request. */
    public static function isUuid(string $value): bool
    {
        return preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/i', $value) === 1;
    }

    /** Returns only the public checkout settings. */
    public function settings(): array
    {
        $settings = (array) get_option(self::SETTINGS, []);
        return [
            'environment' => ($settings['environment'] ?? '') === 'demo' ? 'demo' : 'production',
            'qr' => !empty($settings['qr']),
        ];
    }

    /** Update the checkout scanner option without changing the active environment. */
    public function saveSettings(bool $qr): void
    {
        locked('auth', function () use ($qr): void {
            update_option(self::SETTINGS, ['environment' => $this->settings()['environment'], 'qr' => $qr], false);
        });
    }

    /** Switch future checkouts after ensuring the selected environment has its own store connection. */
    public function activate(string $environment): void
    {
        $environment = $this->environment($environment);
        locked('auth', function () use ($environment): void {
            $connection = $this->read($environment);
            if (empty($connection['access_token']) || empty($connection['store']['id'])) {
                throw new IntegrationError('Connect this environment and select a retailer store before activating it.');
            }
            $this->migrateLegacy();
            $settings = $this->settings();
            if ($settings['environment'] !== $environment
                && !update_option(self::SETTINGS, ['environment' => $environment, 'qr' => $settings['qr']], false)) {
                throw new IntegrationError('WordPress could not change the active environment.');
            }
        });
    }

    /** Test this environment's access without reading a customer's member record. */
    public function testConnection(string $environment): void
    {
        $environment = $this->environment($environment);
        locked('auth', function () use ($environment): void {
            $saved = $this->read($environment);
            if (empty($saved['store']['id'])) {
                throw new IntegrationError('Select a retailer store before testing the connection.');
            }

            // Hosted tokens are limited to member checks. Refresh verifies store eligibility
            // without creating a buyer lookup or using a made-up member reference.
            $hosted = ($saved['mode'] ?? '') === 'hosted';
            $connection = $this->authorisedConnection($environment, $hosted);
            if (!$hosted) {
                $this->requireStore($this->sdk($environment, $connection['access_token']), $connection['store']);
            }
        });
    }

    /** Validate an explicit environment. A null value follows the current checkout setting. */
    private function environment(?string $environment = null): string
    {
        $selected = $environment ?? $this->settings()['environment'];
        if (!in_array($selected, self::ENVIRONMENTS, true)) {
            throw new IntegrationError('Choose Production or Demo.');
        }
        return $selected;
    }

    /** The SDK's explicit environment overrides both its config.php and process defaults. */
    private function sdk(string $environment, ?string $token = null): Client
    {
        return new Client(token: $token, timeoutSeconds: 5, environment: $environment);
    }

    /** Return the exact WordPress callback shared by both environments. */
    public function callbackUrl(): string
    {
        return add_query_arg('action', 'adwc_oauth_callback', admin_url('admin-post.php'));
    }

    /** Connection state for the settings screen, without token or secret disclosure. */
    public function summary(?string $environment = null): array
    {
        $environment = $this->environment($environment);
        $connection = $this->read($environment);
        return [
            'registered' => !empty($connection['client_id']),
            'connected' => !empty($connection['access_token']),
            'hosted' => ($connection['mode'] ?? '') === 'hosted',
            'installation' => isset(((array) get_option(self::INSTALLATIONS, []))[$environment]),
            'store' => $connection['store'] ?? [],
            'stores' => $connection['stores'] ?? [],
        ];
    }

    /**
     * Start browser onboarding without an Airsoft Defence token or existing OAuth client.
     */
    public function startHosted(
        int $userId,
        #[\SensitiveParameter] string $sessionToken,
        ?string $environment = null,
    ): string {
        $environment = $this->environment($environment);
        return locked('auth', function () use ($userId, $sessionToken, $environment): string {
            $session = $this->sessionDigest($sessionToken);
            $callback = $this->callbackUrl();
            $installation = $this->installationId($environment, $callback);
            $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            try {
                $result = $this->sdk($environment)->request('POST', '/integrations/store/connections', json: [
                    'installation_id' => $installation,
                    'redirect_uri' => $callback,
                    'code_challenge' => $challenge,
                ]);
            } catch (ApiException $error) {
                if ($error->statusCode === 404) {
                    throw new IntegrationError(
                        'Hosted connection is unavailable in this environment. Use the existing OAuth client setup below.',
                    );
                }
                if ($error->statusCode === 422) {
                    throw new IntegrationError('Airsoft Defence requires a public HTTPS WordPress callback URL.');
                }
                throw $error;
            }

            $id = $result['attempt_id'] ?? '';
            $approval = $result['approval_url'] ?? '';
            $expires = is_string($result['expires_at'] ?? null) ? strtotime($result['expires_at']) : false;
            if (!is_string($id) || !self::isUuid($id) || !is_string($approval)
                || $expires === false || $expires <= time()
                || !$this->isApprovalUrl($approval, $environment, $id)) {
                throw new IntegrationError('Airsoft Defence returned an invalid connection request.');
            }

            $this->saveHostedAttempt([
                'attempt_id' => $id,
                'installation_id' => $installation,
                'user_id' => $userId,
                'session' => $session,
                'environment' => $environment,
                'callback' => $callback,
                'verifier' => $verifier,
                'expires_at' => min($expires, time() + 600),
            ]);
            return $approval;
        });
    }

    /**
     * Stage the cross-site form POST. Authentication happens on the local confirmation action.
     */
    public function stageHostedProof(string $id, #[\SensitiveParameter] string $proof): void
    {
        if (!self::isUuid($id) || !preg_match('/\A[A-Za-z0-9]{64}\z/', $proof)) {
            throw new IntegrationError('The connection return is invalid.');
        }
        locked('auth', function () use ($id, $proof): void {
            $matches = [];
            foreach (self::ENVIRONMENTS as $environment) {
                try {
                    $candidate = $this->hostedAttempt($environment);
                } catch (IntegrationError) {
                    continue;
                }
                if (($candidate['attempt_id'] ?? '') === $id) {
                    $matches[] = $candidate;
                }
            }
            if (count($matches) !== 1) {
                throw new IntegrationError('The connection request has expired. Start again from WooCommerce.');
            }
            $attempt = $matches[0];
            if (($attempt['proof'] ?? null) !== $proof) {
                $attempt['proof'] = $proof;
                $this->saveHostedAttempt($attempt);
            }
        });
    }

    /** Only the administrator session that began the attempt can see the completion control. */
    public function hostedReady(
        int $userId,
        #[\SensitiveParameter] string $sessionToken,
        ?string $environment = null,
    ): bool {
        $attempt = $this->hostedAttempt($this->environment($environment));
        return $sessionToken !== '' && isset($attempt['proof'])
            && $this->ownsAttempt($attempt, $userId, $sessionToken);
    }

    /** Redeem the staged return and exchange its Passport code using the original verifier. */
    public function finishHosted(
        int $userId,
        #[\SensitiveParameter] string $sessionToken,
        ?string $environment = null,
    ): void {
        $environment = $this->environment($environment);
        locked('auth', function () use ($userId, $sessionToken, $environment): void {
            $attempt = $this->hostedAttempt($environment);
            if (!isset($attempt['proof']) || !$this->ownsAttempt($attempt, $userId, $sessionToken)) {
                throw new IntegrationError('Return to the WordPress session that started this connection, or start again.');
            }

            $sdk = $this->sdk($environment);
            try {
                $response = $sdk->request('POST', '/integrations/store/connections/' . $attempt['attempt_id'] . '/redeem', json: [
                    'code_verifier' => $attempt['verifier'],
                    'approval_proof' => $attempt['proof'],
                ]);
            } catch (ApiException $error) {
                switch ($error->statusCode) {
                    case 403:
                        unset($attempt['proof']);
                        $this->saveHostedAttempt($attempt);
                        throw new IntegrationError('Airsoft Defence rejected the approval. Return from Airsoft Defence again or start over.');
                    case 409:
                        throw new IntegrationError('Retailer approval is pending. Complete it on Airsoft Defence.');
                    case 410:
                    case 422:
                        delete_transient($this->attemptKey($environment));
                        throw new IntegrationError('The connection request can no longer be used. Start a new connection.');
                    default:
                        throw $error;
                }
            }

            // Redemption is one-time and may have rotated the previous credentials.
            delete_transient($this->attemptKey($environment));
            $store = $response['store'] ?? null;
            $clientId = $response['client_id'] ?? '';
            $secret = $response['client_secret'] ?? '';
            $code = $response['authorization_code'] ?? '';
            $scope = $response['scope'] ?? '';
            if (!is_string($clientId) || !self::isUuid($clientId) || !is_string($secret) || $secret === ''
                || !is_string($code) || $code === '' || !in_array($scope, self::SCOPES, true)
                || ($response['redirect_uri'] ?? '') !== $attempt['callback']
                || !is_array($store) || !is_string($store['id'] ?? null) || !self::isUuid($store['id'])
                || !is_string($store['name'] ?? null)) {
                throw new IntegrationError('Airsoft Defence returned incomplete connection details. Start again.');
            }

            $previous = $this->read($environment);
            try {
                $tokens = $sdk->exchangeAuthorizationCode(
                    $clientId, $secret, $attempt['callback'], $code, $attempt['verifier'],
                );
                $connection = $this->applyTokens([
                    'client_id' => $clientId,
                    'client_secret' => $secret,
                    'scope' => $scope,
                    'mode' => 'hosted',
                    'store' => ['id' => $store['id'], 'name' => sanitize_text_field($store['name'])],
                ], $tokens);
                $this->save($environment, $connection);
            } catch (\Throwable) {
                if (($previous['mode'] ?? '') === 'hosted' && $previous['client_id'] === $clientId) {
                    $this->invalidateHosted($environment, $previous);
                }
                throw new IntegrationError('The approval was used, but the connection could not be saved. Start a new connection.');
            }
        });
    }

    /** Check the exact configured origin and the consent path supplied by Airsoft Defence. */
    private function isApprovalUrl(string $url, string $environment, string $id): bool
    {
        $parts = wp_parse_url($url);
        $host = $environment === 'demo' ? 'demo.airsoft-defence.co.uk' : 'airsoft-defence.co.uk';
        return ($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') === $host
            && ($parts['path'] ?? '') === '/integrations/store/connect/' . $id
            && array_intersect(['port', 'user', 'pass', 'query', 'fragment'], array_keys($parts ?: [])) === [];
    }

    /** Keep a stable ID for this site's environment and exact callback address. */
    private function installationId(string $environment, string $callback): string
    {
        if (!str_starts_with($callback, 'https://')) {
            throw new IntegrationError('Use HTTPS for the WordPress OAuth callback.');
        }
        $installations = (array) get_option(self::INSTALLATIONS, []);
        $installation = $installations[$environment] ?? [];
        if (($installation['callback'] ?? '') === $callback
            && is_string($installation['id'] ?? null) && self::isUuid($installation['id'])) {
            return $installation['id'];
        }
        $id = wp_generate_uuid4();
        $installations[$environment] = ['id' => $id, 'callback' => $callback];
        if (!update_option(self::INSTALLATIONS, $installations, false)) {
            throw new IntegrationError('WordPress could not save this installation reference.');
        }
        return $id;
    }

    /** Bind a pending approval to the current WordPress session without storing its cookie token. */
    private function sessionDigest(#[\SensitiveParameter] string $sessionToken): string
    {
        if ($sessionToken === '') {
            throw new IntegrationError('Sign in to WordPress again before connecting Airsoft Defence.');
        }
        return hash('sha256', $sessionToken);
    }

    /** Compare the local administrator and browser session that initiated setup. */
    private function ownsAttempt(array $attempt, int $userId, #[\SensitiveParameter] string $sessionToken): bool
    {
        return $attempt['user_id'] === $userId && $sessionToken !== ''
            && hash_equals($attempt['session'], $this->sessionDigest($sessionToken));
    }

    /** An approval belongs to its original environment even if checkout is switched meanwhile. */
    private function hostedAttempt(string $environment): array
    {
        $sealed = get_transient($this->attemptKey($environment));
        if ($sealed === false) {
            return [];
        }
        $attempt = $this->unseal($sealed);
        if ($attempt['expires_at'] <= time() || $attempt['environment'] !== $environment
            || $attempt['callback'] !== $this->callbackUrl()) {
            return [];
        }
        return $attempt;
    }

    /** Save encrypted approval data only until the original attempt expires. */
    private function saveHostedAttempt(#[\SensitiveParameter] array $attempt): void
    {
        $ttl = $attempt['expires_at'] - time();
        if ($ttl <= 0 || !set_transient($this->attemptKey($attempt['environment']), $this->seal($attempt), $ttl)) {
            throw new IntegrationError('WordPress could not save this connection attempt. Start again.');
        }
    }

    /** Each environment can have one pending hosted approval. */
    private function attemptKey(string $environment): string
    {
        return self::HOSTED_ATTEMPT . '_' . $environment;
    }

    /**
     * Register with a one-time setup input or use a client already made in Authorised Apps.
     * The setup token is used only for the register call and is not saved.
     */
    public function start(
        int $userId,
        #[\SensitiveParameter] string $setupToken,
        string $clientId,
        #[\SensitiveParameter] string $clientSecret,
        string $scope,
        ?string $environment = null,
    ): string {
        $environment = $this->environment($environment);
        return locked('auth', function () use ($userId, $setupToken, $clientId, $clientSecret, $scope, $environment): string {
            $connection = $this->read($environment);
            if (($connection['mode'] ?? '') === 'hosted') {
                throw new IntegrationError('Use the hosted Connect button for this installation.');
            }
            $callback = $this->callbackUrl();
            if (!str_starts_with($callback, 'https://')) {
                throw new IntegrationError('Use HTTPS for the WordPress OAuth callback.');
            }
            if (empty($connection['client_id'])) {
                if ($setupToken !== '') {
                    $registered = $this->sdk($environment, $setupToken)->registerOAuthClient(
                        'WooCommerce – ' . substr((string) wp_parse_url(home_url(), PHP_URL_HOST), 0, 200),
                        $callback,
                        'Retailer defence verification for a WooCommerce installation.',
                    );
                    $data = $registered['data'] ?? [];
                    $clientId = $data['client_id'] ?? '';
                    $clientSecret = $data['client_secret'] ?? '';
                    $granted = is_array($data['scopes'] ?? null) ? $data['scopes'] : [];
                    $available = array_values(array_intersect(self::SCOPES, $granted));
                    $scope = $available[0] ?? '';
                }
                if (!is_string($clientId) || !self::isUuid($clientId) || !is_string($clientSecret)
                    || $clientSecret === '' || !in_array($scope, self::SCOPES, true)) {
                    throw new IntegrationError('Provide a retailer client with the user:limited or user:full scope.');
                }
                $connection = [
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'scope' => $scope,
                ];
                $this->save($environment, $connection);
            }

            delete_transient($this->attemptKey($environment));
            $state = bin2hex(random_bytes(32));
            $verifier = bin2hex(random_bytes(32));
            $attempt = ['user_id' => $userId, 'client_id' => $connection['client_id'],
                'environment' => $environment, 'verifier' => $verifier];
            if (!set_transient($this->stateKey($state), $attempt, 600)) {
                throw new IntegrationError('Could not save the OAuth sign-in attempt. Try again.');
            }

            return $this->sdk($environment)->authorizationUrl(
                $connection['client_id'], $callback, $state, $connection['scope'], $verifier,
            );
        });
    }

    /** Consume the WordPress user's callback state and exchange the code using PKCE. */
    public function complete(int $userId, string $state, #[\SensitiveParameter] string $code): void
    {
        locked('auth', function () use ($userId, $state, $code): void {
            if (!preg_match('/\A[a-f0-9]{64}\z/', $state)) {
                throw new IntegrationError('The sign-in attempt is invalid. Start again.');
            }
            $key = $this->stateKey($state);
            $attempt = get_transient($key);
            if (!is_array($attempt) || $attempt['user_id'] !== $userId) {
                throw new IntegrationError('The sign-in attempt expired. Start again.');
            }
            $environment = $this->environment($attempt['environment']);
            $connection = $this->read($environment);
            if (($connection['mode'] ?? '') === 'hosted'
                || $attempt['client_id'] !== ($connection['client_id'] ?? null)) {
                throw new IntegrationError('The sign-in attempt expired. Start again.');
            }
            delete_transient($key);
            if ($code === '') {
                throw new IntegrationError('Airsoft Defence access was declined. Connect again to continue.');
            }

            $tokens = $this->sdk($environment)->exchangeAuthorizationCode(
                $connection['client_id'], $connection['client_secret'], $this->callbackUrl(), $code, $attempt['verifier'],
            );
            unset($connection['refresh_token']);
            $connection = $this->applyTokens($connection, $tokens);
            $stores = $this->fetchStores($this->sdk($environment, $connection['access_token']));
            if ($stores === []) {
                throw new IntegrationError('The authorised account has no approved retailer stores.');
            }

            $storeId = $connection['store']['id'] ?? '';
            $connection['stores'] = $stores;
            $connection['store'] = $stores[$storeId] ?? (count($stores) === 1 ? reset($stores) : []);
            $this->save($environment, $connection);
        });
    }

    /** Restrict store selection to the currently authorised account's approved stores. */
    public function selectStore(string $storeId, ?string $environment = null): void
    {
        $environment = $this->environment($environment);
        locked('auth', function () use ($storeId, $environment): void {
            if (($this->read($environment)['mode'] ?? '') === 'hosted') {
                throw new IntegrationError('Reconnect on Airsoft Defence to select a different store.');
            }
            $connection = $this->authorisedConnection($environment);
            $stores = $this->fetchStores($this->sdk($environment, $connection['access_token']));
            if (!isset($stores[$storeId])) {
                throw new IntegrationError('This store is not available to the connected retailer account.');
            }
            $connection['stores'] = $stores;
            $connection['store'] = $stores[$storeId];
            $this->save($environment, $connection);
        });
    }

    /** Remove local credentials. Keep the installation reference unless changing retailer accounts. */
    public function disconnect(bool $resetInstallation = false, ?string $environment = null): void
    {
        $environment = $this->environment($environment);
        locked('auth', function () use ($resetInstallation, $environment): void {
            $this->migrateLegacy();
            delete_option($this->connectionKey($environment));
            delete_transient($this->attemptKey($environment));
            if ($resetInstallation) {
                $installations = (array) get_option(self::INSTALLATIONS, []);
                unset($installations[$environment]);
                update_option(self::INSTALLATIONS, $installations, false);
            }
        });
    }

    /** Read the retailer binding for the active checkout or an explicitly chosen environment. */
    public function target(?string $environment = null): array
    {
        $environment = $this->environment($environment ?? $this->settings()['environment']);
        $connection = $this->read($environment);
        return ['environment' => $environment, 'store' => $connection['store'] ?? []];
    }

    /** Verify the stored binding and obtain a current connector before a defence check. */
    public function forStore(array $target): array
    {
        return locked('auth', function () use ($target): array {
            $environment = $target['environment'] ?? '';
            if (!in_array($environment, self::ENVIRONMENTS, true)) {
                throw new IntegrationError('This order has no recorded Airsoft Defence environment.');
            }
            $connection = $this->authorisedConnection($environment);
            $store = $connection['store'] ?? [];
            if (empty($store['id'])) {
                throw new IntegrationError('Select the retailer store in WooCommerce → Airsoft Defence.');
            }
            if (!empty($target['store']['id']) && $target['store']['id'] !== $store['id']) {
                throw new IntegrationError('The order belongs to a different retailer store in this environment.');
            }
            $hosted = ($connection['mode'] ?? '') === 'hosted';
            return [
                $this->sdk($environment, $connection['access_token']),
                $store,
                $hosted ? hash('sha256', $connection['access_token']) : null,
            ];
        });
    }

    /** A rejected token disconnects only the same hosted session, even if a refresh raced it. */
    public function disconnectRejectedHostedToken(string $tokenHash, string $environment): void
    {
        $environment = $this->environment($environment);
        locked('auth', function () use ($tokenHash, $environment): void {
            $connection = $this->read($environment);
            if (($connection['mode'] ?? '') === 'hosted' && !empty($connection['access_token'])
                && hash_equals($tokenHash, hash('sha256', $connection['access_token']))) {
                $this->invalidateHosted($environment, $connection);
            }
        });
    }

    /** Preserve the registration and store while requiring new browser approval. */
    private function invalidateHosted(string $environment, #[\SensitiveParameter] array $connection): void
    {
        unset($connection['access_token'], $connection['refresh_token'], $connection['expires_at']);
        $this->save($environment, $connection);
    }

    /** Verify current store membership through the consenting user's API profile. */
    public function requireStore(Client $client, array $store): void
    {
        if (!isset($this->fetchStores($client)[$store['id']])) {
            throw new IntegrationError('The selected store is no longer authorised. Reconnect or select an approved store.');
        }
    }

    /** Reduce the API profile response to the approved stores it explicitly names. */
    private function fetchStores(Client $client): array
    {
        $profile = $client->userDetails();
        $stores = $profile['user']['stores'] ?? null;
        if (!is_array($stores)) {
            throw new IntegrationError('Airsoft Defence did not return the account’s retailer stores.');
        }

        $result = [];
        foreach ($stores as $store) {
            $id = $store['id'] ?? null;
            if (!is_string($id) || !self::isUuid($id) || !in_array($store['approved'] ?? null, [true, 1, '1'], true)) {
                continue;
            }
            $result[$id] = ['id' => $id, 'name' => sanitize_text_field((string) ($store['name'] ?? $id))];
        }

        return $result;
    }

    /** Rotate OAuth credentials under the auth lock, including an explicit connection test. */
    private function authorisedConnection(string $environment, bool $forceRefresh = false): array
    {
        $connection = $this->read($environment);
        if (empty($connection['access_token'])) {
            throw new IntegrationError($environment === 'demo'
                ? 'Airsoft Defence Demo is disconnected. Connect Demo in WooCommerce → Airsoft Defence.'
                : 'Airsoft Defence Production is disconnected. Connect Production in WooCommerce → Airsoft Defence.');
        }
        if (!$forceRefresh && $connection['expires_at'] > time() + 30) {
            return $connection;
        }
        if (empty($connection['refresh_token'])) {
            throw new IntegrationError('Credentials expired. Reconnect in WooCommerce → Airsoft Defence.');
        }
        try {
            $tokens = $this->sdk($environment)->refreshOAuthToken(
                $connection['client_id'], $connection['client_secret'], $connection['refresh_token'],
            );
        } catch (ApiException $error) {
            if (in_array($error->statusCode, [400, 401, 403, 423], true)) {
                if (($connection['mode'] ?? '') === 'hosted') {
                    $this->invalidateHosted($environment, $connection);
                }
                throw new IntegrationError('Credentials expired or were revoked. Reconnect in WooCommerce → Airsoft Defence.');
            }
            throw $error;
        }
        $connection = $this->applyTokens($connection, $tokens);
        $this->save($environment, $connection);
        return $connection;
    }

    /** Replace short-lived credentials and persist the newest refresh token. */
    private function applyTokens(array $connection, array $tokens): array
    {
        if (!is_string($tokens['access_token'] ?? null) || $tokens['access_token'] === ''
            || !is_numeric($tokens['expires_in'] ?? null) || $tokens['expires_in'] <= 0) {
            throw new IntegrationError('Airsoft Defence returned an incomplete OAuth token response.');
        }
        if (($connection['mode'] ?? '') === 'hosted'
            && (!is_string($tokens['refresh_token'] ?? null) || $tokens['refresh_token'] === '')) {
            throw new IntegrationError('Airsoft Defence did not return a rotating refresh token. Reconnect.');
        }
        $connection['access_token'] = $tokens['access_token'];
        $connection['refresh_token'] = $tokens['refresh_token'] ?? ($connection['refresh_token'] ?? '');
        $connection['expires_at'] = time() + (int) $tokens['expires_in'];
        return $connection;
    }

    /** Build the WordPress transient key for a manual OAuth state value. */
    private function stateKey(string $state): string
    {
        return 'adwc_state_' . hash('sha256', $state);
    }

    /** Persist encrypted token metadata without autoloading it. */
    private function save(string $environment, #[\SensitiveParameter] array $connection): void
    {
        $this->migrateLegacy();
        if (!update_option($this->connectionKey($environment), $this->seal($connection), false)) {
            throw new IntegrationError('WooCommerce could not save the Airsoft Defence connection.');
        }
    }

    /** Encrypt credentials or a pending proof using the WordPress authentication salt. */
    private function seal(#[\SensitiveParameter] array $connection): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $payload = wp_json_encode($connection);
        $key = hash_hmac('sha256', 'adwc-connection-v1', wp_salt('auth'), true);
        $cipher = is_string($payload)
            ? openssl_encrypt($payload, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag)
            : false;
        if ($cipher === false) {
            throw new IntegrationError('WooCommerce could not protect the Airsoft Defence credentials.');
        }
        return base64_encode($nonce . $tag . $cipher);
    }

    /** Read one credential slot. Upgrade-era credentials belong to the saved active environment. */
    private function read(string $environment): array
    {
        $value = get_option($this->connectionKey($environment), '');
        if ($value === '' && $environment === $this->settings()['environment']) {
            $value = get_option(self::LEGACY_OPTION, '');
        }
        return $value === '' ? [] : $this->unseal($value);
    }

    /** Name the encrypted credential slot for a supported environment. */
    private function connectionKey(string $environment): string
    {
        return self::CONNECTION_PREFIX . $environment;
    }

    /**
     * Move the old single encrypted credential into its original environment before a write or switch.
     * A partial migration keeps the destination slot and retries removal of the legacy option.
     */
    private function migrateLegacy(): void
    {
        $legacy = get_option(self::LEGACY_OPTION, false);
        if ($legacy === false) {
            return;
        }

        $key = $this->connectionKey($this->settings()['environment']);
        if (get_option($key, false) === false && !update_option($key, $legacy, false)) {
            throw new IntegrationError('WordPress could not move the previous connection into its environment.');
        }
        if (!delete_option(self::LEGACY_OPTION)) {
            throw new IntegrationError('WordPress could not finish migrating the previous connection.');
        }
    }

    /** Decrypt protected server-side setup or connection data. */
    private function unseal(#[\SensitiveParameter] mixed $value): array
    {
        $sealed = is_string($value) ? base64_decode($value, true) : false;
        if ($sealed === false || strlen($sealed) <= 28) {
            throw new IntegrationError('Saved credentials cannot be opened. Disconnect and reconnect.');
        }
        $key = hash_hmac('sha256', 'adwc-connection-v1', wp_salt('auth'), true);
        $decoded = openssl_decrypt(substr($sealed, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
            substr($sealed, 0, 12), substr($sealed, 12, 16));
        $data = $decoded !== false ? json_decode($decoded, true) : null;
        if (!is_array($data)) {
            throw new IntegrationError('Saved credentials cannot be opened. Disconnect and reconnect.');
        }
        return $data;
    }

    /** Convert transport and HTTP failures into retailer-facing diagnostics. */
    public static function diagnostic(\Throwable $error): string
    {
        if ($error instanceof IntegrationError) {
            return $error->getMessage();
        }
        if ($error instanceof ApiException) {
            return match ($error->statusCode) {
                400, 401 => 'Airsoft Defence did not accept the credentials or sign-in attempt. Reconnect and try again.',
                403 => 'The connected account lacks the required retailer permissions or scope.',
                423 => 'The connected retailer account is on hold. Contact Airsoft Defence.',
                429 => 'Airsoft Defence is rate limiting checks. Wait before trying again.',
                default => 'Airsoft Defence returned HTTP ' . $error->statusCode . '. Try again.',
            };
        }
        if ($error instanceof TransportException) {
            return 'Could not reach Airsoft Defence or read its response. Try again.';
        }
        return 'The integration could not complete this operation. Try again.';
    }
}

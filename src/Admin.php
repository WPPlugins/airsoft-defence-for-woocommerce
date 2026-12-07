<?php

declare(strict_types=1);

namespace AirsoftDefence\WooCommerce;

use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Order;

defined('ABSPATH') || exit;

/** Manage the retailer connection and present results to authorised staff. */
final class Admin
{
    private const PAGE = 'adwc-settings';

    public function __construct(
        private readonly Connection $connection,
        private readonly Orders $orders,
    ) {
    }

    /** Register the admin page, protected setup actions, and order recheck handler. */
    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueStyles']);
        add_action('admin_post_adwc_activate', [$this, 'activate']);
        add_action('admin_post_adwc_test_connection', [$this, 'testConnection']);
        add_action('admin_post_adwc_settings', [$this, 'saveSettings']);
        add_action('admin_post_adwc_connect', [$this, 'connect']);
        add_action('admin_post_adwc_start_hosted', [$this, 'startHosted']);
        add_action('admin_post_adwc_finish_hosted', [$this, 'finishHosted']);
        add_action('admin_post_nopriv_adwc_oauth_callback', [$this, 'callback']);
        add_action('admin_post_adwc_oauth_callback', [$this, 'callback']);
        add_action('admin_post_adwc_store', [$this, 'selectStore']);
        add_action('admin_post_adwc_disconnect', [$this, 'disconnect']);
        add_action('add_meta_boxes', [$this, 'registerOrderPanel'], 10, 2);
        add_filter('woocommerce_admin_shipping_fields', [$this, 'displayBlockMemberId'], 20, 2);
        add_action('wp_ajax_adwc_recheck', [$this, 'ajaxRecheck']);
    }

    /** Add the Airsoft Defence settings page under WooCommerce. */
    public function menu(): void
    {
        add_submenu_page('woocommerce', 'Airsoft Defence', 'Airsoft Defence',
            'manage_woocommerce', self::PAGE, [$this, 'settingsPage']);
    }

    /** Show checkout routing and both independent connections without token details. */
    public function settingsPage(): void
    {
        $this->requireManager();
        $settings = $this->connection->settings();
        $flashKey = $this->flashKey();
        $notice = get_transient($flashKey);
        delete_transient($flashKey);
        $active = $settings['environment'];
        ?>
        <div class="wrap adwc-settings">
            <header class="adwc-admin-brand-heading">
                <span class="adwc-brand adwc-brand--settings" aria-hidden="true"></span>
                <h1>Airsoft Defence</h1>
            </header>
            <?php if (is_array($notice)) : ?>
                <div class="notice <?php echo !empty($notice['error']) ? 'notice-error' : 'notice-success'; ?>">
                    <p><?php echo esc_html($notice['message']); ?></p>
                </div>
            <?php endif; ?>
            <section class="adwc-active adwc-active--<?php echo esc_attr($active); ?>" aria-labelledby="adwc-active-title">
                <div>
                    <p class="adwc-eyebrow">Checkout environment</p>
                    <h2 id="adwc-active-title"><?php echo esc_html(self::environmentLabel($active)); ?> is active</h2>
                    <p><?php echo $active === 'demo'
                        ? 'New orders use demo verification. Switch to Production before accepting live defence checks.'
                        : 'New orders use live verification. You can connect and test Demo separately.'; ?></p>
                </div>
            </section>

            <div class="adwc-environment-grid">
                <?php foreach (Connection::ENVIRONMENTS as $environment) : ?>
                    <?php $this->renderEnvironment($environment, $environment === $active); ?>
                <?php endforeach; ?>
            </div>

            <section class="adwc-card adwc-checkout-settings" aria-labelledby="adwc-checkout-title">
                <h2 id="adwc-checkout-title">Checkout</h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="adwc_settings">
                    <?php wp_nonce_field('adwc_settings'); ?>
                    <label class="adwc-checkbox">
                        <input type="checkbox" name="qr" value="1" <?php checked($settings['qr']); ?>>
                        Offer QR scanning at checkout
                    </label>
                    <p class="description">The buyer can always enter a member ID manually.</p>
                    <?php submit_button('Save checkout settings', 'secondary', 'submit', false); ?>
                </form>
            </section>
        </div>
        <?php
    }

    /**
     * Render a single credential slot. Connect, test, activate and disconnect all post its environment.
     */
    private function renderEnvironment(string $environment, bool $active): void
    {
        $label = self::environmentLabel($environment);
        $host = $environment === 'demo' ? 'demo.airsoft-defence.co.uk' : 'airsoft-defence.co.uk';
        $unreadable = false;
        $pendingError = false;
        try {
            $summary = $this->connection->summary($environment);
        } catch (IntegrationError) {
            $unreadable = true;
            $summary = ['connected' => false, 'registered' => false, 'hosted' => false,
                'installation' => false, 'store' => [], 'stores' => []];
        }
        try {
            $ready = !$unreadable && $this->connection->hostedReady(
                get_current_user_id(), wp_get_session_token(), $environment,
            );
        } catch (IntegrationError) {
            $ready = false;
            $pendingError = true;
        }

        $canUse = $summary['connected'] && !empty($summary['store']);
        $status = match (true) {
            $unreadable => 'Credentials unavailable',
            $canUse => 'Connected',
            $summary['connected'] => 'Select a store',
            $summary['registered'] => 'Reconnect required',
            default => 'Not connected',
        };
        ?>
        <section class="adwc-card" id="adwc-connection-<?php echo esc_attr($environment); ?>"
            aria-labelledby="adwc-<?php echo esc_attr($environment); ?>-title">
            <header class="adwc-card-header">
                <div>
                    <h2 id="adwc-<?php echo esc_attr($environment); ?>-title"><?php echo esc_html($label); ?></h2>
                    <p class="adwc-host"><?php echo esc_html($host); ?></p>
                </div>
                <span class="adwc-badge <?php echo $canUse ? 'adwc-badge--positive' : ''; ?>">
                    <?php echo esc_html($status); ?>
                </span>
            </header>

            <?php if (!empty($summary['store'])) : ?>
                <p class="adwc-store"><span>Retailer store</span><strong><?php echo esc_html($summary['store']['name']); ?></strong></p>
            <?php endif; ?>
            <?php if ($unreadable) : ?>
                <p>Disconnect this environment and reconnect to replace its saved credentials.</p>
            <?php elseif ($pendingError) : ?>
                <p>A saved approval cannot be read. Start a new connection.</p>
            <?php elseif ($ready) : ?>
                <p>Airsoft Defence returned your approval. Finish in this WordPress session.</p>
            <?php endif; ?>
            <div class="adwc-card-actions">
                <?php if (!$unreadable) : ?>
                    <?php if ($ready) : ?>
                        <?php $this->actionButton($environment, 'adwc_finish_hosted', 'Finish connection', 'primary'); ?>
                    <?php else : ?>
                        <?php $this->actionButton(
                            $environment, 'adwc_start_hosted', $summary['connected'] ? 'Reconnect' : 'Connect to Airsoft Defence',
                            $canUse ? 'secondary' : 'primary',
                        ); ?>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($canUse) : ?>
                    <?php $this->actionButton($environment, 'adwc_test_connection', 'Test connection'); ?>
                    <?php if (!$active) : ?>
                        <?php $this->actionButton($environment, 'adwc_activate', 'Use ' . $label . ' for checkout', 'primary'); ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <?php if ($summary['connected'] && !$summary['hosted'] && $summary['stores'] !== []) : ?>
                <form class="adwc-store-selection" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php $this->actionFields($environment, 'adwc_store'); ?>
                    <label>Retailer store
                        <select name="store_id" required>
                            <option value="">Select a store</option>
                            <?php foreach ($summary['stores'] as $store) : ?>
                                <option value="<?php echo esc_attr($store['id']); ?>"
                                    <?php selected($summary['store']['id'] ?? '', $store['id']); ?>>
                                    <?php echo esc_html($store['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <?php submit_button('Save store', 'secondary', 'submit', false); ?>
                </form>
            <?php endif; ?>

            <?php if (!$unreadable && !$summary['hosted']) : ?>
                <?php $this->renderManualSetup($environment, $host, $summary['registered']); ?>
            <?php endif; ?>
            <?php if ($summary['registered'] || $summary['installation'] || $unreadable) : ?>
                <details class="adwc-subsection">
                    <summary>Connection management</summary>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <?php $this->actionFields($environment, 'adwc_disconnect'); ?>
                        <p>Revoke the client on Airsoft Defence under Authorised Apps if you want to revoke its upstream access.</p>
                        <p><label class="adwc-checkbox"><input type="checkbox" name="reset_installation" value="1">
                            Reset the installation reference to connect a different retailer account
                        </label></p>
                        <?php submit_button('Disconnect ' . $label, 'secondary', 'submit', false); ?>
                    </form>
                </details>
            <?php endif; ?>
        </section>
        <?php
    }

    /** Keep the supported manual OAuth path available for older Airsoft Defence deployments. */
    private function renderManualSetup(string $environment, string $host, bool $registered): void
    {
        ?>
        <details class="adwc-subsection">
            <summary>Manual OAuth setup</summary>
            <form class="adwc-manual" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php $this->actionFields($environment, 'adwc_connect'); ?>
                <?php if (!$registered) : ?>
                    <p>Use a setup token or create an OAuth client in
                        <a href="<?php echo esc_url('https://' . $host . '/authorized-apps'); ?>">Airsoft Defence Authorised Apps</a>.
                    </p>
                    <label>Registered callback URL
                        <input class="code" readonly value="<?php echo esc_attr($this->connection->callbackUrl()); ?>">
                    </label>
                    <label>Retailer setup token
                        <input type="password" name="setup_token" autocomplete="off">
                    </label>
                    <label>Client ID
                        <input name="client_id" autocomplete="off">
                    </label>
                    <label>Client secret
                        <input type="password" name="client_secret" autocomplete="off">
                    </label>
                    <label>Scope
                        <select name="scope"><option value="user:limited">user:limited</option>
                            <option value="user:full">user:full</option></select>
                    </label>
                <?php endif; ?>
                <?php submit_button('Continue with manual setup', 'secondary', 'submit', false); ?>
            </form>
        </details>
        <?php
    }

    /** Render a small nonce-protected action for one environment card. */
    private function actionButton(string $environment, string $action, string $label, string $style = 'secondary'): void
    {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php $this->actionFields($environment, $action); ?>
            <?php submit_button($label, $style, 'submit', false); ?>
        </form>
        <?php
    }

    /** Scope a WordPress admin form to the environment printed on its card. */
    private function actionFields(string $environment, string $action): void
    {
        printf('<input type="hidden" name="action" value="%s">', esc_attr($action));
        printf('<input type="hidden" name="environment" value="%s">', esc_attr($environment));
        wp_nonce_field($action . '_' . $environment);
    }

    /** Resolve a human-readable label for configuration and order history. */
    private static function environmentLabel(string $environment): string
    {
        return match ($environment) {
            'demo' => 'Demo',
            'production' => 'Production',
            default => 'Unrecorded',
        };
    }

    /** Load the admin styles only on the integration settings and order screens. */
    public function enqueueStyles(): void
    {
        $screen = get_current_screen();
        if ($screen && in_array($screen->id, ['woocommerce_page_adwc-settings', 'shop_order', 'woocommerce_page_wc-orders'], true)) {
            wp_enqueue_style('adwc-brand', plugins_url('assets/brand.css', PLUGIN_FILE), [], VERSION);
            wp_enqueue_style('adwc-admin', plugins_url('assets/admin.css', PLUGIN_FILE), ['adwc-brand'], VERSION);
        }
    }

    /** Save the availability of QR scanning for both checkout environments. */
    public function saveSettings(): never
    {
        $this->requirePost('adwc_settings');
        $this->finish(function (): string {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The handler verifies its action nonce before invoking this callback.
            $this->connection->saveSettings(isset($_POST['qr']));
            return 'Checkout settings saved.';
        });
    }

    /** Switch the environment used when new checkouts are submitted. */
    public function activate(): never
    {
        $environment = $this->requireEnvironmentPost('adwc_activate');
        $this->finish(function () use ($environment): string {
            $this->connection->activate($environment);
            return self::environmentLabel($environment) . ' now handles new checkouts.';
        });
    }

    /** Verify the named credentials while leaving checkout routing in place. */
    public function testConnection(): never
    {
        $environment = $this->requireEnvironmentPost('adwc_test_connection');
        $this->finish(function () use ($environment): string {
            $this->connection->testConnection($environment);
            return self::environmentLabel($environment) . ' connection verified.';
        });
    }

    /** Start Passport consent for an existing or manually registered client. */
    public function connect(): never
    {
        $environment = $this->requireEnvironmentPost('adwc_connect');
        $this->finish(function () use ($environment): never {
            $url = $this->connection->start(
                get_current_user_id(),
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The handler verifies its action nonce before invoking this callback.
                $this->input($_POST, 'setup_token'),
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The handler verifies its action nonce before invoking this callback.
                $this->input($_POST, 'client_id'),
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The handler verifies its action nonce before invoking this callback.
                $this->input($_POST, 'client_secret'),
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The handler verifies its action nonce before invoking this callback.
                $this->input($_POST, 'scope'),
                $environment,
            );
            $parts = wp_parse_url($url);
            if (($parts['scheme'] ?? '') !== 'https' || ($parts['path'] ?? '') !== '/oauth/authorize'
                || !in_array($parts['host'] ?? '', ['airsoft-defence.co.uk', 'demo.airsoft-defence.co.uk'], true)) {
                throw new IntegrationError('The Airsoft Defence authorization URL could not be verified.');
            }
            $this->redirectToApproval($url);
        });
    }

    /** Start the token-free registration and redirect to the verified Airsoft Defence URL. */
    public function startHosted(): never
    {
        $environment = $this->requireEnvironmentPost('adwc_start_hosted');
        $this->finish(function () use ($environment): never {
            $url = $this->connection->startHosted(get_current_user_id(), wp_get_session_token(), $environment);
            $this->redirectToApproval($url);
        });
    }

    /** Allow the two verified Airsoft Defence hosts for this redirect only. */
    private function redirectToApproval(string $url): never
    {
        $allowHosts = static fn (array $hosts): array => array_merge(
            $hosts,
            ['airsoft-defence.co.uk', 'demo.airsoft-defence.co.uk'],
        );
        add_filter('allowed_redirect_hosts', $allowHosts);
        try {
            wp_safe_redirect($url, 303);
        } finally {
            remove_filter('allowed_redirect_hosts', $allowHosts);
        }
        exit;
    }

    /** Complete the staged proof from the authenticated initiating session. */
    public function finishHosted(): never
    {
        $environment = $this->requireEnvironmentPost('adwc_finish_hosted');
        $this->finish(function () use ($environment): string {
            $this->connection->finishHosted(get_current_user_id(), wp_get_session_token(), $environment);
            return self::environmentLabel($environment) . ' connected to the selected retailer store.';
        });
    }

    /** Accept the cross-site return, or handle the existing OAuth callback for a legacy client. */
    public function callback(): never
    {
        if (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST') {
            nocache_headers();
            try {
                // The cross-site return uses the pending attempt and one-time proof. Finishing requires a WordPress nonce.
                // phpcs:ignore WordPress.Security.NonceVerification.Missing
                $this->connection->stageHostedProof($this->input($_POST, 'attempt_id'), $this->input($_POST, 'approval_proof'));
            } catch (\Throwable $error) {
                wp_die('This Airsoft Defence return could not be accepted. Start again from WooCommerce.',
                    '', ['response' => 400]);
            }

            // Keep the proof and attempt ID out of the browser URL.
            wp_safe_redirect($this->settingsUrl(), 303);
            exit;
        }

        $this->requireManager();
        $this->finish(function (): string {
            // OAuth state is checked against the initiating administrator before the code is exchanged.
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $this->connection->complete(get_current_user_id(), $this->input($_GET, 'state'), $this->input($_GET, 'code'));
            return 'Connected. Confirm the retailer store for this installation.';
        });
    }

    /** Save the retailer store for one manual OAuth connection. */
    public function selectStore(): never
    {
        $environment = $this->requireEnvironmentPost('adwc_store');
        $this->finish(function () use ($environment): string {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The handler verifies its action nonce before invoking this callback.
            $this->connection->selectStore($this->input($_POST, 'store_id'), $environment);
            return self::environmentLabel($environment) . ' retailer store saved.';
        });
    }

    /** Clear a single local credential slot and optionally its installation reference. */
    public function disconnect(): never
    {
        $environment = $this->requireEnvironmentPost('adwc_disconnect');
        $this->finish(function () use ($environment): string {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The handler verifies its action nonce before invoking this callback.
            $this->connection->disconnect(isset($_POST['reset_installation']), $environment);
            return self::environmentLabel($environment) . ' disconnected.';
        });
    }

    /** Display the resolved member ID in WooCommerce's native Checkout Block field. */
    public function displayBlockMemberId(array $fields, mixed $order = null): array
    {
        if (!$order instanceof WC_Order) {
            return $fields;
        }

        $field = Orders::BLOCK_FIELD;
        $blockReference = $fields[$field]['value'] ?? null;
        $checkoutReference = (string) $order->get_meta(Orders::REFERENCE);
        if (is_string($blockReference) && Connection::isUuid($blockReference)
            && strcasecmp($blockReference, $checkoutReference) === 0) {
            $fields[$field]['value'] = Orders::checkoutMemberId($order);
        }

        return $fields;
    }

    /** Register a standalone box below WooCommerce's order details for both storage modes. */
    public function registerOrderPanel(string $screen, mixed $object): void
    {
        if (!current_user_can('manage_woocommerce')
            || !in_array($screen, ['shop_order', wc_get_page_screen_id('shop-order')], true)) {
            return;
        }

        $order = $object instanceof \WP_Post ? wc_get_order($object->ID) : $object;
        if (!$order instanceof WC_Order || !$this->canEditOrder($order)) {
            return;
        }

        add_meta_box('adwc-order-verification', 'Airsoft Defence', [$this, 'orderPanel'], $screen, 'normal', 'default');
    }

    /** Render the staff panel for a legacy WordPress post or an HPOS order. */
    public function orderPanel(mixed $object): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        $order = $object instanceof \WP_Post ? wc_get_order($object->ID) : $object;
        if (!$order instanceof WC_Order || !$this->canEditOrder($order)) {
            return;
        }
        wp_enqueue_script('adwc-admin', plugins_url('assets/admin.js', PLUGIN_FILE), [], VERSION, true);
        ?>
        <div class="adwc-order-panel" data-adwc-order>
            <span class="adwc-brand adwc-brand--order" aria-hidden="true"></span>
            <div data-adwc-results><?php $this->renderResults($order); ?></div>
            <div class="adwc-order-check">
                <label for="adwc-order-member">Member ID</label>
                <input type="text" id="adwc-order-member" data-adwc-member maxlength="50" autocomplete="off"
                    value="<?php echo esc_attr(Orders::currentReference($order)); ?>">
                <?php if (Orders::environmentFor($order) === '') : ?>
                    <label for="adwc-order-check-environment">Airsoft Defence environment</label>
                    <select id="adwc-order-check-environment" data-adwc-environment>
                        <option value="">Choose an environment</option>
                        <option value="demo">Demo</option>
                        <option value="production">Production</option>
                    </select>
                <?php endif; ?>
                <button type="button" class="button" data-adwc-recheck
                    data-order="<?php echo esc_attr((string) $order->get_id()); ?>"
                    data-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
                    data-nonce="<?php echo esc_attr(wp_create_nonce('adwc_recheck_' . $order->get_id())); ?>">
                    Save and check member ID
                </button>
            </div>
            <p data-adwc-progress role="status" aria-live="polite"></p>
        </div>
        <?php
    }

    /** Authorize, run one check, and return the updated admin history. */
    public function ajaxRecheck(): never
    {
        if (!current_user_can('manage_woocommerce') || sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            wp_send_json_error(['message' => 'You cannot recheck this order.'], 403);
        }
        // The validated order ID selects the nonce action. No order is read or changed before verification.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $orderId = filter_var($this->input($_POST, 'order_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($orderId === false) {
            wp_send_json_error(['message' => 'Choose a valid order.'], 400);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Reject missing and non-string nonce fields before core verification.
        if (!is_string($_POST['nonce'] ?? null) || !check_ajax_referer('adwc_recheck_' . $orderId, 'nonce', false)) {
            wp_send_json_error(['message' => 'Refresh the order page before trying again.'], 403);
        }

        $order = wc_get_order($orderId);
        if (!$order instanceof WC_Order || $order->get_type() !== 'shop_order') {
            wp_send_json_error(['message' => 'The order is unavailable.'], 404);
        }
        if (!$this->canEditOrder($order)) {
            wp_send_json_error(['message' => 'You cannot recheck this order.'], 403);
        }
        try {
            if ((isset($_POST['member_id']) && !is_string($_POST['member_id']))
                || (isset($_POST['environment']) && !is_string($_POST['environment']))) {
                throw new IntegrationError('Enter a valid member ID and choose an environment if required.');
            }
            $this->orders->recheck(
                $orderId,
                get_current_user_id(),
                isset($_POST['member_id']) ? sanitize_text_field(wp_unslash($_POST['member_id'])) : null,
                isset($_POST['environment']) ? sanitize_text_field(wp_unslash($_POST['environment'])) : null,
            );
            $order = wc_get_order($orderId);
            if (!$order instanceof WC_Order) {
                throw new IntegrationError('The order is unavailable.');
            }
            $order->read_meta_data(true);
            ob_start();
            $latestStatus = $this->renderResults($order);
            wp_send_json_success([
                'check_failed' => $latestStatus === 'failed',
                'html' => ob_get_clean(),
                'reference' => Orders::currentReference($order),
                'environment' => Orders::environmentFor($order),
            ]);
        } catch (\Throwable $error) {
            wp_send_json_error(['message' => Connection::diagnostic($error)], 409);
        }
    }

    /** Apply the target order capability in either WooCommerce storage mode. */
    private function canEditOrder(WC_Order $order): bool
    {
        $orderId = $order->get_id();
        if ($orderId <= 0 || $order->get_type() !== 'shop_order' || $order->get_status() === 'trash') {
            return false;
        }
        if (current_user_can('edit_shop_order', $orderId)) {
            return true;
        }

        // WooCommerce before 10.7 cannot map the order meta capability for HPOS-only orders.
        // Require the primitive order capabilities only when no real order post can be checked.
        return version_compare(WC_VERSION, '10.7', '<')
            && OrderUtil::custom_orders_table_usage_is_enabled()
            && in_array(get_post_type($orderId), [false, 'shop_order_placehold'], true)
            && current_user_can('edit_shop_orders')
            && current_user_can('edit_others_shop_orders');
    }

    /** Render the order environment and check history, then return the latest staff outcome. */
    private function renderResults(WC_Order $order): ?string
    {
        $reference = Orders::checkoutMemberId($order);
        echo '<p>Checkout member ID: <strong>' . esc_html($reference ?: 'Not provided') . '</strong></p>';
        $staffReference = (string) $order->get_meta(Orders::STAFF_REFERENCE);
        if ($staffReference !== '') {
            echo '<p>Staff-entered member ID: <strong>' . esc_html($staffReference) . '</strong></p>';
        }
        $environment = Orders::environmentFor($order);
        echo '<p class="adwc-order-environment">Environment: <strong>'
            . esc_html(self::environmentLabel($environment)) . '</strong></p>';
        if ($environment !== '') {
            $this->renderOrderConnectionNotice($environment);
        }
        $initial = $order->get_meta(Orders::INITIAL);
        if (!is_array($initial)) {
            $message = $reference === ''
                ? 'No member ID was provided at checkout.'
                : 'No automatic checkout check is recorded yet. Staff can check this order now.';
            echo '<p>' . esc_html($message) . '</p>';
        } else {
            $this->renderSnapshot('Initial checkout check', $initial);
        }

        $rechecks = array_map(static fn ($meta) => $meta->value, $order->get_meta(Orders::RECHECK, false));
        $latest = array_pop($rechecks);
        if (is_array($latest)) {
            $this->renderSnapshot('Latest staff check', $latest);
        }
        if ($rechecks !== []) {
            echo '<details><summary>Earlier rechecks</summary>';
            foreach (array_reverse($rechecks) as $snapshot) {
                if (is_array($snapshot)) {
                    $this->renderSnapshot('Recheck', $snapshot);
                }
            }
            echo '</details>';
        }
        return is_array($latest) ? $latest['status'] ?? null : null;
    }

    /** Explain the availability of the connection saved on this order without making an API call. */
    private function renderOrderConnectionNotice(string $environment): void
    {
        $label = self::environmentLabel($environment);
        try {
            $summary = $this->connection->summary($environment);
            if ($summary['connected'] && !empty($summary['store']['id'])) {
                return;
            }
            $message = $summary['connected']
                ? 'Select a retailer store for ' . $label . ' to check this order.'
                : 'This order uses ' . $label . '. Connect an Airsoft Defence retailer store in ' . $label . ' to check it.';
        } catch (IntegrationError) {
            $message = 'The saved ' . $label . ' credentials are unavailable. Reconnect ' . $label . ' to check this order.';
        }

        $active = $this->connection->settings()['environment'];
        if ($active !== $environment) {
            $message .= ' New orders now use ' . self::environmentLabel($active) . '.';
        }

        printf('<p class="adwc-order-connection">%s <a href="%s">%s</a></p>',
            esc_html($message),
            esc_url($this->settingsUrl() . '#adwc-connection-' . $environment),
            esc_html('Open ' . $label . ' settings'),
        );
    }

    /** Display a single lookup result using escaped order metadata. */
    private function renderSnapshot(string $heading, array $snapshot): void
    {
        $label = match ($snapshot['status'] ?? '') {
            'valid' => 'Defence valid',
            'invalid' => 'Defence invalid',
            'failed' => 'Defence check failed',
            'missing' => 'No member ID',
            default => 'Member not verified',
        };
        $badge = match ($snapshot['status'] ?? '') {
            'valid' => 'adwc-badge--positive',
            'invalid', 'failed' => 'adwc-badge--attention',
            default => '',
        };
        echo '<p class="adwc-order-snapshot">' . esc_html($heading) . '<br><strong class="adwc-badge '
            . esc_attr($badge) . '">' . esc_html($label) . '</strong>';
        if (!empty($snapshot['detail'])) {
            echo '<br>' . esc_html($snapshot['detail']);
        }
        $timestamp = strtotime((string) ($snapshot['checked_at'] ?? ''));
        if ($timestamp !== false) {
            echo '<br><small>' . esc_html(wp_date('j M Y, H:i T', $timestamp)) . '</small>';
        }
        if (!empty($snapshot['member'])) {
            echo '<br><small>Checked member: ' . esc_html($snapshot['member']) . '</small>';
        }
        if (!empty($snapshot['store']['name'])) {
            echo '<br><small>Retailer: ' . esc_html($snapshot['store']['name']) . '</small>';
        }
        if (!empty($snapshot['event'])) {
            echo '<br><small>Check reference: ' . esc_html($snapshot['event']) . '</small>';
        }
        echo '</p>';
    }

    /** Limit access to users who can manage WooCommerce. */
    private function requireManager(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('You cannot manage the Airsoft Defence integration.', '', ['response' => 403]);
        }
    }

    /** Require an authorised POST request with a valid WordPress nonce. */
    private function requirePost(string $action): void
    {
        $this->requireManager();
        if (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            wp_die('This action requires a form submission.', '', ['response' => 405]);
        }
        check_admin_referer($action);
    }

    /** Reject a submitted environment unless its own action nonce also verifies. */
    private function requireEnvironmentPost(string $action): string
    {
        // The environment selects the nonce to verify. Only the allowed values below can reach requirePost().
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $environment = isset($_POST['environment']) && is_string($_POST['environment'])
            ? sanitize_text_field(wp_unslash($_POST['environment'])) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Selects the action nonce verified below.
            : '';
        if (!in_array($environment, Connection::ENVIRONMENTS, true)) {
            wp_die('Choose a valid Airsoft Defence environment.', '', ['response' => 400]);
        }
        $this->requirePost($action . '_' . $environment);
        return $environment;
    }

    /** Read one scalar request parameter for subsequent purpose-specific validation. */
    private function input(array $input, string $key): string
    {
        return is_string($input[$key] ?? null) ? trim(wp_unslash($input[$key])) : '';
    }

    /** Separate short-lived result messages by administrator. */
    private function flashKey(): string
    {
        return 'adwc_notice_' . get_current_user_id();
    }

    /** Return a fixed local landing page for settings actions and callback returns. */
    private function settingsUrl(): string
    {
        return add_query_arg('page', self::PAGE, admin_url('admin.php'));
    }

    /** Run an admin action, show a safe result message, and return to settings. */
    private function finish(callable $action): never
    {
        try {
            $notice = ['message' => $action(), 'error' => false];
        } catch (\Throwable $error) {
            $notice = ['message' => Connection::diagnostic($error), 'error' => true];
        }
        set_transient($this->flashKey(), $notice, 120);
        wp_safe_redirect($this->settingsUrl(), 303);
        exit;
    }
}

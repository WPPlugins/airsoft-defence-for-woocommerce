<?php

declare(strict_types=1);

namespace AirsoftDefence\WooCommerce;

use AirsoftDefence\WooCommerce\Connector\Exception\ApiException;
use WC_Order;

defined('ABSPATH') || exit;

/** Capture the checkout reference and record one initial defence check per submitted order. */
final class Orders
{
    public const FIELD = 'adwc_member_id';
    public const BLOCK_FIELD = 'airsoft-defence/member-id';
    public const REFERENCE = '_adwc_reference';
    public const STAFF_REFERENCE = '_adwc_staff_reference';
    public const INITIAL = '_adwc_initial_check';
    public const RECHECK = '_adwc_recheck';
    private const TARGET = '_adwc_checkout_target';
    private const EVENT = 'adwc_initial_defence_check';
    private const GROUP = 'airsoft-defence';

    public function __construct(private readonly Connection $connection)
    {
    }

    /** Capture both checkout styles and retain payment events as a fallback for existing orders. */
    public function register(): void
    {
        add_action('woocommerce_init', [$this, 'registerBlockField']);
        add_action('woocommerce_after_checkout_billing_form', [$this, 'renderClassicField']);
        add_action('woocommerce_checkout_create_order', [$this, 'saveClassicField']);
        add_action('woocommerce_checkout_order_processed', [$this, 'initialCheck']);
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'saveBlockField']);
        add_action('woocommerce_payment_complete', [$this, 'queuePaidOrder']);
        add_action('woocommerce_order_status_changed', [$this, 'queuePaidOrder']);
        add_action(self::EVENT, [$this, 'initialCheck']);
        add_action('wp_enqueue_scripts', [$this, 'enqueueCheckoutAssets']);
    }

    /** Register the optional reference with WooCommerce’s Checkout Block field API. */
    public function registerBlockField(): void
    {
        if (version_compare(WC_VERSION, '8.9', '<') || !function_exists('woocommerce_register_additional_checkout_field')) {
            return;
        }
        woocommerce_register_additional_checkout_field([
            'id' => self::BLOCK_FIELD,
            'label' => __('Airsoft Defence member ID', 'airsoft-defence-for-woocommerce'),
            'location' => 'order',
            'type' => 'text',
            'required' => false,
            'attributes' => ['data-adwc-member-id' => '1'],
            'sanitize_callback' => [self::class, 'cleanReference'],
        ]);
    }

    /** Render the same optional reference field on shortcode checkout. */
    public function renderClassicField(\WC_Checkout $checkout): void
    {
        woocommerce_form_field(self::FIELD, [
            'type' => 'text',
            'label' => __('Airsoft Defence member ID', 'airsoft-defence-for-woocommerce'),
            'required' => false,
            'custom_attributes' => ['maxlength' => 50, 'data-adwc-member-id' => '1'],
        ], $checkout->get_value(self::FIELD));
    }

    /** Capture the submitted classic-checkout reference on the order. */
    public function saveClassicField(WC_Order $order): void
    {
        // WooCommerce verifies its checkout nonce before creating the order.
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $value = isset($_POST[self::FIELD]) && is_string($_POST[self::FIELD])
            ? sanitize_text_field(wp_unslash($_POST[self::FIELD]))
            : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $this->saveCheckout($order, $value);
    }

    /** Persist the Checkout Block reference, then record the first check before returning. */
    public function saveBlockField(WC_Order $order): void
    {
        // WooCommerce's order-information fields use the documented _wc_other/ prefix.
        $this->saveCheckout($order, $order->get_meta('_wc_other/' . self::BLOCK_FIELD));
        $order->save_meta_data();
        $this->initialCheck($order->get_id());
    }

    /** Limit untrusted checkout input and keep malformed IDs for manual review. */
    public static function cleanReference(mixed $value): string
    {
        return is_string($value) ? sanitize_text_field(trim(substr($value, 0, 150))) : '';
    }

    /** Preserve the environment and retailer selected when the order was first submitted. */
    private function saveCheckout(WC_Order $order, mixed $value): void
    {
        if ($order->meta_exists(self::INITIAL)) {
            return;
        }
        $order->update_meta_data(self::REFERENCE, self::cleanReference($value));
        if (!$order->meta_exists(self::TARGET)) {
            try {
                $target = $this->connection->target();
            } catch (IntegrationError) {
                $target = ['environment' => $this->connection->settings()['environment'], 'store' => []];
            }
            $order->update_meta_data(self::TARGET, $target);
        }
    }

    /** Retain a fallback for eligible orders that receive payment after installation or upgrade. */
    public function queuePaidOrder(int $orderId): void
    {
        $order = wc_get_order($orderId);
        if ($order instanceof WC_Order && $order->get_date_paid() && $this->needsInitialCheck($order)) {
            $this->enqueueInitial($orderId);
        }
    }

    /** Exclude checkout drafts, orders without a submitted ID, and completed snapshots. */
    private function needsInitialCheck(WC_Order $order): bool
    {
        return !$order->has_status(['checkout-draft', 'auto-draft', 'draft', 'trash'])
            && !$order->meta_exists(self::INITIAL)
            && self::environmentFor($order) !== ''
            && (string) $order->get_meta(self::REFERENCE) !== '';
    }

    /** Prefer Action Scheduler, with a unique WP-Cron fallback. */
    private function enqueueInitial(int $orderId): void
    {
        $args = [$orderId];
        if (function_exists('as_enqueue_async_action')) {
            as_enqueue_async_action(self::EVENT, $args, self::GROUP, true);
        } elseif (!wp_next_scheduled(self::EVENT, $args)) {
            wp_schedule_single_event(time() + 5, self::EVENT, $args);
        }
    }

    /** Check a submitted order immediately, or complete a scheduled retry. */
    public function initialCheck(int $orderId): void
    {
        try {
            $this->record($orderId, false, null);
        } catch (IntegrationError) {
            // Retry after a concurrent order lock clears.
            // The persisted snapshot makes a delayed attempt idempotent.
            $args = [$orderId];
            if (!wp_next_scheduled(self::EVENT, $args)) {
                wp_schedule_single_event(time() + 30, self::EVENT, $args);
            }
        }
    }

    /** Validate an optional staff-supplied reference before modifying the order. */
    public function recheck(int $orderId, int $staffId, ?string $reference = null, ?string $environment = null): void
    {
        if ($reference !== null) {
            $reference = trim($reference);
            if (!self::validReference($reference)) {
                throw new IntegrationError('Enter a member ID or digital card UUID using up to 50 letters, numbers, spaces, underscores or hyphens.');
            }
        }
        $this->record($orderId, true, $staffId, $reference, $environment);
    }

    /** Display the member ID saved by the initial lookup while preserving the submitted reference. */
    public static function checkoutMemberId(WC_Order $order): string
    {
        $reference = (string) $order->get_meta(self::REFERENCE);
        if (!Connection::isUuid($reference)) {
            return $reference;
        }

        $initial = $order->get_meta(self::INITIAL);
        return self::memberIdFromMatch($initial['member'] ?? null) ?: $reference;
    }

    /** Use a staff correction when present, otherwise use the resolved checkout member ID. */
    public static function currentReference(WC_Order $order): string
    {
        $staffReference = (string) $order->get_meta(self::STAFF_REFERENCE);
        return $staffReference !== '' ? $staffReference : self::checkoutMemberId($order);
    }

    /** Read a usable member ID from a matched player or a previously recorded lookup. */
    private static function memberIdFromMatch(mixed $value): string
    {
        $memberId = self::cleanReference($value);
        return self::validReference($memberId) && !Connection::isUuid($memberId) ? $memberId : '';
    }

    private static function validReference(string $reference): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9 _-]{0,49}\z/', $reference) === 1;
    }

    /** Record a staff or checkout check while keeping the initial snapshot immutable. */
    private function record(int $orderId, bool $manual, ?int $staffId, ?string $newReference = null, ?string $environment = null): void
    {
        locked('order:' . $orderId, function () use ($orderId, $manual, $staffId, $newReference, $environment): void {
            $order = wc_get_order($orderId);
            if (!$order instanceof WC_Order) {
                if ($manual) {
                    throw new IntegrationError('The order is unavailable.');
                }
                return;
            }

            $order->read_meta_data(true);
            if (!$manual && !$this->needsInitialCheck($order)) {
                return;
            }

            $reference = $manual ? ($newReference ?? self::currentReference($order)) : (string) $order->get_meta(self::REFERENCE);
            if ($manual && $reference === '') {
                throw new IntegrationError('Enter a member ID before checking.');
            }
            $target = $order->get_meta(self::TARGET);
            if (!is_array($target)) {
                $initial = $order->get_meta(self::INITIAL);
                $target = [
                    'environment' => self::environmentFor($order),
                    'store' => is_array($initial) ? $initial['store'] ?? [] : [],
                ];
            }

            if ($manual && self::environmentFor($order) === '') {
                if (!in_array($environment, Connection::ENVIRONMENTS, true)) {
                    throw new IntegrationError('Choose the Airsoft Defence environment for this order.');
                }
                $target = $this->connection->target($environment);
                if (empty($target['store']['id'])) {
                    throw new IntegrationError('Connect a retailer store for this environment before checking.');
                }
                $order->update_meta_data(self::TARGET, $target);
            } elseif ($manual && empty($target['store']['id'])) {
                // A known environment may have been disconnected when the buyer checked out.
                $currentTarget = $this->connection->target($target['environment']);
                if (!empty($currentTarget['store']['id'])) {
                    $target = $currentTarget;
                    $order->update_meta_data(self::TARGET, $target);
                }
            }

            $snapshot = $this->verify($reference, $target);
            if ($newReference !== null && $newReference !== self::currentReference($order)) {
                $staffReference = Connection::isUuid($newReference)
                    ? self::memberIdFromMatch($snapshot['member'] ?? null) ?: $newReference
                    : $newReference;
                $order->update_meta_data(self::STAFF_REFERENCE, $staffReference);
            }
            if ($manual && $order->get_meta(self::STAFF_REFERENCE) !== '') {
                $snapshot['reference_source'] = 'staff';
            }
            $snapshot['checked_at'] = gmdate('c');
            $snapshot['event'] = wp_generate_uuid4();
            $snapshot['staff_id'] = $staffId;
            $snapshot['environment'] = $target['environment'];
            if (!$manual) {
                $order->add_meta_data(self::INITIAL, $snapshot, true);
            } else {
                $order->add_meta_data(self::RECHECK, $snapshot);
            }
            $order->save_meta_data();
        });
    }

    /**
     * Verify an exact member ID or digital card UUID through the PHP Connector.
     * Keep only the outcome, authorised reason, member reference, and store.
     */
    private function verify(string $reference, array $target): array
    {
        $snapshot = ['member' => $reference, 'store' => $target['store'] ?? []];
        if (!self::validReference($reference)) {
            return $snapshot + ['status' => 'unknown', 'detail' => 'The entered member reference has an invalid format.'];
        }

        $hostedTokenHash = null;
        try {
            [$client, $snapshot['store'], $hostedTokenHash] = $this->connection->forStore($target);
            if ($hostedTokenHash === null) {
                $this->connection->requireStore($client, $snapshot['store']);
            }
            $uuid = Connection::isUuid($reference);
            $lookup = $client->request('POST', '/players/search-list', json: [
                $uuid ? 'id' : 'member_id' => $reference,
            ]);
            if (!is_array($lookup['members'] ?? null)) {
                throw new IntegrationError('Airsoft Defence returned an unexpected member lookup response.');
            }

            $matches = [];
            foreach ($lookup['members'] as $member) {
                $id = $member['id'] ?? null;
                $candidate = $member[$uuid ? 'id' : 'member_id'] ?? null;
                if (is_string($id) && Connection::isUuid($id) && is_string($candidate)
                    && strcasecmp($candidate, $reference) === 0) {
                    $matches[$id] = $member['member_id'] ?? $reference;
                }
            }
            if (count($matches) !== 1) {
                return $snapshot + ['status' => 'unknown', 'detail' => count($matches) === 0
                    ? 'No exact member match. Verify the reference with the buyer.'
                    : 'More than one member matched. Review manually.'];
            }

            $snapshot['member'] = self::memberIdFromMatch(reset($matches)) ?: $reference;
            $result = $client->request('GET', '/players/' . array_key_first($matches) . '/status');
            if (!is_bool($result['valid'] ?? null)) {
                throw new IntegrationError('Airsoft Defence did not return a definitive defence result.');
            }

            $reason = match ($result['code'] ?? '') {
                'anv' => 'Account verification is incomplete.',
                'u18' => 'Member does not meet the minimum age requirement.',
                'ph' => 'The account is on hold.',
                'neg', 'ngy' => 'The activity requirements were not met.',
                'pay' => 'Membership payment is required.',
                '12p' => 'The account does not meet the eligibility requirements.',
                default => '',
            };
            return $snapshot + [
                'status' => $result['valid'] ? 'valid' : 'invalid',
                'detail' => !$result['valid'] ? $reason : '',
            ];
        } catch (ApiException $error) {
            if ($hostedTokenHash !== null && in_array($error->statusCode, [401, 403, 423], true)) {
                try {
                    $this->connection->disconnectRejectedHostedToken($hostedTokenHash, $target['environment']);
                } catch (IntegrationError) {
                    // The order still needs the original diagnostic if another request holds the auth lock.
                }
                return $snapshot + [
                    'status' => 'failed',
                    'detail' => 'Airsoft Defence no longer authorises this retailer connection. Reconnect in WooCommerce → Airsoft Defence.',
                ];
            }
            if ($error->statusCode === 404) {
                return $snapshot + ['status' => 'unknown', 'detail' => 'The matched member could not be checked. Review manually.'];
            }
            return $snapshot + ['status' => 'failed', 'detail' => Connection::diagnostic($error)];
        } catch (\Throwable $error) {
            return $snapshot + ['status' => 'failed', 'detail' => Connection::diagnostic($error)];
        }
    }

    /** Read the captured environment. Older orders can use their original recorded result. */
    public static function environmentFor(WC_Order $order): string
    {
        $target = $order->get_meta(self::TARGET);
        $initial = $order->get_meta(self::INITIAL);
        $environment = (is_array($target) ? $target['environment'] ?? null : null)
            ?? (is_array($initial) ? $initial['environment'] ?? '' : '');
        return in_array($environment, Connection::ENVIRONMENTS, true) ? $environment : '';
    }

    /** Load checkout branding, with camera assets enabled by the retailer's settings. */
    public function enqueueCheckoutAssets(): void
    {
        if (!is_checkout() || is_order_received_page() || is_checkout_pay_page()) {
            return;
        }

        $settings = $this->connection->settings();
        $checkout = ['qr' => $settings['qr']];
        if ($settings['qr']) {
            $checkout += [
                'host' => $settings['environment'] === 'demo' ? 'demo.airsoft-defence.co.uk' : 'airsoft-defence.co.uk',
                'decoder' => plugins_url('assets/zxing/index.js', PLUGIN_FILE),
                'wasm' => plugins_url('assets/zxing/zxing_reader.wasm', PLUGIN_FILE),
            ];
            wp_enqueue_style('adwc-scanner', plugins_url('assets/scanner.css', PLUGIN_FILE), [], VERSION);
        }

        wp_enqueue_style('adwc-brand', plugins_url('assets/brand.css', PLUGIN_FILE), [], VERSION);
        wp_enqueue_script('adwc-scanner', plugins_url('assets/scanner.js', PLUGIN_FILE), [], VERSION, true);
        wp_add_inline_script('adwc-scanner', 'window.adwcScannerSettings = ' . wp_json_encode($checkout) . ';', 'before');
    }
}

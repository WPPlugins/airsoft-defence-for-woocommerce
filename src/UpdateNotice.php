<?php

declare(strict_types=1);

namespace AirsoftDefence\WooCommerce;

/** Checks the configured release feed and displays update notices in WordPress admin. */
final class UpdateNotice
{
    /** Set this to the published HTTPS feed when release notifications launch. */
    private const DEFAULT_FEED_URL = '';

    public const CHECK_HOOK = 'adwc_check_release_feed';
    private const DISMISS_ACTION = 'adwc_dismiss_release_notice';
    private const DISMISSED_OPTION = 'adwc_dismissed_release';
    private const MAX_RESPONSE_BYTES = 4096;

    public function register(): void
    {
        add_action('admin_init', [$this, 'schedule']);
        add_action(self::CHECK_HOOK, [$this, 'check']);
        add_action('admin_notices', [$this, 'render']);
        add_action('admin_post_' . self::DISMISS_ACTION, [$this, 'dismiss']);
    }

    /** Schedule from admin so existing installations also start checking after an upgrade. */
    public function schedule(): void
    {
        if ($this->feedUrl() !== null && !wp_next_scheduled(self::CHECK_HOOK)) {
            wp_schedule_event(time(), 'daily', self::CHECK_HOOK);
        }
    }

    /** Fetch the release metadata in WP-Cron, away from checkout and admin page rendering. */
    public function check(): void
    {
        $url = $this->feedUrl();
        if ($url === null) {
            return;
        }

        $response = wp_safe_remote_get($url, [
            'timeout' => 5,
            'redirection' => 0,
            'limit_response_size' => self::MAX_RESPONSE_BYTES + 1,
            'user-agent' => 'Airsoft-Defence-for-WooCommerce',
            'headers' => ['Accept' => 'application/json'],
        ]);
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return;
        }

        $body = wp_remote_retrieve_body($response);
        if (strlen($body) > self::MAX_RESPONSE_BYTES) {
            return;
        }
        $release = json_decode($body, true);
        if (!is_array($release) || !is_string($release['version'] ?? null)
            || preg_match('/\A[0-9]{1,9}(\.[0-9]{1,9}){2}\z/', $release['version']) !== 1
            || (array_key_exists('security', $release) && !is_bool($release['security']))) {
            return;
        }

        // A short feed outage can leave the last known notice in place until the cache expires.
        set_transient($this->cacheKey($url), [
            'version' => $release['version'],
            'security' => $release['security'] ?? false,
        ], 3 * DAY_IN_SECONDS);
    }

    /** Show the latest applicable release on the integration settings screen. */
    public function render(): void
    {
        if (get_current_screen()?->id !== 'woocommerce_page_adwc-settings'
            || !current_user_can('manage_woocommerce')) {
            return;
        }
        $release = $this->availableRelease();
        if ($release === null || get_user_option(self::DISMISSED_OPTION) === $this->noticeId($release)) {
            return;
        }

        $message = $release['security']
            /* translators: %s: Available plugin version. */
            ? __('Airsoft Defence for WooCommerce %s is available and includes an important security fix.', 'airsoft-defence-for-woocommerce')
            /* translators: %s: Available plugin version. */
            : __('Airsoft Defence for WooCommerce %s is available.', 'airsoft-defence-for-woocommerce');
        ?>
        <div class="notice <?php echo $release['security'] ? 'notice-warning' : 'notice-info'; ?>">
            <p><strong><?php echo esc_html(sprintf($message, $release['version'])); ?></strong></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::DISMISS_ACTION); ?>">
                <input type="hidden" name="release" value="<?php echo esc_attr($this->noticeId($release)); ?>">
                <?php wp_nonce_field(self::DISMISS_ACTION); ?>
                <p><button type="submit" class="button button-small"><?php esc_html_e('Dismiss this update', 'airsoft-defence-for-woocommerce'); ?></button></p>
            </form>
        </div>
        <?php
    }

    /** Persist the dismissal for this user and site, using the exact notice they saw. */
    public function dismiss(): void
    {
        if (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST' || !current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You cannot dismiss this update notice.', 'airsoft-defence-for-woocommerce'), '', ['response' => 403]);
        }
        check_admin_referer(self::DISMISS_ACTION);

        $release = $this->availableRelease();
        $submitted = isset($_POST['release']) && is_string($_POST['release'])
            ? sanitize_text_field(wp_unslash($_POST['release']))
            : '';
        if ($release !== null && $submitted === $this->noticeId($release)) {
            update_user_option(get_current_user_id(), self::DISMISSED_OPTION, $this->noticeId($release));
        }

        wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=adwc-settings'));
        exit;
    }

    /** The feed is independent of the Airsoft Defence checkout environment. */
    private function feedUrl(): ?string
    {
        $url = defined('ADWC_UPDATE_FEED_URL') ? trim((string) ADWC_UPDATE_FEED_URL) : self::DEFAULT_FEED_URL;
        return wp_parse_url($url, PHP_URL_SCHEME) === 'https' && wp_parse_url($url, PHP_URL_HOST) ? $url : null;
    }

    private function cacheKey(string $url): string
    {
        return 'adwc_release_' . hash('sha256', $url);
    }

    /** @return array{version: string, security: bool}|null A release newer than the installed plugin. */
    private function availableRelease(): ?array
    {
        $url = $this->feedUrl();
        $release = $url === null ? false : get_transient($this->cacheKey($url));
        return is_array($release) && version_compare($release['version'], VERSION, '>') ? $release : null;
    }

    /** @param array{version: string, security: bool} $release */
    private function noticeId(array $release): string
    {
        // If the same release is flagged as security-critical later, show the updated notice.
        return $release['version'] . ($release['security'] ? '-security' : '');
    }
}

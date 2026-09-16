<?php
/**
 * Plugin Name: WP ShrtFly Integration
 * Plugin URI: https://wordpress-plugins.luongovincenzo.it/plugin/shrtfly-integration
 * Description: Earn from the outgoing links of your site with the ShrtFly Full Page Script.
 * Version: 3.0.0
 * Author: Vincenzo Luongo
 * Author URI: https://www.luongovincenzo.it/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: shrtfly-integration
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.0
 */
if (!defined('ABSPATH')) {
    exit;
}

define("SHRTFLY_INTEGRATION_VERSION", '3.0.0');
define("SHRTFLY_INTEGRATION_PLUGIN_DIR", plugin_dir_path(__FILE__));
define("SHRTFLY_INTEGRATION_PLUGIN_URL", plugin_dir_url(__FILE__));
define("SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX", 'wp_shrtfly_integration_option');
define("SHRTFLY_INTEGRATION_PLUGIN_SETTINGS_GROUP", 'wp_shrtfly_integration-settings-group');

class WPShrtFlyDashboardIntegration {

    private const ALLOWED_ADS_TYPES = ['mainstream', 'adult'];
    private const ALLOWED_DOMAIN_MODES = ['include', 'exclude'];
    private const MENU_SLUG = 'shrtfly-integration';

    protected array $pluginOptions = [];
    private static ?self $instance = null;

    public static function getInstance(): self {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->pluginOptions = [
            'enabled' => get_option(SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX . '_enabled'),
            'enabled_amp' => get_option(SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX . '_enabled_amp'),
            'api_token' => trim((string) get_option(SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX . '_api_token')),
            'include_exclude_domains_choose' => get_option(SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX . '_include_exclude_domains_choose', 'exclude'),
            'include_exclude_domains_value' => trim((string) get_option(SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX . '_include_exclude_domains_value')),
            'ads_type' => get_option(SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX . '_ads_type', 'mainstream'),
        ];

        add_action('init', [$this, 'load_textdomain']);
        add_action('wp_enqueue_scripts', [$this, 'gen_script']);
        add_action('admin_menu', [$this, 'create_admin_menu']);
        add_action('admin_init', [$this, '_registerOptions']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [$this, 'add_plugin_actions']);

        // AMPforWP defines this constant; its main file is "accelerated-moblie-pages.php", so a basename check is fragile
        if ($this->pluginOptions['enabled_amp'] && defined('AMPFORWP_VERSION')) {
            add_action('amp_post_template_head', [$this, 'gen_amp_script']);
        }
    }

    // Bundled translations; language packs from WordPress.org, when present, still take priority
    public function load_textdomain(): void {
        load_plugin_textdomain('shrtfly-integration', false, dirname(plugin_basename(__FILE__)) . '/languages');
    }

    public function add_plugin_actions(array $links): array {
        if (!current_user_can('manage_options')) {
            return $links;
        }
        $settings_link = '<a href="' . esc_url(admin_url('options-general.php?page=' . self::MENU_SLUG)) . '">' . esc_html__('Settings', 'shrtfly-integration') . '</a>';
        array_unshift($links, $settings_link);
        return $links;
    }

    // Without a token the ShrtFly script cannot work, so nothing is loaded
    private function isConfigured(): bool {
        return $this->pluginOptions['enabled'] && $this->pluginOptions['api_token'] !== '';
    }

    private function getScriptVars(): array {
        return [
            'app_url' => 'https://shrtfly.com/',
            'app_api_token' => sanitize_text_field($this->pluginOptions['api_token']),
            'app_advert' => $this->pluginOptions['ads_type'] === 'adult' ? 2 : 1,
        ];
    }

    private function includeExcludeDomainScript(): string {
        $domains = array_filter(array_map('trim', explode(',', $this->pluginOptions['include_exclude_domains_value'])));
        $variable = $this->pluginOptions['include_exclude_domains_choose'] === 'include' ? 'app_domains' : 'app_exclude_domains';

        return 'var ' . $variable . ' = ' . wp_json_encode(array_values($domains)) . ';';
    }

    public function gen_script(): void {
        if (!$this->isConfigured()) {
            return;
        }

        wp_enqueue_script('wp-shrtfly-integration', 'https://shrtfly.com/js/full-page-script.js', [], '1.0', ['strategy' => 'defer', 'in_footer' => true]);

        $inline_script = '';
        foreach ($this->getScriptVars() as $var => $value) {
            $inline_script .= 'var ' . $var . ' = ' . wp_json_encode($value) . ';';
        }
        $inline_script .= $this->includeExcludeDomainScript();

        wp_add_inline_script('wp-shrtfly-integration', $inline_script, 'before');
    }

    public function gen_amp_script(): void {
        if (!$this->isConfigured()) {
            return;
        }

        echo '<!-- [START] wp_shrtfly_integration AMP -->' . "\n";
        echo '<script type="application/json" data-vars-shrtfly>' . "\n";
        // wp_json_encode() escapes "/", so the data cannot close the script tag
        echo wp_json_encode($this->getScriptVars()) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '</script>' . "\n";
        echo '<!-- [END] wp_shrtfly_integration AMP -->' . "\n";
    }

    public function create_admin_menu(): void {
        add_options_page(
            __('ShrtFly Settings', 'shrtfly-integration'),
            __('ShrtFly Settings', 'shrtfly-integration'),
            'manage_options',
            self::MENU_SLUG,
            [$this, 'viewAdminSettingsPage']
        );
    }

    public function enqueue_admin_assets(string $hook): void {
        if ($hook !== 'settings_page_' . self::MENU_SLUG) {
            return;
        }

        wp_enqueue_style('shrtfly-integration-admin', SHRTFLY_INTEGRATION_PLUGIN_URL . 'css/admin.css', [], SHRTFLY_INTEGRATION_VERSION);
    }

    private function domainNameValidate(string $value): bool {
        // Wildcard domains (*.example.com) are handled by the ShrtFly script
        $value = preg_replace('/^\*\./', '', strtolower($value));
        return (bool) preg_match('/^(?!\-)(?:[a-z\d\-]{0,62}[a-z\d]\.){1,126}(?!\d+)[a-z\d]{1,63}$/', $value);
    }

    public function includeExcludeDomainsValueValidate($value): string {
        if (!is_string($value) || trim($value) === '') {
            return '';
        }

        $domains = array_unique(array_filter(array_map('trim', explode(',', $value))));
        $valid_domains = [];
        $invalid_domains = [];

        foreach ($domains as $domain) {
            if ($this->domainNameValidate($domain)) {
                $valid_domains[] = $domain;
            } else {
                $invalid_domains[] = $domain;
            }
        }

        if (!empty($invalid_domains)) {
            add_settings_error(
                SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX . '_include_exclude_domains_value',
                'invalid_domains',
                sprintf(
                    /* translators: %s: comma-separated list of the rejected domains */
                    __('Invalid domain names found: %s', 'shrtfly-integration'),
                    esc_html(implode(', ', $invalid_domains))
                ),
                'error'
            );
        }

        return implode(',', $valid_domains);
    }

    public function sanitizeAdsType($value): string {
        return in_array($value, self::ALLOWED_ADS_TYPES, true) ? $value : 'mainstream';
    }

    public function sanitizeDomainMode($value): string {
        return in_array($value, self::ALLOWED_DOMAIN_MODES, true) ? $value : 'exclude';
    }

    public function _registerOptions(): void {
        $sanitize_checkbox = function ($value): string { return !empty($value) ? '1' : ''; };

        register_setting(SHRTFLY_INTEGRATION_PLUGIN_SETTINGS_GROUP, SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX . '_enabled', ['sanitize_callback' => $sanitize_checkbox]);
        register_setting(SHRTFLY_INTEGRATION_PLUGIN_SETTINGS_GROUP, SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX . '_api_token', ['sanitize_callback' => 'sanitize_text_field']);
        register_setting(SHRTFLY_INTEGRATION_PLUGIN_SETTINGS_GROUP, SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX . '_enabled_amp', ['sanitize_callback' => $sanitize_checkbox]);
        register_setting(SHRTFLY_INTEGRATION_PLUGIN_SETTINGS_GROUP, SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX . '_include_exclude_domains_choose', ['sanitize_callback' => [$this, 'sanitizeDomainMode']]);
        register_setting(SHRTFLY_INTEGRATION_PLUGIN_SETTINGS_GROUP, SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX . '_ads_type', ['sanitize_callback' => [$this, 'sanitizeAdsType']]);
        register_setting(SHRTFLY_INTEGRATION_PLUGIN_SETTINGS_GROUP, SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX . '_include_exclude_domains_value', ['sanitize_callback' => [$this, 'includeExcludeDomainsValueValidate']]);
    }

    private function renderPills(string $option, array $values, array $labels): void {
        $name = SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX . '_' . $option;
        ?>
        <div class="shrtfly-pills" role="radiogroup" aria-labelledby="<?php echo esc_attr($name); ?>-label">
            <?php foreach (array_combine($values, $labels) as $value => $label) : ?>
                <label>
                    <input type="radio" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>" <?php checked($this->pluginOptions[$option], $value); ?> />
                    <span><?php echo esc_html($label); ?></span>
                </label>
            <?php endforeach; ?>
        </div>
        <?php
    }

    public function viewAdminSettingsPage(): void {
        $prefix = SHRTFLY_INTEGRATION_PLUGIN_OPTIONS_PREFIX;
        $demo_domains = (string) file_get_contents(SHRTFLY_INTEGRATION_PLUGIN_DIR . 'domains');
        ?>
        <div class="wrap shrtfly-wrap">
            <h1 class="screen-reader-text"><?php esc_html_e('WP ShrtFly Integration Settings', 'shrtfly-integration'); ?></h1>

            <div class="shrtfly-header">
                <div class="shrtfly-header-left">
                    <div class="shrtfly-header-icon">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3.9 12c0-1.71 1.39-3.1 3.1-3.1h4V7H7c-2.76 0-5 2.24-5 5s2.24 5 5 5h4v-1.9H7c-1.71 0-3.1-1.39-3.1-3.1zM8 13h8v-2H8v2zm9-6h-4v1.9h4c1.71 0 3.1 1.39 3.1 3.1s-1.39 3.1-3.1 3.1h-4V17h4c2.76 0 5-2.24 5-5s-2.24-5-5-5z"/></svg>
                    </div>
                    <span class="shrtfly-header-title"><?php esc_html_e('ShrtFly Integration', 'shrtfly-integration'); ?></span>
                    <span class="shrtfly-header-version">v<?php echo esc_html(SHRTFLY_INTEGRATION_VERSION); ?></span>
                </div>
                <?php if ($this->isConfigured()) : ?>
                    <span class="shrtfly-badge active"><span class="shrtfly-badge-dot"></span> <?php esc_html_e('Active', 'shrtfly-integration'); ?></span>
                <?php else : ?>
                    <span class="shrtfly-badge inactive"><span class="shrtfly-badge-dot"></span> <?php esc_html_e('Inactive', 'shrtfly-integration'); ?></span>
                <?php endif; ?>
            </div>

            <div class="shrtfly-body">
                <form method="post" action="options.php">
                    <?php settings_fields(SHRTFLY_INTEGRATION_PLUGIN_SETTINGS_GROUP); ?>

                    <div class="shrtfly-card">
                        <div class="shrtfly-card-header">
                            <div class="shrtfly-card-icon general">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19.14 12.94c.04-.3.06-.61.06-.94 0-.32-.02-.64-.07-.94l2.03-1.58a.49.49 0 00.12-.61l-1.92-3.32a.49.49 0 00-.59-.22l-2.39.96c-.5-.38-1.03-.7-1.62-.94l-.36-2.54a.48.48 0 00-.48-.41h-3.84c-.24 0-.43.17-.47.41l-.36 2.54c-.59.24-1.13.57-1.62.94l-2.39-.96a.49.49 0 00-.59.22L2.74 8.87c-.12.21-.08.47.12.61l2.03 1.58c-.05.3-.07.62-.07.94s.02.64.07.94l-2.03 1.58a.49.49 0 00-.12.61l1.92 3.32c.12.22.37.29.59.22l2.39-.96c.5.38 1.03.7 1.62.94l.36 2.54c.05.24.24.41.48.41h3.84c.24 0 .44-.17.47-.41l.36-2.54c.59-.24 1.13-.56 1.62-.94l2.39.96c.22.08.47 0 .59-.22l1.92-3.32c.12-.22.07-.47-.12-.61l-2.01-1.58zM12 15.6A3.6 3.6 0 1115.6 12 3.6 3.6 0 0112 15.6z"/></svg>
                            </div>
                            <h2 class="shrtfly-card-title"><?php esc_html_e('General Settings', 'shrtfly-integration'); ?></h2>
                        </div>
                        <div class="shrtfly-card-body">
                            <div class="shrtfly-field">
                                <label class="shrtfly-field-label" for="shrtfly-enabled"><?php esc_html_e('Integration Enabled', 'shrtfly-integration'); ?></label>
                                <div class="shrtfly-field-control">
                                    <label class="shrtfly-toggle">
                                        <input type="checkbox" id="shrtfly-enabled" name="<?php echo esc_attr($prefix); ?>_enabled" value="1" <?php checked($this->pluginOptions['enabled']); ?> />
                                        <span class="shrtfly-toggle-slider"></span>
                                    </label>
                                </div>
                            </div>

                            <div class="shrtfly-field">
                                <label class="shrtfly-field-label" for="shrtfly-enabled-amp"><?php esc_html_e('AMPforWP Integration', 'shrtfly-integration'); ?></label>
                                <div class="shrtfly-field-control">
                                    <label class="shrtfly-toggle">
                                        <input type="checkbox" id="shrtfly-enabled-amp" name="<?php echo esc_attr($prefix); ?>_enabled_amp" value="1" <?php checked($this->pluginOptions['enabled_amp']); ?> />
                                        <span class="shrtfly-toggle-slider"></span>
                                    </label>
                                </div>
                            </div>

                            <div class="shrtfly-field">
                                <div class="shrtfly-field-label" id="<?php echo esc_attr($prefix); ?>_ads_type-label"><?php esc_html_e('Ads Type', 'shrtfly-integration'); ?></div>
                                <div class="shrtfly-field-control">
                                    <?php
                                    $this->renderPills('ads_type', self::ALLOWED_ADS_TYPES, [__('Mainstream', 'shrtfly-integration'), __('Adult', 'shrtfly-integration')]);
                                    ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="shrtfly-card">
                        <div class="shrtfly-card-header">
                            <div class="shrtfly-card-icon api">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zm-6 9c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2zm3.1-9H8.9V6c0-1.71 1.39-3.1 3.1-3.1s3.1 1.39 3.1 3.1v2z"/></svg>
                            </div>
                            <h2 class="shrtfly-card-title"><?php esc_html_e('API Configuration', 'shrtfly-integration'); ?></h2>
                        </div>
                        <div class="shrtfly-card-body">
                            <div class="shrtfly-field">
                                <label class="shrtfly-field-label" for="shrtfly-api-token"><?php esc_html_e('API Token', 'shrtfly-integration'); ?></label>
                                <div class="shrtfly-field-control">
                                    <input type="text" id="shrtfly-api-token" class="shrtfly-input" name="<?php echo esc_attr($prefix); ?>_api_token" value="<?php echo esc_attr($this->pluginOptions['api_token']); ?>" required placeholder="<?php esc_attr_e('Enter your ShrtFly API token', 'shrtfly-integration'); ?>" />
                                    <?php if ($this->pluginOptions['api_token'] !== '') : ?>
                                        <span class="shrtfly-token-status ok"><span class="shrtfly-token-status-dot"></span> <?php esc_html_e('Configured', 'shrtfly-integration'); ?></span>
                                    <?php else : ?>
                                        <span class="shrtfly-token-status missing"><span class="shrtfly-token-status-dot"></span> <?php esc_html_e('Required', 'shrtfly-integration'); ?></span>
                                    <?php endif; ?>
                                    <p class="shrtfly-desc">
                                        <?php
                                        printf(
                                            /* translators: %s: link to the ShrtFly Developer API page */
                                            esc_html__('Get your API token from the %s page.', 'shrtfly-integration'),
                                            '<a href="https://shrtfly.com/publisher/developer-api" target="_blank" rel="noopener">' . esc_html__('ShrtFly Developer API', 'shrtfly-integration') . '</a>'
                                        );
                                        ?>
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="shrtfly-card">
                        <div class="shrtfly-card-header">
                            <div class="shrtfly-card-icon domains">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-1 17.93c-3.95-.49-7-3.85-7-7.93 0-.62.08-1.21.21-1.79L9 15v1c0 1.1.9 2 2 2v1.93zm6.9-2.54c-.26-.81-1-1.39-1.9-1.39h-1v-3c0-.55-.45-1-1-1H8v-2h2c.55 0 1-.45 1-1V7h2c1.1 0 2-.9 2-2v-.41c2.93 1.19 5 4.06 5 7.41 0 2.08-.8 3.97-2.1 5.39z"/></svg>
                            </div>
                            <h2 class="shrtfly-card-title"><?php esc_html_e('Domain Management', 'shrtfly-integration'); ?></h2>
                        </div>
                        <div class="shrtfly-card-body">
                            <div class="shrtfly-field">
                                <div class="shrtfly-field-label" id="<?php echo esc_attr($prefix); ?>_include_exclude_domains_choose-label"><?php esc_html_e('Domain Mode', 'shrtfly-integration'); ?></div>
                                <div class="shrtfly-field-control">
                                    <?php
                                    $this->renderPills('include_exclude_domains_choose', self::ALLOWED_DOMAIN_MODES, [__('Include', 'shrtfly-integration'), __('Exclude', 'shrtfly-integration')]);
                                    ?>
                                    <p class="shrtfly-desc"><?php esc_html_e('Include converts only the links to the listed domains. Exclude converts every link except those to the listed domains.', 'shrtfly-integration'); ?></p>
                                </div>
                            </div>

                            <div class="shrtfly-field">
                                <label class="shrtfly-field-label" for="shrtfly-domains"><?php esc_html_e('Domains List', 'shrtfly-integration'); ?></label>
                                <div class="shrtfly-field-control">
                                    <textarea rows="4" id="shrtfly-domains" class="shrtfly-textarea" name="<?php echo esc_attr($prefix); ?>_include_exclude_domains_value" placeholder="<?php esc_attr_e('example.com, test.org, *.sample.net', 'shrtfly-integration'); ?>"><?php echo esc_textarea($this->pluginOptions['include_exclude_domains_value']); ?></textarea>
                                    <p class="shrtfly-desc"><?php esc_html_e('Comma-separated list of domains. Wildcards supported (*.example.com).', 'shrtfly-integration'); ?></p>
                                    <details class="shrtfly-demo">
                                        <summary class="shrtfly-link"><?php esc_html_e('View demo domains', 'shrtfly-integration'); ?></summary>
                                        <textarea rows="4" class="shrtfly-domains-demo" readonly aria-label="<?php esc_attr_e('Demo domains', 'shrtfly-integration'); ?>"><?php echo esc_textarea($demo_domains); ?></textarea>
                                    </details>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="shrtfly-submit">
                        <?php submit_button(__('Save Settings', 'shrtfly-integration'), 'primary', 'submit', false); ?>
                    </div>
                </form>

                <div class="shrtfly-footer">
                    WP ShrtFly Integration v<?php echo esc_html(SHRTFLY_INTEGRATION_VERSION); ?>
                    &middot;
                    <a href="https://wordpress-plugins.luongovincenzo.it/plugin/shrtfly-integration" target="_blank" rel="noopener"><?php esc_html_e('Plugin Page', 'shrtfly-integration'); ?></a>
                </div>
            </div>
        </div>
        <?php
    }
}

function wp_shrtfly_integration_init(): void {
    WPShrtFlyDashboardIntegration::getInstance();
}
add_action('plugins_loaded', 'wp_shrtfly_integration_init');

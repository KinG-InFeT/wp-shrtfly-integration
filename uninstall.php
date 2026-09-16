<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$shrtfly_integration_options = ['enabled', 'enabled_amp', 'api_token', 'include_exclude_domains_choose', 'include_exclude_domains_value', 'ads_type'];

foreach ($shrtfly_integration_options as $shrtfly_integration_option) {
    delete_option('wp_shrtfly_integration_option_' . $shrtfly_integration_option);
}

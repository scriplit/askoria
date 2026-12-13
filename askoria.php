<?php
/**
 * Plugin Name: Askoria
 * Plugin URI: https://github.com/scriplit/askoria
 * Author URI: https://github.com/scriplit
 * Description: Anonymous Survey Kit for Online Research, Insights and Analytics. This plugin lets you build multi-page questionnaires with private storage, Turnstile, and CSV export.
 * Version: 0.7.0
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * Author: Ennio Zarlenga
 * Text Domain: askoria
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

define('ASKORIA_VERSION', '0.7.0');
define('ASKORIA_FILE', __FILE__);
define('ASKORIA_PATH', plugin_dir_path(__FILE__));
define('ASKORIA_URL', plugin_dir_url(__FILE__));

require_once ASKORIA_PATH . 'includes/class-askoria-activator.php';
require_once ASKORIA_PATH . 'includes/class-askoria-questions.php';
require_once ASKORIA_PATH . 'includes/class-askoria-results.php';
require_once ASKORIA_PATH . 'includes/class-askoria-public.php';
require_once ASKORIA_PATH . 'includes/class-askoria-admin.php';

register_activation_hook(__FILE__, ['ASKORIA_Activator', 'activate']);

add_action('plugins_loaded', static function () {
    load_plugin_textdomain(
        'askoria',
        false,
        dirname(plugin_basename(__FILE__)) . '/languages'
    );
    ASKORIA_Activator::maybe_upgrade();
    (new ASKORIA_Public())->register();
    if (is_admin()) {
        (new ASKORIA_Admin())->register();
    }
});

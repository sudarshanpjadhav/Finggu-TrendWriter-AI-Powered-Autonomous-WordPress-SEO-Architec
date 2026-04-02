<?php
/**
 * Plugin Name: Auto-Content Scout
 * Plugin URI:  https://finggu.com
 * Description: Advanced AI SEO Scout - generates blogs with Direct Answers, Table Schema, and high-ranking E-E-A-T strategies.
 * Version:     2.3.0
 * Author:      Finggu (Sudarshan Jadhav)
 * Author URI:  https://finggu.com
 * License:     GPL-2.0+
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! defined( 'FINGGU_ACS_DIR' ) ) {
    define( 'FINGGU_ACS_DIR', plugin_dir_path( __FILE__ ) );
}

require_once FINGGU_ACS_DIR . 'includes/finggu-acs-core.php';
require_once FINGGU_ACS_DIR . 'admin/finggu-acs-admin.php';

register_activation_hook(   __FILE__, 'finggu_acs_activate' );
register_deactivation_hook( __FILE__, 'finggu_acs_deactivate' );

if ( ! function_exists( 'finggu_acs_activate' ) ) {
    function finggu_acs_activate() {
        if ( function_exists( 'finggu_acs_schedule_cron' ) ) {
            finggu_acs_schedule_cron();
        }
    }
}

if ( ! function_exists( 'finggu_acs_deactivate' ) ) {
    function finggu_acs_deactivate() {
        wp_clear_scheduled_hook( 'finggu_acs_cron' );
    }
}

add_action( 'plugins_loaded', 'finggu_acs_init_admin' );
if ( ! function_exists( 'finggu_acs_init_admin' ) ) {
    function finggu_acs_init_admin() {
        if ( class_exists( 'Finggu_ACS_Admin' ) ) {
            new Finggu_ACS_Admin();
        }
    }
}

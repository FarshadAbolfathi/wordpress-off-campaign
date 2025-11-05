<?php
/**
 * Plugin Name:       Off Campaign Manager for WooCommerce
 * Plugin URI:        https://example.com/
 * Description:       Manage off campaigns with keyword scanning, conditional pricing, and manual assignments.
 * Version:           1.0.0
 * Author:            Farshad Abolfathi
 * Author URI:        https://farshadabolfathi.ir/
 * Text Domain:       wc-off-campaign
 * Domain Path:       /languages
 */

namespace WCOFF;

use WCOFF\Admin\Page;
use WCOFF\Logger;
use WCOFF\Service\Applier;
use WCOFF\Service\ConditionalPricing;
use WCOFF\Service\Scanner;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! defined( 'WCOFF_PLUGIN_FILE' ) ) {
    \define( 'WCOFF_PLUGIN_FILE', __FILE__ );
}

\define( 'WCOFF_PLUGIN_PATH', plugin_dir_path( WCOFF_PLUGIN_FILE ) );
\define( 'WCOFF_PLUGIN_URL', plugin_dir_url( WCOFF_PLUGIN_FILE ) );

\spl_autoload_register( function ( $class ) {
    if ( 0 !== strpos( $class, __NAMESPACE__ . '\\' ) ) {
        return;
    }

    $relative = substr( $class, strlen( __NAMESPACE__ . '\\' ) );
    $relative = str_replace( '\\', DIRECTORY_SEPARATOR, $relative );
    $path     = WCOFF_PLUGIN_PATH . 'includes/' . $relative . '.php';

    if ( file_exists( $path ) ) {
        require_once $path;
    }
} );

require_once WCOFF_PLUGIN_PATH . 'includes/helpers.php';

\register_activation_hook( WCOFF_PLUGIN_FILE, __NAMESPACE__ . '\\activate_plugin' );
\register_deactivation_hook( WCOFF_PLUGIN_FILE, __NAMESPACE__ . '\\deactivate_plugin' );
\add_action( 'plugins_loaded', __NAMESPACE__ . '\\init_plugin' );

function activate_plugin() {
    $defaults = get_option_defaults();

    foreach ( $defaults as $option => $value ) {
        if ( false === get_option( $option ) ) {
            add_option( $option, $value, '', 'no' );
        }
    }
}

function deactivate_plugin() {
    // Nothing to do yet.
}

function init_plugin() {
    load_plugin_textdomain( 'wc-off-campaign', false, basename( dirname( WCOFF_PLUGIN_FILE ) ) . '/languages' );

    if ( ! class_exists( 'WooCommerce' ) ) {
        return;
    }

    $logger      = new Logger();
    $conditional = new ConditionalPricing( $logger );
    $conditional->init();

    if ( is_admin() ) {
        $scanner = new Scanner( $logger );
        $applier = new Applier( $logger );
        $admin   = new Page( $scanner, $applier, $conditional, $logger );
        $admin->hooks();
    }
}

<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

$options = [
    'wc_off_keywords',
    'wc_off_percent',
    'wc_off_category',
    'wc_off_mode',
    'wc_off_search_scope',
    'wc_off_round',
    'wc_off_min_regular',
    'wc_off_batch',
    'wc_off_manual_log',
];

foreach ( $options as $option ) {
    delete_option( $option );
}

if ( defined( 'WCOFF_HARD_UNINSTALL' ) && WCOFF_HARD_UNINSTALL ) {
    global $wpdb;
    $meta_keys = [
        '_wcoff_prev_sale',
        '_wcoff_prev_regular',
        '_wcoff_marked',
        '_wcoff_percent',
        '_wcoff_mode',
    ];

    foreach ( $meta_keys as $key ) {
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }
}

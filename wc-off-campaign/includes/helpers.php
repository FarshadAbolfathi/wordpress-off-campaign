<?php
namespace WCOFF;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function get_option_defaults() {
    return [
        'wc_off_keywords'     => 'دیسک و صفحه,کمک فنر,لنت,تسمه',
        'wc_off_percent'      => 30,
        'wc_off_category'     => 'off',
        'wc_off_mode'         => 'sale',
        'wc_off_search_scope' => [ 'title', 'short', 'desc', 'sku' ],
        'wc_off_round'        => 0,
        'wc_off_min_regular'  => '',
        'wc_off_batch'        => 300,
        'wc_off_noindex'      => 1,
    ];
}

function get_option_value( $option ) {
    $defaults = get_option_defaults();
    $value    = get_option( $option, isset( $defaults[ $option ] ) ? $defaults[ $option ] : '' );

    return $value;
}

function ensure_off_category( $slug ) {
    $term = get_term_by( 'slug', $slug, 'product_cat' );

    if ( $term && ! is_wp_error( $term ) ) {
        return (int) $term->term_id;
    }

    $result = wp_insert_term(
        $slug,
        'product_cat',
        [
            'slug'        => $slug,
            'description' => __( 'Off campaign products', 'wc-off-campaign' ),
        ]
    );

    if ( is_wp_error( $result ) ) {
        return 0;
    }

    return (int) $result['term_id'];
}

function format_round_price( $price, $precision ) {
    if ( '' === $price || null === $price ) {
        return $price;
    }

    if ( -1 === (int) $precision ) {
        return $price;
    }

    $factor = pow( 10, (int) $precision );

    return round( (float) $price * $factor ) / $factor;
}

function parse_keywords( $keywords_string ) {
    $keywords = array_filter( array_map( 'trim', explode( ',', (string) $keywords_string ) ) );

    return array_values( $keywords );
}

function get_rounding_choices() {
    return [
        -1 => __( 'بدون گرد کردن', 'wc-off-campaign' ),
        0  => __( 'بدون اعشار', 'wc-off-campaign' ),
        1  => __( 'یک رقم اعشار', 'wc-off-campaign' ),
        2  => __( 'دو رقم اعشار', 'wc-off-campaign' ),
    ];
}

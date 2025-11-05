<?php
namespace WCOFF\Service;

use WCOFF\Logger;

use function WCOFF\format_round_price;
use function WCOFF\parse_keywords;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Scanner {
    protected $logger;

    public function __construct( Logger $logger ) {
        $this->logger = $logger;
    }

    public function preview( array $args ) {
        $keywords = parse_keywords( $args['keywords'] );
        $scope    = $args['scope'];
        $batch    = (int) $args['batch'];
        $percent  = (int) $args['percent'];
        $round    = (int) $args['round'];
        $min      = '' === $args['min_regular'] ? null : (float) $args['min_regular'];
        $mode     = $args['mode'];

        $page   = isset( $_REQUEST['wcoff_page'] ) ? max( 1, absint( $_REQUEST['wcoff_page'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
        $offset = ( $page - 1 ) * $batch;

        $query = new \WP_Query(
            [
                'post_type'      => [ 'product', 'product_variation' ],
                'fields'         => 'ids',
                'post_status'    => 'publish',
                'posts_per_page' => $batch,
                'offset'         => $offset,
                'orderby'        => 'ID',
                'order'          => 'DESC',
            ]
        );

        $items   = [];
        $matched = 0;

        foreach ( $query->posts as $product_id ) {
            $product = wc_get_product( $product_id );
            if ( ! $product ) {
                continue;
            }

            $display_product = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
            if ( ! $display_product ) {
                continue;
            }

            $match = $this->match_product( $product, $keywords, $scope );
            if ( ! $match && $display_product->get_id() !== $product->get_id() ) {
                $match = $this->match_product( $display_product, $keywords, $scope );
            }
            if ( ! $match ) {
                continue;
            }

            // Skip products with no price or zero price
            $regular_check = $this->get_regular_price_float( $display_product );
            if ( null === $regular_check || $regular_check <= 0 ) {
                continue;
            }

            // Skip products below minimum price
            if ( null !== $min && $regular_check < $min ) {
                continue;
            }

            $matched++;

            $regular_price = $this->get_regular_price_display( $display_product );
            $sale_price    = $this->calculate_sale_preview( $display_product, $percent, $round, $mode );
            $categories    = wc_get_product_category_list( $display_product->get_id(), ', ' );

            $items[] = [
                'id'         => $display_product->get_id(),
                'title'      => $this->highlight_match( $display_product->get_name(), $match['keyword'] ),
                'type'       => $display_product->get_type(),
                'categories' => wp_strip_all_tags( $categories ),
                'regular'    => wp_strip_all_tags( $regular_price ),
                'sale'       => wp_strip_all_tags( $sale_price ),
                'match'      => sprintf( '%1$s – %2$s', $match['field'], $match['keyword'] ),
            ];
        }

        return [
            'items'   => $items,
            'matched' => $matched,
            'scanned' => count( $query->posts ),
            'page'    => $page,
            'hasMore' => ( $query->found_posts > $offset + count( $query->posts ) ),
        ];
    }

    protected function match_product( $product, $keywords, $scope ) {
        if ( empty( $keywords ) ) {
            return [ 'keyword' => '', 'field' => __( 'بدون کلمهٔ کلیدی (انتخاب همه)', 'wc-off-campaign' ) ];
        }

        foreach ( $keywords as $keyword ) {
            $keyword_lower = $this->normalize( $keyword );

            if ( in_array( 'title', $scope, true ) && false !== $this->mb_stripos( $this->normalize( $product->get_name() ), $keyword_lower ) ) {
                return [ 'keyword' => $keyword, 'field' => __( 'عنوان', 'wc-off-campaign' ) ];
            }

            if ( in_array( 'short', $scope, true ) && false !== $this->mb_stripos( $this->normalize( $product->get_short_description() ), $keyword_lower ) ) {
                return [ 'keyword' => $keyword, 'field' => __( 'خلاصه', 'wc-off-campaign' ) ];
            }

            if ( in_array( 'desc', $scope, true ) && false !== $this->mb_stripos( $this->normalize( $product->get_description() ), $keyword_lower ) ) {
                return [ 'keyword' => $keyword, 'field' => __( 'توضیح', 'wc-off-campaign' ) ];
            }

            if ( in_array( 'sku', $scope, true ) && false !== $this->mb_stripos( $this->normalize( $product->get_sku() ), $keyword_lower ) ) {
                return [ 'keyword' => $keyword, 'field' => __( 'SKU', 'wc-off-campaign' ) ];
            }
        }

        return null;
    }

    protected function normalize( $text ) {
        $text = wp_strip_all_tags( (string) $text );
        $text = html_entity_decode( $text, ENT_QUOTES, get_bloginfo( 'charset' ) );

        return $text;
    }

    protected function mb_stripos( $haystack, $needle ) {
        if ( '' === $needle ) {
            return false;
        }

        if ( function_exists( 'mb_stripos' ) ) {
            return mb_stripos( $haystack, $needle );
        }

        return stripos( $haystack, $needle );
    }

    protected function highlight_match( $text, $keyword ) {
        if ( empty( $keyword ) ) {
            return esc_html( $text );
        }

        $pattern = '/' . preg_quote( $keyword, '/' ) . '/iu';

        return preg_replace( $pattern, '<mark>$0</mark>', esc_html( $text ) );
    }

    protected function calculate_sale_preview( $product, $percent, $round, $mode ) {
        if ( 'conditional' === $mode ) {
            return __( 'تخفیف در context نمایش داده می‌شود', 'wc-off-campaign' );
        }

        if ( $product->is_type( 'variable' ) ) {
            $min = $product->get_variation_regular_price( 'min', true );
            $max = $product->get_variation_regular_price( 'max', true );

            if ( '' === $min ) {
                return ''; // No price set.
            }

            $min_sale = $this->discount_value( $min, $percent, $round );
            $max_sale = $this->discount_value( $max, $percent, $round );

            if ( $min_sale === $max_sale ) {
                return wc_price( $min_sale );
            }

            return wc_price( $min_sale ) . ' - ' . wc_price( $max_sale );
        }

        $regular = $product->get_regular_price();
        if ( '' === $regular ) {
            $regular = $product->get_price();
        }

        $sale = $this->discount_value( $regular, $percent, $round );

        return wc_price( $sale );
    }

    protected function discount_value( $price, $percent, $round ) {
        if ( '' === $price || null === $price ) {
            return $price;
        }

        $value = (float) $price * ( 100 - (float) $percent ) / 100;

        return format_round_price( $value, $round );
    }

    protected function get_regular_price_display( $product ) {
        if ( $product->is_type( 'variable' ) ) {
            $min = $product->get_variation_regular_price( 'min', true );
            $max = $product->get_variation_regular_price( 'max', true );
            if ( '' === $min ) {
                return ''; // No price.
            }
            if ( $min === $max ) {
                return wc_price( $min );
            }
            return wc_price( $min ) . ' - ' . wc_price( $max );
        }

        $regular = $product->get_regular_price();
        if ( '' === $regular ) {
            $regular = $product->get_price();
        }

        return wc_price( $regular );
    }

    protected function get_regular_price_float( $product ) {
        if ( $product->is_type( 'variable' ) ) {
            $price = $product->get_variation_regular_price( 'min', true );
            return '' === $price ? null : (float) $price;
        }

        $regular = $product->get_regular_price();
        if ( '' === $regular ) {
            $regular = $product->get_price();
        }

        return '' === $regular ? null : (float) $regular;
    }

    public function search_products( $term ) {
        $results = [ 'results' => [] ];

        if ( empty( $term ) ) {
            return $results;
        }

        $query = new \WP_Query(
            [
                'post_type'      => 'product',
                'post_status'    => [ 'publish', 'private' ],
                'posts_per_page' => 20,
                's'              => $term,
                'fields'         => 'ids',
            ]
        );

        foreach ( $query->posts as $product_id ) {
            $product = wc_get_product( $product_id );
            if ( ! $product ) {
                continue;
            }

            $results['results'][] = [
                'id'    => $product_id,
                'text'  => sprintf( '%1$s (#%2$s)', $product->get_name(), $product_id ),
                'price' => $product->get_price_html(),
                'sku'   => $product->get_sku(),
            ];
        }

        return $results;
    }

    public function collect_matching_ids( array $args ) {
        $keywords = parse_keywords( $args['keywords'] );
        $scope    = $args['scope'];
        $min      = '' === $args['min_regular'] ? null : (float) $args['min_regular'];

        $query = new \WP_Query(
            [
                'post_type'      => [ 'product', 'product_variation' ],
                'fields'         => 'ids',
                'post_status'    => 'publish',
                'posts_per_page' => -1,
            ]
        );

        $ids = [];

        foreach ( $query->posts as $product_id ) {
            $product = wc_get_product( $product_id );
            if ( ! $product ) {
                continue;
            }

            $display_product = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
            if ( ! $display_product ) {
                continue;
            }

            $match = $this->match_product( $product, $keywords, $scope );
            if ( ! $match && $display_product->get_id() !== $product->get_id() ) {
                $match = $this->match_product( $display_product, $keywords, $scope );
            }
            if ( ! $match ) {
                continue;
            }

            // Skip products with no price or zero price
            $regular_check = $this->get_regular_price_float( $display_product );
            if ( null === $regular_check || $regular_check <= 0 ) {
                continue;
            }

            // Skip products below minimum price
            if ( null !== $min && $regular_check < $min ) {
                continue;
            }

            $ids[] = $display_product->get_id();
        }

        return array_values( array_unique( $ids ) );
    }
}

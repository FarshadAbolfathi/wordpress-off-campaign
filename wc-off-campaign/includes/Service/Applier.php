<?php
namespace WCOFF\Service;

use WC_Log_Levels;
use WC_Product_Variable;
use WCOFF\Logger;

use function WCOFF\ensure_off_category;
use function WCOFF\format_round_price;
use function human_time_diff;
use function sanitize_text_field;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Applier {
    protected $logger;
    protected $scanner;

    public function __construct( Logger $logger ) {
        $this->logger = $logger;
    }

    public function set_scanner( Scanner $scanner ) {
        $this->scanner = $scanner;
    }

    public function apply_campaign( array $args ) {
        if ( ! $this->scanner ) {
            return [ 'success' => false, 'message' => __( 'اسکنر در دسترس نیست.', 'wc-off-campaign' ) ];
        }

        $product_ids = $this->scanner->collect_matching_ids( $args );
        $updated     = 0;
        $overrides   = isset( $args['overrides'] ) && is_array( $args['overrides'] ) ? $args['overrides'] : [];

        @set_time_limit( 0 );
        if ( function_exists( 'wp_suspend_cache_addition' ) ) {
            wp_suspend_cache_addition( true );
        }

        $applied_percents = [];

        foreach ( $product_ids as $product_id ) {
            $percent = isset( $overrides[ $product_id ] ) ? (int) $overrides[ $product_id ] : (int) $args['percent'];
            if ( $this->apply_to_product( $product_id, $percent, $args['mode'], $args['round'] ) ) {
                $updated++;
                $applied_percents[ $percent ] = true;
            }
        }

        if ( function_exists( 'wp_suspend_cache_addition' ) ) {
            wp_suspend_cache_addition( false );
        }

        if ( $updated ) {
            $unique_percents = array_keys( $applied_percents );
            if ( 1 === count( $unique_percents ) ) {
                $message = sprintf( esc_html__( '%1$s محصول با تخفیف %2$s٪ به‌روزرسانی شد.', 'wc-off-campaign' ), $updated, absint( $unique_percents[0] ) );
            } else {
                $message = sprintf( esc_html__( '%1$s محصول با تخفیف‌های سفارشی به‌روزرسانی شد.', 'wc-off-campaign' ), $updated );
            }
        } else {
            $message = esc_html__( 'محصولی برای به‌روزرسانی یافت نشد.', 'wc-off-campaign' );
        }
        $this->logger->log( $message, WC_Log_Levels::INFO );

        return [ 'success' => true, 'updated' => $updated, 'message' => $message ];
    }

    public function assign_product( $product_id, $percent, $mode ) {
        $success = $this->apply_to_product( $product_id, $percent, $mode, (int) get_option( 'wc_off_round', 0 ) );

        if ( ! $success ) {
            return [ 'success' => false, 'message' => __( 'اعمال تخفیف ممکن نشد.', 'wc-off-campaign' ) ];
        }

        $message = sprintf( esc_html__( 'محصول #%1$s با تخفیف %2$s٪ به دستهٔ off افزوده شد.', 'wc-off-campaign' ), $product_id, $percent );
        $this->logger->log( $message, WC_Log_Levels::INFO );

        $log = get_option( 'wc_off_manual_log', [] );
        if ( ! is_array( $log ) ) {
            $log = [];
        }

        $product = wc_get_product( $product_id );
        $log[]   = [
            'product_id' => $product_id,
            'percent'    => $percent,
            'mode'       => $mode,
            'time'       => current_time( 'timestamp' ),
            'title'      => $product ? $product->get_name() : sprintf( '#%d', $product_id ),
            'token'      => function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'wcoff_', true ),
        ];

        $log = $this->normalize_manual_log( $log );
        update_option( 'wc_off_manual_log', $log, 'no' );

        return [
            'success' => true,
            'message' => $message,
            'log'     => $this->format_manual_log( $log ),
        ];
    }

    public function get_manual_log_for_display() {
        $log = get_option( 'wc_off_manual_log', [] );
        if ( ! is_array( $log ) ) {
            $log = [];
        }

        $log = $this->normalize_manual_log( $log );
        update_option( 'wc_off_manual_log', $log, 'no' );

        return $this->format_manual_log( $log );
    }

    public function remove_from_off( array $args, $remove_sale ) {
        if ( ! $this->scanner ) {
            return [ 'success' => false, 'message' => __( 'اسکنر در دسترس نیست.', 'wc-off-campaign' ) ];
        }

        $product_ids = $this->scanner->collect_matching_ids( $args );
        $removed     = 0;

        @set_time_limit( 0 );
        if ( function_exists( 'wp_suspend_cache_addition' ) ) {
            wp_suspend_cache_addition( true );
        }

        $overrides = isset( $args['overrides'] ) && is_array( $args['overrides'] ) ? $args['overrides'] : [];

        foreach ( $product_ids as $product_id ) {
            $percent = (int) get_post_meta( $product_id, '_wcoff_percent', true );
            if ( ! $percent && isset( $overrides[ $product_id ] ) ) {
                $percent = (int) $overrides[ $product_id ];
            }
            if ( ! $percent ) {
                $percent = (int) $args['percent'];
            }

            if ( $this->remove_product_flags( $product_id, $percent, $remove_sale ) ) {
                $removed++;
            }
        }

        if ( function_exists( 'wp_suspend_cache_addition' ) ) {
            wp_suspend_cache_addition( false );
        }

        $message = sprintf( esc_html__( '%1$s محصول از دستهٔ off حذف شد.', 'wc-off-campaign' ), $removed );
        $this->logger->log( $message, WC_Log_Levels::INFO );

        return [ 'success' => true, 'updated' => $removed, 'message' => $message ];
    }

    public function restore_prices( array $args ) {
        $product_ids = $this->get_marked_products();
        if ( empty( $product_ids ) ) {
            $product_ids = $this->get_products_with_backups();
        }
        $restored    = 0;

        @set_time_limit( 0 );
        if ( function_exists( 'wp_suspend_cache_addition' ) ) {
            wp_suspend_cache_addition( true );
        }

        foreach ( $product_ids as $product_id ) {
            if ( $this->restore_product( $product_id ) ) {
                $restored++;
            }
        }

        if ( function_exists( 'wp_suspend_cache_addition' ) ) {
            wp_suspend_cache_addition( false );
        }

        $message = sprintf( esc_html__( 'قیمت %1$s محصول بازگردانی شد.', 'wc-off-campaign' ), $restored );
        $this->logger->log( $message, WC_Log_Levels::INFO );

        return [ 'success' => true, 'updated' => $restored, 'message' => $message ];
    }

    protected function apply_to_product( $product_id, $percent, $mode, $round ) {
        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return false;
        }

        $category_id = ensure_off_category( get_option( 'wc_off_category', 'off' ) );
        if ( $category_id ) {
            wp_set_object_terms( $product_id, [ $category_id ], 'product_cat', true );
        }

        $tag = 'off-' . absint( $percent );
        wp_set_object_terms( $product_id, [ $tag ], 'product_tag', true );

        update_post_meta( $product_id, '_wcoff_percent', absint( $percent ) );
        update_post_meta( $product_id, '_wcoff_mode', sanitize_key( $mode ) );
        update_post_meta( $product_id, '_wcoff_marked', current_time( 'timestamp' ) );

        if ( 'sale' === $mode ) {
            $result = $this->apply_sale_mode( $product, $percent, $round );
        } else {
            $result = $this->apply_conditional_mode( $product, $percent );
        }

        wc_delete_product_transients( $product_id );

        return $result;
    }

    protected function apply_sale_mode( $product, $percent, $round ) {
        if ( $product->is_type( 'variable' ) ) {
            $children = $product->get_children();
            foreach ( $children as $child_id ) {
                $variation = wc_get_product( $child_id );
                if ( ! $variation ) {
                    continue;
                }
                $this->backup_pricing_meta( $variation );
                $regular = $variation->get_regular_price();
                if ( '' === $regular ) {
                    $regular = $variation->get_price();
                }
                if ( '' === $regular ) {
                    continue;
                }
                $sale = $this->calculate_sale( $regular, $percent, $round );
                $variation->set_sale_price( $sale );
                $variation->set_price( $sale );
                $variation->save();
                update_post_meta( $child_id, '_wcoff_percent', absint( $percent ) );
                update_post_meta( $child_id, '_wcoff_marked', current_time( 'timestamp' ) );
            }

            $this->backup_pricing_meta( $product );
            WC_Product_Variable::sync( $product->get_id() );
            $product->save();
            return true;
        }

        $this->backup_pricing_meta( $product );
        $regular = $product->get_regular_price();
        if ( '' === $regular ) {
            $regular = $product->get_price();
        }
        if ( '' === $regular ) {
            return false;
        }
        $sale = $this->calculate_sale( $regular, $percent, $round );
        $product->set_sale_price( $sale );
        $product->set_price( $sale );
        $product->save();

        return true;
    }

    protected function apply_conditional_mode( $product, $percent ) {
        update_post_meta( $product->get_id(), '_wcoff_marked', current_time( 'timestamp' ) );
        if ( $product->is_type( 'variable' ) ) {
            foreach ( $product->get_children() as $child_id ) {
                update_post_meta( $child_id, '_wcoff_percent', absint( $percent ) );
                update_post_meta( $child_id, '_wcoff_mode', 'conditional' );
                update_post_meta( $child_id, '_wcoff_marked', current_time( 'timestamp' ) );
            }
        }

        return true;
    }

    protected function remove_product_flags( $product_id, $percent, $remove_sale ) {
        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return false;
        }

        $category_slug = get_option( 'wc_off_category', 'off' );
        $tag_slug      = 'off-' . absint( $percent );

        // Remove category by getting term object first
        if ( $category_slug ) {
            $category_term = get_term_by( 'slug', $category_slug, 'product_cat' );
            if ( $category_term && ! is_wp_error( $category_term ) ) {
                wp_remove_object_terms( $product_id, (int) $category_term->term_id, 'product_cat' );
            }
        }

        // Remove tag by getting term object first
        if ( $tag_slug ) {
            $tag_term = get_term_by( 'slug', $tag_slug, 'product_tag' );
            if ( $tag_term && ! is_wp_error( $tag_term ) ) {
                wp_remove_object_terms( $product_id, (int) $tag_term->term_id, 'product_tag' );
            }
        }

        if ( $remove_sale ) {
            if ( $product->is_type( 'variable' ) ) {
                foreach ( $product->get_children() as $child_id ) {
                    $variation = wc_get_product( $child_id );
                    if ( ! $variation ) {
                        continue;
                    }
                    $variation->set_sale_price( '' );
                    $variation->save();
                }
                WC_Product_Variable::sync( $product->get_id() );
                $product->save();
            } else {
                $product->set_sale_price( '' );
                $product->save();
            }
        }

        wc_delete_product_transients( $product_id );

        delete_post_meta( $product_id, '_wcoff_mode' );
        delete_post_meta( $product_id, '_wcoff_percent' );
        delete_post_meta( $product_id, '_wcoff_marked' );

        if ( $product->is_type( 'variable' ) ) {
            foreach ( $product->get_children() as $child_id ) {
                delete_post_meta( $child_id, '_wcoff_mode' );
                delete_post_meta( $child_id, '_wcoff_percent' );
                delete_post_meta( $child_id, '_wcoff_marked' );
            }
        }

        return true;
    }

    protected function restore_product( $product_id ) {
        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return false;
        }

        $percent  = (int) get_post_meta( $product_id, '_wcoff_percent', true );
        $restored = false;

        if ( $product->is_type( 'variable' ) ) {
            foreach ( $product->get_children() as $child_id ) {
                $variation = wc_get_product( $child_id );
                if ( ! $variation ) {
                    continue;
                }
                $restored = $this->restore_single_product( $variation ) || $restored;
            }
            $restored = $this->restore_single_product( $product ) || $restored;
            WC_Product_Variable::sync( $product->get_id() );
            $product->save();
        } else {
            $restored = $this->restore_single_product( $product );
        }

        if ( $restored ) {
            wc_delete_product_transients( $product_id );
            $this->remove_off_terms( $product_id, $percent );
        } else {
            $cleared = $this->clear_flags_without_price( $product );
            if ( $cleared ) {
                wc_delete_product_transients( $product_id );
                $this->remove_off_terms( $product_id, $percent );
            }
            $restored = $cleared;
        }

        return $restored;
    }

    protected function restore_single_product( $product ) {
        $product_id = $product->get_id();
        $prev_sale  = get_post_meta( $product_id, '_wcoff_prev_sale', true );
        $prev_reg   = get_post_meta( $product_id, '_wcoff_prev_regular', true );

        if ( '' !== $prev_sale || '' !== $prev_reg ) {
            if ( '' !== $prev_reg ) {
                $product->set_regular_price( $prev_reg );
            }
            if ( '' === $prev_sale ) {
                $product->set_sale_price( '' );
                $product->set_price( $prev_reg );
            } else {
                $product->set_sale_price( $prev_sale );
                $product->set_price( $prev_sale );
            }
            $product->save();
            delete_post_meta( $product_id, '_wcoff_prev_sale' );
            delete_post_meta( $product_id, '_wcoff_prev_regular' );
            delete_post_meta( $product_id, '_wcoff_marked' );
            delete_post_meta( $product_id, '_wcoff_percent' );
            delete_post_meta( $product_id, '_wcoff_mode' );
            return true;
        }

        return false;
    }

    protected function get_marked_products() {
        global $wpdb;
        $ids = $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wcoff_marked'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $ids = array_map( 'absint', $ids );
        $ids = array_filter( $ids );

        return array_values( array_unique( $ids ) );
    }

    protected function get_products_with_backups() {
        global $wpdb;
        $ids = $wpdb->get_col(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_wcoff_prev_regular', '_wcoff_prev_sale')" // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        );
        $ids = array_map( 'absint', $ids );
        $ids = array_filter( $ids );

        return array_values( array_unique( $ids ) );
    }

    protected function backup_pricing_meta( $product ) {
        $product_id = $product->get_id();
        if ( '' === get_post_meta( $product_id, '_wcoff_prev_sale', true ) ) {
            $sale = $product->get_sale_price();
            if ( null === $sale ) {
                $sale = '';
            }
            update_post_meta( $product_id, '_wcoff_prev_sale', $sale );
        }
        if ( '' === get_post_meta( $product_id, '_wcoff_prev_regular', true ) ) {
            $regular = $product->get_regular_price();
            if ( null === $regular ) {
                $regular = '';
            }
            update_post_meta( $product_id, '_wcoff_prev_regular', $regular );
        }
    }

    protected function remove_off_terms( $product_id, $percent ) {
        $category_slug = get_option( 'wc_off_category', 'off' );
        if ( $category_slug ) {
            $category_term = get_term_by( 'slug', $category_slug, 'product_cat' );
            if ( $category_term && ! is_wp_error( $category_term ) ) {
                wp_remove_object_terms( $product_id, (int) $category_term->term_id, 'product_cat' );
            }
        }

        if ( $percent > 0 ) {
            $tag_slug = 'off-' . absint( $percent );
            $tag_term = get_term_by( 'slug', $tag_slug, 'product_tag' );
            if ( $tag_term && ! is_wp_error( $tag_term ) ) {
                wp_remove_object_terms( $product_id, (int) $tag_term->term_id, 'product_tag' );
            }
        }
    }

    protected function clear_flags_without_price( $product ) {
        $product_id = $product->get_id();
        $percent    = (int) get_post_meta( $product_id, '_wcoff_percent', true );
        $mode       = get_post_meta( $product_id, '_wcoff_mode', true );
        $marked     = get_post_meta( $product_id, '_wcoff_marked', true );

        $had_flags = ( '' !== $percent || '' !== $mode || '' !== $marked );

        delete_post_meta( $product_id, '_wcoff_prev_sale' );
        delete_post_meta( $product_id, '_wcoff_prev_regular' );
        delete_post_meta( $product_id, '_wcoff_marked' );
        delete_post_meta( $product_id, '_wcoff_percent' );
        delete_post_meta( $product_id, '_wcoff_mode' );

        if ( $product->is_type( 'variable' ) ) {
            foreach ( $product->get_children() as $child_id ) {
                delete_post_meta( $child_id, '_wcoff_prev_sale' );
                delete_post_meta( $child_id, '_wcoff_prev_regular' );
                delete_post_meta( $child_id, '_wcoff_marked' );
                delete_post_meta( $child_id, '_wcoff_percent' );
                delete_post_meta( $child_id, '_wcoff_mode' );
            }
        }

        return $had_flags;
    }

    protected function normalize_manual_log( array $log ) {
        $normalized = [];
        foreach ( $log as $entry ) {
            $product_id = isset( $entry['product_id'] ) ? absint( $entry['product_id'] ) : 0;
            if ( ! $product_id ) {
                continue;
            }

            $product = wc_get_product( $product_id );

            $timestamp = isset( $entry['time'] ) ? absint( $entry['time'] ) : 0;
            if ( ! $timestamp ) {
                $timestamp = current_time( 'timestamp' );
            }

            $normalized[] = [
                'product_id' => $product_id,
                'percent'    => isset( $entry['percent'] ) ? absint( $entry['percent'] ) : 0,
                'mode'       => isset( $entry['mode'] ) ? sanitize_key( $entry['mode'] ) : '',
                'time'       => $timestamp,
                'title'      => isset( $entry['title'] ) && $entry['title'] ? sanitize_text_field( $entry['title'] ) : ( $product ? $product->get_name() : sprintf( '#%d', $product_id ) ),
                'token'      => isset( $entry['token'] ) && $entry['token'] ? sanitize_text_field( $entry['token'] ) : ( function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'wcoff_', true ) ),
            ];
        }

        if ( count( $normalized ) > 10 ) {
            $normalized = array_slice( $normalized, -10 );
        }

        return array_values( $normalized );
    }

    protected function format_manual_log( array $log ) {
        $current_time = current_time( 'timestamp' );

        return array_map(
            function ( $entry ) use ( $current_time ) {
                $timestamp = isset( $entry['time'] ) ? absint( $entry['time'] ) : 0;

                return [
                    'product_id' => isset( $entry['product_id'] ) ? absint( $entry['product_id'] ) : 0,
                    'percent'    => isset( $entry['percent'] ) ? absint( $entry['percent'] ) : 0,
                    'mode'       => isset( $entry['mode'] ) ? sanitize_text_field( $entry['mode'] ) : '',
                    'time'       => $timestamp,
                    'timeAgo'    => $timestamp ? human_time_diff( $timestamp, $current_time ) : '',
                    'title'      => isset( $entry['title'] ) ? sanitize_text_field( $entry['title'] ) : '',
                    'token'      => isset( $entry['token'] ) ? sanitize_text_field( $entry['token'] ) : '',
                ];
            },
            $log
        );
    }

    public function remove_manual_entry( $product_id, $token ) {
        $product_id = absint( $product_id );
        $token      = sanitize_text_field( $token );

        if ( ! $product_id || '' === $token ) {
            return [ 'success' => false, 'message' => __( 'دادهٔ نامعتبر دریافت شد.', 'wc-off-campaign' ) ];
        }

        $log = get_option( 'wc_off_manual_log', [] );
        if ( ! is_array( $log ) ) {
            $log = [];
        }

        $log   = $this->normalize_manual_log( $log );
        $entry = null;

        foreach ( $log as $index => $item ) {
            if ( isset( $item['token'] ) && $item['token'] === $token ) {
                $entry = $item;
                unset( $log[ $index ] );
                break;
            }
        }

        if ( ! $entry ) {
            return [
                'success' => false,
                'message' => __( 'آیتم موردنظر پیدا نشد.', 'wc-off-campaign' ),
                'log'     => $this->format_manual_log( $log ),
            ];
        }

        $percent = isset( $entry['percent'] ) ? absint( $entry['percent'] ) : (int) get_post_meta( $product_id, '_wcoff_percent', true );
        $mode    = isset( $entry['mode'] ) ? sanitize_key( $entry['mode'] ) : get_post_meta( $product_id, '_wcoff_mode', true );

        $remove_sale = ( 'sale' === $mode );
        $removed     = $this->remove_product_flags( $product_id, $percent, $remove_sale );

        $log = array_values( $log );

        if ( ! $removed ) {
            $log[] = $entry;
            $log    = $this->normalize_manual_log( $log );
            update_option( 'wc_off_manual_log', $log, 'no' );
            return [
                'success' => false,
                'message' => __( 'حذف محصول از کمپین ممکن نشد.', 'wc-off-campaign' ),
                'log'     => $this->format_manual_log( $log ),
            ];
        }

        update_option( 'wc_off_manual_log', $log, 'no' );

        $product = wc_get_product( $product_id );
        $title   = $product ? wp_strip_all_tags( $product->get_name() ) : sprintf( '#%d', $product_id );

        $message = sprintf( esc_html__( 'محصول %s از کمپین OFF حذف شد.', 'wc-off-campaign' ), $title );
        $this->logger->log( $message, WC_Log_Levels::INFO );

        return [
            'success' => true,
            'message' => $message,
            'log'     => $this->format_manual_log( $log ),
        ];
    }

    protected function calculate_sale( $regular, $percent, $round ) {
        $value = (float) $regular * ( 100 - (float) $percent ) / 100;
        $value = format_round_price( $value, $round );
        if ( $value < 0 ) {
            $value = 0;
        }
        return $value;
    }
}

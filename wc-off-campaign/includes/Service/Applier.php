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

        @set_time_limit( 0 );
        if ( function_exists( 'wp_suspend_cache_addition' ) ) {
            wp_suspend_cache_addition( true );
        }

        foreach ( $product_ids as $product_id ) {
            if ( $this->apply_to_product( $product_id, $args['percent'], $args['mode'], $args['round'] ) ) {
                $updated++;
            }
        }

        if ( function_exists( 'wp_suspend_cache_addition' ) ) {
            wp_suspend_cache_addition( false );
        }

        $message = sprintf( esc_html__( '%1$s محصول با تخفیف %2$s٪ به‌روزرسانی شد.', 'wc-off-campaign' ), $updated, $args['percent'] );
        $this->logger->log( $message, WC_Log_Levels::INFO );

        return [ 'success' => true, 'updated' => $updated, 'message' => $message ];
    }

    public function assign_product( $product_id, $percent, $mode ) {
        $success = $this->apply_to_product( $product_id, $percent, $mode, (int) get_option( 'wc_off_round', 0 ) );

        if ( ! $success ) {
            return [ 'success' => false, 'message' => __( 'اعمال تخفیف ممکن نشد.', 'wc-off-campaign' ) ];
        }

        $log = get_option( 'wc_off_manual_log', [] );
        if ( ! is_array( $log ) ) {
            $log = [];
        }
        $log[] = [
            'product_id' => $product_id,
            'percent'    => $percent,
            'mode'       => $mode,
            'time'       => current_time( 'timestamp' ),
        ];
        $log = array_slice( $log, -10 );
        update_option( 'wc_off_manual_log', $log, 'no' );

        $message = sprintf( esc_html__( 'محصول #%1$s با تخفیف %2$s٪ به دستهٔ off افزوده شد.', 'wc-off-campaign' ), $product_id, $percent );
        $this->logger->log( $message, WC_Log_Levels::INFO );

        $display_log = array_map(
            function ( $entry ) {
                return [
                    'product_id' => isset( $entry['product_id'] ) ? absint( $entry['product_id'] ) : 0,
                    'percent'    => isset( $entry['percent'] ) ? absint( $entry['percent'] ) : 0,
                    'mode'       => isset( $entry['mode'] ) ? sanitize_text_field( $entry['mode'] ) : '',
                    'time'       => isset( $entry['time'] ) ? human_time_diff( $entry['time'], current_time( 'timestamp' ) ) : '',
                ];
            },
            $log
        );

        return [ 'success' => true, 'message' => $message, 'log' => $display_log ];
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

        foreach ( $product_ids as $product_id ) {
            if ( $this->remove_product_flags( $product_id, $args['percent'], $remove_sale ) ) {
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
        if ( $product->is_type( 'variable' ) ) {
            foreach ( $product->get_children() as $child_id ) {
                update_post_meta( $child_id, '_wcoff_percent', absint( $percent ) );
                update_post_meta( $child_id, '_wcoff_mode', 'conditional' );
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

    protected function calculate_sale( $regular, $percent, $round ) {
        $value = (float) $regular * ( 100 - (float) $percent ) / 100;
        $value = format_round_price( $value, $round );
        if ( $value < 0 ) {
            $value = 0;
        }
        return $value;
    }
}

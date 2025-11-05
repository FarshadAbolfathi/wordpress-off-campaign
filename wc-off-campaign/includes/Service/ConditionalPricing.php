<?php
namespace WCOFF\Service;

use WC_Product;
use WCOFF\Logger;

use function WCOFF\format_round_price;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ConditionalPricing {
    protected $logger;

    public function __construct( Logger $logger ) {
        $this->logger = $logger;
    }

    public function init() {
        add_action( 'init', [ $this, 'register_shortcode' ] );
        add_action( 'init', [ $this, 'register_query_var' ] );
        add_filter( 'query_vars', [ $this, 'add_query_var' ] );
        add_action( 'template_redirect', [ $this, 'detect_category_context' ] );
        add_filter( 'wp_robots', [ $this, 'add_noindex_to_off_category' ] );
        add_filter( 'woocommerce_product_categories_widget_args', [ $this, 'exclude_off_from_widget' ] );
        add_filter( 'woocommerce_product_get_sale_price', [ $this, 'filter_sale_price' ], 9999, 2 );
        add_filter( 'woocommerce_product_variation_get_sale_price', [ $this, 'filter_sale_price' ], 9999, 2 );
        add_filter( 'woocommerce_product_get_price', [ $this, 'filter_product_price' ], 9999, 2 );
        add_filter( 'woocommerce_product_variation_get_price', [ $this, 'filter_product_price' ], 9999, 2 );
        add_filter( 'woocommerce_get_price_html', [ $this, 'filter_price_html' ], 20, 2 );
        add_action( 'woocommerce_add_to_cart', [ $this, 'flag_cart_item' ], 10, 6 );
        add_action( 'woocommerce_before_calculate_totals', [ $this, 'apply_cart_discounts' ], 20 );
        add_action( 'woocommerce_before_add_to_cart_button', [ $this, 'output_context_field' ] );
    }

    public function register_shortcode() {
        add_shortcode( 'off_products', [ $this, 'render_shortcode' ] );
    }

    public function register_query_var() {
        add_rewrite_tag( '%wcoff_context%', '([0-1])' );
    }

    public function add_query_var( $vars ) {
        $vars[] = 'wcoff_context';
        return $vars;
    }

    public function add_noindex_to_off_category( $robots ) {
        // Only apply if noindex option is enabled
        $noindex_enabled = (int) get_option( 'wc_off_noindex', 1 );
        if ( ! $noindex_enabled ) {
            return $robots;
        }

        $slug = get_option( 'wc_off_category', 'off' );

        // Check if we're on the off category page
        if ( is_product_category( $slug ) ) {
            $robots['noindex']  = true;
            $robots['nofollow'] = true;
        }

        // Also apply to single products in off category
        if ( is_product() ) {
            global $post;
            if ( $post && has_term( $slug, 'product_cat', $post->ID ) ) {
                $robots['noindex']  = true;
                $robots['nofollow'] = true;
            }
        }

        return $robots;
    }

    public function exclude_off_from_widget( $args ) {
        $slug = get_option( 'wc_off_category', 'off' );
        $term = get_term_by( 'slug', $slug, 'product_cat' );

        if ( $term && ! is_wp_error( $term ) ) {
            if ( ! isset( $args['exclude'] ) ) {
                $args['exclude'] = [];
            }
            if ( is_string( $args['exclude'] ) ) {
                $args['exclude'] = array_filter( array_map( 'intval', explode( ',', $args['exclude'] ) ) );
            }
            if ( ! is_array( $args['exclude'] ) ) {
                $args['exclude'] = [];
            }
            $args['exclude'][] = $term->term_id;
        }

        return $args;
    }

    public function detect_category_context() {
        $slug = get_option( 'wc_off_category', 'off' );

        // If viewing off category archive
        if ( is_product_category( $slug ) ) {
            Context::push();
            set_query_var( 'wcoff_context', 1 );
            add_action( 'wp_footer', [ Context::class, 'pop' ], 1 );
            add_action( 'wp_footer', [ $this, 'teardown_category_context' ], 2 );
            add_filter( 'woocommerce_loop_add_to_cart_args', [ $this, 'append_context_field' ], 10, 2 );
            add_filter( 'woocommerce_loop_add_to_cart_link', [ $this, 'append_context_link' ], 10, 2 );
            add_filter( 'woocommerce_loop_product_link', [ $this, 'append_context_to_product_link' ], 10, 2 );
        }

        // If viewing single product that belongs to off category
        if ( is_product() ) {
            global $post;
            if ( $post && has_term( $slug, 'product_cat', $post->ID ) ) {
                Context::push();
                set_query_var( 'wcoff_context', 1 );
            }
        }
    }

    public function append_context_field( $args, $product ) {
        if ( ! Context::is_active() ) {
            return $args;
        }
        if ( ! isset( $args['attributes'] ) ) {
            $args['attributes'] = [];
        }
        $args['attributes']['data-wcoff-context'] = '1';
        return $args;
    }

    public function teardown_category_context() {
        remove_filter( 'woocommerce_loop_add_to_cart_args', [ $this, 'append_context_field' ], 10 );
        remove_filter( 'woocommerce_loop_add_to_cart_link', [ $this, 'append_context_link' ], 10 );
        remove_filter( 'woocommerce_loop_product_link', [ $this, 'append_context_to_product_link' ], 10 );
    }

    public function append_context_to_product_link( $link, $product ) {
        if ( ! Context::is_active() ) {
            return $link;
        }

        return add_query_arg( 'wcoff_context', '1', $link );
    }

    public function append_context_link( $link, $product ) {
        if ( ! Context::is_active() ) {
            return $link;
        }

        return preg_replace_callback(
            '/href="([^"]+)"/i',
            function ( $matches ) {
                $url = add_query_arg( 'wcoff_context', '1', $matches[1] );
                return 'href="' . esc_url( $url ) . '"';
            },
            $link
        );
    }

    public function output_context_field() {
        if ( Context::is_active() || ! empty( $_REQUEST['wcoff_context'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
            echo '<input type="hidden" name="wcoff_context" value="1" />';
        }
    }

    public function render_shortcode( $atts ) {
        $atts = shortcode_atts(
            [
                'limit'   => 48,
                'columns' => 4,
                'orderby' => 'date',
                'order'   => 'DESC',
            ],
            $atts,
            'off_products'
        );

        $slug = get_option( 'wc_off_category', 'off' );

        Context::push();
        set_query_var( 'wcoff_context', 1 );

        $args = [
            'post_type'      => 'product',
            'post_status'    => 'publish',
            'posts_per_page' => absint( $atts['limit'] ),
            'orderby'        => sanitize_key( $atts['orderby'] ),
            'order'          => 'ASC' === strtoupper( $atts['order'] ) ? 'ASC' : 'DESC',
            'tax_query'      => [
                [
                    'taxonomy' => 'product_cat',
                    'field'    => 'slug',
                    'terms'    => $slug,
                ],
            ],
        ];

        $query = new \WP_Query( $args );

        add_filter( 'woocommerce_loop_add_to_cart_args', [ $this, 'append_context_field' ], 10, 2 );
        add_filter( 'woocommerce_loop_add_to_cart_link', [ $this, 'append_context_link' ], 10, 2 );
        add_filter( 'woocommerce_loop_product_link', [ $this, 'append_context_to_product_link' ], 10, 2 );

        wp_enqueue_style(
            'wcoff-frontend',
            WCOFF_PLUGIN_URL . 'assets/frontend.css',
            [],
            file_exists( WCOFF_PLUGIN_PATH . 'assets/frontend.css' ) ? filemtime( WCOFF_PLUGIN_PATH . 'assets/frontend.css' ) : false
        );

        ob_start();

        echo '<div class="wcoff-shortcode">';

        if ( $query->have_posts() ) {
            woocommerce_product_loop_start();

            while ( $query->have_posts() ) {
                $query->the_post();
                wc_get_template_part( 'content', 'product' );
            }

            woocommerce_product_loop_end();
        } else {
            wc_no_products_found();
        }

        echo '</div>';

        wp_reset_postdata();

        Context::pop();
        remove_filter( 'woocommerce_loop_add_to_cart_args', [ $this, 'append_context_field' ], 10 );
        remove_filter( 'woocommerce_loop_add_to_cart_link', [ $this, 'append_context_link' ], 10 );
        remove_filter( 'woocommerce_loop_product_link', [ $this, 'append_context_to_product_link' ], 10 );

        return ob_get_clean();
    }

    protected function get_product_percent( WC_Product $product ) {
        $percent = get_post_meta( $product->get_id(), '_wcoff_percent', true );
        if ( '' === $percent ) {
            $percent = get_post_meta( $product->get_parent_id(), '_wcoff_percent', true );
        }

        return $percent ? (int) $percent : 0;
    }

    protected function is_conditional_product( WC_Product $product ) {
        $mode = get_post_meta( $product->get_id(), '_wcoff_mode', true );
        if ( empty( $mode ) && $product->get_parent_id() ) {
            $mode = get_post_meta( $product->get_parent_id(), '_wcoff_mode', true );
        }

        if ( 'conditional' === $mode ) {
            return true;
        }

        return 'conditional' === get_option( 'wc_off_mode', 'sale' );
    }

    public function filter_sale_price( $price, WC_Product $product ) {
        if ( ! $this->is_conditional_product( $product ) ) {
            return $price;
        }

        $percent = $this->get_product_percent( $product );
        if ( ! $percent ) {
            return $price;
        }

        $regular = $product->get_regular_price();
        if ( '' === $regular ) {
            $regular = $product->get_price();
        }
        if ( '' === $regular ) {
            return $price;
        }

        return $this->calculate_discount( $regular, $percent );
    }

    public function filter_product_price( $price, WC_Product $product ) {
        if ( ! $this->is_conditional_product( $product ) ) {
            return $price;
        }

        $percent = $this->get_product_percent( $product );
        if ( ! $percent ) {
            return $price;
        }

        $regular = $product->get_regular_price();
        if ( '' === $regular ) {
            $regular = $price;
        }

        return $this->calculate_discount( $regular, $percent );
    }

    public function filter_price_html( $price_html, WC_Product $product ) {
        if ( ! $this->is_conditional_product( $product ) ) {
            return $price_html;
        }

        $percent = $this->get_product_percent( $product );
        if ( ! $percent ) {
            return $price_html;
        }

        if ( $product->is_type( 'variable' ) ) {
            $min = $product->get_variation_regular_price( 'min', true );
            $max = $product->get_variation_regular_price( 'max', true );
            if ( '' === $min ) {
                return $price_html;
            }
            $min_sale = $this->calculate_discount( $min, $percent );
            $max_sale = $this->calculate_discount( $max, $percent );
            $sale_html = wc_price( $min_sale );
            if ( $min_sale !== $max_sale ) {
                $sale_html .= ' - ' . wc_price( $max_sale );
            }
            return wc_format_sale_price( wc_price( $min ), $sale_html );
        }

        $regular = $product->get_regular_price();
        if ( '' === $regular ) {
            $regular = $product->get_price();
        }

        $sale = $this->calculate_discount( $regular, $percent );

        return wc_format_sale_price( wc_price( $regular ), wc_price( $sale ) );
    }

    public function flag_cart_item( $cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data ) {
        $product = wc_get_product( $variation_id ? $variation_id : $product_id );
        if ( ! $product ) {
            return;
        }

        $percent = $this->get_product_percent( $product );
        if ( ! $percent || ! $this->is_conditional_product( $product ) ) {
            return;
        }

        if ( ! WC()->cart ) {
            return;
        }

        if ( isset( WC()->cart->cart_contents[ $cart_item_key ] ) ) {
            WC()->cart->cart_contents[ $cart_item_key ]['wcoff_applied'] = true;
            WC()->cart->cart_contents[ $cart_item_key ]['wcoff_percent'] = $percent;
            $original = $product->get_regular_price();
            if ( '' === $original ) {
                $original = $product->get_price();
            }
            if ( '' !== $original ) {
                WC()->cart->cart_contents[ $cart_item_key ]['wcoff_original_price'] = $original;
            }
        }
    }

    public function apply_cart_discounts( $cart ) {
        if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
            return;
        }

        if ( ! $cart ) {
            return;
        }

        foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
            $product = $cart_item['data'];
            if ( ! $product instanceof WC_Product ) {
                continue;
            }

            if ( ! $this->is_conditional_product( $product ) ) {
                continue;
            }

            $percent = ! empty( $cart_item['wcoff_percent'] ) ? (int) $cart_item['wcoff_percent'] : $this->get_product_percent( $product );
            if ( ! $percent ) {
                continue;
            }

            $regular = isset( $cart_item['wcoff_original_price'] ) ? $cart_item['wcoff_original_price'] : $product->get_regular_price();
            if ( '' === $regular ) {
                $regular = $product->get_price();
            }
            if ( '' === $regular ) {
                $regular = get_post_meta( $product->get_id(), '_wcoff_prev_regular', true );
            }
            if ( '' === $regular ) {
                continue;
            }

            $price = $this->calculate_discount( $regular, $percent );
            $product->set_price( $price );
            if ( method_exists( $product, 'set_sale_price' ) ) {
                $product->set_sale_price( $price );
            }

            $cart->cart_contents[ $cart_item_key ]['wcoff_applied']        = true;
            $cart->cart_contents[ $cart_item_key ]['wcoff_percent']        = $percent;
            $cart->cart_contents[ $cart_item_key ]['wcoff_original_price'] = $regular;
        }
    }

    protected function calculate_discount( $regular, $percent ) {
        $round = (int) get_option( 'wc_off_round', 0 );
        $value = (float) $regular * ( 100 - (float) $percent ) / 100;
        $value = format_round_price( $value, $round );
        if ( $value < 0 ) {
            $value = 0;
        }
        return $value;
    }
}

class Context {
    protected static $stack = 0;

    public static function push() {
        self::$stack++;
    }

    public static function pop() {
        if ( self::$stack > 0 ) {
            self::$stack--;
        }
    }

    public static function is_active() {
        if ( self::$stack > 0 ) {
            return true;
        }

        if ( intval( get_query_var( 'wcoff_context' ) ) === 1 ) {
            return true;
        }

        return false;
    }
}

if ( ! class_exists( 'WCOFF_Context' ) ) {
    class_alias( __NAMESPACE__ . '\Context', 'WCOFF_Context' );
}

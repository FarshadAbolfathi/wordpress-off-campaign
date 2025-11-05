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
        $batch    = max( 1, (int) $args['batch'] );
        $percent  = (int) $args['percent'];
        $round    = (int) $args['round'];
        $min      = '' === $args['min_regular'] ? null : (float) $args['min_regular'];
        $mode     = $args['mode'];
        $exclude  = isset( $args['exclude_ids'] ) ? array_map( 'absint', (array) $args['exclude_ids'] ) : [];

        $exclude_lookup = array_fill_keys( $exclude, true );
        $query_args     = $this->get_base_query_args( $batch );

        $items         = [];
        $matched       = 0;
        $page          = 1;
        $max_pages     = null;
        $total_found   = 0;
        $scanned_total = 0;
        $seen_ids      = [];

        do {
            $query_args['paged'] = $page;
            $query               = new \WP_Query( $query_args );

            if ( 0 === $query->post_count ) {
                break;
            }

            if ( null === $max_pages ) {
                $max_pages   = (int) $query->max_num_pages;
                $max_pages   = $max_pages > 0 ? $max_pages : 1;
                $total_found = (int) $query->found_posts;
            }

            $scanned_total += $query->post_count;

            foreach ( $query->posts as $product_id ) {
                $product = wc_get_product( $product_id );
                if ( ! $product ) {
                    continue;
                }

                $display_product = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
                if ( ! $display_product ) {
                    continue;
                }

                $display_id = $display_product->get_id();

                if ( isset( $exclude_lookup[ $display_id ] ) ) {
                    continue;
                }

                if ( isset( $seen_ids[ $display_id ] ) ) {
                    continue;
                }

                if ( $product->is_type( 'variation' ) ) {
                    $variation_regular = $this->get_regular_price_float( $product );
                    if ( null === $variation_regular || $variation_regular <= 0 ) {
                        continue;
                    }
                }

                $match = $this->match_product( $product, $keywords, $scope );
                if ( ! $match && $display_id !== $product->get_id() ) {
                    $match = $this->match_product( $display_product, $keywords, $scope );
                }
                if ( ! $match ) {
                    continue;
                }

                $regular_check = $this->get_regular_price_float( $display_product );
                if ( null === $regular_check || $regular_check <= 0 ) {
                    continue;
                }

                if ( null !== $min && $regular_check < $min ) {
                    continue;
                }

                $seen_ids[ $display_id ] = true;
                $matched++;

                $regular_price = $this->get_regular_price_display( $display_product );
                $sale_price    = $this->calculate_sale_preview( $display_product, $percent, $round, $mode );
                $categories    = wc_get_product_category_list( $display_id, ', ' );
                if ( is_wp_error( $categories ) ) {
                    $categories = '';
                }

                $items[] = [
                    'id'         => $display_id,
                    'title'      => $this->highlight_match( $display_product->get_name(), $match['keyword'] ),
                    'type'       => $display_product->get_type(),
                    'categories' => wp_strip_all_tags( $categories ),
                    'regular'    => wp_strip_all_tags( $regular_price ),
                    'sale'       => wp_strip_all_tags( $sale_price ),
                    'match'      => sprintf( '%1$s – %2$s', $match['field'], $match['keyword'] ),
                ];
            }

            $page++;
        } while ( $page <= $max_pages );

        if ( 0 === $total_found ) {
            $total_found = $scanned_total;
        }

        return [
            'items'         => $items,
            'matched'       => $matched,
            'scanned'       => $total_found,
            'page'          => 1,
            'hasMore'       => false,
            'excludedCount' => count( $exclude ),
        ];
    }

    protected function get_base_query_args( $batch ) {
        $limit = (int) $batch;
        if ( $limit < 1 ) {
            $limit = 1;
        }

        return [
            'post_type'           => [ 'product', 'product_variation' ],
            'fields'              => 'ids',
            'post_status'         => 'publish',
            'posts_per_page'      => $limit,
            'orderby'             => 'ID',
            'order'               => 'DESC',
            'ignore_sticky_posts' => true,
            'no_found_rows'       => false,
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
            return __( 'تخفیف در کارت محصولات نمایش داده می‌شود', 'wc-off-campaign' );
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
        $batch    = max( 1, isset( $args['batch'] ) ? (int) $args['batch'] : 300 );
        $exclude  = isset( $args['exclude_ids'] ) ? array_map( 'absint', (array) $args['exclude_ids'] ) : [];

        $exclude_lookup = array_fill_keys( $exclude, true );
        $query_args     = $this->get_base_query_args( $batch );

        $ids       = [];
        $page      = 1;
        $max_pages = null;

        do {
            $query_args['paged'] = $page;
            $query               = new \WP_Query( $query_args );

            if ( 0 === $query->post_count ) {
                break;
            }

            if ( null === $max_pages ) {
                $max_pages = (int) $query->max_num_pages;
                $max_pages = $max_pages > 0 ? $max_pages : 1;
            }

            foreach ( $query->posts as $product_id ) {
                $product = wc_get_product( $product_id );
                if ( ! $product ) {
                    continue;
                }

                $display_product = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
                if ( ! $display_product ) {
                    continue;
                }

                $display_id = $display_product->get_id();

                if ( isset( $exclude_lookup[ $display_id ] ) ) {
                    continue;
                }

                if ( isset( $ids[ $display_id ] ) ) {
                    continue;
                }

                if ( $product->is_type( 'variation' ) ) {
                    $variation_regular = $this->get_regular_price_float( $product );
                    if ( null === $variation_regular || $variation_regular <= 0 ) {
                        continue;
                    }
                }

                $match = $this->match_product( $product, $keywords, $scope );
                if ( ! $match && $display_id !== $product->get_id() ) {
                    $match = $this->match_product( $display_product, $keywords, $scope );
                }
                if ( ! $match ) {
                    continue;
                }

                $regular_check = $this->get_regular_price_float( $display_product );
                if ( null === $regular_check || $regular_check <= 0 ) {
                    continue;
                }

                if ( null !== $min && $regular_check < $min ) {
                    continue;
                }

                $ids[ $display_id ] = true;
            }

            $page++;
        } while ( $page <= $max_pages );

        return array_map( 'absint', array_keys( $ids ) );
    }
}

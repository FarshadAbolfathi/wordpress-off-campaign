<?php
namespace WCOFF\Admin;

use WCOFF\Logger;
use WCOFF\Service\Applier;
use WCOFF\Service\ConditionalPricing;
use WCOFF\Service\Scanner;

use function WCOFF\get_option_defaults;
use function WCOFF\get_option_value;
use function WCOFF\get_rounding_choices;
use function WCOFF\format_round_price;
use function human_time_diff;
use function wc_get_product;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Page {
    protected $scanner;
    protected $applier;
    protected $conditional;
    protected $logger;
    protected $page_hook = '';
    protected $preview_results = [];
    protected $notices = [];
    protected $excluded_ids = [];
    protected $overrides = [];

    public function __construct( Scanner $scanner, Applier $applier, ConditionalPricing $conditional, Logger $logger ) {
        $this->scanner     = $scanner;
        $this->applier     = $applier;
        $this->conditional = $conditional;
        $this->logger      = $logger;
        $this->applier->set_scanner( $this->scanner );
    }

    public function hooks() {
        add_action( 'admin_menu', [ $this, 'register_menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'admin_init', [ $this, 'handle_post' ] );
        add_action( 'admin_notices', [ $this, 'render_notices' ] );
        add_action( 'wp_ajax_wcoff_search_products', [ $this, 'ajax_search_products' ] );
        add_action( 'wp_ajax_wcoff_assign_product', [ $this, 'ajax_assign_product' ] );
        add_action( 'wp_ajax_wcoff_remove_manual_product', [ $this, 'ajax_remove_manual_product' ] );
    }

    public function register_menu() {
        $this->page_hook = add_submenu_page(
            'woocommerce',
            __( 'کمپین OFF', 'wc-off-campaign' ),
            __( 'کمپین OFF', 'wc-off-campaign' ),
            'manage_woocommerce',
            'wc-off-campaign',
            [ $this, 'render_page' ]
        );
    }

    public function enqueue_assets( $hook ) {
        if ( $hook !== $this->page_hook ) {
            return;
        }

        wp_enqueue_style(
            'wcoff-admin',
            WCOFF_PLUGIN_URL . 'assets/admin.css',
            [],
            filemtime( WCOFF_PLUGIN_PATH . 'assets/admin.css' )
        );
        wp_enqueue_script( 'selectWoo' );
        wp_enqueue_style( 'select2' );
        wp_enqueue_script(
            'wcoff-admin',
            WCOFF_PLUGIN_URL . 'assets/admin.js',
            [ 'jquery', 'selectWoo' ],
            filemtime( WCOFF_PLUGIN_PATH . 'assets/admin.js' ),
            true
        );

        $history_data = $this->applier->get_manual_log_for_display();

        wp_localize_script(
            'wcoff-admin',
            'wcoffAdmin',
            [
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => wp_create_nonce( 'wcoff_admin_nonce' ),
                'i18n'    => [
                    'noResults' => __( 'محصولی یافت نشد.', 'wc-off-campaign' ),
                    'searching' => __( 'در حال جستجو...', 'wc-off-campaign' ),
                ],
                'mode'        => get_option_value( 'wc_off_mode' ),
                'history'     => $history_data,
                'i18nInput'   => __( 'لطفاً حداقل دو حرف وارد کنید.', 'wc-off-campaign' ),
                'i18nSelect'  => __( 'ابتدا یک محصول را انتخاب کنید.', 'wc-off-campaign' ),
                'i18nPercent' => __( 'درصد تخفیف معتبر نیست.', 'wc-off-campaign' ),
                'i18nError'   => __( 'خطایی رخ داد. دوباره تلاش کنید.', 'wc-off-campaign' ),
                'i18nRemove'           => __( 'حذف', 'wc-off-campaign' ),
                'i18nRemoveConfirm'      => __( 'این محصول از کمپین OFF و فهرست دستی حذف شود؟', 'wc-off-campaign' ),
                'i18nRemoveSuccess'      => __( 'محصول از کمپین حذف شد.', 'wc-off-campaign' ),
                'processingMessages'     => [
                    'preview' => __( 'در حال آماده‌سازی پیش‌نمایش، لطفاً صبر کنید...', 'wc-off-campaign' ),
                    'remove'  => __( 'در حال به‌روزرسانی لیست پیش‌نمایش...', 'wc-off-campaign' ),
                    'apply'   => __( 'در حال اعمال کمپین، لطفاً صبر کنید...', 'wc-off-campaign' ),
                    'detach'  => __( 'در حال حذف محصولات از off، لطفاً صبر کنید...', 'wc-off-campaign' ),
                ],
            ]
        );
    }

    protected function sanitize_form_data() {
        $defaults = get_option_defaults();

        $keywords = isset( $_POST['wc_off_keywords'] ) ? sanitize_text_field( wp_unslash( $_POST['wc_off_keywords'] ) ) : $defaults['wc_off_keywords'];
        $percent  = isset( $_POST['wc_off_percent'] ) ? max( 1, min( 90, absint( $_POST['wc_off_percent'] ) ) ) : (int) $defaults['wc_off_percent'];
        $category = isset( $_POST['wc_off_category'] ) ? sanitize_title( wp_unslash( $_POST['wc_off_category'] ) ) : $defaults['wc_off_category'];
        $mode     = isset( $_POST['wc_off_mode'] ) && in_array( $_POST['wc_off_mode'], [ 'sale', 'conditional' ], true ) ? sanitize_text_field( wp_unslash( $_POST['wc_off_mode'] ) ) : $defaults['wc_off_mode'];
        $round    = isset( $_POST['wc_off_round'] ) ? (int) sanitize_text_field( wp_unslash( $_POST['wc_off_round'] ) ) : (int) $defaults['wc_off_round'];
        $batch    = isset( $_POST['wc_off_batch'] ) ? max( 50, min( 1000, absint( $_POST['wc_off_batch'] ) ) ) : (int) $defaults['wc_off_batch'];
        $min      = isset( $_POST['wc_off_min_regular'] ) ? wc_format_decimal( wp_unslash( $_POST['wc_off_min_regular'] ) ) : $defaults['wc_off_min_regular'];
        $noindex  = isset( $_POST['wc_off_noindex'] ) ? 1 : 0;
        $exclude  = isset( $_POST['wc_off_exclude'] ) ? array_map( 'absint', (array) $_POST['wc_off_exclude'] ) : [];
        $exclude  = array_values( array_filter( array_unique( $exclude ) ) );
        $override_raw = isset( $_POST['wc_off_override'] ) ? (array) wp_unslash( $_POST['wc_off_override'] ) : [];
        $overrides    = [];
        foreach ( $override_raw as $product_id => $value ) {
            $product_id = absint( $product_id );
            $value      = absint( $value );
            if ( $product_id && $value >= 1 && $value <= 90 ) {
                if ( $value === $percent ) {
                    continue;
                }
                $overrides[ $product_id ] = $value;
            }
        }

        $scope = isset( $_POST['wc_off_scope'] ) ? array_map( 'sanitize_key', (array) $_POST['wc_off_scope'] ) : (array) $defaults['wc_off_search_scope'];
        $scope = array_values( array_intersect( [ 'title', 'short', 'desc', 'sku' ], $scope ) );
        if ( empty( $scope ) ) {
            $scope = [ 'title', 'short', 'desc', 'sku' ];
        }

        $data = [
            'keywords'    => $keywords,
            'percent'     => $percent,
            'category'    => $category,
            'mode'        => $mode,
            'round'       => $round,
            'batch'       => $batch,
            'min_regular' => '' === $min ? '' : (float) $min,
            'scope'       => $scope,
            'exclude_ids' => $exclude,
            'overrides'   => $overrides,
        ];

        update_option( 'wc_off_keywords', $keywords, 'no' );
        update_option( 'wc_off_percent', $percent, 'no' );
        update_option( 'wc_off_category', $category, 'no' );
        update_option( 'wc_off_mode', $mode, 'no' );
        update_option( 'wc_off_search_scope', $scope, 'no' );
        update_option( 'wc_off_round', $round, 'no' );
        update_option( 'wc_off_min_regular', $data['min_regular'], 'no' );
        update_option( 'wc_off_batch', $batch, 'no' );
        update_option( 'wc_off_noindex', $noindex, 'no' );

        return $data;
    }

    public function handle_post() {
        if ( ! isset( $_POST['wcoff_action'] ) ) {
            $this->maybe_load_preview_from_query();
            return;
        }

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }

        check_admin_referer( 'wcoff_action', 'wcoff_nonce' );

        $action             = sanitize_key( wp_unslash( $_POST['wcoff_action'] ) );
        $data               = $this->sanitize_form_data();
        $remove_ids         = isset( $_POST['wcoff_remove_ids'] ) ? array_map( 'absint', (array) $_POST['wcoff_remove_ids'] ) : [];
        $this->excluded_ids = $data['exclude_ids'];
        $this->overrides    = $data['overrides'];

        switch ( $action ) {
            case 'remove_preview':
                if ( ! empty( $remove_ids ) ) {
                    $new_ids = array_diff( $remove_ids, $this->excluded_ids );
                    if ( ! empty( $new_ids ) ) {
                        $this->excluded_ids = array_values( array_unique( array_merge( $this->excluded_ids, $new_ids ) ) );
                        $this->filter_preview_items();
                        $this->notices[]     = [
                            'type'    => 'info',
                            'message' => sprintf(
                                esc_html__( '%s محصول از پیش‌نمایش حذف شد.', 'wc-off-campaign' ),
                                esc_html( number_format_i18n( count( $new_ids ) ) )
                            ),
                        ];
                    } else {
                        $this->notices[] = [
                            'type'    => 'info',
                            'message' => esc_html__( 'محصولات انتخاب‌شده پیش‌تر حذف شده‌اند.', 'wc-off-campaign' ),
                        ];
                    }
                } else {
                    $this->notices[] = [
                        'type'    => 'warning',
                        'message' => esc_html__( 'محصولی برای حذف انتخاب نشده است.', 'wc-off-campaign' ),
                    ];
                }
                // Fall through to refresh preview with updated exclusions.
            case 'preview':
                $data['exclude_ids'] = $this->excluded_ids;
                $data['overrides']   = $this->overrides;
                $this->run_preview( $data );
                $this->notices[]       = [
                    'type'    => 'info',
                    'message' => sprintf(
                        esc_html__( '%1$s محصول بررسی شد، %2$s آیتم مطابق کمپین یافت شد.', 'wc-off-campaign' ),
                        esc_html( $this->preview_results['scanned'] ),
                        esc_html( $this->preview_results['matched'] )
                    ),
                ];
                break;
            case 'apply':
                $result = $this->applier->apply_campaign( $data );
                $this->redirect_with_notice( 'success', $result['message'] );
                break;
            case 'detach':
                $remove_sale = isset( $_POST['wcoff_remove_sale'] ) ? (bool) absint( $_POST['wcoff_remove_sale'] ) : false;
                $result      = $this->applier->remove_from_off( $data, $remove_sale );
                $this->redirect_with_notice( 'success', $result['message'] );
                break;
            default:
                break;
        }
    }

    protected function maybe_load_preview_from_query() {
        if ( isset( $_GET['wcoff_preview'] ) && '1' === $_GET['wcoff_preview'] ) { // phpcs:ignore WordPress.Security.NonceVerification
            $data = [
                'keywords'    => get_option_value( 'wc_off_keywords' ),
                'percent'     => (int) get_option_value( 'wc_off_percent' ),
                'category'    => sanitize_title( get_option_value( 'wc_off_category' ) ),
                'mode'        => in_array( get_option_value( 'wc_off_mode' ), [ 'sale', 'conditional' ], true ) ? get_option_value( 'wc_off_mode' ) : 'sale',
                'round'       => (int) get_option_value( 'wc_off_round' ),
                'batch'       => (int) get_option_value( 'wc_off_batch' ),
                'min_regular' => get_option_value( 'wc_off_min_regular' ),
                'scope'       => (array) get_option_value( 'wc_off_search_scope' ),
                'exclude_ids' => [],
                'overrides'   => [],
            ];

            $this->excluded_ids   = [];
            $this->overrides      = [];
            $this->run_preview( $data );
        }
    }

    protected function redirect_with_notice( $type, $message ) {
        $url = add_query_arg(
            [
                'page'          => 'wc-off-campaign',
                'wcoff_notice'  => $type,
                'wcoff_message' => rawurlencode( wp_kses_post( $message ) ),
            ],
            admin_url( 'admin.php' )
        );

        wp_safe_redirect( $url );
        exit;
    }

    public function render_notices() {
        if ( isset( $_GET['page'] ) && 'wc-off-campaign' === $_GET['page'] && isset( $_GET['wcoff_notice'], $_GET['wcoff_message'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
            $type    = sanitize_key( wp_unslash( $_GET['wcoff_notice'] ) );
            $message = wp_kses_post( wp_unslash( $_GET['wcoff_message'] ) );
            printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), $message );
        }

        foreach ( $this->notices as $notice ) {
            printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $notice['type'] ), wp_kses_post( $notice['message'] ) );
        }
    }

    public function render_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'شما اجازهٔ دسترسی ندارید.', 'wc-off-campaign' ) );
        }

        $keywords = get_option_value( 'wc_off_keywords' );
        $percent  = (int) get_option_value( 'wc_off_percent' );
        $category = get_option_value( 'wc_off_category' );
        $mode     = get_option_value( 'wc_off_mode' );
        $scope    = (array) get_option_value( 'wc_off_search_scope' );
        $round    = (int) get_option_value( 'wc_off_round' );
        $min      = get_option_value( 'wc_off_min_regular' );
        $batch    = (int) get_option_value( 'wc_off_batch' );
        $noindex  = (int) get_option_value( 'wc_off_noindex' );

        $rounding_options = get_rounding_choices();
        ?>
        <div class="wrap wcoff-admin">
            <h1><?php esc_html_e( 'مدیریت کمپین OFF', 'wc-off-campaign' ); ?></h1>
            <form method="post" action="">
                <?php wp_nonce_field( 'wcoff_action', 'wcoff_nonce' ); ?>
                <?php foreach ( $this->excluded_ids as $excluded_id ) : ?>
                    <input type="hidden" name="wc_off_exclude[]" value="<?php echo esc_attr( $excluded_id ); ?>" />
                <?php endforeach; ?>
                <table class="form-table">
                    <tbody>
                        <tr>
                            <th scope="row"><label for="wc_off_keywords"><?php esc_html_e( 'عبارات کلیدی', 'wc-off-campaign' ); ?></label></th>
                            <td>
                                <input type="text" class="regular-text" name="wc_off_keywords" id="wc_off_keywords" value="<?php echo esc_attr( $keywords ); ?>" />
                                <p class="description"><?php esc_html_e( 'کلمات را با کاما جدا کنید.', 'wc-off-campaign' ); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wc_off_percent"><?php esc_html_e( 'درصد تخفیف', 'wc-off-campaign' ); ?></label></th>
                            <td>
                                <input type="number" min="1" max="90" name="wc_off_percent" id="wc_off_percent" value="<?php echo esc_attr( $percent ); ?>" />
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wc_off_category"><?php esc_html_e( 'نام و اسلاگ دسته بندی', 'wc-off-campaign' ); ?></label></th>
                            <td>
                                <input type="text" name="wc_off_category" id="wc_off_category" value="<?php echo esc_attr( $category ); ?>" />
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e( 'حالت اعمال', 'wc-off-campaign' ); ?></th>
                            <td>
                                <label><input type="radio" name="wc_off_mode" value="sale" <?php checked( $mode, 'sale' ); ?> /> <?php esc_html_e( 'قیمت فروش ویژه (sale)', 'wc-off-campaign' ); ?></label><br />
                                <label><input type="radio" name="wc_off_mode" value="conditional" <?php checked( $mode, 'conditional' ); ?> /> <?php esc_html_e( 'تخفیف شرطی', 'wc-off-campaign' ); ?></label>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e( 'دامنهٔ جست‌وجو', 'wc-off-campaign' ); ?></th>
                            <td class="wcoff-scope">
                                <?php
                                $scopes = [
                                    'title' => __( 'عنوان', 'wc-off-campaign' ),
                                    'short' => __( 'خلاصه', 'wc-off-campaign' ),
                                    'desc'  => __( 'توضیح', 'wc-off-campaign' ),
                                    'sku'   => __( 'SKU', 'wc-off-campaign' ),
                                ];
                                foreach ( $scopes as $key => $label ) {
                                    ?>
                                    <label><input type="checkbox" name="wc_off_scope[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $scope, true ), true ); ?> /> <?php echo esc_html( $label ); ?></label><br />
                                    <?php
                                }
                                ?>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wc_off_min_regular"><?php esc_html_e( 'حداقل قیمت عادی', 'wc-off-campaign' ); ?></label></th>
                            <td>
                                <input type="number" min="0" step="0.01" name="wc_off_min_regular" id="wc_off_min_regular" value="<?php echo esc_attr( $min ); ?>" />
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wc_off_round"><?php esc_html_e( 'گرد کردن قیمت', 'wc-off-campaign' ); ?></label></th>
                            <td>
                                <select name="wc_off_round" id="wc_off_round">
                                    <?php foreach ( $rounding_options as $value => $label ) : ?>
                                        <option value="<?php echo esc_attr( $value ); ?>" <?php selected( $round, $value ); ?>><?php echo esc_html( $label ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wc_off_batch"><?php esc_html_e( 'اندازهٔ دستهٔ پردازش', 'wc-off-campaign' ); ?></label></th>
                            <td>
                                <input type="number" min="50" max="1000" name="wc_off_batch" id="wc_off_batch" value="<?php echo esc_attr( $batch ); ?>" />
                                <p class="description">
                                    <?php esc_html_e( 'تعداد محصولاتی که در هر دور پردازش می‌شوند.مثلا برای فروشگاه ما که حدود 5500 داره اگه روی 200 ست بشه. به ازای هر 1000 محصول 5 دور اجرا میشه - اگر خطای تایم اوت مشاهده کردید این عدد کمتر کنید مثلا 150' ); ?><br />
                                    
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e( 'سئو (SEO)', 'wc-off-campaign' ); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="wc_off_noindex" value="1" <?php checked( $noindex, 1 ); ?> />
                                    <?php esc_html_e( 'جلوگیری از ایندکس شدن دسته off در موتورهای جستجو (noindex, nofollow)', 'wc-off-campaign' ); ?>
                                </label>
                            
                            </td>
                        </tr>
                    </tbody>
                </table>
                <div class="wcoff-actions-bar">
                    <span class="wcoff-counter">
                        <?php
                        if ( ! empty( $this->preview_results ) ) {
                            printf(
                                esc_html__( 'یافته‌ها: %1$s از %2$s بررسی شده', 'wc-off-campaign' ),
                                esc_html( $this->preview_results['matched'] ),
                                esc_html( $this->preview_results['scanned'] )
                            );
                            if ( ! empty( $this->excluded_ids ) ) {
                                echo '<br />';
                                printf(
                                    esc_html__( 'حذف‌شده از پیش‌نمایش: %s آیتم', 'wc-off-campaign' ),
                                    esc_html( number_format_i18n( count( $this->excluded_ids ) ) )
                                );
                            }
                        }
                        ?>
                    </span>
                    <div class="wcoff-processing" aria-live="polite" hidden></div>
                    <div class="wcoff-buttons">
                        <button type="submit" class="button wcoff-action-button" data-wcoff-loading="preview" name="wcoff_action" value="preview"><?php esc_html_e( 'پیش‌نمایش', 'wc-off-campaign' ); ?></button>
                        <button type="submit" class="button button-primary wcoff-action-button" data-wcoff-loading="apply" name="wcoff_action" value="apply"><?php esc_html_e( 'اعمال', 'wc-off-campaign' ); ?></button>
                        <button type="submit" class="button wcoff-action-button" data-wcoff-loading="detach" name="wcoff_action" value="detach"><?php esc_html_e( 'حذف از off', 'wc-off-campaign' ); ?></button>
                        <label class="wcoff-remove-sale"><input type="checkbox" name="wcoff_remove_sale" value="1" /> <?php esc_html_e( 'حذف قیمت sale هنگام حذف', 'wc-off-campaign' ); ?></label>
                    </div>
                </div>

                <div class="wcoff-manual">
                    <h2><?php esc_html_e( 'جست‌وجوی دستی محصول', 'wc-off-campaign' ); ?></h2>
                    <select id="wcoff-manual-search" style="width:100%"></select>
                    <div class="wcoff-manual-controls">
                        <label>
                            <?php esc_html_e( 'درصد تخفیف اختصاصی', 'wc-off-campaign' ); ?>
                            <input type="number" min="1" max="90" id="wcoff-manual-percent" value="<?php echo esc_attr( $percent ); ?>" />
                        </label>
                        <button class="button button-primary" id="wcoff-manual-apply" data-mode="<?php echo esc_attr( $mode ); ?>"><?php esc_html_e( 'افزودن به off', 'wc-off-campaign' ); ?></button>
                    </div>
                    <div id="wcoff-manual-log"></div>
                    <?php $this->render_manual_history(); ?>
                </div>

                <?php $this->render_preview_table(); ?>
            </form>
        </div>
        <?php
    }

    protected function render_manual_history() {
        $history = $this->applier->get_manual_log_for_display();
        if ( empty( $history ) ) {
            return;
        }

        echo '<ul class="wcoff-manual-history wcoff-manual-history--fallback">';
        foreach ( array_reverse( $history ) as $entry ) {
            $title   = isset( $entry['title'] ) ? $entry['title'] : '';
            $percent = isset( $entry['percent'] ) ? absint( $entry['percent'] ) : 0;
            $mode    = isset( $entry['mode'] ) ? sanitize_text_field( $entry['mode'] ) : '';
            $time    = isset( $entry['timeAgo'] ) ? $entry['timeAgo'] : '';
            printf(
                '<li><span class="wcoff-history-title">%1$s</span> <span class="wcoff-history-meta">%2$s%% (%3$s)</span> <span class="wcoff-history-time">%4$s</span></li>',
                esc_html( $title ),
                esc_html( $percent ),
                esc_html( $mode ),
                esc_html( $time )
            );
        }
        echo '</ul>';
    }

    protected function render_preview_table() {
        if ( empty( $this->preview_results ) ) {
            return;
        }
        if ( empty( $this->preview_results['items'] ) ) {
            $message = esc_html__( 'نتیجه‌ای برای نمایش وجود ندارد.', 'wc-off-campaign' );
            if ( ! empty( $this->preview_results['excludedCount'] ) ) {
                /* translators: %s: number of excluded items. */
                $message .= ' ' . sprintf(
                    esc_html__( 'تعداد %s محصول از پیش‌نمایش حذف شده‌اند.', 'wc-off-campaign' ),
                    esc_html( number_format_i18n( (int) $this->preview_results['excludedCount'] ) )
                );
            }
            echo '<p class="description">' . $message . '</p>';
            return;
        }
        ?>
        <h2><?php esc_html_e( 'نتایج پیش‌نمایش', 'wc-off-campaign' ); ?></h2>
        <div class="wcoff-preview-actions">
            <button type="submit" class="button wcoff-action-button" data-wcoff-loading="remove" name="wcoff_action" value="remove_preview"><?php esc_html_e( 'حذف انتخاب‌شده از پیش‌نمایش', 'wc-off-campaign' ); ?></button>
        </div>
        <table class="widefat fixed striped">
            <thead>
                <tr>
                    <th class="check-column"><span class="screen-reader-text"><?php esc_html_e( 'انتخاب', 'wc-off-campaign' ); ?></span></th>
                    <th><?php esc_html_e( 'ID', 'wc-off-campaign' ); ?></th>
                    <th><?php esc_html_e( 'عنوان', 'wc-off-campaign' ); ?></th>
                    <th><?php esc_html_e( 'نوع', 'wc-off-campaign' ); ?></th>
                    <th><?php esc_html_e( 'دسته‌ها', 'wc-off-campaign' ); ?></th>
                    <th><?php esc_html_e( 'قیمت عادی', 'wc-off-campaign' ); ?></th>
                    <th><?php esc_html_e( 'قیمت فروش جدید', 'wc-off-campaign' ); ?></th>
                    <th><?php esc_html_e( 'درصد اختصاصی', 'wc-off-campaign' ); ?></th>
                    <th><?php esc_html_e( 'کلمهٔ match', 'wc-off-campaign' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php
                $default_percent = (int) get_option_value( 'wc_off_percent' );
                $round_setting  = (int) get_option_value( 'wc_off_round' );
                $current_mode   = get_option_value( 'wc_off_mode' );
                ?>
                <?php foreach ( $this->preview_results['items'] as $item ) : ?>
                    <tr>
                        <td class="check-column">
                            <input type="checkbox" name="wcoff_remove_ids[]" value="<?php echo esc_attr( $item['id'] ); ?>" />
                        </td>
                        <td><?php echo esc_html( $item['id'] ); ?></td>
                        <td>
                            <a href="<?php echo esc_url( get_edit_post_link( $item['id'] ) ); ?>"><?php echo wp_kses_post( $item['title'] ); ?></a>
                        </td>
                        <td><?php echo esc_html( $item['type'] ); ?></td>
                        <td><?php echo esc_html( $item['categories'] ); ?></td>
                        <td><?php echo esc_html( $item['regular'] ); ?></td>
                        <?php
                        $override_value = isset( $this->overrides[ (int) $item['id'] ] ) ? $this->overrides[ (int) $item['id'] ] : $default_percent;
                        $sale_display   = $item['sale'];

                        if ( isset( $this->overrides[ (int) $item['id'] ] ) && $override_value !== $default_percent ) {
                            $recalculated = $this->calculate_override_sale_preview( (int) $item['id'], $override_value, $current_mode, $round_setting );
                            if ( '' !== $recalculated ) {
                                $sale_display = $recalculated;
                            }
                        }
                        ?>
                        <td><?php echo esc_html( $sale_display ); ?></td>
                        <td>
                            <input type="number" min="1" max="90" class="wcoff-override-input" name="wc_off_override[<?php echo esc_attr( $item['id'] ); ?>]" data-product-id="<?php echo esc_attr( $item['id'] ); ?>" data-default="<?php echo esc_attr( $default_percent ); ?>" value="<?php echo esc_attr( $override_value ); ?>" />
                        </td>
                        <td><?php echo wp_kses_post( $item['match'] ); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    public function ajax_search_products() {
        check_ajax_referer( 'wcoff_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error();
        }

        $term    = isset( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        $results = $this->scanner->search_products( $term );

        wp_send_json( $results );
    }

    public function ajax_assign_product() {
        check_ajax_referer( 'wcoff_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => __( 'دسترسی غیرمجاز.', 'wc-off-campaign' ) ] );
        }

        $product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
        $percent    = isset( $_POST['percent'] ) ? max( 1, min( 90, absint( $_POST['percent'] ) ) ) : (int) get_option_value( 'wc_off_percent' );
        $mode       = isset( $_POST['mode'] ) && in_array( $_POST['mode'], [ 'sale', 'conditional' ], true ) ? sanitize_text_field( wp_unslash( $_POST['mode'] ) ) : get_option_value( 'wc_off_mode' );

        if ( ! $product_id ) {
            wp_send_json_error( [ 'message' => __( 'شناسهٔ محصول معتبر نیست.', 'wc-off-campaign' ) ] );
        }

        $result = $this->applier->assign_product( $product_id, $percent, $mode );

        if ( $result['success'] ) {
            wp_send_json_success( $result );
        }

        wp_send_json_error( $result );
    }

    public function ajax_remove_manual_product() {
        check_ajax_referer( 'wcoff_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => __( 'دسترسی غیرمجاز.', 'wc-off-campaign' ) ] );
        }

        $product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
        $token      = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';

        if ( ! $product_id || '' === $token ) {
            wp_send_json_error( [ 'message' => __( 'دادهٔ نامعتبر دریافت شد.', 'wc-off-campaign' ) ] );
        }

        $result = $this->applier->remove_manual_entry( $product_id, $token );

        if ( $result['success'] ) {
            wp_send_json_success( $result );
        }

        wp_send_json_error( $result );
    }

    protected function run_preview( array $data ) {
        if ( isset( $data['overrides'] ) && is_array( $data['overrides'] ) ) {
            $this->overrides = $data['overrides'];
        }

        $data['exclude_ids'] = $this->excluded_ids;
        $results              = $this->scanner->preview( $data );
        $this->preview_results = $this->apply_exclusions_to_preview( $results );
        $this->limit_overrides_to_results();
    }

    protected function apply_exclusions_to_preview( array $results ) {
        if ( empty( $results['items'] ) ) {
            $results['items']         = [];
            $results['matched']       = 0;
            $results['excludedCount'] = count( $this->excluded_ids );
            $this->overrides          = [];
            return $results;
        }

        $excluded_lookup = array_fill_keys( $this->excluded_ids, true );
        $items           = [];
        foreach ( $results['items'] as $item ) {
            if ( isset( $item['id'] ) && isset( $excluded_lookup[ (int) $item['id'] ] ) ) {
                continue;
            }
            $items[] = $item;
        }

        $results['items']         = $items;
        $results['matched']       = count( $items );
        $results['excludedCount'] = count( $this->excluded_ids );

        return $results;
    }

    protected function filter_preview_items() {
        if ( empty( $this->preview_results['items'] ) ) {
            return;
        }

        $excluded_lookup = array_fill_keys( $this->excluded_ids, true );
        $filtered        = [];

        foreach ( $this->preview_results['items'] as $item ) {
            if ( ! isset( $item['id'] ) ) {
                continue;
            }
            $id = (int) $item['id'];
            if ( isset( $excluded_lookup[ $id ] ) ) {
                unset( $this->overrides[ $id ] );
                continue;
            }
            $filtered[] = $item;
        }

        $this->preview_results['items']         = $filtered;
        $this->preview_results['matched']       = count( $filtered );
        $this->preview_results['excludedCount'] = count( $this->excluded_ids );
        $this->limit_overrides_to_results();
    }

    protected function calculate_override_sale_preview( $product_id, $percent, $mode, $round ) {
        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return '';
        }

        if ( 'conditional' === $mode ) {
            return __( 'تخفیف در context نمایش داده می‌شود', 'wc-off-campaign' );
        }

        if ( $product->is_type( 'variable' ) ) {
            $min = $product->get_variation_regular_price( 'min', true );
            $max = $product->get_variation_regular_price( 'max', true );

            if ( '' === $min ) {
                return '';
            }

            $min_sale = $this->apply_discount_to_value( $min, $percent, $round );
            $max_sale = $this->apply_discount_to_value( $max, $percent, $round );

            if ( null === $min_sale || null === $max_sale ) {
                return '';
            }

            if ( $min_sale === $max_sale ) {
                return wp_strip_all_tags( wc_price( $min_sale ) );
            }

            return wp_strip_all_tags( wc_price( $min_sale ) ) . ' - ' . wp_strip_all_tags( wc_price( $max_sale ) );
        }

        $regular = $product->get_regular_price();
        if ( '' === $regular ) {
            $regular = $product->get_price();
        }

        if ( '' === $regular ) {
            return '';
        }

        $sale = $this->apply_discount_to_value( $regular, $percent, $round );
        if ( null === $sale ) {
            return '';
        }

        return wp_strip_all_tags( wc_price( $sale ) );
    }

    protected function apply_discount_to_value( $value, $percent, $round ) {
        if ( '' === $value || null === $value ) {
            return null;
        }

        $discounted = (float) $value * ( 100 - (float) $percent ) / 100;
        $discounted = format_round_price( $discounted, $round );
        if ( $discounted < 0 ) {
            $discounted = 0;
        }

        return $discounted;
    }

    protected function limit_overrides_to_results() {
        if ( empty( $this->overrides ) ) {
            return;
        }

        if ( empty( $this->preview_results['items'] ) ) {
            $this->overrides = [];
            return;
        }

        $valid_ids = [];
        foreach ( $this->preview_results['items'] as $item ) {
            if ( isset( $item['id'] ) ) {
                $valid_ids[ (int) $item['id'] ] = true;
            }
        }

        $this->overrides = array_filter(
            $this->overrides,
            function ( $value, $key ) use ( $valid_ids ) {
                return isset( $valid_ids[ $key ] );
            },
            ARRAY_FILTER_USE_BOTH
        );
    }
}

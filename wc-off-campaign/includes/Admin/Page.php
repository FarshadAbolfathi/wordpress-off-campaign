<?php
namespace WCOFF\Admin;

use WCOFF\Logger;
use WCOFF\Service\Applier;
use WCOFF\Service\ConditionalPricing;
use WCOFF\Service\Scanner;

use function WCOFF\get_option_defaults;
use function WCOFF\get_option_value;
use function WCOFF\get_rounding_choices;
use function human_time_diff;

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

        $history = get_option( 'wc_off_manual_log', [] );
        if ( ! is_array( $history ) ) {
            $history = [];
        }
        $history_data = array_map(
            function ( $entry ) {
                return [
                    'product_id' => isset( $entry['product_id'] ) ? absint( $entry['product_id'] ) : 0,
                    'percent'    => isset( $entry['percent'] ) ? absint( $entry['percent'] ) : 0,
                    'mode'       => isset( $entry['mode'] ) ? sanitize_text_field( $entry['mode'] ) : '',
                    'time'       => isset( $entry['time'] ) ? human_time_diff( $entry['time'], current_time( 'timestamp' ) ) : '',
                ];
            },
            $history
        );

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
                'i18nEmpty'   => __( 'هنوز محصولی به صورت دستی افزوده نشده است.', 'wc-off-campaign' ),
                'i18nInput'   => __( 'لطفاً حداقل دو حرف وارد کنید.', 'wc-off-campaign' ),
                'i18nSelect'  => __( 'ابتدا یک محصول را انتخاب کنید.', 'wc-off-campaign' ),
                'i18nPercent' => __( 'درصد تخفیف معتبر نیست.', 'wc-off-campaign' ),
                'i18nError'   => __( 'خطایی رخ داد. دوباره تلاش کنید.', 'wc-off-campaign' ),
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

        $action = sanitize_key( wp_unslash( $_POST['wcoff_action'] ) );
        $data   = $this->sanitize_form_data();

        switch ( $action ) {
            case 'preview':
                $this->preview_results = $this->scanner->preview( $data );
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
            case 'restore':
                $result = $this->applier->restore_prices( $data );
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
            ];

            $this->preview_results = $this->scanner->preview( $data );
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
            <div class="notice notice-warning inline"><p><?php esc_html_e( 'قبل از اعمال یا بازگردانی کمپین، از پایگاه دادهٔ خود بکاپ تهیه کنید.', 'wc-off-campaign' ); ?></p></div>
            <form method="post" action="">
                <?php wp_nonce_field( 'wcoff_action', 'wcoff_nonce' ); ?>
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
                            <th scope="row"><label for="wc_off_category"><?php esc_html_e( 'اسلاگ دستهٔ هدف', 'wc-off-campaign' ); ?></label></th>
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
                                    <?php esc_html_e( 'تعداد محصولاتی که در هر دور پردازش می‌شوند. اگر 1000 محصول دارید و این عدد 200 باشد، 5 دور اجرا می‌شود.', 'wc-off-campaign' ); ?><br />
                                    <strong><?php esc_html_e( 'نکته:', 'wc-off-campaign' ); ?></strong> <?php esc_html_e( 'پیام "125 محصول از 200 بررسی شده" یعنی 125 محصول پیدا شده، نه اینکه 200 محصول دارید!', 'wc-off-campaign' ); ?>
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
                                <p class="description"><?php esc_html_e( 'توصیه می‌شود: با فعال کردن این گزینه، گوگل صفحه دسته‌بندی off را ایندکس نمی‌کند و تمرکز سئو شما روی صفحات اصلی باقی می‌ماند.', 'wc-off-campaign' ); ?></p>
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
                        }
                        ?>
                    </span>
                    <div class="wcoff-buttons">
                        <button type="submit" class="button" name="wcoff_action" value="preview"><?php esc_html_e( 'پیش‌نمایش', 'wc-off-campaign' ); ?></button>
                        <button type="submit" class="button button-primary" name="wcoff_action" value="apply"><?php esc_html_e( 'اعمال', 'wc-off-campaign' ); ?></button>
                        <button type="submit" class="button" name="wcoff_action" value="detach"><?php esc_html_e( 'حذف از off', 'wc-off-campaign' ); ?></button>
                        <label class="wcoff-remove-sale"><input type="checkbox" name="wcoff_remove_sale" value="1" /> <?php esc_html_e( 'حذف قیمت sale هنگام حذف', 'wc-off-campaign' ); ?></label>
                        <button type="submit" class="button" name="wcoff_action" value="restore"><?php esc_html_e( 'بازگردانی قیمت‌ها', 'wc-off-campaign' ); ?></button>
                    </div>
                </div>
            </form>

            <hr />
            <h2><?php esc_html_e( 'جست‌وجوی دستی محصول', 'wc-off-campaign' ); ?></h2>
            <div class="wcoff-manual">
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
        </div>
        <?php
    }

    protected function render_manual_history() {
        $history = get_option( 'wc_off_manual_log', [] );
        if ( empty( $history ) || ! is_array( $history ) ) {
            echo '<p class="description">' . esc_html__( 'هنوز محصولی به صورت دستی افزوده نشده است.', 'wc-off-campaign' ) . '</p>';
            return;
        }

        echo '<ul class="wcoff-manual-history">';
        foreach ( array_reverse( $history ) as $entry ) {
            $product_id = isset( $entry['product_id'] ) ? absint( $entry['product_id'] ) : 0;
            $percent    = isset( $entry['percent'] ) ? absint( $entry['percent'] ) : 0;
            $mode       = isset( $entry['mode'] ) ? sanitize_text_field( $entry['mode'] ) : '';
            $time       = isset( $entry['time'] ) ? human_time_diff( $entry['time'], current_time( 'timestamp' ) ) : '';
            printf( '<li>%1$s &ndash; %2$s%% (%3$s) &mdash; %4$s</li>', esc_html( sprintf( '#%d', $product_id ) ), esc_html( $percent ), esc_html( $mode ), esc_html( $time ) );
        }
        echo '</ul>';
    }

    protected function render_preview_table() {
        if ( empty( $this->preview_results['items'] ) ) {
            return;
        }
        ?>
        <h2><?php esc_html_e( 'نتایج پیش‌نمایش', 'wc-off-campaign' ); ?></h2>
        <table class="widefat fixed striped">
            <thead>
                <tr>
                    <th><?php esc_html_e( 'ID', 'wc-off-campaign' ); ?></th>
                    <th><?php esc_html_e( 'عنوان', 'wc-off-campaign' ); ?></th>
                    <th><?php esc_html_e( 'نوع', 'wc-off-campaign' ); ?></th>
                    <th><?php esc_html_e( 'دسته‌ها', 'wc-off-campaign' ); ?></th>
                    <th><?php esc_html_e( 'قیمت عادی', 'wc-off-campaign' ); ?></th>
                    <th><?php esc_html_e( 'قیمت فروش جدید', 'wc-off-campaign' ); ?></th>
                    <th><?php esc_html_e( 'کلمهٔ match', 'wc-off-campaign' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $this->preview_results['items'] as $item ) : ?>
                    <tr>
                        <td><?php echo esc_html( $item['id'] ); ?></td>
                        <td>
                            <a href="<?php echo esc_url( get_edit_post_link( $item['id'] ) ); ?>"><?php echo wp_kses_post( $item['title'] ); ?></a>
                        </td>
                        <td><?php echo esc_html( $item['type'] ); ?></td>
                        <td><?php echo esc_html( $item['categories'] ); ?></td>
                        <td><?php echo esc_html( $item['regular'] ); ?></td>
                        <td><?php echo esc_html( $item['sale'] ); ?></td>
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
}

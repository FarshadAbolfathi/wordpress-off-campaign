<?php
namespace WCOFF;

use WC_Logger;
use WC_Log_Levels;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Logger {
    /**
     * WooCommerce logger instance.
     *
     * @var WC_Logger
     */
    protected $logger;

    /**
     * Logger constructor.
     */
    public function __construct() {
        if ( function_exists( 'wc_get_logger' ) ) {
            $this->logger = wc_get_logger();
        } else {
            $this->logger = new WC_Logger();
        }
    }

    /**
     * Write log entry.
     *
     * @param string $message Message to log.
     * @param string $level   Level name.
     */
    public function log( $message, $level = WC_Log_Levels::INFO ) {
        if ( ! $this->logger ) {
            return;
        }

        $this->logger->log( $level, wp_strip_all_tags( $message ), [ 'source' => 'wc-off-campaign' ] );
    }
}

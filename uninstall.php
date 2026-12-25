<?php
/**
 * Removes the keys and the planned tasks. Products and orders keep their seats, because a shop needs its sales history.
 *
 * @package SeatmapPro\Seating
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'woocommerce_seatmap_pro_settings' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'seatmap_pro_cancel_unpaid' );
	as_unschedule_all_actions( 'seatmap_pro_release' );
}

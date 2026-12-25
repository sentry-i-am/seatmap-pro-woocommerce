<?php
/**
 * Runs one share of Plugin Check and prints one line per finding. The argument 0of3 means the first of three shares.
 *
 * @package SeatmapPro\Seating
 */

list( $share, $shares ) = array_map( 'intval', explode( 'of', end( $argv ) ) );

// The map program is part of the Seatmap Pro service and its license does not allow a copy in a GPL plugin, so the page
// loads it from the npm mirror. The readme names the address.
$known = array( 'PluginCheck.CodeAnalysis.Offloading.OffloadedContent' );

$_SERVER['HTTP_HOST'] = '127.0.0.1';
error_reporting( E_ALL & ~E_DEPRECATED );
require '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
activate_plugin( 'plugin-check/plugin.php' );
wp_set_current_user( 1 );

$failed = 0;
$done   = 0;
$checks = array_keys( ( new WordPress\Plugin_Check\Checker\Default_Check_Repository() )->get_checks()->to_map() );
foreach ( $checks as $i => $slug ) {
	if ( $i % $shares !== $share ) {
		continue;
	}
	try {
		$runner = new WordPress\Plugin_Check\Checker\AJAX_Runner();
		$runner->set_check_slugs( array( $slug ) );
		$runner->set_plugin( 'seatmap-pro-seating/seatmap-pro-seating.php' );
		$result = $runner->run();
	} catch ( Throwable $error ) {
		echo "BROKEN $slug ", $error->getMessage(), "\n";
		++$failed;
		continue;
	}
	++$done;
	foreach ( array( 'ERROR' => $result->get_errors(), 'WARNING' => $result->get_warnings() ) as $type => $files ) {
		foreach ( $files as $file => $lines ) {
			foreach ( $lines as $line => $columns ) {
				foreach ( array_merge( ...array_values( $columns ) ) as $finding ) {
					$is_known = in_array( $finding['code'], $known, true );
					$failed  += $is_known ? 0 : 1;
					echo $is_known ? 'KNOWN ' : '', "$type $file:$line {$finding['code']} ", wp_strip_all_tags( $finding['message'] ), "\n";
				}
			}
		}
	}
}
echo "$done checks, $failed new findings\n";
exit( $failed || ! $done ? 1 : 0 );

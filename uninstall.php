<?php
/**
 * Uninstall.
 *
 * Scheduled work is always removed. Alerts, logs and settings are removed only when
 * "Delete data on uninstall" is on: thousands of alerts lost by deleting the plugin
 * cannot be brought back.
 *
 * @package PREVELSTOCK
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'prevel-stock-notifier' );
}

$prevelstock_ayarlar = get_option( 'prevelstock_settings', array() );

if ( ! is_array( $prevelstock_ayarlar ) || ( $prevelstock_ayarlar['veri_sil_kaldirmada'] ?? 'hayir' ) !== 'evet' ) {
	return;
}

global $wpdb;

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}prevelstock_subscribers" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}prevelstock_log" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery

delete_option( 'prevelstock_settings' );
delete_option( 'prevelstock_schema' );
delete_option( 'prevelstock_wa_baglanti' );
delete_option( 'prevelstock_send_slots' );
delete_option( 'prevelstock_kvkk_kimlik' );
delete_option( 'prevelstock_endpoint_flushed' ); // Written before 0.5.0.

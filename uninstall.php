<?php
/**
 * Suppression de l'extension (pas la simple désactivation) : efface les tables et réglages de Rythmo.
 * Les comptes WordPress des membres sont conservés.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;
foreach ( array( 'meds', 'doses', 'carers', 'push_subs', 'notif_log', 'catalog' ) as $t ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'rythmo_' . $t ); // phpcs:ignore WordPress.DB.PreparedSQL
}
foreach ( array( 'rythmo_db_version', 'rythmo_page_id', 'rythmo_vapid_public', 'rythmo_vapid_private', 'rythmo_cron_key', 'rythmo_open_registration', 'rythmo_auto_update', 'rythmo_last_tick' ) as $o ) {
	delete_option( $o );
}
delete_site_transient( 'rythmo_gh_release' );
$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE 'rythmo\\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL
wp_clear_scheduled_hook( 'rythmo_tick' );

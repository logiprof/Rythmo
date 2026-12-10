<?php
/**
 * Activation : tables, rôle, page de l'appli, clés de notification, tâche planifiée.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Rythmo_Install {

	public static function activate() {
		self::create_tables();
		self::add_role();
		self::ensure_page();
		Rythmo_Push::ensure_keys();
		if ( ! get_option( 'rythmo_cron_key' ) ) {
			update_option( 'rythmo_cron_key', wp_generate_password( 32, false ), false );
		}
		if ( false === get_option( 'rythmo_open_registration' ) ) {
			update_option( 'rythmo_open_registration', 1 );
		}
		if ( ! wp_next_scheduled( 'rythmo_tick' ) ) {
			wp_schedule_event( time() + 60, 'rythmo_minute', 'rythmo_tick' );
		}
		update_option( 'rythmo_db_version', RYTHMO_DB_VERSION );
		flush_rewrite_rules();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'rythmo_tick' );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'rythmo_db_version' ) !== RYTHMO_DB_VERSION ) {
			self::create_tables();
			update_option( 'rythmo_db_version', RYTHMO_DB_VERSION );
		}
		if ( ! wp_next_scheduled( 'rythmo_tick' ) ) {
			wp_schedule_event( time() + 60, 'rythmo_minute', 'rythmo_tick' );
		}
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		$meds = Rythmo_DB::t( 'meds' );
		dbDelta(
			"CREATE TABLE $meds (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			catalog_id bigint(20) unsigned DEFAULT NULL,
			name varchar(191) NOT NULL,
			dosage varchar(100) NOT NULL DEFAULT '',
			form varchar(50) NOT NULL DEFAULT '',
			unit varchar(30) NOT NULL DEFAULT 'comprimé',
			color varchar(20) NOT NULL DEFAULT '#E0533D',
			instructions varchar(255) NOT NULL DEFAULT '',
			interval_min int(11) NOT NULL DEFAULT 0,
			max_per_dose decimal(8,2) DEFAULT NULL,
			max_24h decimal(8,2) DEFAULT NULL,
			default_qty decimal(8,2) NOT NULL DEFAULT 1,
			schedule varchar(255) NOT NULL DEFAULT '',
			remind_interval tinyint(1) NOT NULL DEFAULT 1,
			remind_schedule tinyint(1) NOT NULL DEFAULT 1,
			notice_url varchar(255) NOT NULL DEFAULT '',
			sort_order int(11) NOT NULL DEFAULT 0,
			active tinyint(1) NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id)
			) $c;"
		);

		$doses = Rythmo_DB::t( 'doses' );
		dbDelta(
			"CREATE TABLE $doses (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			med_id bigint(20) unsigned NOT NULL,
			taken_at datetime NOT NULL,
			qty decimal(8,2) NOT NULL DEFAULT 1,
			late_entry tinyint(1) NOT NULL DEFAULT 0,
			forced tinyint(1) NOT NULL DEFAULT 0,
			by_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			note varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY med_taken (med_id,taken_at),
			KEY user_taken (user_id,taken_at)
			) $c;"
		);

		$carers = Rythmo_DB::t( 'carers' );
		dbDelta(
			"CREATE TABLE $carers (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			patient_id bigint(20) unsigned NOT NULL,
			carer_id bigint(20) unsigned DEFAULT NULL,
			email varchar(191) NOT NULL,
			can_record tinyint(1) NOT NULL DEFAULT 0,
			token varchar(64) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			invited_at datetime NOT NULL,
			accepted_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY patient_id (patient_id),
			KEY carer_id (carer_id),
			KEY token (token)
			) $c;"
		);

		$subs = Rythmo_DB::t( 'push_subs' );
		dbDelta(
			"CREATE TABLE $subs (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			endpoint text NOT NULL,
			endpoint_hash char(64) NOT NULL,
			p256dh varchar(255) NOT NULL,
			auth varchar(100) NOT NULL,
			user_agent varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			last_ok datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY endpoint_hash (endpoint_hash),
			KEY user_id (user_id)
			) $c;"
		);

		$log = Rythmo_DB::t( 'notif_log' );
		dbDelta(
			"CREATE TABLE $log (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			med_id bigint(20) unsigned NOT NULL,
			kind varchar(20) NOT NULL,
			ref_key varchar(64) NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY once (user_id,med_id,kind,ref_key)
			) $c;"
		);

		$catalog = Rythmo_DB::t( 'catalog' );
		dbDelta(
			"CREATE TABLE $catalog (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(191) NOT NULL,
			substance varchar(255) NOT NULL DEFAULT '',
			form varchar(100) NOT NULL DEFAULT '',
			dosage varchar(100) NOT NULL DEFAULT '',
			auth_no varchar(30) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY name (name)
			) $c;"
		);
	}

	public static function add_role() {
		if ( ! get_role( RYTHMO_ROLE ) ) {
			add_role( RYTHMO_ROLE, 'Membre Rythmo', array( 'read' => true ) );
		}
	}

	public static function ensure_page() {
		$page_id = (int) get_option( 'rythmo_page_id' );
		if ( $page_id && get_post( $page_id ) && 'trash' !== get_post_status( $page_id ) ) {
			return $page_id;
		}
		$page_id = wp_insert_post(
			array(
				'post_title'   => 'Rythmo',
				'post_name'    => 'rythmo',
				'post_content' => '[rythmo]',
				'post_status'  => 'publish',
				'post_type'    => 'page',
			)
		);
		if ( $page_id && ! is_wp_error( $page_id ) ) {
			update_option( 'rythmo_page_id', (int) $page_id );
		}
		return (int) $page_id;
	}

	public static function app_url( $args = array() ) {
		$page_id = (int) get_option( 'rythmo_page_id' );
		$url     = $page_id ? get_permalink( $page_id ) : home_url( '/' );
		return $args ? add_query_arg( $args, $url ) : $url;
	}
}

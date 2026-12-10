<?php
/**
 * Plugin Name:       Rythmo
 * Description:       Suivi des prises de médicaments : rappels, compte à rebours, dose maximale sur 24 h et proches aidants. Webapp installable (PWA).
 * Version:           0.2.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Rythmo
 * License:           GPL-2.0-or-later
 * Text Domain:       rythmo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'RYTHMO_VERSION', '0.2.0' );
define( 'RYTHMO_DB_VERSION', '1' );
define( 'RYTHMO_FILE', __FILE__ );
define( 'RYTHMO_DIR', plugin_dir_path( __FILE__ ) );
define( 'RYTHMO_URL', plugin_dir_url( __FILE__ ) );
define( 'RYTHMO_ROLE', 'rythmo_member' );

require_once RYTHMO_DIR . 'includes/class-rythmo-db.php';
require_once RYTHMO_DIR . 'includes/class-rythmo-install.php';
require_once RYTHMO_DIR . 'includes/class-rythmo-rules.php';
require_once RYTHMO_DIR . 'includes/class-rythmo-access.php';
require_once RYTHMO_DIR . 'includes/class-rythmo-push.php';
require_once RYTHMO_DIR . 'includes/class-rythmo-reminders.php';
require_once RYTHMO_DIR . 'includes/class-rythmo-rest.php';
require_once RYTHMO_DIR . 'includes/class-rythmo-front.php';
require_once RYTHMO_DIR . 'includes/class-rythmo-admin.php';
require_once RYTHMO_DIR . 'includes/class-rythmo-updater.php';

register_activation_hook( __FILE__, array( 'Rythmo_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Rythmo_Install', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Rythmo_Install', 'maybe_upgrade' ) );
add_filter( 'cron_schedules', array( 'Rythmo_Reminders', 'cron_schedules' ) );
add_action( 'rythmo_tick', array( 'Rythmo_Reminders', 'run' ) );
add_action( 'rest_api_init', array( 'Rythmo_REST', 'register_routes' ) );

Rythmo_Front::init();
Rythmo_Admin::init();
Rythmo_Updater::init();

<?php
/**
 * Banc d'essai minimal : imite les fonctions WordPress utilisées par Rythmo,
 * avec une vraie base MariaDB/MySQL. Pour les tests seulement (exclu du zip).
 */

define( 'ABSPATH', sys_get_temp_dir() . '/rythmo-wp/' );
@mkdir( ABSPATH . 'wp-admin/includes', 0777, true );
foreach ( array( 'upgrade.php', 'user.php' ) as $f ) {
	file_put_contents( ABSPATH . 'wp-admin/includes/' . $f, '<?php' );
}
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['_opts']    = array();
$GLOBALS['_meta']    = array();
$GLOBALS['_users']   = array();
$GLOBALS['_uid']     = 0;
$GLOBALS['_mails']   = array();
$GLOBALS['_http']    = array();
$GLOBALS['_hooks']   = array();

class wpdb_shim {
	public $prefix = 'wp_';
	public $insert_id = 0;
	public $usermeta = 'wp_usermeta';
	private $db;
	public function __construct() {
		$this->db = new mysqli( '127.0.0.1', 'wp', 'wp', 'wptest' );
		$this->db->set_charset( 'utf8mb4' );
	}
	public function get_charset_collate() { return 'DEFAULT CHARSET=utf8mb4'; }
	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	public function prepare( $q, ...$args ) {
		if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
		$i = 0;
		$db = $this->db;
		return preg_replace_callback( '/%[dsf]/', function ( $m ) use ( &$i, $args, $db ) {
			$v = $args[ $i++ ];
			if ( '%d' === $m[0] ) return (string) (int) $v;
			if ( '%f' === $m[0] ) return (string) (float) $v;
			return "'" . $db->real_escape_string( (string) $v ) . "'";
		}, $q );
	}
	public function query( $q ) {
		$r = $this->db->query( $q );
		if ( false === $r ) { throw new Exception( 'SQL: ' . $this->db->error . "\n" . $q ); }
		$this->insert_id = $this->db->insert_id;
		return is_bool( $r ) ? $this->db->affected_rows : $r->num_rows;
	}
	private function rows( $q ) {
		$r = $this->db->query( $q );
		if ( false === $r ) { throw new Exception( 'SQL: ' . $this->db->error . "\n" . $q ); }
		return $r->fetch_all( MYSQLI_ASSOC );
	}
	public function get_results( $q, $o = null ) { return $this->rows( $q ); }
	public function get_row( $q, $o = null ) { $r = $this->rows( $q ); return $r ? $r[0] : null; }
	public function get_var( $q ) { $r = $this->rows( $q ); return $r ? array_values( $r[0] )[0] : null; }
	public function get_col( $q ) { return array_map( function ( $x ) { return array_values( $x )[0]; }, $this->rows( $q ) ); }
	private function fmt( $v ) { return null === $v ? 'NULL' : "'" . $this->db->real_escape_string( (string) $v ) . "'"; }
	public function insert( $t, $data ) {
		$cols = implode( ',', array_keys( $data ) );
		$vals = implode( ',', array_map( array( $this, 'fmt' ), array_values( $data ) ) );
		return $this->query( "INSERT INTO $t ($cols) VALUES ($vals)" );
	}
	public function update( $t, $data, $where ) {
		$set = implode( ',', array_map( function ( $k, $v ) { return "$k = " . $this->fmt( $v ); }, array_keys( $data ), $data ) );
		$w   = implode( ' AND ', array_map( function ( $k, $v ) { return "$k = " . $this->fmt( $v ); }, array_keys( $where ), $where ) );
		return $this->query( "UPDATE $t SET $set WHERE $w" );
	}
	public function delete( $t, $where ) {
		$w = implode( ' AND ', array_map( function ( $k, $v ) { return "$k = " . $this->fmt( $v ); }, array_keys( $where ), $where ) );
		return $this->query( "DELETE FROM $t WHERE $w" );
	}
}
$GLOBALS['wpdb'] = new wpdb_shim();

function dbDelta( $sql ) { global $wpdb; $wpdb->query( preg_replace( '/CREATE TABLE/', 'CREATE TABLE IF NOT EXISTS', $sql, 1 ) ); }

class WP_Error {
	public $code; public $message; public $data;
	public function __construct( $c = '', $m = '', $d = array() ) { $this->code = $c; $this->message = $m; $this->data = $d; }
	public function get_error_code() { return $this->code; }
}
function is_wp_error( $x ) { return $x instanceof WP_Error; }

class WP_REST_Request implements ArrayAccess {
	private $p;
	public function __construct( $p = array() ) { $this->p = $p; }
	public function get_param( $k ) { return $this->p[ $k ] ?? null; }
	public function get_params() { return $this->p; }
	public function get_json_params() { return $this->p; }
	public function offsetExists( $k ): bool { return isset( $this->p[ $k ] ); }
	public function offsetGet( $k ): mixed { return $this->p[ $k ] ?? null; }
	public function offsetSet( $k, $v ): void { $this->p[ $k ] = $v; }
	public function offsetUnset( $k ): void { unset( $this->p[ $k ] ); }
}

class WP_User {
	public $ID; public $user_email; public $display_name; public $user_login; public $roles = array();
	public function exists() { return $this->ID > 0; }
}

function add_action() {}
function add_filter() {}
function add_shortcode() {}
function register_activation_hook() {}
function register_deactivation_hook() {}
function register_rest_route() {}
function plugin_dir_path( $f ) { return dirname( $f ) . '/'; }
function plugin_dir_url( $f ) { return 'https://exemple.ch/wp-content/plugins/rythmo/'; }
function plugin_basename( $f ) { return 'rythmo/rythmo.php'; }
function get_option( $k, $d = false ) { return $GLOBALS['_opts'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['_opts'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['_opts'][ $k ] ); }
function get_transient( $k ) { return $GLOBALS['_opts'][ 't_' . $k ] ?? false; }
function set_transient( $k, $v, $e = 0 ) { $GLOBALS['_opts'][ 't_' . $k ] = $v; }
function delete_transient( $k ) { unset( $GLOBALS['_opts'][ 't_' . $k ] ); }
function get_site_transient( $k ) { return get_transient( $k ); }
function set_site_transient( $k, $v, $e = 0 ) { set_transient( $k, $v ); }
function delete_site_transient( $k ) { delete_transient( $k ); }
function get_user_meta( $u, $k, $s = false ) { return $GLOBALS['_meta'][ $u ][ $k ] ?? ''; }
function update_user_meta( $u, $k, $v ) { $GLOBALS['_meta'][ $u ][ $k ] = $v; }
function get_userdata( $id ) { return $GLOBALS['_users'][ $id ] ?? false; }
function get_user_by( $f, $v ) { foreach ( $GLOBALS['_users'] as $u ) { if ( 'email' === $f && $u->user_email === $v ) return $u; } return false; }
function email_exists( $e ) { $u = get_user_by( 'email', $e ); return $u ? $u->ID : false; }
function username_exists( $l ) { foreach ( $GLOBALS['_users'] as $u ) { if ( $u->user_login === $l ) return $u->ID; } return false; }
function sanitize_user( $u ) { return preg_replace( '/[^a-z0-9_.\-]/', '', $u ); }
function wp_insert_user( $d ) {
	$u = new WP_User();
	$u->ID = count( $GLOBALS['_users'] ) + 1;
	$u->user_email = $d['user_email']; $u->display_name = $d['display_name']; $u->user_login = $d['user_login']; $u->roles = array( $d['role'] );
	$GLOBALS['_users'][ $u->ID ] = $u;
	update_user_meta( $u->ID, 'first_name', $d['first_name'] );
	return $u->ID;
}
function wp_update_user( $d ) { $GLOBALS['_users'][ $d['ID'] ]->display_name = $d['display_name']; }
function wp_new_user_notification( $id ) { $GLOBALS['_mails'][] = array( 'new_user', $id ); }
function wp_timezone() { return new DateTimeZone( 'Europe/Zurich' ); }
function wp_json_encode( $d, $f = 0 ) { return json_encode( $d, $f ); }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function wp_remote_post( $url, $args ) { $GLOBALS['_http'][] = array( $url, $args ); return array( 'response' => array( 'code' => 201 ), 'body' => '' ); }
function wp_remote_get( $url, $args ) { return new WP_Error( 'offline', 'test' ); }
function wp_remote_retrieve_response_code( $r ) { return $r['response']['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_email( $s ) { return trim( (string) $s ); }
function is_email( $s ) { return (bool) filter_var( $s, FILTER_VALIDATE_EMAIL ); }
function sanitize_hex_color( $c ) { return preg_match( '/^#[0-9a-fA-F]{6}$/', $c ) ? $c : null; }
function esc_url_raw( $u ) { return (string) $u; }
function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $k ) ); }
function wp_unslash( $s ) { return $s; }
function get_current_user_id() { return $GLOBALS['_uid']; }
function is_user_logged_in() { return $GLOBALS['_uid'] > 0; }
function wp_get_current_user() { return $GLOBALS['_users'][ $GLOBALS['_uid'] ] ?? new WP_User(); }
function user_can( $u, $c ) { return false; }
function current_user_can( $c ) { return false; }
function wp_generate_password( $n = 12 ) { return substr( bin2hex( random_bytes( $n ) ), 0, $n ); }
function wp_mail( $to, $s, $m ) { $GLOBALS['_mails'][] = array( $to, $s, $m ); return true; }
function rest_url( $p = '' ) { return 'https://exemple.ch/wp-json/' . $p; }
function home_url( $p = '' ) { return 'https://exemple.ch' . $p; }
function get_permalink( $id ) { return 'https://exemple.ch/rythmo/'; }
function add_query_arg( $args, $b = null, $c = null ) { if ( ! is_array( $args ) ) { $args = array( $args => $b ); $url = $c; } else { $url = $b; } return $url . ( strpos( $url, '?' ) ? '&' : '?' ) . http_build_query( $args ); }
function trailingslashit( $s ) { return rtrim( $s, '/' ) . '/'; }
function timezone_identifiers_list_shim() { return timezone_identifiers_list(); }
function wp_logout() {}
function wpautop( $s ) { return $s; }
function esc_html( $s ) { return htmlspecialchars( $s ); }
function remove_accents( $s ) { return iconv( 'UTF-8', 'ASCII//TRANSLIT', $s ); }
function is_ssl() { return true; }

require_once dirname( __DIR__ ) . '/includes/class-rythmo-db.php';
require_once dirname( __DIR__ ) . '/includes/class-rythmo-install.php';
require_once dirname( __DIR__ ) . '/includes/class-rythmo-rules.php';
require_once dirname( __DIR__ ) . '/includes/class-rythmo-access.php';
require_once dirname( __DIR__ ) . '/includes/class-rythmo-push.php';
require_once dirname( __DIR__ ) . '/includes/class-rythmo-reminders.php';
require_once dirname( __DIR__ ) . '/includes/class-rythmo-rest.php';
define( 'RYTHMO_VERSION', 'test' );
define( 'RYTHMO_ROLE', 'rythmo_member' );

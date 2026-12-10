<?php
/**
 * Serveur de démonstration pour tester l'interface :
 *   php -S 127.0.0.1:8099 tests/server.php
 * Utilisateur connecté : cookie « uid » (1 par défaut, 0 = déconnecté).
 */

require __DIR__ . '/wp-shim.php';

$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$root = dirname( __DIR__ );

// Utilisateurs de démonstration (non persistants : recréés à chaque requête).
foreach ( array( 1 => array( 'Tali', 'tali@exemple.ch' ), 2 => array( 'Papa', 'papa@exemple.ch' ) ) as $id => $u ) {
	$o = new WP_User();
	$o->ID = $id; $o->display_name = $u[0]; $o->user_email = $u[1]; $o->user_login = strtolower( $u[0] ); $o->roles = array( 'rythmo_member' );
	$GLOBALS['_users'][ $id ] = $o;
	$GLOBALS['_meta'][ $id ]  = array( 'first_name' => $u[0], 'rythmo_consent' => '2026-12-10 08:00:00', 'rythmo_tz' => 'Europe/Zurich' );
}
$GLOBALS['_uid'] = isset( $_COOKIE['uid'] ) ? (int) $_COOKIE['uid'] : 1;
$GLOBALS['_opts']['rythmo_open_registration'] = 1;
$GLOBALS['_opts']['rythmo_vapid_public'] = 'BOrH4eZBKzXo-Wv3NIHBTq7m0Dtgz0Xz6Qy5O2x4dM5ixm1h1V0OQzBPP6OsAH5dkKXhCV3K-y8lHMXnTk1DrNw';

if ( 0 === strpos( $path, '/wp-content/plugins/rythmo/' ) ) {
	$file = $root . substr( $path, strlen( '/wp-content/plugins/rythmo' ) );
	if ( is_file( $file ) ) {
		$types = array( 'css' => 'text/css', 'js' => 'application/javascript', 'svg' => 'image/svg+xml', 'png' => 'image/png' );
		header( 'Content-Type: ' . ( $types[ pathinfo( $file, PATHINFO_EXTENSION ) ] ?? 'application/octet-stream' ) );
		readfile( $file );
		exit;
	}
	http_response_code( 404 );
	exit;
}

if ( 0 === strpos( $path, '/wp-json/rythmo/v1/' ) ) {
	$route  = substr( $path, strlen( '/wp-json/rythmo/v1/' ) );
	$method = $_SERVER['REQUEST_METHOD'];
	$body   = json_decode( file_get_contents( 'php://input' ), true );
	$params = array_merge( $_GET, is_array( $body ) ? $body : array() );
	$map    = array(
		array( 'POST', 'auth/login', 'login' ), array( 'POST', 'auth/register', 'register' ), array( 'POST', 'auth/logout', 'logout' ),
		array( 'GET', 'me', 'get_me' ), array( 'POST', 'me', 'update_me' ), array( 'GET', 'today', 'today' ),
		array( 'GET', 'meds', 'list_meds' ), array( 'POST', 'meds', 'create_med' ), array( 'PUT', 'meds/(\d+)', 'update_med' ), array( 'DELETE', 'meds/(\d+)', 'delete_med' ),
		array( 'GET', 'doses', 'list_doses' ), array( 'POST', 'doses', 'create_dose' ), array( 'PUT', 'doses/(\d+)', 'update_dose' ), array( 'DELETE', 'doses/(\d+)', 'delete_dose' ),
		array( 'GET', 'catalog', 'catalog' ), array( 'GET', 'carers', 'list_carers' ), array( 'POST', 'carers', 'invite_carer' ),
		array( 'PUT', 'carers/(\d+)', 'update_carer' ), array( 'DELETE', 'carers/(\d+)', 'delete_carer' ), array( 'POST', 'carers/accept', 'accept_carer' ),
		array( 'POST', 'push/subscribe', 'push_subscribe' ), array( 'POST', 'push/test', 'push_test' ), array( 'GET', 'account/export', 'account_export' ),
	);
	header( 'Content-Type: application/json; charset=utf-8' );
	foreach ( $map as $m ) {
		if ( $m[0] === $method && preg_match( '#^' . $m[1] . '$#', $route, $mm ) ) {
			if ( isset( $mm[1] ) ) {
				$params['id'] = (int) $mm[1];
			}
			if ( ! in_array( $m[2], array( 'login', 'register' ), true ) && ! $GLOBALS['_uid'] ) {
				http_response_code( 401 );
				echo json_encode( array( 'code' => 'rest_forbidden', 'message' => 'Non connecté' ) );
				exit;
			}
			$res = call_user_func( array( 'Rythmo_REST', $m[2] ), new WP_REST_Request( $params ) );
			if ( is_wp_error( $res ) ) {
				http_response_code( $res->data['status'] ?? 400 );
				echo json_encode( array( 'code' => $res->code, 'message' => $res->message, 'data' => $res->data ) );
			} else {
				echo json_encode( $res );
			}
			exit;
		}
	}
	http_response_code( 404 );
	echo json_encode( array( 'code' => 'rest_no_route', 'message' => 'Route inconnue ' . $method . ' ' . $route ) );
	exit;
}

$config = array(
	'version' => 'démo', 'rest' => 'http://' . $_SERVER['HTTP_HOST'] . '/wp-json/rythmo/v1/', 'nonce' => 'x',
	'loggedIn' => $GLOBALS['_uid'] > 0, 'userId' => $GLOBALS['_uid'], 'appUrl' => 'http://' . $_SERVER['HTTP_HOST'] . '/rythmo/',
	'swUrl' => '/nosw.js', 'scope' => '/rythmo/', 'vapid' => $GLOBALS['_opts']['rythmo_vapid_public'],
	'logo' => '/wp-content/plugins/rythmo/assets/logo.svg', 'privacyUrl' => '', 'openSignup' => true, 'siteName' => 'Démo',
);
?><!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Rythmo</title><link rel="stylesheet" href="/wp-content/plugins/rythmo/assets/app.css">
<script>window.RYTHMO = <?php echo json_encode( $config, JSON_UNESCAPED_SLASHES ); ?>;</script>
<script src="/wp-content/plugins/rythmo/assets/app.js" defer></script></head>
<body><div id="app"></div></body></html>

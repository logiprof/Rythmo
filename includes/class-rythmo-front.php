<?php
/**
 * Page de l'appli (plein écran, sans le thème), manifeste PWA, service worker,
 * et accès des membres (pas de tableau de bord WordPress pour eux).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Rythmo_Front {

	public static function init() {
		add_shortcode( 'rythmo', array( __CLASS__, 'shortcode' ) );
		add_filter( 'template_include', array( __CLASS__, 'template' ), 99 );
		add_action( 'init', array( __CLASS__, 'serve_special' ), 1 );
		add_action( 'admin_init', array( __CLASS__, 'block_admin' ) );
		add_filter( 'show_admin_bar', array( __CLASS__, 'admin_bar' ) );
		add_filter( 'login_redirect', array( __CLASS__, 'login_redirect' ), 10, 3 );
	}

	public static function is_member_only( $user = null ) {
		$user = $user ? $user : wp_get_current_user();
		if ( ! $user || ! $user->exists() ) {
			return false;
		}
		return in_array( RYTHMO_ROLE, (array) $user->roles, true ) && ! user_can( $user, 'edit_posts' );
	}

	public static function block_admin() {
		if ( wp_doing_ajax() || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}
		if ( self::is_member_only() ) {
			wp_safe_redirect( Rythmo_Install::app_url() );
			exit;
		}
	}

	public static function admin_bar( $show ) {
		return self::is_member_only() ? false : $show;
	}

	public static function login_redirect( $redirect, $requested, $user ) {
		if ( $user instanceof WP_User && self::is_member_only( $user ) ) {
			return Rythmo_Install::app_url();
		}
		return $redirect;
	}

	/** Ailleurs que sur la page de l'appli, le code court affiche un simple lien. */
	public static function shortcode() {
		return '<p><a class="wp-element-button" href="' . esc_url( Rythmo_Install::app_url() ) . '">Ouvrir Rythmo</a></p>';
	}

	public static function is_app_page() {
		$page_id = (int) get_option( 'rythmo_page_id' );
		return $page_id && is_page( $page_id );
	}

	public static function template( $template ) {
		if ( self::is_app_page() ) {
			return RYTHMO_DIR . 'templates/app.php';
		}
		return $template;
	}

	/** Chemin (scope) de la page de l'appli, ex. « /rythmo/ ». */
	public static function scope() {
		$path = wp_parse_url( Rythmo_Install::app_url(), PHP_URL_PATH );
		return $path ? trailingslashit( $path ) : '/';
	}

	public static function asset( $file ) {
		return RYTHMO_URL . 'assets/' . $file . '?v=' . RYTHMO_VERSION;
	}

	/** Configuration transmise à app.js. */
	public static function config() {
		$user = wp_get_current_user();
		return array(
			'version'    => RYTHMO_VERSION,
			'rest'       => esc_url_raw( rest_url( Rythmo_REST::NS . '/' ) ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'loggedIn'   => is_user_logged_in(),
			'userId'     => (int) $user->ID,
			'appUrl'     => Rythmo_Install::app_url(),
			'swUrl'      => home_url( '/?rythmo=sw' ),
			'scope'      => self::scope(),
			'vapid'      => Rythmo_Push::public_key(),
			'logo'       => self::asset( 'logo.svg' ),
			'privacyUrl' => get_privacy_policy_url(),
			'openSignup' => (bool) get_option( 'rythmo_open_registration' ),
			'siteName'   => get_bloginfo( 'name' ),
		);
	}

	public static function serve_special() {
		if ( empty( $_GET['rythmo'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$what = sanitize_key( wp_unslash( $_GET['rythmo'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'sw' === $what ) {
			header( 'Content-Type: application/javascript; charset=utf-8' );
			header( 'Service-Worker-Allowed: /' );
			header( 'Cache-Control: no-cache' );
			$js = file_get_contents( RYTHMO_DIR . 'assets/sw.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			echo str_replace( // phpcs:ignore WordPress.Security.EscapeOutput
				array( '__VERSION__', '__APP_URL__', '__ASSETS__', '__REST__' ),
				array( RYTHMO_VERSION, esc_url_raw( Rythmo_Install::app_url() ), esc_url_raw( RYTHMO_URL . 'assets/' ), esc_url_raw( rest_url( Rythmo_REST::NS . '/' ) ) ),
				$js
			);
			exit;
		}
		if ( 'manifest' === $what ) {
			header( 'Content-Type: application/manifest+json; charset=utf-8' );
			$icons = RYTHMO_URL . 'assets/icons/';
			echo wp_json_encode( // phpcs:ignore WordPress.Security.EscapeOutput
				array(
					'name'             => 'Rythmo',
					'short_name'       => 'Rythmo',
					'description'      => 'Vos prises de médicaments, à l\'heure.',
					'lang'             => 'fr',
					'start_url'        => Rythmo_Install::app_url(),
					'scope'            => self::scope(),
					'id'               => self::scope(),
					'display'          => 'standalone',
					'orientation'      => 'portrait',
					'background_color' => '#F6F7F9',
					'theme_color'      => '#F6F7F9',
					'icons'            => array(
						array(
							'src'   => $icons . 'icon-192.png',
							'sizes' => '192x192',
							'type'  => 'image/png',
						),
						array(
							'src'   => $icons . 'icon-512.png',
							'sizes' => '512x512',
							'type'  => 'image/png',
						),
						array(
							'src'     => $icons . 'maskable-512.png',
							'sizes'   => '512x512',
							'type'    => 'image/png',
							'purpose' => 'maskable',
						),
					),
				),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			);
			exit;
		}
	}
}

<?php
/**
 * Mises à jour depuis GitHub (dépôt logiprof/Rythmo).
 *
 * WordPress interroge la dernière « release » publiée sur GitHub. Si sa version est plus récente
 * que la version installée, la mise à jour apparaît dans Extensions et Tableau de bord > Mises à jour,
 * et s'installe toute seule si les mises à jour automatiques sont activées pour Rythmo.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Rythmo_Updater {

	const REPO      = 'logiprof/Rythmo';
	const ASSET     = 'rythmo.zip';
	const CACHE_KEY = 'rythmo_gh_release';
	const CACHE_TTL = 6 * HOUR_IN_SECONDS;

	public static function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder' ), 10, 4 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto_update' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'clear_cache' ), 10, 0 );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
	}

	public static function basename() {
		return plugin_basename( RYTHMO_FILE );
	}

	public static function clear_cache() {
		delete_site_transient( self::CACHE_KEY );
	}

	/** Dernière release GitHub, mise en cache 6 h. */
	public static function release( $force = false ) {
		if ( ! $force ) {
			$cached = get_site_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$res = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'Rythmo-WordPress/' . RYTHMO_VERSION,
				),
			)
		);
		$data = null;
		if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
			$json = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( is_array( $json ) && ! empty( $json['tag_name'] ) ) {
				$package = '';
				foreach ( (array) ( $json['assets'] ?? array() ) as $a ) {
					if ( isset( $a['name'] ) && self::ASSET === $a['name'] ) {
						$package = $a['browser_download_url'];
					}
				}
				$data = array(
					'version'   => ltrim( $json['tag_name'], 'vV' ),
					'package'   => $package ? $package : ( $json['zipball_url'] ?? '' ),
					'url'       => $json['html_url'] ?? 'https://github.com/' . self::REPO,
					'notes'     => (string) ( $json['body'] ?? '' ),
					'published' => (string) ( $json['published_at'] ?? '' ),
				);
			}
		}
		// En cas d'échec, on réessaie dans 1 h seulement.
		set_site_transient( self::CACHE_KEY, $data ? $data : array(), $data ? self::CACHE_TTL : HOUR_IN_SECONDS );
		return $data ? $data : array();
	}

	protected static function item( $rel ) {
		return (object) array(
			'id'            => 'github.com/' . self::REPO,
			'slug'          => 'rythmo',
			'plugin'        => self::basename(),
			'new_version'   => $rel ? $rel['version'] : RYTHMO_VERSION,
			'url'           => 'https://github.com/' . self::REPO,
			'package'       => $rel ? $rel['package'] : '',
			'icons'         => array(
				'1x' => RYTHMO_URL . 'assets/icons/icon-192.png',
				'2x' => RYTHMO_URL . 'assets/icons/icon-512.png',
			),
			'requires_php'  => '7.4',
			'compatibility' => new stdClass(),
		);
	}

	public static function inject_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			$transient = new stdClass();
		}
		$rel  = self::release();
		$base = self::basename();
		if ( $rel && ! empty( $rel['package'] ) && version_compare( $rel['version'], RYTHMO_VERSION, '>' ) ) {
			$transient->response[ $base ] = self::item( $rel );
			unset( $transient->no_update[ $base ] );
		} else {
			// Inscrit l'extension parmi celles « à jour » : le bouton des mises à jour automatiques apparaît.
			$transient->no_update[ $base ] = self::item( null );
			unset( $transient->response[ $base ] );
		}
		return $transient;
	}

	public static function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || 'rythmo' !== $args->slug ) {
			return $result;
		}
		$rel = self::release();
		return (object) array(
			'name'          => 'Rythmo',
			'slug'          => 'rythmo',
			'version'       => $rel ? $rel['version'] : RYTHMO_VERSION,
			'author'        => 'Rythmo',
			'homepage'      => 'https://github.com/' . self::REPO,
			'requires_php'  => '7.4',
			'last_updated'  => $rel ? $rel['published'] : '',
			'download_link' => $rel ? $rel['package'] : '',
			'sections'      => array(
				'description' => '<p>Suivi des prises de médicaments : rappels, compte à rebours, dose maximale sur 24 h et proches aidants.</p>',
				'changelog'   => $rel ? wpautop( esc_html( $rel['notes'] ) ) : '',
			),
		);
	}

	/**
	 * Le zip d'une release contient déjà le dossier « rythmo ». Si on retombe sur l'archive source
	 * de GitHub (dossier « logiprof-Rythmo-abc123 »), on renomme le dossier comme l'extension installée.
	 */
	public static function fix_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;
		if ( empty( $hook_extra['plugin'] ) || self::basename() !== $hook_extra['plugin'] ) {
			return $source;
		}
		$wanted = trailingslashit( $remote_source ) . dirname( self::basename() ) . '/';
		if ( trailingslashit( $source ) === $wanted ) {
			return $source;
		}
		if ( $wp_filesystem && $wp_filesystem->move( $source, $wanted, true ) ) {
			return $wanted;
		}
		return new WP_Error( 'rythmo_folder', 'Impossible de préparer le dossier de la mise à jour.' );
	}

	/** Réglages > Rythmo peut forcer les mises à jour automatiques. */
	public static function auto_update( $update, $item ) {
		if ( isset( $item->plugin ) && self::basename() === $item->plugin && get_option( 'rythmo_auto_update' ) ) {
			return true;
		}
		return $update;
	}

	public static function row_meta( $links, $file ) {
		if ( self::basename() === $file ) {
			$links[] = '<a href="' . esc_url( admin_url( 'options-general.php?page=rythmo' ) ) . '">Réglages</a>';
			$links[] = '<a href="https://github.com/' . self::REPO . '/releases" target="_blank" rel="noopener">Versions sur GitHub</a>';
		}
		return $links;
	}
}

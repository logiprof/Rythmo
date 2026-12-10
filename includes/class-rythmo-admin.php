<?php
/**
 * Réglages > Rythmo : page de l'appli, inscriptions, mises à jour, rappels, catalogue.
 * Aucune donnée de santé n'est affichée ici.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Rythmo_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_rythmo_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_rythmo_check_updates', array( __CLASS__, 'check_updates' ) );
		add_action( 'admin_post_rythmo_import', array( __CLASS__, 'import_catalog' ) );
		add_action( 'admin_post_rythmo_regen_keys', array( __CLASS__, 'regen_keys' ) );
		add_action( 'admin_post_rythmo_test_push', array( __CLASS__, 'test_push' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( RYTHMO_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=rythmo' ) ) . '">Réglages</a>' );
		return $links;
	}

	public static function menu() {
		add_options_page( 'Rythmo', 'Rythmo', 'manage_options', 'rythmo', array( __CLASS__, 'page' ) );
	}

	protected static function back( $msg, $type = 'success' ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => 'rythmo',
					'rythmo_msg' => rawurlencode( $msg ),
					'rythmo_t'   => $type,
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	protected static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Accès refusé.' );
		}
		check_admin_referer( $action );
	}

	public static function save_settings() {
		self::guard( 'rythmo_settings' );
		update_option( 'rythmo_open_registration', empty( $_POST['open_registration'] ) ? 0 : 1 );
		update_option( 'rythmo_auto_update', empty( $_POST['auto_update'] ) ? 0 : 1 );
		self::back( 'Réglages enregistrés.' );
	}

	public static function check_updates() {
		self::guard( 'rythmo_check_updates' );
		Rythmo_Updater::release( true );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		$rel = Rythmo_Updater::release();
		if ( ! $rel ) {
			self::back( 'GitHub n\'a pas répondu ou aucune version n\'est publiée pour le moment.', 'warning' );
		}
		if ( version_compare( $rel['version'], RYTHMO_VERSION, '>' ) ) {
			self::back( 'Nouvelle version ' . $rel['version'] . ' disponible : voir Tableau de bord > Mises à jour.' );
		}
		self::back( 'Rythmo est à jour (version ' . RYTHMO_VERSION . ').' );
	}

	public static function regen_keys() {
		self::guard( 'rythmo_regen_keys' );
		global $wpdb;
		Rythmo_Push::ensure_keys( true );
		$wpdb->query( 'DELETE FROM ' . Rythmo_DB::t( 'push_subs' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		self::back( 'Nouvelles clés créées. Chaque appareil doit réactiver les rappels dans Réglages de l\'appli.' );
	}

	public static function test_push() {
		self::guard( 'rythmo_test_push' );
		$n = Rythmo_Push::send_to_user(
			get_current_user_id(),
			array(
				'title' => 'Rythmo',
				'body'  => 'Test depuis l\'administration.',
				'url'   => Rythmo_Install::app_url(),
				'tag'   => 'test',
			)
		);
		self::back( $n ? "Notification envoyée à $n appareil(s)." : 'Aucun appareil abonné pour votre compte : activez les rappels dans l\'appli.', $n ? 'success' : 'warning' );
	}

	/* ---------- Import du catalogue (CSV) ---------- */

	protected static function find_col( $headers, $needles ) {
		foreach ( $headers as $i => $h ) {
			$h = strtolower( remove_accents( (string) $h ) );
			foreach ( $needles as $n ) {
				if ( false !== strpos( $h, $n ) ) {
					return $i;
				}
			}
		}
		return null;
	}

	public static function import_catalog() {
		self::guard( 'rythmo_import' );
		global $wpdb;
		if ( empty( $_FILES['csv']['tmp_name'] ) || ! is_uploaded_file( $_FILES['csv']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			self::back( 'Choisissez un fichier CSV.', 'error' );
		}
		$path = $_FILES['csv']['tmp_name']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$fh   = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $fh ) {
			self::back( 'Lecture du fichier impossible.', 'error' );
		}
		$first = fgets( $fh );
		$delim = ';';
		$best  = 0;
		foreach ( array( ';', ',', "\t" ) as $d ) {
			$c = substr_count( (string) $first, $d );
			if ( $c > $best ) {
				$best  = $c;
				$delim = $d;
			}
		}
		rewind( $fh );

		$fix = function ( $row ) {
			return array_map(
				function ( $v ) {
					$v = (string) $v;
					if ( ! mb_check_encoding( $v, 'UTF-8' ) ) {
						$v = mb_convert_encoding( $v, 'UTF-8', 'Windows-1252' );
					}
					return trim( preg_replace( '/^\xEF\xBB\xBF/', '', $v ) );
				},
				(array) $row
			);
		};

		// La ligne d'en-tête peut être précédée de lignes de titre (export Excel de Swissmedic).
		$map = null;
		for ( $i = 0; $i < 15 && ( $row = fgetcsv( $fh, 0, $delim ) ) !== false; $i++ ) {
			$row  = $fix( $row );
			$name = self::find_col( $row, array( 'bezeichnung', 'denomination', 'designation', 'praparat', 'nom du', 'name', 'nom' ) );
			if ( null !== $name ) {
				$map = array(
					'name'      => $name,
					'substance' => self::find_col( $row, array( 'wirkstoff', 'principe', 'substance', 'active' ) ),
					'form'      => self::find_col( $row, array( 'darreichung', 'forme', 'form' ) ),
					'dosage'    => self::find_col( $row, array( 'dosierung', 'dosage', 'starke', 'strength' ) ),
					'auth_no'   => self::find_col( $row, array( 'zulassungsnummer', 'autorisation', 'zulassungs-nr', 'numero', 'authorisation' ) ),
				);
				break;
			}
		}
		if ( ! $map ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			self::back( 'Colonne du nom introuvable. La première ligne doit contenir les titres de colonnes (ex. « Bezeichnung des Arzneimittels » ou « Nom »).', 'error' );
		}

		$t = Rythmo_DB::t( 'catalog' );
		if ( ! empty( $_POST['replace'] ) ) {
			$wpdb->query( "TRUNCATE TABLE $t" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		$batch = array();
		$count = 0;
		$seen  = array();
		$flush = function () use ( &$batch, $wpdb, $t ) {
			if ( ! $batch ) {
				return;
			}
			$place = array();
			$vals  = array();
			foreach ( $batch as $b ) {
				$place[] = '(%s,%s,%s,%s,%s)';
				array_push( $vals, $b[0], $b[1], $b[2], $b[3], $b[4] );
			}
			$wpdb->query( $wpdb->prepare( "INSERT INTO $t (name, substance, form, dosage, auth_no) VALUES " . implode( ',', $place ), $vals ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			$batch = array();
		};
		$get = function ( $row, $k ) use ( $map ) {
			return ( null !== $map[ $k ] && isset( $row[ $map[ $k ] ] ) ) ? $row[ $map[ $k ] ] : '';
		};
		while ( ( $row = fgetcsv( $fh, 0, $delim ) ) !== false ) {
			$row  = $fix( $row );
			$name = mb_substr( $get( $row, 'name' ), 0, 191 );
			if ( '' === $name ) {
				continue;
			}
			$item = array(
				$name,
				mb_substr( $get( $row, 'substance' ), 0, 255 ),
				mb_substr( $get( $row, 'form' ), 0, 100 ),
				mb_substr( $get( $row, 'dosage' ), 0, 100 ),
				mb_substr( $get( $row, 'auth_no' ), 0, 30 ),
			);
			$key  = md5( implode( '|', $item ) );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$batch[]      = $item;
			$count++;
			if ( count( $batch ) >= 300 ) {
				$flush();
			}
		}
		$flush();
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		self::back( $count . ' médicaments importés dans le catalogue.' );
	}

	/* ---------- Page ---------- */

	public static function page() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$rel       = Rythmo_Updater::release();
		$last_tick = (int) get_option( 'rythmo_last_tick' );
		$cron_url  = rest_url( Rythmo_REST::NS . '/cron' ) . '?key=' . rawurlencode( (string) get_option( 'rythmo_cron_key' ) );
		$catalog   = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Rythmo_DB::t( 'catalog' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$members   = count( get_users( array( 'role' => RYTHMO_ROLE, 'fields' => 'ID' ) ) );
		$devices   = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Rythmo_DB::t( 'push_subs' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$post      = admin_url( 'admin-post.php' );
		?>
		<div class="wrap">
			<h1>Rythmo</h1>
			<?php if ( ! empty( $_GET['rythmo_msg'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-<?php echo esc_attr( sanitize_key( $_GET['rythmo_t'] ?? 'success' ) ); // phpcs:ignore ?> is-dismissible"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['rythmo_msg'] ) ) ); // phpcs:ignore ?></p></div>
			<?php endif; ?>

			<?php if ( ! is_ssl() && 0 !== strpos( home_url(), 'https://' ) ) : ?>
				<div class="notice notice-error"><p><strong>Le site n'est pas en HTTPS.</strong> L'installation de l'appli et les rappels ne fonctionnent qu'en HTTPS.</p></div>
			<?php endif; ?>

			<h2>L'appli</h2>
			<p>Adresse à ouvrir sur le téléphone : <a href="<?php echo esc_url( Rythmo_Install::app_url() ); ?>" target="_blank"><?php echo esc_html( Rythmo_Install::app_url() ); ?></a></p>
			<p><?php echo (int) $members; ?> membre(s) · <?php echo (int) $devices; ?> appareil(s) abonné(s) aux rappels</p>

			<form method="post" action="<?php echo esc_url( $post ); ?>">
				<?php wp_nonce_field( 'rythmo_settings' ); ?>
				<input type="hidden" name="action" value="rythmo_settings">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Inscriptions</th>
						<td><label><input type="checkbox" name="open_registration" value="1" <?php checked( (bool) get_option( 'rythmo_open_registration' ) ); ?>> Tout le monde peut créer un compte depuis l'appli</label></td>
					</tr>
					<tr>
						<th scope="row">Mises à jour</th>
						<td><label><input type="checkbox" name="auto_update" value="1" <?php checked( (bool) get_option( 'rythmo_auto_update' ) ); ?>> Installer automatiquement les nouvelles versions publiées sur GitHub</label>
						<p class="description">Vous pouvez aussi utiliser le lien « Activer les mises à jour auto » dans la liste des extensions.</p></td>
					</tr>
				</table>
				<?php submit_button( 'Enregistrer' ); ?>
			</form>

			<h2>Version</h2>
			<p>Installée : <strong><?php echo esc_html( RYTHMO_VERSION ); ?></strong>
			<?php if ( $rel ) : ?>
				· Dernière sur GitHub : <strong><?php echo esc_html( $rel['version'] ); ?></strong>
			<?php else : ?>
				· Dernière sur GitHub : inconnue
			<?php endif; ?></p>
			<form method="post" action="<?php echo esc_url( $post ); ?>">
				<?php wp_nonce_field( 'rythmo_check_updates' ); ?>
				<input type="hidden" name="action" value="rythmo_check_updates">
				<?php submit_button( 'Vérifier maintenant', 'secondary', 'submit', false ); ?>
			</form>

			<h2>Rappels</h2>
			<p>Dernier passage : <strong><?php echo $last_tick ? esc_html( human_time_diff( $last_tick ) ) . ' ' : 'jamais'; ?></strong><?php echo $last_tick ? '' : ''; ?>
			<?php if ( $last_tick && time() - $last_tick > 300 ) : ?>
				<span style="color:#b32d2e"> — les rappels ne passent pas assez souvent.</span>
			<?php endif; ?></p>
			<p>WP-Cron ne s'exécute que lorsque quelqu'un visite le site. Pour des rappels à l'heure, créez chez votre hébergeur (ou sur cron-job.org) une tâche qui appelle <strong>chaque minute</strong> cette adresse :</p>
			<p><input type="text" class="large-text code" readonly value="<?php echo esc_attr( $cron_url ); ?>" onclick="this.select()"></p>
			<form method="post" action="<?php echo esc_url( $post ); ?>" style="display:inline-block;margin-right:8px">
				<?php wp_nonce_field( 'rythmo_test_push' ); ?>
				<input type="hidden" name="action" value="rythmo_test_push">
				<?php submit_button( 'M\'envoyer une notification de test', 'secondary', 'submit', false ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( $post ); ?>" style="display:inline-block" onsubmit="return confirm('Tous les appareils devront réactiver les rappels. Continuer ?');">
				<?php wp_nonce_field( 'rythmo_regen_keys' ); ?>
				<input type="hidden" name="action" value="rythmo_regen_keys">
				<?php submit_button( 'Régénérer les clés de notification', 'delete', 'submit', false ); ?>
			</form>

			<h2>Catalogue des médicaments</h2>
			<p><?php echo (int) $catalog; ?> médicament(s) dans le catalogue. Aucune posologie n'y figure : chaque utilisateur saisit la sienne d'après son ordonnance.</p>
			<p>Source : la <a href="https://www.swissmedic.ch/swissmedic/fr/home/services/listen_neu.html" target="_blank" rel="noopener">liste des médicaments autorisés de Swissmedic</a> (Excel). Ouvrez-la dans Excel ou LibreOffice, puis enregistrez-la au format CSV et importez-la ici.</p>
			<form method="post" action="<?php echo esc_url( $post ); ?>" enctype="multipart/form-data">
				<?php wp_nonce_field( 'rythmo_import' ); ?>
				<input type="hidden" name="action" value="rythmo_import">
				<p><input type="file" name="csv" accept=".csv,text/csv"></p>
				<p><label><input type="checkbox" name="replace" value="1" checked> Remplacer le catalogue existant</label></p>
				<?php submit_button( 'Importer', 'secondary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}
}

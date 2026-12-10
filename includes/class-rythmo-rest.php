<?php
/**
 * API REST de la webapp : /wp-json/rythmo/v1/...
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Rythmo_REST {

	const NS = 'rythmo/v1';

	public static function register_routes() {
		$auth   = array( __CLASS__, 'logged_in' );
		$public = '__return_true';

		$r = array(
			array( 'auth/login', 'POST', 'login', $public ),
			array( 'auth/register', 'POST', 'register', $public ),
			array( 'auth/lost', 'POST', 'lost_password', $public ),
			array( 'auth/logout', 'POST', 'logout', $auth ),
			array( 'me', 'GET', 'get_me', $auth ),
			array( 'me', 'POST', 'update_me', $auth ),
			array( 'today', 'GET', 'today', $auth ),
			array( 'meds', 'GET', 'list_meds', $auth ),
			array( 'meds', 'POST', 'create_med', $auth ),
			array( 'meds/(?P<id>\d+)', 'PUT', 'update_med', $auth ),
			array( 'meds/(?P<id>\d+)', 'DELETE', 'delete_med', $auth ),
			array( 'doses', 'GET', 'list_doses', $auth ),
			array( 'doses', 'POST', 'create_dose', $auth ),
			array( 'doses/(?P<id>\d+)', 'PUT', 'update_dose', $auth ),
			array( 'doses/(?P<id>\d+)', 'DELETE', 'delete_dose', $auth ),
			array( 'catalog', 'GET', 'catalog', $auth ),
			array( 'carers', 'GET', 'list_carers', $auth ),
			array( 'carers', 'POST', 'invite_carer', $auth ),
			array( 'carers/(?P<id>\d+)', 'PUT', 'update_carer', $auth ),
			array( 'carers/(?P<id>\d+)', 'DELETE', 'delete_carer', $auth ),
			array( 'carers/accept', 'POST', 'accept_carer', $auth ),
			array( 'carers/invite-info', 'GET', 'invite_info', $public ),
			array( 'push/subscribe', 'POST', 'push_subscribe', $auth ),
			array( 'push/unsubscribe', 'POST', 'push_unsubscribe', $auth ),
			array( 'push/test', 'POST', 'push_test', $auth ),
			array( 'account/export', 'GET', 'account_export', $auth ),
			array( 'account/delete', 'POST', 'account_delete', $auth ),
			array( 'cron', 'GET', 'cron', $public ),
		);
		foreach ( $r as $route ) {
			register_rest_route(
				self::NS,
				'/' . $route[0],
				array(
					'methods'             => $route[1],
					'callback'            => array( __CLASS__, $route[2] ),
					'permission_callback' => $route[3],
				)
			);
		}
	}

	/* ---------- Aides ---------- */

	public static function logged_in() {
		return is_user_logged_in();
	}

	protected static function err( $code, $message, $status = 400, $extra = array() ) {
		return new WP_Error( $code, $message, array_merge( array( 'status' => $status ), $extra ) );
	}

	protected static function uid() {
		return get_current_user_id();
	}

	/** Personne concernée (soi par défaut) si l'utilisateur a le droit de la voir. */
	protected static function patient( WP_REST_Request $req ) {
		$uid = self::uid();
		$pid = (int) $req->get_param( 'patient' );
		if ( ! $pid || $pid === $uid ) {
			return $uid;
		}
		return Rythmo_Access::can_view( $uid, $pid ) ? $pid : 0;
	}

	protected static function rate_limited( $bucket, $max, $seconds ) {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key = 'rythmo_rl_' . $bucket . '_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= $max ) {
			return true;
		}
		set_transient( $key, $n + 1, $seconds );
		return false;
	}

	protected static function parse_time( $value ) {
		if ( empty( $value ) ) {
			return time();
		}
		$ts = strtotime( (string) $value );
		return $ts ? $ts : null;
	}

	protected static function med_for( $id, $patient_id ) {
		$med = Rythmo_DB::get_med( $id );
		return ( $med && $med['user_id'] === (int) $patient_id ) ? $med : null;
	}

	/* ---------- Connexion et inscription ---------- */

	public static function login( WP_REST_Request $req ) {
		if ( self::rate_limited( 'login', 8, 15 * MINUTE_IN_SECONDS ) ) {
			return self::err( 'rythmo_rate', 'Trop de tentatives. Réessayez dans 15 minutes.', 429 );
		}
		$login = trim( (string) $req->get_param( 'login' ) );
		$pass  = (string) $req->get_param( 'password' );
		if ( is_email( $login ) ) {
			$u = get_user_by( 'email', $login );
			if ( $u ) {
				$login = $u->user_login;
			}
		}
		$user = wp_signon(
			array(
				'user_login'    => $login,
				'user_password' => $pass,
				'remember'      => true,
			),
			is_ssl()
		);
		if ( is_wp_error( $user ) ) {
			return self::err( 'rythmo_login', 'E-mail ou mot de passe incorrect.', 403 );
		}
		return array( 'ok' => true );
	}

	public static function register( WP_REST_Request $req ) {
		if ( ! get_option( 'rythmo_open_registration' ) ) {
			return self::err( 'rythmo_closed', 'Les inscriptions sont fermées pour le moment.', 403 );
		}
		if ( self::rate_limited( 'register', 5, HOUR_IN_SECONDS ) ) {
			return self::err( 'rythmo_rate', 'Trop de demandes. Réessayez plus tard.', 429 );
		}
		$name    = sanitize_text_field( (string) $req->get_param( 'name' ) );
		$email   = sanitize_email( (string) $req->get_param( 'email' ) );
		$consent = (bool) $req->get_param( 'consent' );
		if ( ! $name || ! is_email( $email ) ) {
			return self::err( 'rythmo_invalid', 'Indiquez votre prénom et une adresse e-mail valide.' );
		}
		if ( ! $consent ) {
			return self::err( 'rythmo_consent', 'Votre accord est nécessaire pour créer un compte.' );
		}
		if ( email_exists( $email ) ) {
			// Même réponse que pour un nouveau compte, pour ne pas révéler qui est inscrit.
			return array( 'ok' => true );
		}
		$base  = sanitize_user( strtolower( strstr( $email, '@', true ) ), true );
		$base  = $base ? $base : 'membre';
		$login = $base;
		$i     = 1;
		while ( username_exists( $login ) ) {
			$login = $base . ( ++$i );
		}
		$id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_email'   => $email,
				'user_pass'    => wp_generate_password( 24, true, true ),
				'first_name'   => $name,
				'display_name' => $name,
				'role'         => RYTHMO_ROLE,
			)
		);
		if ( is_wp_error( $id ) ) {
			return self::err( 'rythmo_register', 'Le compte n\'a pas pu être créé.' );
		}
		update_user_meta( $id, 'rythmo_consent', Rythmo_DB::now() );
		$tz = (string) $req->get_param( 'tz' );
		if ( $tz && in_array( $tz, timezone_identifiers_list(), true ) ) {
			update_user_meta( $id, 'rythmo_tz', $tz );
		}
		// E-mail avec le lien pour choisir son mot de passe : il vérifie aussi l'adresse.
		wp_new_user_notification( $id, null, 'user' );
		return array( 'ok' => true );
	}

	public static function lost_password( WP_REST_Request $req ) {
		if ( self::rate_limited( 'lost', 5, HOUR_IN_SECONDS ) ) {
			return self::err( 'rythmo_rate', 'Trop de demandes. Réessayez plus tard.', 429 );
		}
		$email = sanitize_email( (string) $req->get_param( 'email' ) );
		if ( is_email( $email ) && email_exists( $email ) ) {
			retrieve_password( $email );
		}
		return array( 'ok' => true );
	}

	public static function logout() {
		wp_logout();
		return array( 'ok' => true );
	}

	/* ---------- Profil ---------- */

	public static function get_me() {
		global $wpdb;
		$uid = self::uid();
		$u   = wp_get_current_user();
		return array(
			'id'          => $uid,
			'name'        => Rythmo_Access::display_name( $uid ),
			'email'       => $u->user_email,
			'tz'          => Rythmo_DB::user_tz( $uid )->getName(),
			'quiet_from'  => (string) get_user_meta( $uid, 'rythmo_quiet_from', true ),
			'quiet_to'    => (string) get_user_meta( $uid, 'rythmo_quiet_to', true ),
			'consent'     => Rythmo_DB::iso( get_user_meta( $uid, 'rythmo_consent', true ) ),
			'is_admin'    => current_user_can( 'manage_options' ),
			'following'   => self::following( $uid ),
			'push_count'  => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Rythmo_DB::t( 'push_subs' ) . ' WHERE user_id = %d', $uid ) ),
		);
	}

	public static function update_me( WP_REST_Request $req ) {
		$uid = self::uid();
		if ( null !== $req->get_param( 'name' ) ) {
			$name = sanitize_text_field( (string) $req->get_param( 'name' ) );
			if ( $name ) {
				update_user_meta( $uid, 'first_name', $name );
				wp_update_user(
					array(
						'ID'           => $uid,
						'display_name' => $name,
					)
				);
			}
		}
		$tz = $req->get_param( 'tz' );
		if ( $tz && in_array( $tz, timezone_identifiers_list(), true ) ) {
			update_user_meta( $uid, 'rythmo_tz', $tz );
		}
		foreach ( array( 'quiet_from', 'quiet_to' ) as $k ) {
			$v = $req->get_param( $k );
			if ( null !== $v ) {
				$v = (string) $v;
				update_user_meta( $uid, 'rythmo_' . $k, preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $v ) ? $v : '' );
			}
		}
		if ( $req->get_param( 'consent' ) && ! get_user_meta( $uid, 'rythmo_consent', true ) ) {
			update_user_meta( $uid, 'rythmo_consent', Rythmo_DB::now() );
		}
		return self::get_me();
	}

	protected static function following( $uid ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT patient_id, can_record FROM ' . Rythmo_DB::t( 'carers' ) . " WHERE carer_id = %d AND status = 'active'", $uid ),
			ARRAY_A
		);
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'id'         => (int) $r['patient_id'],
				'name'       => Rythmo_Access::display_name( (int) $r['patient_id'] ),
				'can_record' => (bool) $r['can_record'],
			);
		}
		return $out;
	}

	/* ---------- Journée ---------- */

	public static function today( WP_REST_Request $req ) {
		$pid = self::patient( $req );
		if ( ! $pid ) {
			return self::err( 'rythmo_forbidden', 'Accès refusé.', 403 );
		}
		$now  = time();
		$tz   = Rythmo_DB::user_tz( $pid );
		$meds = array();
		foreach ( Rythmo_DB::get_meds( $pid ) as $m ) {
			$m['status'] = Rythmo_Rules::status( $m, $now, $tz );
			$meds[]      = $m;
		}
		return array(
			'now'     => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
			'patient' => array(
				'id'         => $pid,
				'name'       => Rythmo_Access::display_name( $pid ),
				'self'       => $pid === self::uid(),
				'can_record' => Rythmo_Access::can_record( self::uid(), $pid ),
				'tz'         => $tz->getName(),
			),
			'meds'    => $meds,
		);
	}

	/* ---------- Médicaments ---------- */

	public static function list_meds( WP_REST_Request $req ) {
		$pid = self::patient( $req );
		if ( ! $pid ) {
			return self::err( 'rythmo_forbidden', 'Accès refusé.', 403 );
		}
		return Rythmo_DB::get_meds( $pid, ! $req->get_param( 'all' ) );
	}

	protected static function med_fields( WP_REST_Request $req, $partial = false ) {
		$f = array();
		$p = $req->get_json_params();
		$p = is_array( $p ) ? $p : $req->get_params();

		if ( ! $partial || array_key_exists( 'name', $p ) ) {
			$f['name'] = mb_substr( sanitize_text_field( (string) ( $p['name'] ?? '' ) ), 0, 191 );
			if ( '' === $f['name'] ) {
				return self::err( 'rythmo_invalid', 'Le nom du médicament est obligatoire.' );
			}
		}
		$text = array(
			'dosage'       => 100,
			'form'         => 50,
			'unit'         => 30,
			'instructions' => 255,
		);
		foreach ( $text as $k => $len ) {
			if ( array_key_exists( $k, $p ) ) {
				$f[ $k ] = mb_substr( sanitize_text_field( (string) $p[ $k ] ), 0, $len );
			}
		}
		if ( array_key_exists( 'color', $p ) ) {
			$c          = sanitize_hex_color( (string) $p['color'] );
			$f['color'] = $c ? $c : '#E0533D';
		}
		if ( array_key_exists( 'interval_min', $p ) ) {
			$f['interval_min'] = max( 0, min( 10080, (int) $p['interval_min'] ) );
		}
		foreach ( array( 'max_per_dose', 'max_24h' ) as $k ) {
			if ( array_key_exists( $k, $p ) ) {
				$v       = $p[ $k ];
				$f[ $k ] = ( '' === $v || null === $v ) ? null : max( 0, min( 9999, round( (float) str_replace( ',', '.', (string) $v ), 2 ) ) );
				if ( 0.0 === $f[ $k ] ) {
					$f[ $k ] = null;
				}
			}
		}
		if ( array_key_exists( 'default_qty', $p ) ) {
			$f['default_qty'] = max( 0.25, min( 999, round( (float) str_replace( ',', '.', (string) $p['default_qty'] ), 2 ) ) );
		}
		if ( array_key_exists( 'schedule', $p ) ) {
			$s             = is_array( $p['schedule'] ) ? implode( ',', $p['schedule'] ) : (string) $p['schedule'];
			$f['schedule'] = implode( ',', Rythmo_DB::parse_schedule( $s ) );
		}
		foreach ( array( 'remind_interval', 'remind_schedule', 'active' ) as $k ) {
			if ( array_key_exists( $k, $p ) ) {
				$f[ $k ] = $p[ $k ] ? 1 : 0;
			}
		}
		if ( array_key_exists( 'catalog_id', $p ) ) {
			$f['catalog_id'] = $p['catalog_id'] ? (int) $p['catalog_id'] : null;
		}
		if ( array_key_exists( 'notice_url', $p ) ) {
			$f['notice_url'] = esc_url_raw( (string) $p['notice_url'] );
		}
		if ( array_key_exists( 'sort_order', $p ) ) {
			$f['sort_order'] = (int) $p['sort_order'];
		}
		return $f;
	}

	public static function create_med( WP_REST_Request $req ) {
		global $wpdb;
		$f = self::med_fields( $req );
		if ( is_wp_error( $f ) ) {
			return $f;
		}
		$f['user_id']    = self::uid();
		$f['created_at'] = Rythmo_DB::now();
		$f['updated_at'] = $f['created_at'];
		$wpdb->insert( Rythmo_DB::t( 'meds' ), $f );
		$med = Rythmo_DB::get_med( $wpdb->insert_id );
		return $med ? $med : self::err( 'rythmo_db', 'Enregistrement impossible.', 500 );
	}

	public static function update_med( WP_REST_Request $req ) {
		global $wpdb;
		$med = self::med_for( (int) $req['id'], self::uid() );
		if ( ! $med ) {
			return self::err( 'rythmo_not_found', 'Médicament introuvable.', 404 );
		}
		$f = self::med_fields( $req, true );
		if ( is_wp_error( $f ) ) {
			return $f;
		}
		$f['updated_at'] = Rythmo_DB::now();
		$wpdb->update( Rythmo_DB::t( 'meds' ), $f, array( 'id' => $med['id'] ) );
		return Rythmo_DB::get_med( $med['id'] );
	}

	/** ?mode=archive (par défaut) garde l'historique ; ?mode=delete efface aussi les prises. */
	public static function delete_med( WP_REST_Request $req ) {
		global $wpdb;
		$med = self::med_for( (int) $req['id'], self::uid() );
		if ( ! $med ) {
			return self::err( 'rythmo_not_found', 'Médicament introuvable.', 404 );
		}
		if ( 'delete' === $req->get_param( 'mode' ) ) {
			$wpdb->delete( Rythmo_DB::t( 'doses' ), array( 'med_id' => $med['id'] ) );
			$wpdb->delete( Rythmo_DB::t( 'meds' ), array( 'id' => $med['id'] ) );
		} else {
			$wpdb->update(
				Rythmo_DB::t( 'meds' ),
				array(
					'active'     => 0,
					'updated_at' => Rythmo_DB::now(),
				),
				array( 'id' => $med['id'] )
			);
		}
		return array( 'ok' => true );
	}

	/* ---------- Prises ---------- */

	public static function list_doses( WP_REST_Request $req ) {
		global $wpdb;
		$pid = self::patient( $req );
		if ( ! $pid ) {
			return self::err( 'rythmo_forbidden', 'Accès refusé.', 403 );
		}
		$to   = self::parse_time( $req->get_param( 'to' ) );
		$from = $req->get_param( 'from' ) ? self::parse_time( $req->get_param( 'from' ) ) : $to - 14 * DAY_IN_SECONDS;
		if ( ! $from || ! $to ) {
			return self::err( 'rythmo_invalid', 'Dates invalides.' );
		}
		$sql  = 'SELECT d.*, m.name AS med_name, m.dosage AS med_dosage, m.unit AS med_unit, m.color AS med_color FROM '
			. Rythmo_DB::t( 'doses' ) . ' d JOIN ' . Rythmo_DB::t( 'meds' ) . ' m ON m.id = d.med_id'
			. ' WHERE d.user_id = %d AND d.taken_at >= %s AND d.taken_at <= %s';
		$args = array( $pid, Rythmo_DB::to_sql( $from ), Rythmo_DB::to_sql( $to ) );
		if ( $req->get_param( 'med' ) ) {
			$sql   .= ' AND d.med_id = %d';
			$args[] = (int) $req->get_param( 'med' );
		}
		$sql .= ' ORDER BY d.taken_at DESC, d.id DESC LIMIT 2000';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$d               = Rythmo_DB::cast_dose( $r );
			$d['med_name']   = $r['med_name'];
			$d['med_dosage'] = $r['med_dosage'];
			$d['med_unit']   = $r['med_unit'];
			$d['med_color']  = $r['med_color'];
			$d['by_name']    = ( $d['by_user_id'] && $d['by_user_id'] !== $pid ) ? Rythmo_Access::display_name( $d['by_user_id'] ) : '';
			unset( $d['ts'] );
			$out[] = $d;
		}
		return $out;
	}

	protected static function save_dose( WP_REST_Request $req, $existing = null ) {
		global $wpdb;
		$uid = self::uid();
		$now = time();

		if ( $existing ) {
			$med = Rythmo_DB::get_med( $existing['med_id'] );
		} else {
			$med = Rythmo_DB::get_med( (int) $req->get_param( 'med_id' ) );
		}
		if ( ! $med || ! Rythmo_Access::can_record( $uid, $med['user_id'] ) ) {
			return self::err( 'rythmo_forbidden', 'Vous ne pouvez pas noter de prise pour ce médicament.', 403 );
		}

		$qty = $req->get_param( 'qty' );
		$qty = ( null === $qty || '' === $qty ) ? ( $existing ? $existing['qty'] : $med['default_qty'] ) : (float) str_replace( ',', '.', (string) $qty );
		if ( $qty <= 0 || $qty > 999 ) {
			return self::err( 'rythmo_invalid', 'Quantité invalide.' );
		}
		$at_param = $req->get_param( 'taken_at' );
		$at       = $at_param ? self::parse_time( $at_param ) : ( $existing ? $existing['ts'] : $now );
		if ( ! $at ) {
			return self::err( 'rythmo_invalid', 'Heure invalide.' );
		}
		if ( $at > $now + 5 * MINUTE_IN_SECONDS ) {
			return self::err( 'rythmo_future', 'Une prise ne peut pas être notée dans le futur.' );
		}

		$warnings = Rythmo_Rules::check( $med, $qty, $at, $existing ? $existing['id'] : 0 );
		$blocking = Rythmo_Rules::blocking( $warnings );
		if ( $blocking && ! $req->get_param( 'confirm' ) ) {
			return self::err( 'rythmo_confirm', 'Confirmation nécessaire.', 409, array( 'warnings' => $warnings ) );
		}

		$note = mb_substr( sanitize_text_field( (string) $req->get_param( 'note' ) ), 0, 255 );
		$row  = array(
			'qty'        => $qty,
			'taken_at'   => Rythmo_DB::to_sql( $at ),
			'late_entry' => ( $now - $at > 10 * MINUTE_IN_SECONDS ) ? 1 : 0,
			'forced'     => $blocking ? 1 : 0,
		);
		if ( null !== $req->get_param( 'note' ) || ! $existing ) {
			$row['note'] = $note;
		}

		if ( $existing ) {
			$wpdb->update( Rythmo_DB::t( 'doses' ), $row, array( 'id' => $existing['id'] ) );
			$id = $existing['id'];
		} else {
			$row['user_id']    = $med['user_id'];
			$row['med_id']     = $med['id'];
			$row['by_user_id'] = $uid;
			$row['created_at'] = Rythmo_DB::now();
			$wpdb->insert( Rythmo_DB::t( 'doses' ), $row );
			$id = (int) $wpdb->insert_id;
		}
		return array(
			'id'       => $id,
			'warnings' => $warnings,
			'status'   => Rythmo_Rules::status( $med, time(), Rythmo_DB::user_tz( $med['user_id'] ) ),
		);
	}

	protected static function dose_row( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Rythmo_DB::t( 'doses' ) . ' WHERE id = %d', $id ), ARRAY_A );
		return $row ? Rythmo_DB::cast_dose( $row ) : null;
	}

	public static function create_dose( WP_REST_Request $req ) {
		return self::save_dose( $req );
	}

	public static function update_dose( WP_REST_Request $req ) {
		$d = self::dose_row( (int) $req['id'] );
		if ( ! $d || ! Rythmo_Access::can_record( self::uid(), $d['user_id'] ) ) {
			return self::err( 'rythmo_not_found', 'Prise introuvable.', 404 );
		}
		return self::save_dose( $req, $d );
	}

	public static function delete_dose( WP_REST_Request $req ) {
		global $wpdb;
		$d = self::dose_row( (int) $req['id'] );
		if ( ! $d || ! Rythmo_Access::can_record( self::uid(), $d['user_id'] ) ) {
			return self::err( 'rythmo_not_found', 'Prise introuvable.', 404 );
		}
		$wpdb->delete( Rythmo_DB::t( 'doses' ), array( 'id' => $d['id'] ) );
		return array( 'ok' => true );
	}

	/* ---------- Catalogue ---------- */

	public static function catalog( WP_REST_Request $req ) {
		global $wpdb;
		$q = trim( sanitize_text_field( (string) $req->get_param( 'q' ) ) );
		if ( mb_strlen( $q ) < 2 ) {
			return array();
		}
		$t    = Rythmo_DB::t( 'catalog' );
		$like = $wpdb->esc_like( $q );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, name, substance, form, dosage, auth_no FROM $t
				WHERE name LIKE %s OR substance LIKE %s
				ORDER BY (name LIKE %s) DESC, name ASC LIMIT 20",
				'%' . $like . '%',
				'%' . $like . '%',
				$like . '%'
			),
			ARRAY_A
		);
		return $rows ? $rows : array();
	}

	/* ---------- Proches aidants ---------- */

	public static function list_carers() {
		global $wpdb;
		$uid  = self::uid();
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . Rythmo_DB::t( 'carers' ) . " WHERE patient_id = %d AND status IN ('pending','active') ORDER BY invited_at DESC", $uid ),
			ARRAY_A
		);
		$mine = array();
		foreach ( (array) $rows as $r ) {
			$mine[] = array(
				'id'         => (int) $r['id'],
				'email'      => $r['email'],
				'name'       => $r['carer_id'] ? Rythmo_Access::display_name( (int) $r['carer_id'] ) : '',
				'status'     => $r['status'],
				'can_record' => (bool) $r['can_record'],
				'invited_at' => Rythmo_DB::iso( $r['invited_at'] ),
			);
		}
		$following = array();
		$rows      = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . Rythmo_DB::t( 'carers' ) . " WHERE carer_id = %d AND status = 'active'", $uid ),
			ARRAY_A
		);
		foreach ( (array) $rows as $r ) {
			$following[] = array(
				'id'         => (int) $r['id'],
				'patient_id' => (int) $r['patient_id'],
				'name'       => Rythmo_Access::display_name( (int) $r['patient_id'] ),
				'can_record' => (bool) $r['can_record'],
			);
		}
		return array(
			'carers'    => $mine,
			'following' => $following,
		);
	}

	public static function invite_carer( WP_REST_Request $req ) {
		global $wpdb;
		$uid   = self::uid();
		$email = sanitize_email( (string) $req->get_param( 'email' ) );
		if ( ! is_email( $email ) ) {
			return self::err( 'rythmo_invalid', 'Adresse e-mail invalide.' );
		}
		if ( strtolower( $email ) === strtolower( wp_get_current_user()->user_email ) ) {
			return self::err( 'rythmo_invalid', 'Vous ne pouvez pas vous inviter vous-même.' );
		}
		if ( self::rate_limited( 'invite_' . $uid, 10, DAY_IN_SECONDS ) ) {
			return self::err( 'rythmo_rate', 'Trop d\'invitations aujourd\'hui.', 429 );
		}
		$token = wp_generate_password( 40, false );
		$wpdb->insert(
			Rythmo_DB::t( 'carers' ),
			array(
				'patient_id' => $uid,
				'email'      => $email,
				'can_record' => $req->get_param( 'can_record' ) ? 1 : 0,
				'token'      => $token,
				'status'     => 'pending',
				'invited_at' => Rythmo_DB::now(),
			)
		);
		$name = Rythmo_Access::display_name( $uid );
		$link = Rythmo_Install::app_url( array( 'invite' => $token ) );
		wp_mail(
			$email,
			sprintf( '%s vous invite comme proche aidant sur Rythmo', $name ),
			sprintf(
				"Bonjour,\n\n%s vous invite à suivre ses prises de médicaments sur Rythmo, comme proche aidant.\n\nPour accepter, ouvrez ce lien (et créez un compte si vous n'en avez pas) :\n%s\n\nSi vous ne connaissez pas cette personne, ignorez simplement cet e-mail.\n",
				$name,
				$link
			)
		);
		return self::list_carers();
	}

	public static function update_carer( WP_REST_Request $req ) {
		global $wpdb;
		$wpdb->update(
			Rythmo_DB::t( 'carers' ),
			array( 'can_record' => $req->get_param( 'can_record' ) ? 1 : 0 ),
			array(
				'id'         => (int) $req['id'],
				'patient_id' => self::uid(),
			)
		);
		return self::list_carers();
	}

	/** La personne retire un aidant, ou l'aidant arrête de suivre quelqu'un. */
	public static function delete_carer( WP_REST_Request $req ) {
		global $wpdb;
		$uid = self::uid();
		$id  = (int) $req['id'];
		$t   = Rythmo_DB::t( 'carers' );
		$wpdb->query( $wpdb->prepare( "UPDATE $t SET status = 'revoked' WHERE id = %d AND (patient_id = %d OR carer_id = %d)", $id, $uid, $uid ) );
		return self::list_carers();
	}

	public static function invite_info( WP_REST_Request $req ) {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT patient_id FROM ' . Rythmo_DB::t( 'carers' ) . " WHERE token = %s AND status = 'pending'", (string) $req->get_param( 'token' ) ),
			ARRAY_A
		);
		if ( ! $row ) {
			return self::err( 'rythmo_not_found', 'Invitation introuvable ou déjà utilisée.', 404 );
		}
		return array( 'name' => Rythmo_Access::display_name( (int) $row['patient_id'] ) );
	}

	public static function accept_carer( WP_REST_Request $req ) {
		global $wpdb;
		$uid = self::uid();
		$t   = Rythmo_DB::t( 'carers' );
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM $t WHERE token = %s AND status = 'pending'", (string) $req->get_param( 'token' ) ),
			ARRAY_A
		);
		if ( ! $row ) {
			return self::err( 'rythmo_not_found', 'Invitation introuvable ou déjà utilisée.', 404 );
		}
		if ( (int) $row['patient_id'] === $uid ) {
			return self::err( 'rythmo_invalid', 'Cette invitation vient de votre propre compte.' );
		}
		// Un seul lien actif par paire.
		$wpdb->query( $wpdb->prepare( "UPDATE $t SET status = 'revoked' WHERE patient_id = %d AND carer_id = %d AND status = 'active'", $row['patient_id'], $uid ) );
		$wpdb->update(
			$t,
			array(
				'carer_id'    => $uid,
				'status'      => 'active',
				'accepted_at' => Rythmo_DB::now(),
				'token'       => wp_generate_password( 40, false ),
			),
			array( 'id' => $row['id'] )
		);
		return array(
			'ok'         => true,
			'patient_id' => (int) $row['patient_id'],
			'name'       => Rythmo_Access::display_name( (int) $row['patient_id'] ),
		);
	}

	/* ---------- Notifications ---------- */

	public static function push_subscribe( WP_REST_Request $req ) {
		$endpoint = esc_url_raw( (string) $req->get_param( 'endpoint' ) );
		$keys     = (array) $req->get_param( 'keys' );
		if ( ! $endpoint || 0 !== strpos( $endpoint, 'https://' ) || empty( $keys['p256dh'] ) || empty( $keys['auth'] ) ) {
			return self::err( 'rythmo_invalid', 'Abonnement invalide.' );
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		Rythmo_Push::save_subscription( self::uid(), $endpoint, sanitize_text_field( $keys['p256dh'] ), sanitize_text_field( $keys['auth'] ), $ua );
		return array( 'ok' => true );
	}

	public static function push_unsubscribe( WP_REST_Request $req ) {
		Rythmo_Push::delete_subscription( self::uid(), (string) $req->get_param( 'endpoint' ) );
		return array( 'ok' => true );
	}

	public static function push_test() {
		$n = Rythmo_Push::send_to_user(
			self::uid(),
			array(
				'title' => 'Rythmo',
				'body'  => 'Les rappels fonctionnent sur cet appareil.',
				'url'   => Rythmo_Install::app_url(),
				'tag'   => 'test',
			)
		);
		return array( 'sent' => $n );
	}

	/* ---------- Compte ---------- */

	public static function account_export() {
		global $wpdb;
		$uid = self::uid();
		return array(
			'exported_at' => gmdate( 'c' ),
			'profile'     => self::get_me(),
			'medications' => Rythmo_DB::get_meds( $uid, false ),
			'doses'       => $wpdb->get_results( $wpdb->prepare( 'SELECT id, med_id, taken_at, qty, late_entry, forced, by_user_id, note FROM ' . Rythmo_DB::t( 'doses' ) . ' WHERE user_id = %d ORDER BY taken_at', $uid ), ARRAY_A ),
			'carers'      => self::list_carers(),
		);
	}

	public static function account_delete( WP_REST_Request $req ) {
		global $wpdb;
		if ( 'SUPPRIMER' !== (string) $req->get_param( 'confirm' ) ) {
			return self::err( 'rythmo_invalid', 'Tapez SUPPRIMER pour confirmer.' );
		}
		$uid = self::uid();
		if ( user_can( $uid, 'manage_options' ) ) {
			return self::err( 'rythmo_admin', 'Un compte administrateur ne peut pas être supprimé depuis l\'appli.', 403 );
		}
		$wpdb->delete( Rythmo_DB::t( 'doses' ), array( 'user_id' => $uid ) );
		$wpdb->delete( Rythmo_DB::t( 'meds' ), array( 'user_id' => $uid ) );
		$wpdb->delete( Rythmo_DB::t( 'carers' ), array( 'patient_id' => $uid ) );
		$wpdb->delete( Rythmo_DB::t( 'carers' ), array( 'carer_id' => $uid ) );
		$wpdb->delete( Rythmo_DB::t( 'push_subs' ), array( 'user_id' => $uid ) );
		$wpdb->delete( Rythmo_DB::t( 'notif_log' ), array( 'user_id' => $uid ) );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_logout();
		wp_delete_user( $uid );
		return array( 'ok' => true );
	}

	/* ---------- Tâche planifiée appelée par un cron externe ---------- */

	public static function cron( WP_REST_Request $req ) {
		$key = (string) get_option( 'rythmo_cron_key' );
		if ( ! $key || ! hash_equals( $key, (string) $req->get_param( 'key' ) ) ) {
			return self::err( 'rythmo_forbidden', 'Clé invalide.', 403 );
		}
		Rythmo_Reminders::run();
		return array(
			'ok'  => true,
			'at'  => gmdate( 'c' ),
		);
	}
}

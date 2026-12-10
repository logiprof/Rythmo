<?php
/**
 * Rappels, exécutés chaque minute (WP-Cron ou cron serveur) :
 * - fin de l'intervalle : « vous pouvez reprendre X » ;
 * - heures prévues : « c'est l'heure de X » ;
 * - prise oubliée : relance après 30 min, puis alerte aux aidants après 1 h.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Rythmo_Reminders {

	const WINDOW         = 20 * 60;  // Un rappel en retard de plus de 20 min n'est plus envoyé.
	const REMIND_LATE    = 30 * 60;  // Relance de l'utilisateur.
	const REMIND_CARERS  = 60 * 60;  // Alerte aux aidants.

	public static function cron_schedules( $s ) {
		$s['rythmo_minute'] = array(
			'interval' => 60,
			'display'  => 'Rythmo : chaque minute',
		);
		return $s;
	}

	/** Évite deux exécutions en même temps (cron serveur + WP-Cron). */
	public static function run() {
		if ( get_transient( 'rythmo_tick_lock' ) ) {
			return;
		}
		set_transient( 'rythmo_tick_lock', 1, 50 );
		try {
			self::tick( time() );
		} finally {
			delete_transient( 'rythmo_tick_lock' );
			update_option( 'rythmo_last_tick', time(), false );
		}
	}

	/** Enregistre un envoi ; faux s'il a déjà eu lieu. */
	protected static function once( $user_id, $med_id, $kind, $key ) {
		global $wpdb;
		$ok = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . Rythmo_DB::t( 'notif_log' ) . ' (user_id, med_id, kind, ref_key, created_at) VALUES (%d, %d, %s, %s, %s)',
				$user_id,
				$med_id,
				$kind,
				$key,
				Rythmo_DB::now()
			)
		);
		return 1 === (int) $ok;
	}

	protected static function in_quiet_hours( $user_id, $now, $tz ) {
		$from = get_user_meta( $user_id, 'rythmo_quiet_from', true );
		$to   = get_user_meta( $user_id, 'rythmo_quiet_to', true );
		if ( ! $from || ! $to || $from === $to ) {
			return false;
		}
		$hm = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $tz )->format( 'H:i' );
		return ( $from < $to ) ? ( $hm >= $from && $hm < $to ) : ( $hm >= $from || $hm < $to );
	}

	protected static function label( $med ) {
		return trim( $med['name'] . ' ' . $med['dosage'] );
	}

	public static function tick( $now ) {
		global $wpdb;
		$users = $wpdb->get_col(
			'SELECT DISTINCT user_id FROM ' . Rythmo_DB::t( 'meds' ) . ' WHERE active = 1 AND (remind_interval = 1 OR remind_schedule = 1)'
		);
		$url   = Rythmo_Install::app_url();

		foreach ( (array) $users as $uid ) {
			$uid   = (int) $uid;
			$tz    = Rythmo_DB::user_tz( $uid );
			$quiet = self::in_quiet_hours( $uid, $now, $tz );
			$name  = Rythmo_Access::display_name( $uid );

			foreach ( Rythmo_DB::get_meds( $uid ) as $med ) {
				$st = Rythmo_Rules::status( $med, $now, $tz );

				// 1. Fin de l'intervalle (médicaments sans heures prévues, ou si demandé).
				if ( $med['remind_interval'] && $med['interval_min'] > 0 && $st['last_dose'] ) {
					$ready = strtotime( $st['last_dose']['taken_at'] ) + $med['interval_min'] * 60;
					if ( $now >= $ready && $now - $ready < self::WINDOW && ! $quiet
						&& self::once( $uid, $med['id'], 'interval', (string) $st['last_dose']['id'] ) ) {
						$msg = $st['can_take_at']
							? 'L\'intervalle est écoulé, mais la dose maximale sur 24 h est atteinte.'
							: 'L\'intervalle minimum est écoulé : vous pouvez reprendre ce médicament si besoin.';
						Rythmo_Push::send_to_user(
							$uid,
							array(
								'title' => self::label( $med ),
								'body'  => $msg,
								'url'   => $url,
								'tag'   => 'interval-' . $med['id'],
							)
						);
					}
				}

				// 2 à 4. Heures prévues.
				if ( ! $med['remind_schedule'] ) {
					continue;
				}
				foreach ( $st['slots'] as $slot ) {
					if ( 'done' === $slot['state'] ) {
						continue;
					}
					$key = gmdate( 'Ymd-Hi', $slot['ts'] );

					if ( $now >= $slot['ts'] && $now - $slot['ts'] < self::WINDOW && ! $quiet
						&& self::once( $uid, $med['id'], 'slot', $key ) ) {
						Rythmo_Push::send_to_user(
							$uid,
							array(
								'title' => 'C\'est l\'heure : ' . self::label( $med ),
								'body'  => 'Prise prévue à ' . $slot['time'] . ( $med['instructions'] ? ' · ' . $med['instructions'] : '' ),
								'url'   => $url,
								'tag'   => 'slot-' . $med['id'],
							)
						);
					}

					$late = $slot['ts'] + self::REMIND_LATE;
					if ( $now >= $late && $now - $late < self::WINDOW && ! $quiet
						&& self::once( $uid, $med['id'], 'late', $key ) ) {
						Rythmo_Push::send_to_user(
							$uid,
							array(
								'title' => 'Prise oubliée ? ' . self::label( $med ),
								'body'  => 'Prévue à ' . $slot['time'] . ', pas encore notée.',
								'url'   => $url,
								'tag'   => 'slot-' . $med['id'],
							)
						);
					}

					$alert = $slot['ts'] + self::REMIND_CARERS;
					if ( $now >= $alert && $now - $alert < self::WINDOW
						&& self::once( $uid, $med['id'], 'carers', $key ) ) {
						foreach ( Rythmo_Access::active_carers( $uid ) as $carer ) {
							Rythmo_Push::send_to_user(
								$carer,
								array(
									'title' => $name . ' : prise non notée',
									'body'  => self::label( $med ) . ' était prévu à ' . $slot['time'] . '.',
									'url'   => add_query_arg( 'patient', $uid, $url ),
									'tag'   => 'carer-' . $uid . '-' . $med['id'],
								)
							);
						}
					}
				}
			}
		}

		// Nettoyage du journal des envois (plus de 3 jours).
		$wpdb->query(
			$wpdb->prepare( 'DELETE FROM ' . Rythmo_DB::t( 'notif_log' ) . ' WHERE created_at < %s', Rythmo_DB::to_sql( $now - 3 * DAY_IN_SECONDS ) )
		);
	}
}

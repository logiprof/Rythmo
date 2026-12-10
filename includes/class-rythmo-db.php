<?php
/**
 * Accès aux tables et petites aides de date.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Rythmo_DB {

	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'rythmo_' . $name;
	}

	/** Date UTC au format MySQL. */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/** Timestamp -> DATETIME UTC. */
	public static function to_sql( $ts ) {
		return gmdate( 'Y-m-d H:i:s', (int) $ts );
	}

	/** DATETIME UTC -> timestamp. */
	public static function to_ts( $sql ) {
		if ( empty( $sql ) ) {
			return null;
		}
		return (int) strtotime( $sql . ' UTC' );
	}

	/** DATETIME UTC -> ISO 8601 (Z). */
	public static function iso( $sql ) {
		if ( empty( $sql ) ) {
			return null;
		}
		return gmdate( 'Y-m-d\TH:i:s\Z', self::to_ts( $sql ) );
	}

	/** Fuseau horaire de l'utilisateur. */
	public static function user_tz( $user_id ) {
		$tz = get_user_meta( $user_id, 'rythmo_tz', true );
		if ( $tz ) {
			try {
				return new DateTimeZone( $tz );
			} catch ( Exception $e ) {
				// Fuseau invalide : on retombe sur celui du site.
			}
		}
		return wp_timezone();
	}

	public static function get_med( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'meds' ) . ' WHERE id = %d', $id ), ARRAY_A );
		return $row ? self::cast_med( $row ) : null;
	}

	public static function get_meds( $user_id, $active_only = true ) {
		global $wpdb;
		$sql = 'SELECT * FROM ' . self::t( 'meds' ) . ' WHERE user_id = %d';
		if ( $active_only ) {
			$sql .= ' AND active = 1';
		}
		$sql .= ' ORDER BY sort_order ASC, name ASC';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $user_id ), ARRAY_A );
		return array_map( array( __CLASS__, 'cast_med' ), $rows ? $rows : array() );
	}

	public static function cast_med( $row ) {
		return array(
			'id'               => (int) $row['id'],
			'user_id'          => (int) $row['user_id'],
			'catalog_id'       => $row['catalog_id'] ? (int) $row['catalog_id'] : null,
			'name'             => $row['name'],
			'dosage'           => $row['dosage'],
			'form'             => $row['form'],
			'unit'             => $row['unit'],
			'color'            => $row['color'],
			'instructions'     => $row['instructions'],
			'interval_min'     => (int) $row['interval_min'],
			'max_per_dose'     => null === $row['max_per_dose'] ? null : (float) $row['max_per_dose'],
			'max_24h'          => null === $row['max_24h'] ? null : (float) $row['max_24h'],
			'default_qty'      => (float) $row['default_qty'],
			'schedule'         => self::parse_schedule( $row['schedule'] ),
			'remind_interval'  => (bool) $row['remind_interval'],
			'remind_schedule'  => (bool) $row['remind_schedule'],
			'active'           => (bool) $row['active'],
			'notice_url'       => $row['notice_url'],
		);
	}

	public static function parse_schedule( $str ) {
		$out = array();
		foreach ( explode( ',', (string) $str ) as $t ) {
			$t = trim( $t );
			if ( preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $t ) ) {
				$out[] = $t;
			}
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	/** Prises d'un médicament entre deux timestamps (inclus), triées par date. */
	public static function doses_for_med( $med_id, $from_ts, $to_ts ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::t( 'doses' ) . ' WHERE med_id = %d AND taken_at >= %s AND taken_at <= %s ORDER BY taken_at ASC, id ASC',
				$med_id,
				self::to_sql( $from_ts ),
				self::to_sql( $to_ts )
			),
			ARRAY_A
		);
		return array_map( array( __CLASS__, 'cast_dose' ), $rows ? $rows : array() );
	}

	public static function last_dose_before( $med_id, $ts, $exclude_id = 0 ) {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . self::t( 'doses' ) . ' WHERE med_id = %d AND taken_at <= %s AND id <> %d ORDER BY taken_at DESC, id DESC LIMIT 1',
				$med_id,
				self::to_sql( $ts ),
				$exclude_id
			),
			ARRAY_A
		);
		return $row ? self::cast_dose( $row ) : null;
	}

	public static function cast_dose( $row ) {
		return array(
			'id'         => (int) $row['id'],
			'user_id'    => (int) $row['user_id'],
			'med_id'     => (int) $row['med_id'],
			'taken_at'   => self::iso( $row['taken_at'] ),
			'ts'         => self::to_ts( $row['taken_at'] ),
			'qty'        => (float) $row['qty'],
			'late_entry' => (bool) $row['late_entry'],
			'forced'     => (bool) $row['forced'],
			'by_user_id' => (int) $row['by_user_id'],
			'note'       => $row['note'],
		);
	}
}

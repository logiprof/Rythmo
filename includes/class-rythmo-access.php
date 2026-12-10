<?php
/**
 * Droits d'accès : chaque utilisateur voit ses données ; un proche aidant actif voit
 * celles de la personne qui l'a invité et, si elle l'a permis, peut noter une prise.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Rythmo_Access {

	/** Lien aidant actif entre $carer_id et $patient_id, ou null. */
	public static function link( $carer_id, $patient_id ) {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . Rythmo_DB::t( 'carers' ) . " WHERE carer_id = %d AND patient_id = %d AND status = 'active' LIMIT 1",
				$carer_id,
				$patient_id
			),
			ARRAY_A
		);
		return $row ? $row : null;
	}

	public static function can_view( $user_id, $patient_id ) {
		if ( ! $user_id ) {
			return false;
		}
		if ( (int) $user_id === (int) $patient_id ) {
			return true;
		}
		return (bool) self::link( $user_id, $patient_id );
	}

	public static function can_record( $user_id, $patient_id ) {
		if ( ! $user_id ) {
			return false;
		}
		if ( (int) $user_id === (int) $patient_id ) {
			return true;
		}
		$l = self::link( $user_id, $patient_id );
		return $l && (int) $l['can_record'] === 1;
	}

	/** Aidants actifs d'un utilisateur (ids). */
	public static function active_carers( $patient_id ) {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					'SELECT carer_id FROM ' . Rythmo_DB::t( 'carers' ) . " WHERE patient_id = %d AND status = 'active' AND carer_id IS NOT NULL",
					$patient_id
				)
			)
		);
	}

	/** Prénom ou nom affiché. */
	public static function display_name( $user_id ) {
		$u = get_userdata( $user_id );
		if ( ! $u ) {
			return '';
		}
		$first = get_user_meta( $user_id, 'first_name', true );
		return $first ? $first : $u->display_name;
	}
}

<?php
/**
 * Règles de prise : intervalle minimum, dose maximale par prise et sur 24 h glissantes,
 * plan du jour (heures prévues, retards).
 *
 * Les fonctions « pures » (status_from, check_from) reçoivent les prises en paramètre
 * pour pouvoir être testées sans base de données.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Rythmo_Rules {

	const DAY      = 86400;
	const NEAR_PCT = 0.8;   // Message orange dès 80 % du maximum sur 24 h.
	const LATE_MIN = 30;    // Une prise prévue est « en retard » 30 min après l'heure.

	/** Durée lisible : 85 -> « 1 h 25 min ». */
	public static function human_minutes( $min ) {
		$min = max( 0, (int) ceil( $min ) );
		$h   = intdiv( $min, 60 );
		$m   = $min % 60;
		if ( $h && $m ) {
			return $h . ' h ' . $m . ' min';
		}
		if ( $h ) {
			return $h . ' h';
		}
		return $m . ' min';
	}

	public static function fmt_qty( $q ) {
		$q = round( (float) $q, 2 );
		return rtrim( rtrim( number_format( $q, 2, ',', '' ), '0' ), ',' );
	}

	/**
	 * Moment le plus tôt où l'on peut reprendre $qty sans dépasser $max sur 24 h glissantes.
	 *
	 * @param array $doses Prises (avec 'ts' et 'qty') des dernières 24 h, triées par date.
	 */
	public static function free_24h_at( $doses, $max, $qty, $now ) {
		$window = array();
		$total  = 0.0;
		foreach ( $doses as $d ) {
			if ( $d['ts'] > $now - self::DAY && $d['ts'] <= $now ) {
				$window[] = $d;
				$total   += $d['qty'];
			}
		}
		if ( $total + $qty <= $max + 1e-9 ) {
			return null;
		}
		foreach ( $window as $d ) {
			$total -= $d['qty'];
			if ( $total + $qty <= $max + 1e-9 ) {
				return $d['ts'] + self::DAY;
			}
		}
		return $now + self::DAY;
	}

	/**
	 * État d'un médicament à l'instant $now.
	 *
	 * @param array        $med   Médicament (cast_med).
	 * @param array        $doses Prises depuis au moins 24 h et depuis minuit local, triées.
	 * @param array|null   $last  Dernière prise avant $now (peut être plus ancienne que 24 h).
	 * @param int          $now   Timestamp.
	 * @param DateTimeZone $tz    Fuseau de l'utilisateur.
	 */
	public static function status_from( $med, $doses, $last, $now, $tz ) {
		$total24 = 0.0;
		foreach ( $doses as $d ) {
			if ( $d['ts'] > $now - self::DAY && $d['ts'] <= $now ) {
				$total24 += $d['qty'];
			}
		}

		$next_interval = null;
		if ( $last && $med['interval_min'] > 0 ) {
			$t = $last['ts'] + $med['interval_min'] * 60;
			if ( $t > $now ) {
				$next_interval = $t;
			}
		}

		$free24 = null;
		if ( null !== $med['max_24h'] && $med['max_24h'] > 0 ) {
			$free24 = self::free_24h_at( $doses, $med['max_24h'], max( 0.01, $med['default_qty'] ), $now );
		}

		$can_take_at = null;
		$reason      = null;
		if ( $next_interval || $free24 ) {
			if ( $free24 && ( ! $next_interval || $free24 > $next_interval ) ) {
				$can_take_at = $free24;
				$reason      = 'max_24h';
			} else {
				$can_take_at = $next_interval;
				$reason      = 'interval';
			}
		}

		return array(
			'last_dose'     => $last ? array(
				'id'       => $last['id'],
				'taken_at' => gmdate( 'Y-m-d\TH:i:s\Z', $last['ts'] ),
				'qty'      => $last['qty'],
			) : null,
			'interval_end'  => $next_interval ? gmdate( 'Y-m-d\TH:i:s\Z', $next_interval ) : null,
			'can_take_at'   => $can_take_at ? gmdate( 'Y-m-d\TH:i:s\Z', $can_take_at ) : null,
			'wait_reason'   => $reason,
			'total_24h'     => round( $total24, 2 ),
			'max_24h'       => $med['max_24h'],
			'near_max'      => ( $med['max_24h'] && $total24 >= self::NEAR_PCT * $med['max_24h'] ),
			'slots'         => self::slots_from( $med, $doses, $now, $tz ),
		);
	}

	/** Bornes du jour local (timestamps). */
	public static function day_bounds( $now, $tz ) {
		$d     = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $tz );
		$start = $d->setTime( 0, 0, 0 );
		$end   = $start->modify( '+1 day' );
		return array( $start->getTimestamp(), $end->getTimestamp(), $start );
	}

	/**
	 * Plan du jour : chaque heure prévue est « faite » si une prise tombe dans sa fenêtre
	 * [heure − 60 min ; heure suivante − 60 min[ (la dernière va jusqu'à minuit).
	 */
	public static function slots_from( $med, $doses, $now, $tz ) {
		if ( empty( $med['schedule'] ) ) {
			return array();
		}
		list( $day_start, $day_end, $start_dt ) = self::day_bounds( $now, $tz );
		$times = array();
		foreach ( $med['schedule'] as $hm ) {
			list( $h, $m ) = array_map( 'intval', explode( ':', $hm ) );
			$times[]       = array( $hm, $start_dt->setTime( $h, $m )->getTimestamp() );
		}
		$out   = array();
		$count = count( $times );
		for ( $i = 0; $i < $count; $i++ ) {
			list( $hm, $ts ) = $times[ $i ];
			$from            = max( $day_start, $ts - 3600 );
			$to              = ( $i + 1 < $count ) ? $times[ $i + 1 ][1] - 3600 : $day_end;
			$done            = null;
			foreach ( $doses as $d ) {
				if ( $d['ts'] >= $from && $d['ts'] < $to ) {
					$done = $d;
					break;
				}
			}
			if ( $done ) {
				$state = 'done';
			} elseif ( $now >= $ts + self::LATE_MIN * 60 ) {
				$state = 'late';
			} elseif ( $now >= $ts ) {
				$state = 'due';
			} else {
				$state = 'upcoming';
			}
			$out[] = array(
				'time'  => $hm,
				'at'    => gmdate( 'Y-m-d\TH:i:s\Z', $ts ),
				'state' => $state,
				'ts'    => $ts,
			);
		}
		return $out;
	}

	/**
	 * Contrôles avant d'enregistrer une prise.
	 *
	 * @param array      $med    Médicament.
	 * @param float      $qty    Quantité prise.
	 * @param int        $at     Moment de la prise.
	 * @param array      $doses  Prises dans les 24 h précédant $at (autres que celle modifiée).
	 * @param array|null $prev   Prise précédente avant $at (autre que celle modifiée).
	 * @return array Liste d'alertes : code, level (danger|warning), message.
	 */
	public static function check_from( $med, $qty, $at, $doses, $prev ) {
		$w    = array();
		$unit = $med['unit'] ? $med['unit'] : 'unité';

		if ( $prev && $med['interval_min'] > 0 ) {
			$ready = $prev['ts'] + $med['interval_min'] * 60;
			if ( $at < $ready ) {
				$left = ( $ready - $at ) / 60;
				$w[]  = array(
					'code'    => 'too_early',
					'level'   => 'warning',
					'message' => sprintf(
						'Trop tôt : l\'intervalle minimum est de %s. Encore %s à attendre.',
						self::human_minutes( $med['interval_min'] ),
						self::human_minutes( $left )
					),
				);
			}
		}

		if ( null !== $med['max_per_dose'] && $med['max_per_dose'] > 0 && $qty > $med['max_per_dose'] + 1e-9 ) {
			$w[] = array(
				'code'    => 'over_per_dose',
				'level'   => 'danger',
				'message' => sprintf(
					'Dose par prise dépassée : %s %s au lieu de %s au maximum.',
					self::fmt_qty( $qty ),
					$unit,
					self::fmt_qty( $med['max_per_dose'] )
				),
			);
		}

		if ( null !== $med['max_24h'] && $med['max_24h'] > 0 ) {
			$total = 0.0;
			foreach ( $doses as $d ) {
				if ( $d['ts'] > $at - self::DAY && $d['ts'] <= $at ) {
					$total += $d['qty'];
				}
			}
			$after = $total + $qty;
			if ( $after > $med['max_24h'] + 1e-9 ) {
				$w[] = array(
					'code'    => 'over_24h',
					'level'   => 'danger',
					'message' => sprintf(
						'Dose maximale sur 24 h dépassée : %s %s au total au lieu de %s au maximum.',
						self::fmt_qty( $after ),
						$unit,
						self::fmt_qty( $med['max_24h'] )
					),
				);
			} elseif ( $after >= self::NEAR_PCT * $med['max_24h'] ) {
				$w[] = array(
					'code'    => 'near_24h',
					'level'   => 'info',
					'message' => sprintf(
						'Après cette prise : %s %s sur %s autorisés en 24 h.',
						self::fmt_qty( $after ),
						$unit,
						self::fmt_qty( $med['max_24h'] )
					),
				);
			}
		}
		return $w;
	}

	/** Les alertes qui demandent une confirmation (tout sauf « info »). */
	public static function blocking( $warnings ) {
		return array_values(
			array_filter(
				$warnings,
				function ( $w ) {
					return 'info' !== $w['level'];
				}
			)
		);
	}

	/* ---------- Versions branchées sur la base ---------- */

	public static function status( $med, $now, $tz ) {
		list( $day_start ) = self::day_bounds( $now, $tz );
		$from              = min( $now - self::DAY, $day_start );
		$doses             = Rythmo_DB::doses_for_med( $med['id'], $from, $now + self::DAY );
		$last              = Rythmo_DB::last_dose_before( $med['id'], $now );
		return self::status_from( $med, $doses, $last, $now, $tz );
	}

	public static function check( $med, $qty, $at, $exclude_id = 0 ) {
		$doses = Rythmo_DB::doses_for_med( $med['id'], $at - self::DAY, $at );
		if ( $exclude_id ) {
			$doses = array_values(
				array_filter(
					$doses,
					function ( $d ) use ( $exclude_id ) {
						return $d['id'] !== $exclude_id;
					}
				)
			);
		}
		$prev = Rythmo_DB::last_dose_before( $med['id'], $at, $exclude_id );
		return self::check_from( $med, $qty, $at, $doses, $prev );
	}
}

<?php
/**
 * Notifications Web Push (RFC 8030), chiffrées (RFC 8291, aes128gcm) et signées VAPID (RFC 8292).
 * Sans bibliothèque externe : OpenSSL suffit (PHP 7.3+).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Rythmo_Push {

	/** En-tête DER d'une clé publique P-256 non compressée (SubjectPublicKeyInfo). */
	const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

	public static function b64u_encode( $bin ) {
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' );
	}

	public static function b64u_decode( $str ) {
		$str = strtr( $str, '-_', '+/' );
		$pad = strlen( $str ) % 4;
		if ( $pad ) {
			$str .= str_repeat( '=', 4 - $pad );
		}
		return base64_decode( $str );
	}

	/** Nouvelle paire de clés EC P-256 : [ressource, clé publique brute 65 octets, PEM privé]. */
	public static function new_keypair() {
		$key = openssl_pkey_new(
			array(
				'curve_name'       => 'prime256v1',
				'private_key_type' => OPENSSL_KEYTYPE_EC,
			)
		);
		if ( ! $key ) {
			return null;
		}
		$d   = openssl_pkey_get_details( $key );
		$pub = "\x04" . str_pad( $d['ec']['x'], 32, "\0", STR_PAD_LEFT ) . str_pad( $d['ec']['y'], 32, "\0", STR_PAD_LEFT );
		openssl_pkey_export( $key, $pem );
		return array( $key, $pub, $pem );
	}

	public static function ensure_keys( $force = false ) {
		if ( ! $force && get_option( 'rythmo_vapid_public' ) && get_option( 'rythmo_vapid_private' ) ) {
			return true;
		}
		$kp = self::new_keypair();
		if ( ! $kp ) {
			return false;
		}
		update_option( 'rythmo_vapid_public', self::b64u_encode( $kp[1] ), false );
		update_option( 'rythmo_vapid_private', $kp[2], false );
		return true;
	}

	public static function public_key() {
		return (string) get_option( 'rythmo_vapid_public' );
	}

	public static function raw_to_pem_public( $raw ) {
		$der = hex2bin( self::P256_SPKI_PREFIX ) . $raw;
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
	}

	/** Signature DER ECDSA -> 64 octets r||s (format JWS ES256). */
	public static function der_to_raw( $der ) {
		$pos = 2;
		if ( ord( $der[1] ) & 0x80 ) {
			$pos += ord( $der[1] ) & 0x7f;
		}
		$out = '';
		for ( $i = 0; $i < 2; $i++ ) {
			$pos++; // 0x02 INTEGER
			$len  = ord( $der[ $pos ] );
			$pos++;
			$int  = substr( $der, $pos, $len );
			$pos += $len;
			$int  = ltrim( $int, "\0" );
			$out .= str_pad( $int, 32, "\0", STR_PAD_LEFT );
		}
		return $out;
	}

	public static function vapid_header( $endpoint ) {
		$p   = wp_parse_url( $endpoint );
		$aud = $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		$sub = 'mailto:' . get_option( 'admin_email' );
		$h   = self::b64u_encode( wp_json_encode( array( 'typ' => 'JWT', 'alg' => 'ES256' ) ) );
		$c   = self::b64u_encode(
			wp_json_encode(
				array(
					'aud' => $aud,
					'exp' => time() + 12 * 3600,
					'sub' => $sub,
				)
			)
		);
		$key = openssl_pkey_get_private( get_option( 'rythmo_vapid_private' ) );
		if ( ! $key || ! openssl_sign( $h . '.' . $c, $sig, $key, OPENSSL_ALGO_SHA256 ) ) {
			return null;
		}
		$jwt = $h . '.' . $c . '.' . self::b64u_encode( self::der_to_raw( $sig ) );
		return 'vapid t=' . $jwt . ', k=' . self::public_key();
	}

	/**
	 * Chiffre $payload pour un abonnement (RFC 8291).
	 *
	 * @return string|null Corps binaire aes128gcm.
	 */
	public static function encrypt( $payload, $ua_public_b64, $auth_b64 ) {
		$ua_public = self::b64u_decode( $ua_public_b64 );
		$auth      = self::b64u_decode( $auth_b64 );
		if ( 65 !== strlen( $ua_public ) || 16 !== strlen( $auth ) ) {
			return null;
		}
		$kp = self::new_keypair();
		if ( ! $kp ) {
			return null;
		}
		list( $as_key, $as_public ) = $kp;

		$peer   = openssl_pkey_get_public( self::raw_to_pem_public( $ua_public ) );
		$secret = $peer ? openssl_pkey_derive( $peer, $as_key, 32 ) : false;
		if ( ! $secret ) {
			return null;
		}

		$prk_key  = hash_hmac( 'sha256', $secret, $auth, true );
		$key_info = "WebPush: info\0" . $ua_public . $as_public;
		$ikm      = hash_hmac( 'sha256', $key_info . "\x01", $prk_key, true );

		$salt  = random_bytes( 16 );
		$prk   = hash_hmac( 'sha256', $ikm, $salt, true );
		$cek   = substr( hash_hmac( 'sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true ), 0, 16 );
		$nonce = substr( hash_hmac( 'sha256', "Content-Encoding: nonce\0\x01", $prk, true ), 0, 12 );

		$tag    = '';
		$cipher = openssl_encrypt( $payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16 );
		if ( false === $cipher ) {
			return null;
		}
		$header = $salt . pack( 'N', 4096 ) . chr( 65 ) . $as_public;
		return $header . $cipher . $tag;
	}

	/** Envoie un message à un abonnement. Retourne le code HTTP (0 en cas d'erreur locale). */
	public static function send_to_sub( $sub, $message ) {
		$body = self::encrypt( wp_json_encode( $message ), $sub['p256dh'], $sub['auth'] );
		$auth = self::vapid_header( $sub['endpoint'] );
		if ( null === $body || null === $auth ) {
			return 0;
		}
		$res = wp_remote_post(
			$sub['endpoint'],
			array(
				'timeout' => 10,
				'headers' => array(
					'Authorization'    => $auth,
					'TTL'              => '3600',
					'Urgency'          => 'high',
					'Content-Type'     => 'application/octet-stream',
					'Content-Encoding' => 'aes128gcm',
				),
				'body'    => $body,
			)
		);
		if ( is_wp_error( $res ) ) {
			return 0;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		global $wpdb;
		if ( 404 === $code || 410 === $code ) {
			$wpdb->delete( Rythmo_DB::t( 'push_subs' ), array( 'id' => $sub['id'] ) );
		} elseif ( $code >= 200 && $code < 300 ) {
			$wpdb->update( Rythmo_DB::t( 'push_subs' ), array( 'last_ok' => Rythmo_DB::now() ), array( 'id' => $sub['id'] ) );
		}
		return $code;
	}

	/** Envoie à tous les appareils d'un utilisateur. Retourne le nombre d'envois réussis. */
	public static function send_to_user( $user_id, $message ) {
		global $wpdb;
		$subs = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . Rythmo_DB::t( 'push_subs' ) . ' WHERE user_id = %d', $user_id ),
			ARRAY_A
		);
		$ok   = 0;
		foreach ( (array) $subs as $s ) {
			$code = self::send_to_sub( $s, $message );
			if ( $code >= 200 && $code < 300 ) {
				$ok++;
			}
		}
		return $ok;
	}

	public static function save_subscription( $user_id, $endpoint, $p256dh, $auth, $ua ) {
		global $wpdb;
		$hash = hash( 'sha256', $endpoint );
		$t    = Rythmo_DB::t( 'push_subs' );
		$wpdb->delete( $t, array( 'endpoint_hash' => $hash ) );
		return (bool) $wpdb->insert(
			$t,
			array(
				'user_id'       => $user_id,
				'endpoint'      => $endpoint,
				'endpoint_hash' => $hash,
				'p256dh'        => $p256dh,
				'auth'          => $auth,
				'user_agent'    => substr( (string) $ua, 0, 250 ),
				'created_at'    => Rythmo_DB::now(),
			)
		);
	}

	public static function delete_subscription( $user_id, $endpoint ) {
		global $wpdb;
		return $wpdb->delete(
			Rythmo_DB::t( 'push_subs' ),
			array(
				'user_id'       => $user_id,
				'endpoint_hash' => hash( 'sha256', $endpoint ),
			)
		);
	}
}

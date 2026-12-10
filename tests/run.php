<?php
/**
 * Tests de Rythmo : php tests/run.php (nécessite MariaDB/MySQL, base « wptest », utilisateur wp/wp).
 */

require __DIR__ . '/wp-shim.php';

$fails = 0;
$count = 0;
function ok( $cond, $label ) {
	global $fails, $count;
	$count++;
	if ( $cond ) {
		echo "  ok  $label\n";
	} else {
		$fails++;
		echo "  ÉCHEC  $label\n";
	}
}
function as_user( $id ) { $GLOBALS['_uid'] = $id; }
function req( $p = array() ) { return new WP_REST_Request( $p ); }

global $wpdb;
foreach ( array( 'meds', 'doses', 'carers', 'push_subs', 'notif_log', 'catalog' ) as $t ) {
	$wpdb->query( "DROP TABLE IF EXISTS wp_rythmo_$t" );
}
Rythmo_Install::create_tables();
Rythmo_Push::ensure_keys();

echo "Règles (fonctions pures)\n";
$tz  = new DateTimeZone( 'Europe/Zurich' );
$med = array(
	'id' => 1, 'interval_min' => 360, 'max_per_dose' => 2.0, 'max_24h' => 8.0, 'default_qty' => 2.0,
	'schedule' => array(), 'unit' => 'comprimé',
);
$now = strtotime( '2026-12-10 12:00:00 UTC' );
$d   = function ( $h, $q, $id = 0 ) use ( $now ) { return array( 'id' => $id, 'ts' => $now - (int) ( $h * 3600 ), 'qty' => $q ); };

$w = Rythmo_Rules::check_from( $med, 2, $now, array( $d( 2, 2 ) ), $d( 2, 2 ) );
ok( 'too_early' === $w[0]['code'] && false !== strpos( $w[0]['message'], '4 h' ), 'prise 2 h après une prise, intervalle 6 h : trop tôt, encore 4 h' );

$w = Rythmo_Rules::check_from( $med, 2, $now, array( $d( 7, 2 ) ), $d( 7, 2 ) );
ok( ! Rythmo_Rules::blocking( $w ), 'prise 7 h après : aucune alerte bloquante' );

$w = Rythmo_Rules::check_from( $med, 3, $now, array(), null );
ok( 'over_per_dose' === $w[0]['code'], '3 comprimés pour un maximum de 2 par prise : alerte' );

$doses = array( $d( 23, 2 ), $d( 17, 2 ), $d( 11, 2 ) );
$w     = Rythmo_Rules::check_from( $med, 2, $now, $doses, $d( 11, 2 ) );
$codes = array_column( $w, 'code' );
ok( in_array( 'near_24h', $codes, true ) && ! in_array( 'over_24h', $codes, true ), '8 sur 8 en 24 h : information, pas de dépassement' );

$doses[] = $d( 6, 2 );
$w       = Rythmo_Rules::check_from( $med, 2, $now, $doses, $d( 6, 2 ) );
ok( in_array( 'over_24h', array_column( $w, 'code' ), true ), '10 sur 8 en 24 h : dépassement' );

$doses_old = array( $d( 25, 2 ), $d( 17, 2 ), $d( 11, 2 ), $d( 6, 2 ) );
$w         = Rythmo_Rules::check_from( $med, 2, $now, $doses_old, $d( 6, 2 ) );
ok( ! in_array( 'over_24h', array_column( $w, 'code' ), true ), 'une prise d\'il y a 25 h ne compte plus (24 h glissantes)' );

$free = Rythmo_Rules::free_24h_at( array( $d( 23, 2 ), $d( 17, 2 ), $d( 11, 2 ), $d( 5, 2 ) ), 8, 2, $now );
ok( $free === $now + 3600, 'maximum atteint : nouvelle prise possible quand la plus ancienne sort des 24 h (dans 1 h)' );

$st = Rythmo_Rules::status_from( $med, array( $d( 23, 2 ), $d( 17, 2 ), $d( 11, 2 ), $d( 5, 2 ) ), $d( 5, 2, 9 ), $now, $tz );
ok( 'interval' === $st['wait_reason'] && $st['can_take_at'] === gmdate( 'Y-m-d\TH:i:s\Z', $now + 3600 ), 'statut : intervalle et maximum finissent ensemble' );

$st = Rythmo_Rules::status_from( $med, array( $d( 21, 2 ), $d( 15, 2 ), $d( 10, 2 ), $d( 5, 2 ) ), $d( 5, 2, 9 ), $now, $tz );
ok( 'max_24h' === $st['wait_reason'] && $st['can_take_at'] === gmdate( 'Y-m-d\TH:i:s\Z', $now + 3 * 3600 ), 'statut : le maximum sur 24 h bloque plus longtemps que l\'intervalle' );

$sched = array_merge( $med, array( 'schedule' => array( '08:00', '12:00', '19:00' ) ) );
$noon  = strtotime( '2026-12-10 13:00:00 Europe/Zurich' );
$sl    = Rythmo_Rules::slots_from( $sched, array( array( 'id' => 1, 'ts' => strtotime( '2026-12-10 08:10:00 Europe/Zurich' ), 'qty' => 1 ) ), $noon, $tz );
ok( 'done' === $sl[0]['state'] && 'late' === $sl[1]['state'] && 'upcoming' === $sl[2]['state'], 'plan du jour : 08:00 pris, 12:00 en retard à 13:00, 19:00 à venir' );

echo "\nAPI (avec base de données)\n";
as_user( 0 );
update_option( 'rythmo_open_registration', 1 );
$r = Rythmo_REST::register( req( array( 'name' => 'Tali', 'email' => 'tali@exemple.ch', 'consent' => true, 'tz' => 'Europe/Zurich' ) ) );
ok( ! is_wp_error( $r ) && 1 === count( $GLOBALS['_users'] ), 'inscription avec accord' );
$r = Rythmo_REST::register( req( array( 'name' => 'X', 'email' => 'x@exemple.ch', 'consent' => false ) ) );
ok( is_wp_error( $r ) && 'rythmo_consent' === $r->code, 'inscription refusée sans accord' );
update_option( 'rythmo_open_registration', 1 );
$GLOBALS['_opts'] = array_filter( $GLOBALS['_opts'], function ( $k ) { return 0 !== strpos( $k, 't_rythmo_rl' ); }, ARRAY_FILTER_USE_KEY );
Rythmo_REST::register( req( array( 'name' => 'Papa', 'email' => 'papa@exemple.ch', 'consent' => true ) ) );
$tali = 1;
$papa = 2;

as_user( $tali );
$m = Rythmo_REST::create_med( req( array( 'name' => 'Paracétamol', 'dosage' => '500 mg', 'unit' => 'comprimé', 'interval_min' => 360, 'max_per_dose' => 2, 'max_24h' => 8, 'default_qty' => 2, 'schedule' => array( '19:00', '08:00', '25:00' ), 'color' => '#2563EB' ) ) );
ok( is_array( $m ) && 360 === $m['interval_min'] && array( '08:00', '19:00' ) === $m['schedule'], 'création d\'un médicament (heures triées, heure invalide ignorée)' );
$bad = Rythmo_REST::create_med( req( array( 'name' => '' ) ) );
ok( is_wp_error( $bad ), 'nom obligatoire' );

$r1 = Rythmo_REST::create_dose( req( array( 'med_id' => $m['id'], 'taken_at' => gmdate( 'c', time() - 2 * 3600 ) ) ) );
ok( is_array( $r1 ) && $r1['id'] > 0, 'prise notée (il y a 2 h)' );
$r2 = Rythmo_REST::create_dose( req( array( 'med_id' => $m['id'] ) ) );
ok( is_wp_error( $r2 ) && 409 === $r2->data['status'] && 'too_early' === $r2->data['warnings'][0]['code'], 'nouvelle prise trop tôt : 409 avec alerte' );
$r3 = Rythmo_REST::create_dose( req( array( 'med_id' => $m['id'], 'confirm' => true ) ) );
ok( is_array( $r3 ), 'confirmée : enregistrée quand même' );
$forced = $wpdb->get_var( 'SELECT forced FROM wp_rythmo_doses WHERE id = ' . (int) $r3['id'] );
ok( '1' === (string) $forced, 'la prise confirmée est marquée « malgré une alerte »' );
$late = $wpdb->get_var( 'SELECT late_entry FROM wp_rythmo_doses WHERE id = ' . (int) $r1['id'] );
ok( '1' === (string) $late, 'la prise notée après coup est marquée' );
$fut = Rythmo_REST::create_dose( req( array( 'med_id' => $m['id'], 'taken_at' => gmdate( 'c', time() + 3600 ), 'confirm' => true ) ) );
ok( is_wp_error( $fut ), 'prise dans le futur refusée' );

$t = Rythmo_REST::today( req() );
ok( 1 === count( $t['meds'] ) && 4.0 === $t['meds'][0]['status']['total_24h'], 'journée : total sur 24 h = 4' );
$list = Rythmo_REST::list_doses( req() );
ok( 2 === count( $list ) && 'Paracétamol' === $list[0]['med_name'], 'historique : 2 prises' );

$upd = Rythmo_REST::update_dose( req( array( 'id' => $r1['id'], 'qty' => 3 ) ) );
ok( is_wp_error( $upd ) && 'over_per_dose' === $upd->data['warnings'][0]['code'], 'modifier une prise contrôle aussi les règles' );

echo "\nProches aidants\n";
as_user( $papa );
ok( is_wp_error( Rythmo_REST::today( req( array( 'patient' => $tali ) ) ) ), 'sans invitation : accès refusé' );
as_user( $tali );
$inv = Rythmo_REST::invite_carer( req( array( 'email' => 'papa@exemple.ch', 'can_record' => false ) ) );
ok( 1 === count( $inv['carers'] ) && 'pending' === $inv['carers'][0]['status'], 'invitation envoyée' );
$mail = end( $GLOBALS['_mails'] );
preg_match( '/invite=([A-Za-z0-9]+)/', $mail[2], $mm );
ok( ! empty( $mm[1] ), 'l\'e-mail contient le lien d\'invitation' );
as_user( $papa );
$acc = Rythmo_REST::accept_carer( req( array( 'token' => $mm[1] ) ) );
ok( is_array( $acc ) && $tali === $acc['patient_id'], 'invitation acceptée' );
ok( is_wp_error( Rythmo_REST::accept_carer( req( array( 'token' => $mm[1] ) ) ) ), 'le lien ne sert qu\'une fois' );
$t = Rythmo_REST::today( req( array( 'patient' => $tali ) ) );
ok( ! is_wp_error( $t ) && false === $t['patient']['can_record'], 'l\'aidant voit la journée, sans pouvoir noter' );
ok( is_wp_error( Rythmo_REST::create_dose( req( array( 'med_id' => $m['id'], 'confirm' => true ) ) ) ), 'l\'aidant « consulter » ne peut pas noter' );
as_user( $tali );
Rythmo_REST::update_carer( req( array( 'id' => $inv['carers'][0]['id'], 'can_record' => true ) ) );
as_user( $papa );
$byp = Rythmo_REST::create_dose( req( array( 'med_id' => $m['id'], 'confirm' => true ) ) );
ok( is_array( $byp ), 'avec le droit « noter », l\'aidant peut enregistrer une prise' );
$hist = Rythmo_REST::list_doses( req( array( 'patient' => $tali ) ) );
ok( 'Papa' === $hist[0]['by_name'], 'l\'historique indique qui a noté la prise' );
ok( is_wp_error( Rythmo_REST::update_med( req( array( 'id' => $m['id'], 'name' => 'X' ) ) ) ), 'l\'aidant ne peut pas modifier les médicaments' );

echo "\nRappels\n";
as_user( $tali );
$sub = Rythmo_Push::new_keypair();
Rythmo_Push::save_subscription( $tali, 'https://fcm.googleapis.com/fcm/send/abc', Rythmo_Push::b64u_encode( $sub[1] ), Rythmo_Push::b64u_encode( random_bytes( 16 ) ), 'test' );
$csub = Rythmo_Push::new_keypair();
Rythmo_Push::save_subscription( $papa, 'https://web.push.apple.com/xyz', Rythmo_Push::b64u_encode( $csub[1] ), Rythmo_Push::b64u_encode( random_bytes( 16 ) ), 'test' );

$wpdb->query( 'DELETE FROM wp_rythmo_doses' );
$wpdb->query( 'UPDATE wp_rythmo_meds SET active = 0 WHERE id = ' . (int) $m['id'] );
$m2   = Rythmo_REST::create_med( req( array( 'name' => 'Vitamine D', 'schedule' => array( '08:00' ), 'remind_interval' => false ) ) );
$slot = ( new DateTimeImmutable( 'today 08:00', $tz ) )->getTimestamp();
$GLOBALS['_http'] = array();
Rythmo_Reminders::tick( $slot + 60 );
ok( 1 === count( $GLOBALS['_http'] ) && 0 === strpos( $GLOBALS['_http'][0][0], 'https://fcm' ), 'à 08:01 : rappel « c\'est l\'heure » envoyé à Tali' );
Rythmo_Reminders::tick( $slot + 120 );
ok( 1 === count( $GLOBALS['_http'] ), 'pas de doublon à 08:02' );
Rythmo_Reminders::tick( $slot + 31 * 60 );
ok( 2 === count( $GLOBALS['_http'] ), 'à 08:31 : relance « prise oubliée »' );
Rythmo_Reminders::tick( $slot + 61 * 60 );
ok( 3 === count( $GLOBALS['_http'] ) && 0 === strpos( $GLOBALS['_http'][2][0], 'https://web.push.apple' ), 'à 09:01 : alerte envoyée à l\'aidant' );
$h = $GLOBALS['_http'][0][1]['headers'];
ok( 0 === strpos( $h['Authorization'], 'vapid t=' ) && 'aes128gcm' === $h['Content-Encoding'], 'envoi signé VAPID et chiffré aes128gcm' );

// Le paracétamol : rappel de fin d'intervalle.
$wpdb->query( 'DELETE FROM wp_rythmo_notif_log' );
$GLOBALS['_http'] = array();
$wpdb->insert( 'wp_rythmo_doses', array( 'user_id' => $tali, 'med_id' => $m['id'], 'taken_at' => gmdate( 'Y-m-d H:i:s', time() - 6 * 3600 - 60 ), 'qty' => 2, 'by_user_id' => $tali, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
$wpdb->query( 'UPDATE wp_rythmo_meds SET remind_schedule = 0, active = 1 WHERE id = ' . (int) $m['id'] );
$wpdb->query( 'UPDATE wp_rythmo_meds SET active = 0 WHERE id = ' . (int) $m2['id'] );
Rythmo_Reminders::tick( time() );
ok( 1 === count( $GLOBALS['_http'] ), 'fin de l\'intervalle de 6 h : rappel envoyé' );

update_user_meta( $tali, 'rythmo_quiet_from', '00:00' );
update_user_meta( $tali, 'rythmo_quiet_to', '23:59' );
$wpdb->query( 'DELETE FROM wp_rythmo_notif_log' );
$GLOBALS['_http'] = array();
Rythmo_Reminders::tick( time() );
ok( 0 === count( $GLOBALS['_http'] ), 'heures de silence : aucun rappel' );

// Déchiffrement du message par un « navigateur » (Node) pour vérifier le chiffrement.
$ua   = Rythmo_Push::new_keypair();
$auth = random_bytes( 16 );
openssl_pkey_export( $ua[0], $ua_pem );
$body = Rythmo_Push::encrypt( '{"title":"Bonjour"}', Rythmo_Push::b64u_encode( $ua[1] ), Rythmo_Push::b64u_encode( $auth ) );
file_put_contents( '/tmp/rythmo-push.json', json_encode( array( 'pem' => $ua_pem, 'pub' => base64_encode( $ua[1] ), 'auth' => base64_encode( $auth ), 'body' => base64_encode( $body ) ) ) );
$out = trim( (string) shell_exec( 'node ' . escapeshellarg( __DIR__ . '/decrypt.js' ) . ' /tmp/rythmo-push.json 2>&1' ) );
ok( '{"title":"Bonjour"}' === $out, 'un navigateur peut déchiffrer la notification (RFC 8291)' );

$jwt = explode( ' ', $GLOBALS['_http'] ? $GLOBALS['_http'][0][1]['headers']['Authorization'] : Rythmo_Push::vapid_header( 'https://fcm.googleapis.com/x' ) )[1];
$jwt = rtrim( substr( $jwt, 2 ), ',' );
$out = trim( (string) shell_exec( 'node ' . escapeshellarg( __DIR__ . '/verify-jwt.js' ) . ' ' . escapeshellarg( $jwt ) . ' ' . escapeshellarg( Rythmo_Push::public_key() ) . ' 2>&1' ) );
ok( 'valid' === $out, 'la signature VAPID (ES256) est valide' );

echo "\nCompte\n";
as_user( $tali );
$exp = Rythmo_REST::account_export();
ok( count( $exp['medications'] ) === 2 && count( $exp['doses'] ) >= 1, 'export des données' );
ok( is_wp_error( Rythmo_REST::account_delete( req( array( 'confirm' => 'non' ) ) ) ), 'suppression refusée sans « SUPPRIMER »' );

echo "\n" . ( $count - $fails ) . "/$count tests réussis\n";
exit( $fails ? 1 : 0 );

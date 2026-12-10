<?php
/**
 * Page de l'appli : une coquille HTML minimale, sans le thème du site.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'DONOTCACHEPAGE' ) ) {
	define( 'DONOTCACHEPAGE', true ); // Le jeton de sécurité change à chaque session.
}
nocache_headers();

$rythmo_config = Rythmo_Front::config();
$rythmo_icons  = RYTHMO_URL . 'assets/icons/';
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#F6F7F9">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Rythmo">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<title>Rythmo</title>
<link rel="manifest" href="<?php echo esc_url( home_url( '/?rythmo=manifest' ) ); ?>">
<link rel="icon" type="image/png" sizes="32x32" href="<?php echo esc_url( $rythmo_icons . 'favicon-32.png' ); ?>">
<link rel="apple-touch-icon" href="<?php echo esc_url( $rythmo_icons . 'apple-touch-icon.png' ); ?>">
<link rel="stylesheet" href="<?php echo esc_url( Rythmo_Front::asset( 'app.css' ) ); ?>">
<script>window.RYTHMO = <?php echo wp_json_encode( $rythmo_config, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ); ?>;</script>
<script src="<?php echo esc_url( Rythmo_Front::asset( 'app.js' ) ); ?>" defer></script>
</head>
<body>
<div id="app" aria-live="polite">
	<div class="boot"><img src="<?php echo esc_url( Rythmo_Front::asset( 'logo.svg' ) ); ?>" alt="Rythmo" width="160" height="44"></div>
</div>
<noscript><p style="padding:24px;font-family:system-ui">Rythmo a besoin de JavaScript pour fonctionner.</p></noscript>
</body>
</html>

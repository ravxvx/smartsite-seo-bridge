<?php
/**
 * Plugin Name: SmartSite Hero Motion
 * Description: Makes the floating service cards on the SmartSite home page gently move and adds three more cards. Works without editing the theme.
 * Version: 1.0.0
 * Author: SmartSite.ie
 * License: GPL-2.0-or-later
 * Text Domain: smartsite-hero-motion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SmartSite_Hero_Motion {

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'start_buffer' ), 1 );
		add_action( 'wp_head', array( __CLASS__, 'print_css' ), 99 );
		register_activation_hook( __FILE__, array( __CLASS__, 'purge_cache' ) );
		register_deactivation_hook( __FILE__, array( __CLASS__, 'purge_cache' ) );
	}

	public static function purge_cache() {
		do_action( 'litespeed_purge_all' );
	}

	/** Extra cards: class, glyph, title, subtitle. */
	private static function cards() {
		return apply_filters(
			'smartsite_hero_cards',
			array(
				array( 'card-tl', '◎', 'Websites & Stores', 'WordPress, WooCommerce' ),
				array( 'card-mr', '✦', 'AI Automation', 'Smarter workflows' ),
				array( 'card-bl', '⬢', 'Managed Hosting', 'Care plans' ),
			)
		);
	}

	public static function start_buffer() {
		if ( ! is_front_page() || is_admin() || is_feed() ) {
			return;
		}
		ob_start( array( __CLASS__, 'inject' ) );
	}

	public static function inject( $html ) {
		$marker = '<div class="ss-orbit-caption">';
		if ( false === strpos( $html, $marker ) || false !== strpos( $html, 'ss-float-card card-extra' ) ) {
			return $html;
		}
		$out = '';
		foreach ( self::cards() as $c ) {
			$out .= '<div class="ss-float-card card-extra ' . esc_attr( $c[0] ) . '"><span>' . esc_html( $c[1] ) . '</span><div><b>' . esc_html( $c[2] ) . '</b><small>' . esc_html( $c[3] ) . '</small></div><i></i></div>';
		}
		return str_replace( $marker, $out . $marker, $html );
	}

	public static function print_css() {
		if ( ! is_front_page() ) {
			return;
		}
		$css = '@keyframes ssFloatA{0%,100%{transform:translate(0,0)}50%{transform:translate(-4px,-10px)}}'
			. '@keyframes ssFloatB{0%,100%{transform:translate(0,0)}50%{transform:translate(5px,9px)}}'
			. '@keyframes ssFloatC{0%,100%{transform:translate(0,0)}33%{transform:translate(4px,-7px)}66%{transform:translate(-4px,5px)}}'
			. '@keyframes ssDot{0%,100%{box-shadow:0 0 0 0 #4ad6b755}50%{box-shadow:0 0 0 6px #4ad6b700}}'
			. '.ss-orbit .ss-float-card{animation:ssFloatA 6s ease-in-out infinite;will-change:transform}'
			. '.ss-orbit .ss-float-card.card-left{animation:ssFloatB 7s ease-in-out -2s infinite}'
			. '.ss-orbit .ss-float-card.card-bottom{animation:ssFloatC 8s ease-in-out -4s infinite}'
			. '.ss-orbit .ss-float-card.card-tl{animation:ssFloatB 6.5s ease-in-out -1s infinite}'
			. '.ss-orbit .ss-float-card.card-mr{animation:ssFloatC 7.5s ease-in-out -3s infinite}'
			. '.ss-orbit .ss-float-card.card-bl{animation:ssFloatA 8.5s ease-in-out -5s infinite}'
			. '.ss-orbit .ss-float-card:hover{animation-play-state:paused}'
			. '.ss-orbit .ss-float-card i{animation:ssDot 2.6s ease-in-out infinite}'
			. '.ss-orbit .ss-float-card.card-tl{top:5px;left:-3px;right:auto}'
			. '.ss-orbit .ss-float-card.card-mr{right:-3px;left:auto;top:215px}'
			. '.ss-orbit .ss-float-card.card-bl{left:-3px;right:auto;bottom:5px;top:auto}'
			. '@media(max-width:700px){.ss-orbit .ss-float-card.card-extra{display:none}}'
			. '@media(prefers-reduced-motion:reduce){.ss-orbit .ss-float-card,.ss-orbit .ss-float-card i{animation:none!important}}';
		echo '<style id="ss-hero-motion">' . $css . '</style>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput
	}
}

SmartSite_Hero_Motion::init();

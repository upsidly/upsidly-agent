<?php
/**
 * Rapport de santé du site pour la surveillance Upsidly (sans IA) : mises à jour, erreurs PHP récentes,
 * réglages à risque, tâches planifiées en retard, état « Santé du site » de WordPress.
 *
 * @package Upsidly_Agent
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rapport structuré, lu par api.upsidly.app (opération signée site.health).
 */
class Upsidly_Agent_Site_Report {

	/**
	 * Rapport complet.
	 *
	 * @return array
	 */
	public static function build() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		require_once ABSPATH . 'wp-admin/includes/update.php';
		// Vérifications fraîches (au plus toutes les heures, comme WordPress).
		wp_version_check();
		wp_update_plugins();
		wp_update_themes();

		return array(
			'plugin_version' => UPSIDLY_AGENT_VERSION,
			'core'           => self::core(),
			'plugins'        => self::plugins(),
			'themes'         => self::themes(),
			'errors'         => self::errors(),
			'settings'       => array(
				'php_version'   => PHP_VERSION,
				'debug_display' => defined( 'WP_DEBUG' ) && WP_DEBUG && ( ! defined( 'WP_DEBUG_DISPLAY' ) || WP_DEBUG_DISPLAY ) && '0' !== (string) ini_get( 'display_errors' ),
				'file_edit'     => ! ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ),
				'https'         => 0 === strpos( home_url(), 'https://' ),
				'indexable'     => '1' === (string) get_option( 'blog_public', '1' ),
			),
			'cron_overdue'   => self::cron_overdue(),
			'site_health'    => self::site_health(),
			'checked_at'     => time(),
		);
	}

	/**
	 * Version de WordPress et mise à jour disponible.
	 *
	 * @return array
	 */
	private static function core() {
		$current = (string) get_bloginfo( 'version' );
		$update  = null;
		foreach ( (array) get_core_updates() as $offer ) {
			if ( is_object( $offer ) && 'upgrade' === ( $offer->response ?? '' ) && version_compare( (string) $offer->current, $current, '>' ) ) {
				$update = (string) $offer->current;
				break;
			}
		}
		return array(
			'version' => $current,
			'update'  => $update,
			// Même branche (6.8.1 → 6.8.2) : correctif de sécurité ou de maintenance.
			'minor'   => null !== $update && implode( '.', array_slice( explode( '.', $update ), 0, 2 ) ) === implode( '.', array_slice( explode( '.', $current ), 0, 2 ) ),
		);
	}

	/**
	 * Extensions installées et mises à jour disponibles.
	 *
	 * @return array
	 */
	private static function plugins() {
		$updates = get_site_transient( 'update_plugins' );
		$active  = (array) get_option( 'active_plugins', array() );
		$list    = array();
		$total   = 0;
		$count   = 0;
		foreach ( get_plugins() as $file => $data ) {
			++$total;
			$is_active = in_array( $file, $active, true ) || ( is_multisite() && is_plugin_active_for_network( $file ) );
			if ( $is_active ) {
				++$count;
			}
			$offer = $updates->response[ $file ] ?? null;
			if ( ! is_object( $offer ) || empty( $offer->new_version ) ) {
				continue;
			}
			$list[] = array(
				'file'    => (string) $file,
				'name'    => (string) $data['Name'],
				'version' => (string) $data['Version'],
				'update'  => (string) $offer->new_version,
				'active'  => $is_active,
				'package' => ! empty( $offer->package ),
			);
		}
		return array(
			'total'   => $total,
			'active'  => $count,
			'updates' => array_slice( $list, 0, 50 ),
		);
	}

	/**
	 * Thèmes à mettre à jour.
	 *
	 * @return array
	 */
	private static function themes() {
		$updates = get_site_transient( 'update_themes' );
		$active  = get_stylesheet();
		$parent  = get_template();
		$list    = array();
		foreach ( (array) ( $updates->response ?? array() ) as $stylesheet => $data ) {
			$theme  = wp_get_theme( (string) $stylesheet );
			$list[] = array(
				'slug'    => (string) $stylesheet,
				'name'    => (string) $theme->get( 'Name' ),
				'version' => (string) $theme->get( 'Version' ),
				'update'  => (string) ( $data['new_version'] ?? '' ),
				'active'  => in_array( (string) $stylesheet, array( $active, $parent ), true ),
				'package' => ! empty( $data['package'] ),
			);
		}
		return array( 'updates' => $list );
	}

	/**
	 * Erreurs PHP graves des dernières 24 h (journal WordPress et journal PHP), messages anonymisés.
	 *
	 * @return array
	 */
	private static function errors() {
		$files = array();
		$debug = ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) ) ? WP_DEBUG_LOG : WP_CONTENT_DIR . '/debug.log';
		$files[] = $debug;
		$php = (string) ini_get( 'error_log' );
		if ( '' !== $php && realpath( $php ) !== realpath( $debug ) ) {
			$files[] = $php;
		}
		$since  = time() - DAY_IN_SECONDS;
		$fatal  = 0;
		$total  = 0;
		$recent = array();
		foreach ( $files as $path ) {
			if ( ! is_readable( $path ) || ! is_file( $path ) || filemtime( $path ) < $since ) {
				continue;
			}
			$size = (int) filesize( $path );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- journal local, lecture bornée aux 512 derniers Ko.
			$data = (string) file_get_contents( $path, false, null, max( 0, $size - 524288 ) );
			foreach ( preg_split( '/\R/', $data ) as $line ) {
				if ( ! preg_match( '/^\[([^\]]+)\]\s+(PHP\s+)?(Fatal error|Parse error|Warning|Error)\b:?\s*(.*)$/i', $line, $m ) ) {
					continue;
				}
				$time = strtotime( $m[1] );
				if ( false === $time || $time < $since ) {
					continue;
				}
				++$total;
				if ( 0 !== stripos( $m[3], 'Warning' ) ) {
					++$fatal;
					$message = Upsidly_Agent_Guard::redact_text( mb_substr( trim( $m[4] ), 0, 220 ) );
					$recent[ md5( preg_replace( '/\d+/', '', $message ) ) ] = $message;
				}
			}
		}
		return array(
			'fatal_24h'    => $fatal,
			'total_24h'    => $total,
			'recent_fatal' => array_slice( array_values( $recent ), -3 ),
		);
	}

	/**
	 * Tâches planifiées en retard de plus d'une heure (WP-Cron bloqué).
	 *
	 * @return int
	 */
	private static function cron_overdue() {
		$overdue = 0;
		foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
			if ( (int) $timestamp < time() - HOUR_IN_SECONDS ) {
				$overdue += count( (array) $hooks );
			}
		}
		return $overdue;
	}

	/**
	 * Dernier résultat de l'outil « Santé du site » de WordPress (si calculé).
	 *
	 * @return array|null
	 */
	private static function site_health() {
		$result = get_transient( 'health-check-site-status-result' );
		if ( ! is_string( $result ) && ! is_array( $result ) ) {
			return null;
		}
		$data = is_string( $result ) ? json_decode( $result, true ) : $result;
		if ( ! is_array( $data ) ) {
			return null;
		}
		return array(
			'good'        => (int) ( $data['good'] ?? 0 ),
			'recommended' => (int) ( $data['recommended'] ?? 0 ),
			'critical'    => (int) ( $data['critical'] ?? 0 ),
		);
	}
}

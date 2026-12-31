<?php
/**
 * Plugin Name:       Create2be – Cloudflare and WP-Optimize refresh
 * Description:       Vide les caches de WP-Optimize et de Cloudflare dès qu'un contenu public est publié, modifié ou retiré, quel que soit le rôle de l'utilisateur.
 * Version:           1.1.0
 * Requires at least: 6.7
 * Requires PHP:      7.4
 * Tested up to:      7.2
 * Update URI:        https://github.com/Create2be/create2be-cloudflare-refresh
 * Author:            Create2be
 * Author URI:        https://create2.be
 * License:           GPL-2.0-or-later
 *
 * Réglage requis : purge automatique du cache activée dans l'extension Cloudflare.
 * Un avertissement s'affiche dans l'administration si ce réglage manque ou si une purge échoue.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/updates.php';

final class C2B_Cloudflare_Refresh {

	/** Contenus non consultables directement, mais visibles dans les pages. */
	private const EXTRA_TYPES = array(
		'et_template',
		'et_theme_builder',
		'et_header_layout',
		'et_body_layout',
		'et_footer_layout',
		'et_pb_layout',
		'tribe_venue',
		'tribe_organizer',
	);

	/** Échecs de la dernière purge, conservés jusqu'à la prochaine purge réussie. */
	private const OPTION = 'c2b_cloudflare_refresh_errors';

	private const ACTION = 'c2b_cloudflare_refresh_retry';

	/** @var bool Une seule purge par requête. */
	private static $scheduled = false;

	/** @var string|null Réponse de Cloudflare : null sans réponse, '' en cas de succès, sinon l'erreur. */
	private static $cloudflare_response = null;

	public static function init(): void {
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 10, 3 );
		add_action( 'deleted_post', array( __CLASS__, 'on_delete' ), 10, 2 );
		add_action( 'edited_term', array( __CLASS__, 'on_term' ), 10, 3 );
		add_action( 'delete_term', array( __CLASS__, 'on_term' ), 10, 3 );
		add_action( 'wp_update_nav_menu', array( __CLASS__, 'schedule' ), 10, 0 );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'retry' ) );
	}

	public static function on_status( $new_status, $old_status, $post ): void {
		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return; // Brouillon, révision ou enregistrement automatique.
		}
		if ( $post instanceof WP_Post && self::is_relevant( $post->post_type ) ) {
			self::schedule();
		}
	}

	public static function on_delete( $post_id, $post = null ): void {
		if ( $post instanceof WP_Post && 'publish' === $post->post_status && self::is_relevant( $post->post_type ) ) {
			self::schedule();
		}
	}

	public static function on_term( $term_id, $tt_id, $taxonomy ): void {
		if ( is_taxonomy_viewable( $taxonomy ) ) {
			self::schedule();
		}
	}

	private static function is_relevant( string $type ): bool {
		$relevant = is_post_type_viewable( $type ) || in_array( $type, self::EXTRA_TYPES, true );
		return (bool) apply_filters( 'c2b_cloudflare_refresh_post_type', $relevant, $type );
	}

	/** Reporte la purge en fin de requête, une fois tous les champs enregistrés. */
	public static function schedule(): void {
		if ( self::$scheduled ) {
			return;
		}
		self::$scheduled = true;
		add_action( 'shutdown', array( __CLASS__, 'purge' ), PHP_INT_MAX );
	}

	public static function purge(): void {
		// Le cache local d'abord : sinon Cloudflare pourrait y reprendre une ancienne page.
		$errors = array_filter(
			array(
				'WP-Optimize' => self::attempt( array( __CLASS__, 'purge_wp_optimize' ) ),
				'Cloudflare'  => self::attempt( array( __CLASS__, 'purge_cloudflare' ) ),
			)
		);

		if ( $errors ) {
			update_option( self::OPTION, array( 'time' => time(), 'errors' => $errors ), false );
		} elseif ( false !== get_option( self::OPTION ) ) {
			delete_option( self::OPTION );
		}
	}

	/** Renvoie une chaîne vide en cas de succès, sinon la cause de l'échec. */
	private static function attempt( callable $purge ): string {
		try {
			return $purge();
		} catch ( \Throwable $e ) {
			return self::clean( $e->getMessage() );
		}
	}

	private static function purge_wp_optimize(): string {
		if ( function_exists( 'WP_Optimize' ) && method_exists( WP_Optimize(), 'get_page_cache' ) ) {
			$cache = WP_Optimize()->get_page_cache();
			if ( method_exists( $cache, 'is_enabled' ) && ! $cache->is_enabled() ) {
				return ''; // Cache de pages désactivé : rien à vider.
			}
			return false === $cache->purge() ? 'la purge du cache de pages a été refusée.' : '';
		}
		if ( function_exists( 'wpo_cache_flush' ) ) {
			wpo_cache_flush();
			return '';
		}
		return 'l\'extension est inactive ou sa fonction de purge est introuvable.';
	}

	private static function purge_cloudflare(): string {
		$problem = self::cloudflare_problem();
		if ( '' !== $problem ) {
			return $problem;
		}

		// purgeCacheEverything() ne renvoie rien : la réponse de l'API est lue au passage.
		self::$cloudflare_response = null;
		add_action( 'http_api_debug', array( __CLASS__, 'read_response' ), 10, 5 );
		try {
			$class = '\Cloudflare\APO\WordPress\Hooks';
			( new $class() )->purgeCacheEverything();
		} finally {
			remove_action( 'http_api_debug', array( __CLASS__, 'read_response' ), 10 );
		}

		return null === self::$cloudflare_response
			? 'aucune demande de purge n\'a été envoyée. Vérifier la connexion au compte et le domaine.'
			: self::$cloudflare_response;
	}

	/** Extension ou réglage manquant, vérifié sans appel à Cloudflare. */
	private static function cloudflare_problem(): string {
		if ( ! method_exists( '\Cloudflare\APO\WordPress\Hooks', 'purgeCacheEverything' ) ) {
			return 'l\'extension est inactive ou sa fonction de purge est introuvable.';
		}
		foreach ( array( 'plugin_specific_cache', 'automatic_platform_optimization' ) as $name ) {
			$setting = get_option( $name );
			$value   = is_array( $setting ) && isset( $setting['value'] ) ? $setting['value'] : false;
			if ( false !== $value && 'off' !== $value ) {
				return '';
			}
		}
		return 'la purge automatique du cache est désactivée dans l\'extension Cloudflare.';
	}

	/** Relève la réponse de l'API Cloudflare pendant la purge. */
	public static function read_response( $response, $context, $transport, $args, $url ): void {
		if ( 'response' !== $context || 'api.cloudflare.com' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			return;
		}

		$is_purge = false !== strpos( (string) wp_parse_url( $url, PHP_URL_PATH ), '/purge_cache' );
		$error    = '';

		if ( is_wp_error( $response ) ) {
			$error = $response->get_error_message();
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( $code < 200 || $code > 299 || ! is_array( $body ) || empty( $body['success'] ) ) {
				$detail = isset( $body['errors'][0]['message'] ) && is_string( $body['errors'][0]['message'] ) ? $body['errors'][0]['message'] : 'réponse inattendue';
				$error  = $detail . ' (HTTP ' . $code . ')';
			}
		}

		// Une recherche de zone réussie ne prouve pas que la purge a eu lieu.
		if ( $is_purge || '' !== $error ) {
			self::$cloudflare_response = self::clean( $error );
		}
	}

	private static function clean( string $message ): string {
		return wp_html_excerpt( sanitize_text_field( $message ), 300, '…' );
	}

	public static function render_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$stored = get_option( self::OPTION );
		$errors = is_array( $stored ) && isset( $stored['errors'] ) && is_array( $stored['errors'] ) ? $stored['errors'] : array();

		// Le réglage est contrôlé à chaque affichage, sans attendre la prochaine purge.
		$problem = self::cloudflare_problem();
		if ( '' !== $problem ) {
			$errors['Cloudflare'] = $problem;
		}
		if ( ! $errors ) {
			return;
		}

		echo '<div class="notice notice-error"><p><strong>Le cache du site n\'est pas vidé correctement.</strong> Les visiteurs peuvent voir d\'anciennes pages.</p><ul class="ul-disc">';
		foreach ( $errors as $label => $message ) {
			echo '<li><strong>' . esc_html( $label ) . '</strong> : ' . esc_html( $message ) . '</li>';
		}
		echo '</ul>';
		if ( isset( $stored['time'] ) ) {
			echo '<p>Dernier échec : ' . esc_html( wp_date( 'd/m/Y H:i', (int) $stored['time'] ) ) . '.</p>';
		}
		echo '<p><a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION ) ) . '">Relancer la purge</a>';
		if ( isset( $errors['Cloudflare'] ) && class_exists( '\Cloudflare\APO\WordPress\Hooks' ) ) {
			echo ' <a class="button" href="' . esc_url( admin_url( 'options-general.php?page=cloudflare' ) ) . '">Ouvrir les réglages Cloudflare</a>';
		}
		echo '</p></div>';
	}

	public static function retry(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Action non autorisée.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		self::purge();
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}

C2B_Cloudflare_Refresh::init();

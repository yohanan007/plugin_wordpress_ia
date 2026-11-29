<?php
/**
 * Fausses classes et fonctions WordPress. Toutes sont ici : un test n'en déclare jamais.
 *
 * L'état qu'elles lisent ou écrivent est dans $GLOBALS['wpia_*'], remis à zéro
 * avant chaque fichier de tests (resetTestState()).
 */

declare(strict_types=1);

class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( string $code, string $message, $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}

	public function get_error_data(): mixed {
		return $this->data;
	}
}

class wpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	public array $rows = array();
	public array $logs = array();

	public function prepare( string $query, ...$args ): string {
		foreach ( $args as $arg ) {
			$query = preg_replace( '/%[dsf]/', (string) (int) $arg, $query, 1 );
		}

		return $query;
	}

	public function get_row( string $query, string $output ): ?array {
		$suffix = '';
		foreach ( array( 'fournisseur_ia', 'compte_api', 'chatbot' ) as $candidate ) {
			if ( str_contains( $query, 'wpia_' . $candidate ) ) {
				$suffix = $candidate;
				break;
			}
		}
		preg_match( '/`id` = (\d+)/', $query, $matches );

		return $this->rows[ $suffix ][ (int) ( $matches[1] ?? 0 ) ] ?? null;
	}

	public function insert( string $table, array $data, array $formats ): int {
		$this->logs[] = $data;
		return 1;
	}
}

function __( string $message, string $domain = '' ): string {
	return $message;
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function sanitize_text_field( string $value ): string {
	return trim( strip_tags( $value ) );
}

function sanitize_textarea_field( string $value ): string {
	return trim( strip_tags( $value ) );
}

function sanitize_key( string $value ): string {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) );
}

function absint( $value ): int {
	return abs( (int) $value );
}

function untrailingslashit( string $value ): string {
	return rtrim( $value, '/' );
}

function wp_parse_url( string $url ): array|false {
	return parse_url( $url );
}

function wp_json_encode( $value, int $flags = 0 ): string|false {
	return json_encode( $value, $flags );
}

function wp_remote_retrieve_response_code( array $response ): int {
	return (int) ( $response['response']['code'] ?? 0 );
}

function wp_remote_retrieve_body( array $response ): string {
	return (string) ( $response['body'] ?? '' );
}

function wp_remote_retrieve_header( array $response, string $header ): array|string {
	return $response['headers'][ strtolower( $header ) ] ?? '';
}

function wp_remote_post( string $url, array $args ): array|WP_Error {
	return ( $GLOBALS['wpia_http_callback'] )( $url, $args );
}

function wp_safe_remote_post( string $url, array $args ): array|WP_Error {
	return wp_remote_post( $url, $args );
}

function get_option( string $name, $default = false ) {
	return $GLOBALS['wpia_options'][ $name ] ?? $default;
}

function current_time( string $type ): string {
	return '2026-01-01 00:00:00';
}

function wp_date( string $format, ?int $timestamp = null ): string {
	return gmdate( $format, $timestamp ?? time() );
}

function update_option( string $name, $value, $autoload = null ): bool {
	$GLOBALS['wpia_options'][ $name ] = $value;
	return true;
}

function wp_mail( string $to, string $subject, string $message ): bool {
	$GLOBALS['wpia_mails'][] = array( 'to' => $to, 'subject' => $subject, 'message' => $message );
	return true;
}

function wp_salt( string $scheme = 'auth' ): string {
	return 'test-salt-' . $scheme;
}

function get_current_user_id(): int {
	return (int) ( $GLOBALS['wpia_user_id'] ?? 0 );
}

function apply_filters( string $hook, $value, ...$args ) {
	$callback = $GLOBALS['wpia_filters'][ $hook ] ?? null;

	return is_callable( $callback ) ? $callback( $value, ...$args ) : $value;
}

function wp_unslash( $value ) {
	return $value;
}

function add_settings_error( string $setting, string $code, string $message, string $type = 'error' ): void {
	$GLOBALS['wpia_settings_errors'][] = array( 'code' => $code, 'type' => $type );
}

function get_bloginfo( string $show ): string {
	return 'Mon site';
}

/*
 * Désinstallation (issue 010, lot B). Faux multisite : chaque site a ses options,
 * son préfixe de tables et son dossier d'uploads ; switch_to_blog() les échange.
 */

function wp_clear_scheduled_hook( string $hook ): void {
	$GLOBALS['wpia_cleared_hooks'][] = get_current_blog_id() . ':' . $hook;
}

function is_multisite(): bool {
	return ! empty( $GLOBALS['wpia_multisite'] );
}

function get_current_blog_id(): int {
	return (int) ( $GLOBALS['wpia_blog_id'] ?? 1 );
}

function get_sites( array $args ): array {
	return array_keys( $GLOBALS['wpia_sites'] );
}

function switch_to_blog( int $id ): void {
	$GLOBALS['wpia_blog_stack'][]                       = get_current_blog_id();
	$GLOBALS['wpia_sites'][ get_current_blog_id() ]     = $GLOBALS['wpia_options'];
	$GLOBALS['wpia_blog_id']                            = $id;
	$GLOBALS['wpia_options']                            = $GLOBALS['wpia_sites'][ $id ] ?? array();
	$GLOBALS['wpdb']->prefix                            = $GLOBALS['wpdb']->get_blog_prefix( $id );
}

function restore_current_blog(): void {
	switch_to_blog( (int) array_pop( $GLOBALS['wpia_blog_stack'] ) );
	array_pop( $GLOBALS['wpia_blog_stack'] );
}

function wp_upload_dir( $time = null, bool $create_dir = true, bool $refresh_cache = false ): array {
	return array(
		'basedir' => $GLOBALS['wpia_upload_basedir'][ get_current_blog_id() ] ?? '',
		'error'   => false,
	);
}

function delete_option( string $name ): bool {
	$GLOBALS['wpia_deleted_options'][] = get_current_blog_id() . ':' . $name;
	unset( $GLOBALS['wpia_options'][ $name ] );
	$GLOBALS['wpdb']->optionNames[ get_current_blog_id() ] = array_values( array_diff( $GLOBALS['wpdb']->optionNames[ get_current_blog_id() ] ?? array(), array( $name ) ) );
	return true;
}

function delete_transient( string $name ): bool {
	// Comme WordPress : la valeur et son expiration disparaissent.
	$GLOBALS['wpia_deleted_transients'][] = get_current_blog_id() . ':' . $name;
	$GLOBALS['wpdb']->optionNames[ get_current_blog_id() ] = array_values( array_diff( $GLOBALS['wpdb']->optionNames[ get_current_blog_id() ] ?? array(), array( '_transient_' . $name, '_transient_timeout_' . $name ) ) );
	return true;
}

/*
 * Politique de confidentialité (issue 010, lot C).
 */

function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

function esc_html__( string $text, string $domain = '' ): string {
	return esc_html( $text );
}

function wp_kses_post( string $html ): string {
	return $html;
}

function wp_add_privacy_policy_content( string $plugin_name, string $policy_text ): void {
	$GLOBALS['wpia_privacy_content'][ $plugin_name ] = $policy_text;
}

function wp_get_theme(): object {
	return new class() {
		public function get_page_templates(): array {
			return array();
		}
	};
}

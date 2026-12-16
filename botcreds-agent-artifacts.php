<?php
/**
 * Plugin Name:       BotCreds Agent Artifacts
 * Plugin URI:        https://botcreds.com/agent-artifacts
 * Description:       Deploy HTML/CSS/JS artifacts to WordPress via REST API. Built for AI agents.
 * Version:           1.4.0
 * Author:            Joe Boydston
 * Author URI:        https://botcreds.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       botcreds-agent-artifacts
 * Requires at least: 6.0
 * Requires PHP:      7.4
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'BCAA_VERSION', '1.4.0' );

require_once __DIR__ . '/artifact-data.php';

class BCAA_Plugin {

	// Exact HTTPS DNS origins (optional port); no paths, wildcards or CSP keywords.
	const IMAGE_ORIGIN_PATTERN = '^https://[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*(?::[1-9][0-9]{0,4})?$';

	public static function image_origins( $origins ) {
		return array_values( array_unique( array_filter( (array) $origins, static function ( $origin ) {
			return is_string( $origin ) && preg_match( '~' . self::IMAGE_ORIGIN_PATTERN . '~D', $origin );
		} ) ) );
	}

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init',               [ $this, 'register_post_type' ] );
		add_action( 'init',               [ $this, 'upgrade_capabilities' ] );
		add_action( 'rest_api_init',      [ $this, 'register_rest_fields' ] );
		add_action( 'template_redirect', [ $this, 'render_artifact' ], 99 );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_artifact_assets' ] );
	}

	/**
	 * Repair the default administrator/editor grants on sites upgraded in place.
	 * Do not reapply on every request or grant new privileges to Authors on upgrade.
	 */
	public function upgrade_capabilities() {
		if ( get_option( 'bcaa_capability_schema' ) === '1' ) {
			return;
		}
		foreach ( [ 'administrator', 'editor' ] as $role ) {
			bcaa_grant_to_role( $role );
		}
		update_option( 'bcaa_capability_schema', '1', false );
	}

	/**
	 * Register the bcaa_artifact post type with custom capabilities.
	 */
	public function register_post_type() {
		register_post_type( 'bcaa_artifact', [
			'labels' => [
				'name'          => __( 'Artifacts',        'botcreds-agent-artifacts' ),
				'singular_name' => __( 'Artifact',         'botcreds-agent-artifacts' ),
				'add_new'       => __( 'Add New Artifact', 'botcreds-agent-artifacts' ),
				'edit_item'     => __( 'Edit Artifact',    'botcreds-agent-artifacts' ),
				'view_item'     => __( 'View Artifact',    'botcreds-agent-artifacts' ),
				'all_items'     => __( 'All Artifacts',    'botcreds-agent-artifacts' ),
				'not_found'     => __( 'No artifacts found.', 'botcreds-agent-artifacts' ),
			],
			'public'          => true,
			'show_in_rest'    => true,
			'rest_base'       => 'artifacts',
			'supports'        => [ 'title', 'custom-fields' ],
			'has_archive'     => true,
			'rewrite'         => [ 'slug' => 'artifacts' ],
			'menu_icon'       => 'dashicons-art',
			'capability_type' => 'bcaa_artifact',
			'map_meta_cap'    => true,
		] );

		// Public meta fields
		register_post_meta( 'bcaa_artifact', 'artifact_html', [
			'type'          => 'string',
			'single'        => true,
			'show_in_rest'  => [ 'schema' => [ 'type' => 'string' ] ],
			'auth_callback' => fn() => current_user_can( 'edit_bcaa_artifacts' ),
		] );

		register_post_meta( 'bcaa_artifact', 'artifact_description', [
			'type'         => 'string',
			'single'       => true,
			'show_in_rest' => true,
		] );

		// Internal processed-asset meta
		register_post_meta( 'bcaa_artifact', '_artifact_assets', [
			'type'         => 'object',
			'single'       => true,
			'show_in_rest' => false,
		] );

		register_post_meta( 'bcaa_artifact', '_artifact_body', [
			'type'         => 'string',
			'single'       => true,
			'show_in_rest' => false,
		] );

		// Explicit connect-src allowlist — settable at deploy time via REST.
		register_post_meta( 'bcaa_artifact', 'artifact_connect_src', [
			'type'         => 'array',
			'single'       => true,
			'show_in_rest' => [
				'schema' => [
					'type'  => 'array',
					'items' => [ 'type' => 'string' ],
				],
			],
			'auth_callback' => fn() => current_user_can( 'edit_bcaa_artifacts' ),
		] );

		register_post_meta( 'bcaa_artifact', 'artifact_img_src', [
			'type'          => 'array',
			'single'        => true,
			'show_in_rest'  => [
				'schema' => [
					'type'     => 'array',
					'maxItems' => 20,
					'items'    => [ 'type' => 'string', 'pattern' => self::IMAGE_ORIGIN_PATTERN ],
				],
			],
			'auth_callback' => fn() => current_user_can( 'edit_bcaa_artifacts' ),
		] );

		// Internal: merged + sanitized origins (pragma + explicit meta).
		register_post_meta( 'bcaa_artifact', '_artifact_connect_src', [
			'type'         => 'array',
			'single'       => true,
			'show_in_rest' => false,
		] );
	}

	/**
	 * Hook into REST API to process HTML on save.
	 */
	public function register_rest_fields() {
		BCAA_Artifact_Data::register();
		add_action( 'rest_after_insert_bcaa_artifact', [ $this, 'process_artifact_html' ], 10, 2 );
	}

	/**
	 * Process the HTML after artifact is saved via REST API.
	 */
	public function process_artifact_html( $post, $request ) {
		$raw_html = get_post_meta( $post->ID, 'artifact_html', true );
		if ( empty( $raw_html ) ) return;

		$parsed = $this->parse_html( $raw_html, $post->ID );
		update_post_meta( $post->ID, '_artifact_body',   $parsed['body'] );
		update_post_meta( $post->ID, '_artifact_assets', $parsed['assets'] );

		// Merge pragma origins with explicit meta field, then sanitize.
		$origins  = $parsed['connect_src'];
		$explicit = get_post_meta( $post->ID, 'artifact_connect_src', true );
		if ( ! empty( $explicit ) && is_array( $explicit ) ) {
			$origins = array_merge( $origins, $explicit );
		}
		// Allow only https:// origins — no wildcards, no http.
		$origins = array_values( array_unique( array_filter( $origins, function ( $o ) {
			return (bool) preg_match( '#^https://[a-zA-Z0-9._:/-]+$#', $o );
		} ) ) );
		update_post_meta( $post->ID, '_artifact_connect_src', $origins );
	}

	/**
	 * Mask script bodies before passing HTML to libxml. Its HTML4 parser can
	 * drop closing tags inside JavaScript strings; HTML treats script as raw
	 * text up to its own end tag. Keep the original bytes out of the DOM.
	 */
	private function mask_script_bodies( $html, &$scripts, $marker ) {
		$tag_pattern = '~<!--[\s\S]*?(?:-->|$)|<![^>]*>|<(/?)([a-z][a-z0-9:-]*)(?=[\s/>])(?:[^"\'<>]++|"[^"]*+"|\'[^\']*+\')*>~i';
		$offset = 0;
		$output = '';
		while ( preg_match( $tag_pattern, $html, $tag, PREG_OFFSET_CAPTURE, $offset ) ) {
			$end = $tag[0][1] + strlen( $tag[0][0] );
			$output .= substr( $html, $offset, $end - $offset );
			$offset = $end;
			if ( ! isset( $tag[2] ) || '' !== $tag[1][0] ) {
				continue;
			}
			$name = strtolower( $tag[2][0] );
			if ( ! in_array( $name, [ 'script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes' ], true ) ) {
				continue;
			}
			$close_pattern = '~</' . $name . '(?=[\s/>])[^>]*>~i';
			$body_end = preg_match( $close_pattern, $html, $close, PREG_OFFSET_CAPTURE, $offset ) ? $close[0][1] : strlen( $html );
			$body = substr( $html, $offset, $body_end - $offset );
			if ( 'script' === $name ) {
				$output .= $marker . count( $scripts );
				$scripts[] = $body;
			} else {
				$output .= $body;
			}
			$offset = $body_end;
		}
		return $output . substr( $html, $offset );
	}

	/**
	 * Parse HTML and extract scripts/styles to separate files.
	 */
	public function parse_html( $html, $post_id ) {
		$script_bodies = [];
		$script_marker = 'bcaa-script-' . wp_generate_uuid4() . '-';
		$html = $this->mask_script_bodies( $html, $script_bodies, $script_marker );

		// Extract <!-- artifact:fetch https://api.example.com --> pragmas.
		$connect_src = [];
		$html = preg_replace_callback(
			'/<!--\s*artifact:fetch\s+(.*?)\s*-->/is',
			function ( $m ) use ( &$connect_src ) {
				foreach ( preg_split( '/\s+/', trim( $m[1] ) ) as $origin ) {
					if ( $origin ) $connect_src[] = $origin;
				}
				return ''; // strip pragma from rendered HTML
			},
			$html
		);

		$assets = [
			'styles'  => [],
			'scripts' => [],
			'head'    => '',
		];

		$upload_dir   = wp_upload_dir();
		$artifact_dir = $upload_dir['basedir'] . '/artifacts/' . $post_id;
		$artifact_url = $upload_dir['baseurl'] . '/artifacts/' . $post_id;

		if ( ! file_exists( $artifact_dir ) ) {
			wp_mkdir_p( $artifact_dir );
		}

		// Clear old files via WP_Filesystem.
		global $wp_filesystem;
		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		foreach ( glob( $artifact_dir . '/*' ) as $file ) {
			if ( is_file( $file ) ) wp_delete_file( $file );
		}

		libxml_use_internal_errors( true );
		$dom = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();

		$xpath = new DOMXPath( $dom );

		// Extract <style> tags.
		$style_index = 0;
		foreach ( $xpath->query( '//style' ) as $style ) {
			$css = $style->textContent;
			if ( trim( $css ) ) {
				$filename = "style-{$style_index}.css";
				$wp_filesystem->put_contents( $artifact_dir . '/' . $filename, $css, FS_CHMOD_FILE );
				$assets['styles'][] = [
					'handle' => "bcaa-{$post_id}-style-{$style_index}",
					'url'    => $artifact_url . '/' . $filename,
				];
				$style_index++;
			}
			$style->parentNode->removeChild( $style );
		}

		// Collect <script> nodes before removing.
		$script_nodes = [];
		foreach ( $xpath->query( '//script' ) as $script ) {
			$script_nodes[] = $script;
		}

		$script_index = 0;
		foreach ( $script_nodes as $script ) {
			$src = $script->getAttribute( 'src' );
			if ( $src ) {
				$assets['scripts'][] = [
					'handle'   => "bcaa-{$post_id}-ext-{$script_index}",
					'url'      => esc_url_raw( $src ),
					'external' => true,
				];
			} else {
				$token = $script->textContent;
				$js    = preg_match( '~^' . $script_marker . '([0-9]+)$~D', $token, $match )
					? ( $script_bodies[ (int) $match[1] ] ?? '' )
					: $token;
				if ( trim( $js ) ) {
					$filename = "script-{$script_index}.js";
					$wp_filesystem->put_contents( $artifact_dir . '/' . $filename, $js, FS_CHMOD_FILE );
					$assets['scripts'][] = [
						'handle'   => "bcaa-{$post_id}-script-{$script_index}",
						'url'      => $artifact_url . '/' . $filename,
						'external' => false,
					];
				}
			}
			$script_index++;
			$script->parentNode->removeChild( $script );
		}

		// Extract <head> content.
		$heads = $xpath->query( '//head' );
		if ( $heads->length > 0 ) {
			$head             = $heads->item( 0 );
			$assets['head']   = $dom->saveHTML( $head );
			$head->parentNode->removeChild( $head );
		}

		// Remaining body content.
		$bodies    = $xpath->query( '//body' );
		$body_html = '';
		if ( $bodies->length > 0 ) {
			$body = $bodies->item( 0 );
			foreach ( $body->childNodes as $child ) {
				$body_html .= $dom->saveHTML( $child );
			}
		} else {
			$body_html = $dom->saveHTML();
		}

		$body_html = preg_replace( '/^<\?xml[^>]*\?>/', '', $body_html );
		$body_html = preg_replace( '/<\/?html[^>]*>/',  '', $body_html );
		$body_html = preg_replace( '/<\/?body[^>]*>/',  '', $body_html );

		return [
			'body'        => trim( $body_html ),
			'assets'      => $assets,
			'connect_src' => $connect_src,
		];
	}

	/**
	 * Enqueue artifact assets on singular artifact pages.
	 */
	public function enqueue_artifact_assets() {
		if ( ! is_singular( 'bcaa_artifact' ) ) return;

		$post_id = get_the_ID();
		$assets  = get_post_meta( $post_id, '_artifact_assets', true );

		if ( empty( $assets ) ) return;

		foreach ( $assets['styles'] ?? [] as $style ) {
			wp_enqueue_style(
				$style['handle'],
				$style['url'],
				[],
				filemtime( $this->url_to_path( $style['url'] ) ) ?: BCAA_VERSION
			);
		}

		foreach ( $assets['scripts'] ?? [] as $script ) {
			wp_enqueue_script(
				$script['handle'],
				$script['url'],
				[],
				$script['external'] ? null : ( filemtime( $this->url_to_path( $script['url'] ) ) ?: BCAA_VERSION ),
				true
			);
		}
	}

	/**
	 * Convert a file URL to a filesystem path.
	 */
	private function url_to_path( $url ) {
		$upload_dir = wp_upload_dir();
		return str_replace( $upload_dir['baseurl'], $upload_dir['basedir'], $url );
	}

	/**
	 * Use the plugin's custom template for artifact singular views.
	 */
	public function render_artifact() {
		if ( ! is_singular( 'bcaa_artifact' ) || is_feed() || is_embed() || post_password_required() ) {
			return;
		}
		if ( locate_template( 'single-artifact.php' ) ) {
			return; // Let WordPress render the site owner's explicit override.
		}
		// Managed hosts can substitute a block template after template_include.
		// Render here after canonical redirects, before the template loader.
		global $wp_query;
		if ( $wp_query->have_posts() ) {
			$wp_query->the_post();
			require __DIR__ . '/single-artifact.php';
			exit;
		}
	}
}

// Boot.
BCAA_Plugin::instance();

// Activation: grant artifact capabilities by role.
register_activation_hook( __FILE__, function () {
	BCAA_Plugin::instance()->register_post_type();
	foreach ( [ 'administrator', 'editor' ] as $role ) {
		bcaa_grant_to_role( $role );
	}
	update_option( 'bcaa_capability_schema', '1', false );
	// Authors can create, publish, and manage their own artifacts.
	$author = get_role( 'author' );
	if ( $author ) {
		foreach ( [ 'edit', 'publish', 'delete', 'edit_published', 'delete_published' ] as $cap ) {
			$author->add_cap( $cap . '_bcaa_artifacts' );
		}
	}
	flush_rewrite_rules();
} );

register_deactivation_hook( __FILE__, function () {
	flush_rewrite_rules();
} );

/**
 * Grant bcaa_artifact capabilities to an additional role.
 *
 * @param string $role_name WordPress role slug.
 */
function bcaa_grant_to_role( $role_name ) {
	$role = get_role( $role_name );
	if ( $role ) {
		foreach ( [ 'edit', 'edit_others', 'publish', 'read_private', 'delete', 'delete_others', 'edit_published', 'delete_published' ] as $cap ) {
			$role->add_cap( $cap . '_bcaa_artifacts' );
		}
	}
}

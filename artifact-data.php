<?php
/**
 * Permission-checked dataset storage and delivery.
 *
 * @package BCAA
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class BCAA_Artifact_Data {

	const ROUTE = '/artifacts/(?P<id>[1-9][0-9]*)/data/(?P<name>[a-z0-9][a-z0-9_-]{0,63}\.(?:json|geojson))';
	const MAX_BYTES = 8 * 1024 * 1024;

	public static function register() {
		register_rest_route( 'wp/v2', self::ROUTE, [
			[
				'methods'             => 'GET',
				'permission_callback' => [ self::class, 'can_read' ],
				'callback'            => [ self::class, 'read' ],
			],
			[
				'methods'             => 'PUT',
				'permission_callback' => [ self::class, 'can_edit' ],
				'callback'            => [ self::class, 'replace' ],
			],
		] );
		add_filter( 'rest_post_dispatch', [ self::class, 'no_cache' ], 10, 3 );
		add_filter( 'rest_pre_serve_request', [ self::class, 'serve_json' ], 10, 4 );
	}

	private static function not_found() {
		return new WP_Error( 'bcaa_data_not_found', __( 'Artifact data not found.', 'botcreds-agent-artifacts' ), [ 'status' => 404 ] );
	}

	private static function artifact( $request ) {
		$post = get_post( (int) $request->get_url_params()['id'] );
		return $post && 'bcaa_artifact' === $post->post_type && ! in_array( $post->post_status, [ 'trash', 'auto-draft' ], true ) ? $post : null;
	}

	public static function can_read( $request ) {
		$post = self::artifact( $request );
		if ( ! $post ) {
			return self::not_found();
		}
		if ( current_user_can( 'edit_post', $post->ID ) ) {
			return true;
		}
		if ( ! post_password_required( $post ) && ( is_post_publicly_viewable( $post ) || current_user_can( 'read_post', $post->ID ) ) ) {
			return true;
		}
		return self::not_found();
	}

	public static function can_edit( $request ) {
		$post = self::artifact( $request );
		if ( ! $post ) {
			return self::not_found();
		}
		return current_user_can( 'edit_post', $post->ID ) ? true : new WP_Error(
			'bcaa_data_forbidden', __( 'You cannot edit this artifact.', 'botcreds-agent-artifacts' ), [ 'status' => rest_authorization_required_code() ]
		);
	}

	private static function key( $request ) {
		return '_bcaa_dataset_' . strtolower( $request->get_url_params()['name'] );
	}

	public static function read( $request ) {
		$json = get_post_meta( (int) $request->get_url_params()['id'], self::key( $request ), true );
		return is_string( $json ) && '' !== $json ? new WP_REST_Response( $json ) : self::not_found();
	}

	public static function replace( $request ) {
		$json = $request->get_body();
		if ( strlen( $json ) > self::MAX_BYTES ) {
			return new WP_Error( 'bcaa_data_too_large', __( 'Datasets must not exceed 8 MiB.', 'botcreds-agent-artifacts' ), [ 'status' => 413 ] );
		}
		$type = substr( strtolower( $request->get_url_params()['name'] ), -8 ) === '.geojson' ? 'geojson' : 'json';
		$data = json_decode( $json, false, 128 );
		if ( JSON_ERROR_NONE !== json_last_error() || ( 'geojson' === $type && ! self::is_geojson( $data ) ) ) {
			return new WP_Error( 'bcaa_data_invalid', __( 'Invalid JSON or GeoJSON dataset.', 'botcreds-agent-artifacts' ), [ 'status' => 400 ] );
		}

		$id  = (int) $request->get_url_params()['id'];
		$key = self::key( $request );
		// WordPress unslashes metadata on write. Preserve the original JSON bytes.
		if ( ! update_post_meta( $id, $key, wp_slash( $json ) ) && $json !== get_post_meta( $id, $key, true ) ) {
			return new WP_Error( 'bcaa_data_write_failed', __( 'Could not save the dataset.', 'botcreds-agent-artifacts' ), [ 'status' => 500 ] );
		}

		return new WP_REST_Response( [
			'name' => strtolower( $request->get_url_params()['name'] ),
			'url'  => rest_url( ltrim( $request->get_route(), '/' ) ),
		] );
	}

	/**
	 * Check the top-level GeoJSON type and its required member.
	 * This is not geometry/topology validation.
	 */
	private static function is_geojson( $data ) {
		if ( ! is_object( $data ) || ! isset( $data->type ) || ! is_string( $data->type ) ) {
			return false;
		}
		switch ( $data->type ) {
			case 'FeatureCollection':
				return isset( $data->features ) && is_array( $data->features );
			case 'Feature':
				return property_exists( $data, 'geometry' ) && ( null === $data->geometry || is_object( $data->geometry ) )
					&& property_exists( $data, 'properties' ) && ( null === $data->properties || is_object( $data->properties ) );
			case 'GeometryCollection':
				return isset( $data->geometries ) && is_array( $data->geometries );
			case 'Point':
			case 'MultiPoint':
			case 'LineString':
			case 'MultiLineString':
			case 'Polygon':
			case 'MultiPolygon':
				return isset( $data->coordinates ) && is_array( $data->coordinates );
		}
		return false;
	}

	private static function is_data_route( $request ) {
		return preg_match( '~^/wp/v2' . self::ROUTE . '$~iD', $request->get_route() );
	}

	public static function no_cache( $response, $server, $request ) {
		if ( self::is_data_route( $request ) ) {
			// Visibility can change at any time, even for a previously public URL.
			$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
			$response->header( 'X-Content-Type-Options', 'nosniff' );
		}
		return $response;
	}

	public static function serve_json( $served, $response, $request, $server ) {
		if ( ! self::is_data_route( $request ) ) {
			return $served;
		}
		// Keep the outer response uncacheable, including REST envelope mode.
		$server->send_header( 'Cache-Control', 'private, no-store, max-age=0' );
		$server->send_header( 'X-Content-Type-Options', 'nosniff' );
		if ( $served || 'GET' !== $request->get_method() || 200 !== $response->get_status() || ! is_string( $response->get_data() ) ) {
			return $served;
		}
		// Serve the validated original JSON, never executable JSONP or re-encoded numbers.
		$server->send_header( 'Content-Type', 'application/json; charset=UTF-8' );
		echo $response->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated JSON with a JSON-only response type.
		return true;
	}
}

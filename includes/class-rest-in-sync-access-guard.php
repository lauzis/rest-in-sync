<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Limits what the sync user's Application Password can reach on the remote site.
 *
 * An Application Password is not scoped: it can do over REST whatever its user
 * can do. The sync only ever needs a handful of routes, so on the remote
 * server, a request authenticated with an Application Password of the chosen
 * "Sync user" is refused (403) unless it is one of them:
 *
 * - GET  /rest-in-sync/v1/version
 * - GET, POST/PUT/PATCH  /rest-in-sync/v1/meta/{id}
 * - GET  /wp/v2/{rest_base}, /wp/v2/{rest_base}/{id}, /wp/v2/{rest_base}/{id}/revisions
 * - POST/PUT/PATCH  /wp/v2/{rest_base}/{id}
 *
 * where {rest_base} belongs to a public, REST-enabled post type other than media. Nothing can be
 * created or deleted, and users, settings, plugins, media and every other route
 * stay out of reach even if the user's role would allow them. The same user
 * logging in to wp-admin with their normal password is not affected.
 */
class Rest_In_Sync_Access_Guard {

	public function __construct() {
		add_filter( 'rest_pre_dispatch', array( $this, 'guard_rest' ), 5, 3 );
		add_filter( 'authenticate', array( $this, 'guard_xmlrpc' ), 100 );
	}

	/**
	 * @param mixed           $result
	 * @param WP_REST_Server  $server
	 * @param WP_REST_Request $request
	 * @return mixed
	 */
	public function guard_rest( $result, $server, $request ) {
		if ( null !== $result || ! $this->is_restricted_request() ) {
			return $result;
		}

		if ( self::is_allowed( $request->get_method(), $request->get_route() ) ) {
			return $result;
		}

		Rest_In_Sync_Logs::add_error(
			'access_guard',
			sprintf( 'Refused %s %s for the sync user', $request->get_method(), $request->get_route() ),
			array( 'user_id' => get_current_user_id() )
		);

		return new WP_Error(
			'rest_in_sync_route_not_allowed',
			__( 'This Application Password belongs to the REST in Sync sync user and may only be used for syncing posts.', 'rest-in-sync' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Application Passwords also work over XML-RPC; the sync never uses it, so
	 * the sync user is refused there outright.
	 *
	 * @param WP_User|WP_Error|null $user
	 * @return WP_User|WP_Error|null
	 */
	public function guard_xmlrpc( $user ) {
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST && $user instanceof WP_User && $this->is_sync_user( $user->ID ) ) {
			return new WP_Error( 'rest_in_sync_xmlrpc_not_allowed', __( 'The REST in Sync sync user may not use XML-RPC.', 'rest-in-sync' ) );
		}

		return $user;
	}

	/**
	 * Whether a method and route are among those the sync uses.
	 *
	 * @param string $method
	 * @param string $route  e.g. /wp/v2/posts/12
	 * @return bool
	 */
	public static function is_allowed( $method, $route ) {
		$method = strtoupper( (string) $method );
		$read   = in_array( $method, array( 'GET', 'HEAD' ), true );
		$write  = in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true );
		$route  = '/' . trim( (string) $route, '/' );
		$ns     = '/' . Rest_In_Sync_Rest_Controller::NAMESPACE_NAME;

		if ( $read && $ns . '/version' === $route ) {
			return true;
		}

		if ( ( $read || $write ) && preg_match( '#^' . preg_quote( $ns, '#' ) . '/meta/\d+$#', $route ) ) {
			return true;
		}

		if ( ! preg_match( '#^/wp/v2/([^/]+)(?:/(\d+)(/revisions)?)?$#', $route, $m ) ) {
			return false;
		}

		if ( ! in_array( $m[1], self::rest_bases(), true ) ) {
			return false;
		}

		$has_id    = isset( $m[2] ) && '' !== $m[2];
		$revisions = ! empty( $m[3] );

		if ( $read ) {
			return true;
		}

		// Writes only to an existing item, never to the collection (which
		// would create a post) and never to its revisions.
		return $write && $has_id && ! $revisions;
	}

	/** @return string[] REST bases of public, REST-enabled post types. */
	private static function rest_bases() {
		$bases = array();

		foreach ( get_post_types( array( 'public' => true, 'show_in_rest' => true ), 'objects' ) as $type ) {
			// Media is public too, but the sync never touches it, and uploads
			// are the riskiest thing a leaked key could do.
			if ( 'attachment' === $type->name ) {
				continue;
			}

			$bases[] = ! empty( $type->rest_base ) ? $type->rest_base : $type->name;
		}

		return $bases;
	}

	private function is_restricted_request() {
		if ( ! Rest_In_Sync_Settings::is_remote_server() ) {
			return false;
		}

		$user_id = get_current_user_id();

		if ( ! $user_id || ! $this->is_sync_user( $user_id ) ) {
			return false;
		}

		// Only requests made with an Application Password; the same user's
		// own wp-admin session is left alone.
		return function_exists( 'rest_get_authenticated_app_password' ) && null !== rest_get_authenticated_app_password();
	}

	private function is_sync_user( $user_id ) {
		$sync_user = Rest_In_Sync_Settings::get_sync_user_id();

		return $sync_user > 0 && (int) $user_id === $sync_user;
	}
}

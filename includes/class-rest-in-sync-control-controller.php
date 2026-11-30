<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes that drive the sync from outside the admin screens.
 *
 * Everything the Sync, Details and Logs pages can do over admin-ajax (which
 * needs a browser session and a nonce) is exposed here under
 * /wp-json/rest-in-sync/v1/control/..., authenticated like any other REST
 * request — typically an Application Password. That lets a script, a test
 * suite or an MCP server check posts, compare them field by field, and push or
 * pull, exercising exactly the same code paths as the buttons.
 *
 * Every route requires manage_options, the same capability the AJAX handlers
 * require, because pushing writes to the remote site.
 */
class Rest_In_Sync_Control_Controller {

	const BASE = '/control';

	/** Sync statuses a post can be filtered by; "unchecked" means no status meta yet. */
	const LIST_STATUSES = array( 'out_of_sync', 'in_sync', 'never_synced', 'unchecked', 'any' );

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		$ns   = Rest_In_Sync_Rest_Controller::NAMESPACE_NAME;
		$post = self::BASE . '/posts/(?P<post_id>\d+)';

		$routes = array(
			self::BASE . '/status'          => array( 'GET', 'get_status' ),
			self::BASE . '/test-connection' => array( 'POST', 'test_connection' ),
			self::BASE . '/batch'           => array( 'POST', 'run_batch' ),
			self::BASE . '/logs'            => array( 'GET', 'get_logs' ),
			self::BASE . '/posts'           => array( 'GET', 'list_posts' ),
			$post                           => array( 'GET', 'get_post_state' ),
			$post . '/check'                => array( 'POST', 'check_post' ),
			$post . '/compare'              => array( 'GET', 'compare_post' ),
			$post . '/push'                 => array( 'POST', 'push_post' ),
			$post . '/pull'                 => array( 'POST', 'pull_post' ),
			$post . '/ignore'               => array( 'POST', 'ignore_post' ),
		);

		foreach ( $routes as $route => $def ) {
			register_rest_route( $ns, $route, array(
				array(
					'methods'             => $def[0],
					'callback'            => array( $this, $def[1] ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			) );
		}
	}

	public function check_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Configuration and health in one place: the first thing to look at when a
	 * sync misbehaves. The application password is reported only as set/unset.
	 */
	public function get_status() {
		global $wpdb;

		$counts = $wpdb->get_results( $wpdb->prepare(
			"SELECT meta_value AS status, COUNT(*) AS n FROM {$wpdb->postmeta} WHERE meta_key = %s GROUP BY meta_value",
			Rest_In_Sync_Sync_Checker::META_STATUS
		), ARRAY_A );

		$by_status = array();
		foreach ( $counts as $row ) {
			$by_status[ $row['status'] ] = (int) $row['n'];
		}

		$versions = Rest_In_Sync_Version::check( true );
		$remote   = Rest_In_Sync_Version::remote();

		return rest_ensure_response( array(
			'site'                  => home_url(),
			'local_version'         => Rest_In_Sync_Version::local(),
			'remote_version'        => is_wp_error( $remote ) ? null : $remote,
			'versions_match'        => true === $versions,
			'version_error'         => is_wp_error( $versions ) ? $versions->get_error_message() : null,
			'is_remote_server'      => Rest_In_Sync_Settings::is_remote_server(),
			'sync_user'             => Rest_In_Sync_Settings::get_sync_user_login() ?: null,
			'sync_user_exists'      => Rest_In_Sync_Settings::get_sync_user_id() > 0,
			'connection_configured' => Rest_In_Sync_Settings::is_connection_configured(),
			'remote_site_url'       => Rest_In_Sync_Settings::get_site_url(),
			'remote_username'       => Rest_In_Sync_Settings::get_username(),
			'app_password_set'      => '' !== trim( (string) Rest_In_Sync_Settings::get_app_password() ),
			'post_types'            => Rest_In_Sync_Settings::get_post_types_to_sync(),
			'cron'                  => array(
				'batch_size'      => Rest_In_Sync_Settings::get_cron_batch_size(),
				'interval'        => Rest_In_Sync_Settings::get_cron_interval(),
				'threshold_hours' => Rest_In_Sync_Settings::get_resync_threshold_hours(),
				'next_run'        => $this->format_time( wp_next_scheduled( Rest_In_Sync_Cron::HOOK ) ),
			),
			'posts_by_status'       => $by_status,
			'diff_cache'            => Rest_In_Sync_Diff_Cache::stats(),
			'logging_enabled'       => Rest_In_Sync_Settings::logging_enabled(),
		) );
	}

	public function test_connection() {
		return rest_ensure_response( ( new Rest_In_Sync_Connection_Tester() )->test() );
	}

	/**
	 * Runs one cron batch now and reports which posts it checked, so a test can
	 * drive the cron path without waiting for WP-Cron.
	 */
	public function run_batch() {
		$blocked = $this->driver_error();
		if ( $blocked ) {
			return $blocked;
		}

		global $wpdb;

		$started = time();
		Rest_In_Sync_Sync_Checker::run();

		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND CAST(meta_value AS UNSIGNED) >= %d ORDER BY post_id",
			Rest_In_Sync_Sync_Checker::META_LAST_CHECKED,
			$started
		) );

		return rest_ensure_response( array(
			'checked' => array_map( array( $this, 'post_state' ), array_filter( array_map( 'get_post', $ids ) ) ),
		) );
	}

	public function get_logs( WP_REST_Request $request ) {
		$limit = max( 1, min( 500, (int) ( $request->get_param( 'limit' ) ?: 50 ) ) );

		return rest_ensure_response( array(
			'enabled' => Rest_In_Sync_Settings::logging_enabled(),
			'lines'   => Rest_In_Sync_Logs::read( $limit ),
		) );
	}

	/**
	 * Lists posts by sync status, newest check first. Status "unchecked" lists
	 * syncable posts that have never been checked at all.
	 */
	public function list_posts( WP_REST_Request $request ) {
		$status   = (string) ( $request->get_param( 'status' ) ?: 'out_of_sync' );
		$per_page = max( 1, min( 200, (int) ( $request->get_param( 'per_page' ) ?: 50 ) ) );
		$page     = max( 1, (int) ( $request->get_param( 'page' ) ?: 1 ) );

		if ( ! in_array( $status, self::LIST_STATUSES, true ) ) {
			return new WP_Error( 'rest_in_sync_bad_status', 'status must be one of: ' . implode( ', ', self::LIST_STATUSES ), array( 'status' => 400 ) );
		}

		$post_type = $request->get_param( 'post_type' );
		$args      = array(
			'post_type'      => $post_type ? array_map( 'sanitize_key', (array) $post_type ) : Rest_In_Sync_Settings::get_post_types_to_sync(),
			'post_status'    => Rest_In_Sync_Sync_Checker::ELIGIBLE_POST_STATUSES,
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'suppress_filters' => true,
		);

		if ( 'unchecked' === $status ) {
			$args['meta_query'] = array( array( 'key' => Rest_In_Sync_Sync_Checker::META_STATUS, 'compare' => 'NOT EXISTS' ) );
		} elseif ( 'any' !== $status ) {
			$args['meta_query'] = array( array( 'key' => Rest_In_Sync_Sync_Checker::META_STATUS, 'value' => $status ) );
		}

		$search = (string) $request->get_param( 'search' );
		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		$query = new WP_Query( $args );

		return rest_ensure_response( array(
			'total' => (int) $query->found_posts,
			'page'  => $page,
			'posts' => array_map( array( $this, 'post_state' ), $query->posts ),
		) );
	}

	public function get_post_state( WP_REST_Request $request ) {
		$post = $this->post_from( $request );

		return is_wp_error( $post ) ? $post : rest_ensure_response( $this->post_state( $post, true ) );
	}

	/** Re-runs the sync check for one post and returns its new state and stored diff. */
	public function check_post( WP_REST_Request $request ) {
		$post = $this->post_from( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$blocked = $this->driver_error();
		if ( $blocked ) {
			return $blocked;
		}

		$result = ( new Rest_In_Sync_Sync_Checker() )->check_single( $post );

		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 502, 'post' => $this->post_state( $post ) ) );

			return $result;
		}

		$state = $this->post_state( get_post( $post->ID ), true );

		return rest_ensure_response( $state );
	}

	/**
	 * The live, full field-by-field comparison the Details page shows.
	 *
	 * Params: only_diff (default true) leaves out equal fields; max_length
	 * (default 0 = no limit) truncates long values such as post content.
	 */
	public function compare_post( WP_REST_Request $request ) {
		$post = $this->post_from( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$comparison = ( new Rest_In_Sync_Sync_Checker() )->get_comparison( $post );

		if ( is_wp_error( $comparison ) ) {
			return $this->as_rest_error( $comparison );
		}

		$only_diff  = ! in_array( (string) $request->get_param( 'only_diff' ), array( '0', 'false' ), true );
		$max_length = max( 0, (int) $request->get_param( 'max_length' ) );
		$rows       = array();

		foreach ( $comparison['rows'] as $row ) {
			if ( $only_diff && empty( $row['differs'] ) ) {
				continue;
			}

			$row['excluded_from_sync'] = Rest_In_Sync_Field_Settings::is_excluded_from_sync( $row['key'] );
			$row['excluded_from_diff'] = Rest_In_Sync_Field_Settings::is_excluded_from_diff( $row['key'] );
			$row['local']              = $this->truncate( $row['local'], $max_length );
			$row['remote']             = $this->truncate( $row['remote'], $max_length );
			$rows[]                    = $row;
		}

		$comparison['total_rows']     = count( $comparison['rows'] );
		$comparison['differing_rows'] = count( array_filter( $comparison['rows'], static function ( $r ) {
			return ! empty( $r['differs'] );
		} ) );
		$comparison['rows']           = $rows;

		return rest_ensure_response( $comparison );
	}

	/** Body: {"fields": ["title", "content", "<meta_key>", ...]}. */
	public function push_post( WP_REST_Request $request ) {
		return $this->transfer( $request, 'push_to_remote' );
	}

	/** Body: {"fields": ["title", "content", "<meta_key>", ...]}. */
	public function pull_post( WP_REST_Request $request ) {
		return $this->transfer( $request, 'pull_from_remote' );
	}

	public function ignore_post( WP_REST_Request $request ) {
		$post = $this->post_from( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		( new Rest_In_Sync_Sync_Checker() )->ignore_until_next_check( $post );

		return rest_ensure_response( $this->post_state( $post ) );
	}

	private function transfer( WP_REST_Request $request, $method ) {
		$post = $this->post_from( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$fields = $request->get_param( 'fields' );
		$fields = is_array( $fields ) ? array_values( array_filter( array_map( 'sanitize_text_field', $fields ) ) ) : array();

		if ( empty( $fields ) ) {
			return new WP_Error( 'rest_in_sync_no_fields', 'Pass "fields": a list of field or meta keys, e.g. ["title","content"].', array( 'status' => 400 ) );
		}

		$result = ( new Rest_In_Sync_Sync_Checker() )->$method( $post, $fields );

		if ( is_wp_error( $result ) ) {
			return $this->as_rest_error( $result );
		}

		return rest_ensure_response( array(
			'done'   => true,
			'fields' => $fields,
			'state'  => $this->post_state( get_post( $post->ID ), true ),
		) );
	}

	/**
	 * Why this site cannot drive a sync, or null when it can. Checked up front
	 * because check_single()/run_batch() return silently in these cases.
	 */
	private function driver_error() {
		if ( Rest_In_Sync_Settings::is_remote_server() ) {
			return new WP_Error( 'rest_in_sync_remote_server', 'This site is set as the remote server ("This is the remote server" in Settings), so it does not run sync checks.', array( 'status' => 409 ) );
		}

		if ( ! Rest_In_Sync_Settings::is_connection_configured() ) {
			return new WP_Error( 'rest_in_sync_not_configured', 'The remote connection (site URL, username, application password) is not fully configured.', array( 'status' => 409 ) );
		}

		return null;
	}

	private function post_from( WP_REST_Request $request ) {
		$post = get_post( (int) $request['post_id'] );

		if ( ! $post || 'revision' === $post->post_type ) {
			return new WP_Error( 'rest_in_sync_not_found', 'Post not found.', array( 'status' => 404 ) );
		}

		return $post;
	}

	/**
	 * A post's sync bookkeeping. With $with_diff, also the stored diff (the
	 * fields that differed at the last check).
	 */
	private function post_state( WP_Post $post, $with_diff = false ) {
		$meta = static function ( $key ) use ( $post ) {
			return get_post_meta( $post->ID, $key, true );
		};

		$last_checked = (int) $meta( Rest_In_Sync_Sync_Checker::META_LAST_CHECKED );
		$language     = apply_filters( 'wpml_element_language_code', null, array( 'element_id' => $post->ID, 'element_type' => $post->post_type ) );

		$state = array(
			'id'              => $post->ID,
			'title'           => $post->post_title,
			'post_type'       => $post->post_type,
			'post_status'     => $post->post_status,
			'slug'            => $post->post_name,
			'language'        => $language,
			'link'            => get_permalink( $post ),
			'sync_status'     => $meta( Rest_In_Sync_Sync_Checker::META_STATUS ) ?: 'unchecked',
			'remote_id'       => (int) $meta( Rest_In_Sync_Sync_Checker::META_REMOTE_ID ) ?: null,
			'uuid'            => $meta( Rest_In_Sync_Sync_Checker::META_UUID ) ?: null,
			'last_checked'    => $this->format_time( $last_checked ),
			'last_checked_ts' => $last_checked,
			'checked_version' => $meta( Rest_In_Sync_Sync_Checker::META_CHECKED_VERSION ) ?: null,
			'ignored'         => '1' === $meta( Rest_In_Sync_Sync_Checker::META_IGNORED ),
		);

		if ( $with_diff ) {
			$state['diff'] = null;
			$diff_id       = $meta( Rest_In_Sync_Sync_Checker::META_DIFF_ID );

			if ( $diff_id && wp_is_uuid( $diff_id ) && is_readable( REST_IN_SYNC_DIFF_PATH . $diff_id . '.json' ) ) {
				$file          = json_decode( (string) file_get_contents( REST_IN_SYNC_DIFF_PATH . $diff_id . '.json' ), true );
				$state['diff'] = isset( $file['diff'] ) ? $this->summarize_diff( $file['diff'] ) : null;
			}
		}

		return $state;
	}

	/** The stored diff with long values shortened; the full values come from /compare. */
	private function summarize_diff( $diff ) {
		if ( ! is_array( $diff ) ) {
			return $diff;
		}

		foreach ( $diff as $key => $value ) {
			$diff[ $key ] = is_array( $value ) ? $this->summarize_diff( $value ) : $this->truncate( $value, 300 );
		}

		return $diff;
	}

	private function truncate( $value, $max_length ) {
		if ( ! is_string( $value ) ) {
			if ( is_scalar( $value ) || null === $value ) {
				return $value;
			}
			$value = wp_json_encode( $value );
		}

		if ( $max_length > 0 && mb_strlen( $value ) > $max_length ) {
			return mb_substr( $value, 0, $max_length ) . sprintf( '… [%d more chars]', mb_strlen( $value ) - $max_length );
		}

		return $value;
	}

	private function format_time( $ts ) {
		return $ts ? gmdate( 'c', (int) $ts ) : null;
	}

	/** Sync errors carry no HTTP status; give them a 4xx/5xx one so clients see a failure. */
	private function as_rest_error( WP_Error $error ) {
		$data = $error->get_error_data();

		if ( ! is_array( $data ) || empty( $data['status'] ) ) {
			$data           = is_array( $data ) ? $data : array();
			$data['status'] = 'rest_in_sync_no_remote_match' === $error->get_error_code() ? 404 : 409;
			$error->add_data( $data );
		}

		return $error;
	}
}

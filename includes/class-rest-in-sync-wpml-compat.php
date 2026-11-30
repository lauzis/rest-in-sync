<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps synced translations from being overwritten by WPML.
 *
 * WPML remembers for each translation whether it was last edited in the
 * normal WordPress editor ("native-editor") or in WPML's translation editor.
 * Only the second kind is rebuilt from WPML's string translations whenever
 * its original is saved, which throws away any text that was edited in the
 * post itself (or, when the strings have no translations, replaces the
 * translation with the original language).
 *
 * WPML only recognises a native edit when it comes from the classic edit
 * screen, so a translation written by the sync (a REST write on the remote
 * server, or a pull on this site) would be marked "translation-editor".
 * Since the sync copies finished post content, it is a native edit, and is
 * marked as one.
 */
class Rest_In_Sync_Wpml_Compat {

	/** @var int Depth of pulls in progress on this site. */
	private static $pulling = 0;

	public function __construct() {
		add_filter( 'wpml_pb_is_editing_translation_with_native_editor', array( $this, 'mark_native' ), 10, 2 );
	}

	/** Call around a pull's writes to this site. */
	public static function begin_pull() {
		++self::$pulling;
	}

	public static function end_pull() {
		self::$pulling = max( 0, self::$pulling - 1 );
	}

	/**
	 * @param bool $is_native
	 * @param int  $post_id
	 * @return bool
	 */
	public function mark_native( $is_native, $post_id ) {
		if ( $is_native ) {
			return true;
		}

		return self::$pulling > 0 || $this->is_sync_rest_write();
	}

	/** A REST write by the sync user's Application Password on the remote server. */
	private function is_sync_rest_write() {
		if ( ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! Rest_In_Sync_Settings::is_remote_server() ) {
			return false;
		}

		$sync_user = Rest_In_Sync_Settings::get_sync_user_id();

		return $sync_user > 0
			&& get_current_user_id() === $sync_user
			&& function_exists( 'rest_get_authenticated_app_password' )
			&& null !== rest_get_authenticated_app_password();
	}
}

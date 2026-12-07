<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Lauzis\WpPackages\I18n\Language;

/**
 * A post's language, as the site's translation plugin has it.
 *
 * Asked of the shared Language class, so it is the same with WPML, with
 * Polylang or with neither. Never the language of the request: the sync runs
 * from cron and REST, where the request's language says nothing about the post.
 */
class Rest_In_Sync_Language {

	/**
	 * @param WP_Post|int $post
	 * @return string A language code ("lv"), or '' when no translation plugin knows the post.
	 */
	public static function for_post( $post ) {
		$post_id = $post instanceof WP_Post ? (int) $post->ID : (int) $post;

		if ( $post_id <= 0 || ! class_exists( Language::class ) ) {
			return '';
		}

		return Language::for_post( $post_id, false );
	}
}

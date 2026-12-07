<?php

use Lauzis\WpPackages\Testing\LanguageFixture as F;
use PHPUnit\Framework\TestCase;

/**
 * The language sent with remote lookups and reported by the control API: the
 * post's own, the same with WPML, with Polylang or with neither.
 * Run per translation plugin: LANG_BACKEND=wpml|polylang|none.
 */
class LanguageTest extends TestCase {

	private bool $multilingual;

	protected function setUp(): void {
		F::reset( array( 'lv' => 'lv', 'en' => 'en_US', 'ru' => 'ru_RU' ), 'lv' );
		F::post( 10, 'lv', 'post', 'article' );
		F::post( 11, 'ru', 'post', 'article' );
		F::post( 20, 'en', 'page' );

		$this->multilingual = 'none' !== ( getenv( 'LANG_BACKEND' ) ?: 'none' );
	}

	public function test_a_post_has_its_language(): void {
		$this->assertSame( $this->multilingual ? 'ru' : '', Rest_In_Sync_Language::for_post( new WP_Post( array( 'ID' => 11, 'post_type' => 'post' ) ) ) );
		$this->assertSame( $this->multilingual ? 'en' : '', Rest_In_Sync_Language::for_post( 20 ) );
	}

	public function test_the_default_language_is_sent_too(): void {
		// Not left out for the default language: the remote may scope a
		// lookup without "lang" to whatever language it picks for the request.
		$this->assertSame( $this->multilingual ? 'lv' : '', Rest_In_Sync_Language::for_post( 10 ) );
	}

	public function test_not_the_language_of_the_request(): void {
		// The cron or a REST call may run in any language.
		F::$current = 'en';

		$this->assertSame( $this->multilingual ? 'ru' : '', Rest_In_Sync_Language::for_post( 11 ) );
	}

	public function test_a_post_no_plugin_knows_has_none(): void {
		$this->assertSame( '', Rest_In_Sync_Language::for_post( 999 ) );
		$this->assertSame( '', Rest_In_Sync_Language::for_post( 0 ) );
	}
}

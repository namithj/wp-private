<?php
/**
 * Tests for the wp-private/protected block (F022).
 *
 * @package WpPrivate
 */

require_once dirname( __DIR__ ) . '/includes/class-wpp-test-case.php';

/**
 * Class BlockTest
 *
 * @group blocks
 */
class BlockTest extends WPP_Test_Case {

	const MARKUP = '<!-- wp:wp-private/protected --><!-- wp:paragraph --><p>SECRET</p><!-- /wp:paragraph --><!-- /wp:wp-private/protected -->';

	/**
	 * The block is registered, dynamic, and has no attributes yet.
	 *
	 * @return void
	 */
	public function test_block_is_registered() {
		$type = WP_Block_Type_Registry::get_instance()->get_registered( 'wp-private/protected' );
		$this->assertNotNull( $type );
		$this->assertTrue( $type->is_dynamic() );
	}

	/**
	 * WP-BB-1: the callback gets the rendered inner blocks and visitors never see them.
	 *
	 * @return void
	 */
	public function test_visitor_gets_prompt_and_user_gets_inner_blocks() {
		$out = do_blocks( self::MARKUP );
		$this->assertStringNotContainsString( 'SECRET', $out );
		$this->assertStringContainsString( 'wp-private-prompt', $out );

		$this->login_as();
		$out = do_blocks( self::MARKUP );
		$this->assertStringContainsString( 'SECRET</p>', $out );
	}

	/**
	 * Block and shortcode give identical prompt markup.
	 *
	 * @return void
	 */
	public function test_prompt_matches_shortcode() {
		$normalise = static fn( $html ) => preg_replace( '/wp-private-(loginform|user-login|user-pass|rememberme|submit)-\d+/', 'wp-private-$1-N', $html );
		$this->assertSame( $normalise( do_shortcode( '[protected]SECRET[/protected]' ) ), $normalise( do_blocks( self::MARKUP ) ) );
	}

	/**
	 * A blocked user gets the stored message.
	 *
	 * @return void
	 */
	public function test_blocked_user() {
		$id = $this->login_as();
		$this->store( [ 'blocked_users' => [ (string) $id ] ] );
		$out = do_blocks( self::MARKUP );
		$this->assertStringNotContainsString( 'SECRET', $out );
		$this->assertSame( \WpPrivate\Settings::authorized_text(), $out );
	}

	/**
	 * Anonymous REST (context=view) shows the prompt, not the content; edit context is refused.
	 *
	 * @return void
	 */
	public function test_rest_does_not_leak() {
		$post_id  = self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_content' => self::MARKUP,
			]
		);
		$request  = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
		$response = rest_do_request( $request );
		$this->assertStringNotContainsString( 'SECRET', wp_json_encode( $response->get_data() ) );

		$request = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
		$request->set_param( 'context', 'edit' );
		$this->assertSame( 401, rest_do_request( $request )->get_status() );
	}

	/**
	 * The builder's editor stylesheet is not printed on the front end.
	 *
	 * @return void
	 */
	public function test_editor_style_not_on_front_end() {
		do_action( 'wp_enqueue_scripts' );
		$this->assertFalse( wp_style_is( 'wp-private-blocks-editor-style', 'enqueued' ) );
		$this->assertFalse( wp_style_is( 'wp-private-blocks-editor-style', 'registered' ) );
	}

	/**
	 * Post content with one footnote inside the block and one outside.
	 *
	 * @return int Post ID.
	 */
	private function footnote_post() {
		$content = '<!-- wp:wp-private/protected --><!-- wp:paragraph --><p>SECRET<sup data-fn="fn1" class="fn"><a href="#fn1" id="fn1-link">1</a></sup></p><!-- /wp:paragraph --><!-- /wp:wp-private/protected --><!-- wp:paragraph --><p>Open<sup data-fn="fn2" class="fn"><a href="#fn2" id="fn2-link">2</a></sup></p><!-- /wp:paragraph --><!-- wp:footnotes /-->';
		$post_id = self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_content' => $content,
			]
		);
		$notes   = [
			[
				'id'      => 'fn1',
				'content' => 'FN-HIDDEN',
			],
			[
				'id'      => 'fn2',
				'content' => 'FN-OPEN',
			],
		];
		update_post_meta( $post_id, 'footnotes', wp_json_encode( $notes ) );
		return $post_id;
	}

	/**
	 * Render the post through the_content on the front end.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function render_post( $post_id ) {
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );
		$out = apply_filters( 'the_content', $GLOBALS['post']->post_content );
		wp_reset_postdata();
		return $out;
	}

	/**
	 * Footnote text for a reference inside the block is not printed to visitors.
	 *
	 * @return void
	 */
	public function test_footnotes_hidden_on_front_end_for_visitor() {
		$out = $this->render_post( $this->footnote_post() );
		$this->assertStringNotContainsString( 'FN-HIDDEN', $out );
		$this->assertStringContainsString( 'FN-OPEN', $out );
	}

	/**
	 * Anonymous REST does not return the hidden footnote.
	 *
	 * @return void
	 */
	public function test_footnotes_hidden_in_rest() {
		// Core exposes the meta only for post types that support custom fields, as a site's theme or plugin may enable.
		add_post_type_support( 'post', 'custom-fields' );
		register_block_core_footnotes_post_meta();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$post_id                   = $this->footnote_post();
		$data                      = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id ) )->get_data();
		$json                      = wp_json_encode( $data['meta'] ?? [] );
		unregister_meta_key( 'post', 'footnotes', 'post' );
		remove_post_type_support( 'post', 'custom-fields' );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertStringNotContainsString( 'FN-HIDDEN', $json );
		$this->assertStringContainsString( 'FN-OPEN', $json );
	}

	/**
	 * A user who may see the block gets every footnote.
	 *
	 * @return void
	 */
	public function test_footnotes_shown_to_allowed_user() {
		$post_id = $this->footnote_post();
		$this->login_as();
		$out = $this->render_post( $post_id );
		$this->assertStringContainsString( 'FN-HIDDEN', $out );
		$this->assertStringContainsString( 'FN-OPEN', $out );
	}

	/**
	 * A blocked user does not get the hidden footnote.
	 *
	 * @return void
	 */
	public function test_footnotes_hidden_from_blocked_user() {
		$post_id = $this->footnote_post();
		$id      = $this->login_as();
		$this->store( [ 'blocked_users' => [ (string) $id ] ] );
		$out = $this->render_post( $post_id );
		$this->assertStringNotContainsString( 'FN-HIDDEN', $out );
		$this->assertStringContainsString( 'FN-OPEN', $out );
	}

	/**
	 * Someone who can edit the post gets the full meta (the editor saves it back).
	 *
	 * @return void
	 */
	public function test_footnotes_full_for_editor() {
		$post_id = $this->footnote_post();
		$this->login_as( 'editor' );
		$meta = get_post_meta( $post_id, 'footnotes', true );
		$this->assertStringContainsString( 'FN-HIDDEN', $meta );
		$this->assertStringContainsString( 'FN-OPEN', $meta );
	}

	/**
	 * A post without the block keeps its footnote meta untouched.
	 *
	 * @return void
	 */
	public function test_footnotes_untouched_without_block() {
		$post_id = self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Open<sup data-fn="fn1">1</sup></p><!-- /wp:paragraph -->',
			]
		);
		update_post_meta( $post_id, 'footnotes', '[{"id":"fn1","content":"FN-HIDDEN"}]' );
		$this->assertStringContainsString( 'FN-HIDDEN', get_post_meta( $post_id, 'footnotes', true ) );
	}
}

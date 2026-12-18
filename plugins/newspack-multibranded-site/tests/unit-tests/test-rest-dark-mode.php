<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class TestRestDarkMode
 *
 * @package Newspack_Multibranded_Site
 */

use Newspack_Multibranded_Site\Meta\Block_Theme_Dark_Palette;
use Newspack_Multibranded_Site\Meta\Dark_Mode;
use Newspack_Multibranded_Site\Meta\Logo;
use Newspack_Multibranded_Site\Meta\Logo_Alt;
use Newspack_Multibranded_Site\Meta\Logo_Alt_Reversed;
use Newspack_Multibranded_Site\Meta\Logo_Reversed;

/**
 * Editing a brand's dark mode, dark colors and logos over REST.
 */
class TestRestDarkMode extends Newspack_Multibranded_Rest_Testcase {

	/**
	 * Metas with a value that is fine and one that is not.
	 *
	 * @return array[]
	 */
	public function metas() {
		return [
			'dark mode'         => [ Dark_Mode::class, 'no', 'maybe' ],
			'dark palette'      => [ Block_Theme_Dark_Palette::class, [ 'accent-2' => '#FFa496' ], [ 'accent' => 'red;}' ] ],
			'reversed logo'     => [ Logo_Reversed::class, 123, 'invalid' ],
			'alt logo'          => [ Logo_Alt::class, 123, 'invalid' ],
			'reversed alt logo' => [ Logo_Alt_Reversed::class, 123, 'invalid' ],
		];
	}

	/**
	 * The same people as for the brand's other settings can edit them.
	 *
	 * @param string $meta  Meta class.
	 * @param mixed  $valid A valid value.
	 *
	 * @dataProvider metas
	 */
	public function test_permissions( $meta, $valid ) {
		$this->assertSame( Logo::get_capability(), $meta::get_capability() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->dispatch_request_to_edit_termmeta( $meta::get_key(), $valid )->get_status() );

		wp_set_current_user( $this->secondary_user_id->ID );
		$this->assertSame( 403, $this->dispatch_request_to_edit_termmeta( $meta::get_key(), $valid )->get_status() );
		$this->assertFalse( metadata_exists( 'term', $this->term1->term_id, $meta::get_key() ) );
	}

	/**
	 * Valid values are saved and invalid ones refused.
	 *
	 * @param string $meta    Meta class.
	 * @param mixed  $valid   A valid value.
	 * @param mixed  $invalid An invalid value.
	 *
	 * @dataProvider metas
	 */
	public function test_input( $meta, $valid, $invalid ) {
		wp_set_current_user( $this->user_id->ID );
		$response = $this->dispatch_request_to_edit_termmeta( $meta::get_key(), $valid );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $valid, $response->get_data()['meta'][ $meta::get_key() ] );

		$this->assertSame( 400, $this->dispatch_request_to_edit_termmeta( $meta::get_key(), $invalid )->get_status() );
		$this->assertEquals( $valid, get_term_meta( $this->term1->term_id, $meta::get_key(), true ) );
	}

	/**
	 * Values saved without REST are cleaned too.
	 */
	public function test_sanitize() {
		$id = $this->term1->term_id;
		update_term_meta( $id, Dark_Mode::get_key(), 'maybe' );
		update_term_meta( $id, Logo_Alt::get_key(), '12abc' );
		update_term_meta(
			$id,
			Block_Theme_Dark_Palette::get_key(),
			[
				'accent'   => '#abc',
				'base'     => "#000000\n",
				'contrast' => '#fff;}body{display:none',
				'a}b'      => '#ffffff',
			]
		);

		$this->assertSame( 'yes', get_term_meta( $id, Dark_Mode::get_key(), true ) );
		$this->assertEquals( 12, get_term_meta( $id, Logo_Alt::get_key(), true ) );
		$this->assertSame( [ 'accent' => '#abc' ], get_term_meta( $id, Block_Theme_Dark_Palette::get_key(), true ) );
	}

	/**
	 * A brand that never saved the setting takes part in dark mode.
	 */
	public function test_default() {
		wp_set_current_user( $this->user_id->ID );
		$data = $this->server->dispatch( new WP_REST_Request( 'GET', '/wp/v2/brand/' . $this->term1->term_id ) )->get_data();
		$this->assertSame( 'yes', $data['meta'][ Dark_Mode::get_key() ] );
		$this->assertSame( [], (array) $data['meta'][ Block_Theme_Dark_Palette::get_key() ] );
	}
}

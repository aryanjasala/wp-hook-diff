<?php

declare( strict_types = 1 );

namespace WpHookDiff\Tests;

use PHPUnit\Framework\TestCase;
use WpHookDiff\Extractor;
use WpHookDiff\Names;

final class ExtractorTest extends TestCase {

	/** @var array<string, array<string, mixed>> */
	private static array $hooks = [];

	/** @var array<string, array<string, mixed>> */
	private static array $functions = [];

	public static function setUpBeforeClass(): void {
		$result = ( new Extractor() )->extract( (string) file_get_contents( __DIR__ . '/fixtures/sample.php' ) );
		foreach ( $result['hooks'] as $hook ) {
			self::$hooks[ $hook['name'] ] = $hook;
		}
		foreach ( $result['deprecated_functions'] as $function ) {
			self::$functions[ $function['name'] ] = $function;
		}
	}

	public function test_finds_every_hook_and_skips_plumbing(): void {
		$names = array_keys( self::$hooks );
		sort( $names );
		$this->assertSame(
			[ 'in_closure', 'login_headertitle', 'old_action', 'option_{$option}', 'pre_option_{$option}', 'save_post_{$post->post_type}', 'widget_title', 'wp_body_open', 'wpmu_new_blog' ],
			$names
		);
	}

	public function test_literal_hook(): void {
		$this->assertSame( 'action', self::$hooks['wp_body_open']['type'] );
		$this->assertFalse( self::$hooks['wp_body_open']['dynamic'] );
		$this->assertSame( '5.2.0', self::$hooks['wp_body_open']['since'] );
		$this->assertSame( 7, self::$hooks['wp_body_open']['line'] );
		$this->assertNull( self::$hooks['wp_body_open']['deprecated'] );
	}

	public function test_dynamic_names_are_normalised(): void {
		$this->assertTrue( self::$hooks['pre_option_{$option}']['dynamic'] );
		$this->assertSame( 'filter', self::$hooks['pre_option_{$option}']['type'] );
		$this->assertSame( '1.5.0', self::$hooks['pre_option_{$option}']['since'], 'first @since wins' );
		$this->assertTrue( self::$hooks['option_{$option}']['dynamic'], 'concatenation becomes braces' );
		$this->assertNull( self::$hooks['option_{$option}']['since'], '"documented in" has no @since' );
		$this->assertTrue( self::$hooks['save_post_{$post->post_type}']['dynamic'] );
	}

	public function test_since_mu_and_nested_docblocks(): void {
		$this->assertSame( '3.0.0', self::$hooks['wpmu_new_blog']['since'] );
		$this->assertSame( 'action', self::$hooks['wpmu_new_blog']['type'] );
		$this->assertSame( '2.6.0', self::$hooks['widget_title']['since'], 'docblock on an array item' );
		$this->assertSame( '3.7.0', self::$hooks['save_post_{$post->post_type}']['since'], 'not the enclosing function docblock' );
		$this->assertSame( '6.1.0', self::$hooks['in_closure']['since'] );
	}

	public function test_deprecated_hooks(): void {
		$this->assertSame( [ 'version' => '5.2.0', 'replacement' => 'login_headertext' ], self::$hooks['login_headertitle']['deprecated'] );
		$this->assertSame( 'filter', self::$hooks['login_headertitle']['type'] );
		$this->assertSame( [ 'version' => '6.0.0', 'replacement' => null ], self::$hooks['old_action']['deprecated'] );
		$this->assertSame( 'action', self::$hooks['old_action']['type'] );
	}

	public function test_deprecated_functions(): void {
		$this->assertSame( [ 'old_thing', 'Old_Class::old_method' ], array_keys( self::$functions ) );
		$this->assertSame( '5.5.0', self::$functions['old_thing']['version'] );
		$this->assertSame( 'new_thing()', self::$functions['old_thing']['replacement'] );
		$this->assertSame( '4.9.0', self::$functions['Old_Class::old_method']['version'] );
		$this->assertNull( self::$functions['Old_Class::old_method']['replacement'] );
	}

	public function test_file_without_hooks_is_not_parsed(): void {
		$this->assertSame( [ 'hooks' => [], 'deprecated_functions' => [] ], ( new Extractor() )->extract( '<?php echo 1;' ) );
	}

	public function test_since_parsing(): void {
		$this->assertSame( '4.4.0', Extractor::since( "/**\n * @since 4.4.0\n */" ) );
		$this->assertSame( '3.0.0', Extractor::since( "/**\n * @since MU (3.0.0)\n */" ) );
		$this->assertNull( Extractor::since( '/** This action is documented in wp-admin/x.php */' ) );
	}

	public function test_shape(): void {
		$this->assertSame( 'save_post_{*}', Names::shape( 'save_post_{$post->post_type}' ) );
		$this->assertSame( 'save_post_', Names::literal_text( 'save_post_{$post_type}' ) );
	}
}

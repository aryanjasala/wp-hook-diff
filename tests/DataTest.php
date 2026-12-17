<?php

declare( strict_types = 1 );

namespace WpHookDiff\Tests;

use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks the built data/ folder: every file against its JSON schema, and
 * facts confirmed by reading the WordPress source of each release. Set
 * HOOKDIFF_DATA to test another folder. Skipped when nothing is built.
 */
final class DataTest extends TestCase {

	private static function dir(): string {
		return getenv( 'HOOKDIFF_DATA' ) ?: dirname( __DIR__ ) . '/data';
	}

	/**
	 * @return mixed
	 */
	private static function json( string $relative ) {
		$path = self::dir() . '/' . $relative;
		if ( ! is_file( $path ) ) {
			self::markTestSkipped( "{$relative} not built" );
		}
		return json_decode( (string) file_get_contents( $path ), false, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function hooks( string $version ): array {
		$doc = self::json( "hooks/{$version}.json" );
		return json_decode( (string) json_encode( $doc ), true );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function diff( string $from, string $to ): array {
		return json_decode( (string) json_encode( self::json( "diff/{$from}...{$to}.json" ) ), true );
	}

	private static function assertValid( mixed $data, string $schema, string $label ): void {
		$validator = new Validator();
		$validator->validate( $data, (object) [ '$ref' => 'file://' . dirname( __DIR__ ) . '/schema/' . $schema ] );
		$errors = array_map( static fn ( array $e ): string => $e['property'] . ': ' . $e['message'], array_slice( $validator->getErrors(), 0, 5 ) );
		self::assertTrue( $validator->isValid(), $label . ' ' . implode( '; ', $errors ) );
	}

	/**
	 * @return iterable<string, array{0: string, 1: string}>
	 */
	public static function files(): iterable {
		$dir = self::dir();
		foreach ( glob( $dir . '/hooks/*.json' ) ?: [] as $file ) {
			yield 'hooks/' . basename( $file ) => [ $file, 'hooks.schema.json' ];
		}
		foreach ( glob( $dir . '/diff/*.json' ) ?: [] as $file ) {
			yield 'diff/' . basename( $file ) => [ $file, 'diff.schema.json' ];
		}
		if ( is_file( $dir . '/versions.json' ) ) {
			yield 'versions.json' => [ $dir . '/versions.json', 'versions.schema.json' ];
		} else {
			yield 'not built' => [ '', '' ];
		}
	}

	#[DataProvider( 'files' )]
	public function test_file_matches_schema( string $file, string $schema ): void {
		if ( '' === $file ) {
			$this->markTestSkipped( 'data/ not built' );
		}
		self::assertValid( json_decode( (string) file_get_contents( $file ), false, 512, JSON_THROW_ON_ERROR ), $schema, basename( $file ) );
	}

	public function test_versions_cover_every_major_from_5_0_oldest_first(): void {
		$versions = array_map( static fn ( object $v ): string => $v->version, self::json( 'versions.json' ) );
		$this->assertSame( '5.0', $versions[0] );
		$sorted = $versions;
		usort( $sorted, 'version_compare' );
		$this->assertSame( $sorted, $versions );
		foreach ( [ '5.0', '5.9', '6.0', '6.9', '7.0' ] as $major ) {
			$this->assertContains( $major, $versions );
		}
	}

	public function test_wp_body_open_arrived_in_5_2(): void {
		$this->assertArrayNotHasKey( 'wp_body_open', self::hooks( '5.1' )['hooks'] );
		$hook = self::hooks( '5.2' )['hooks']['wp_body_open'];
		$this->assertSame( 'action', $hook['type'] );
		$this->assertSame( '5.2.0', $hook['since'] );
		$this->assertFalse( $hook['dynamic'] );
		$this->assertStringStartsWith( 'wp-includes/general-template.php:', $hook['files'][0] );
		$this->assertContains( 'wp_body_open', self::diff( '5.1', '5.2' )['added'] );
	}

	public function test_login_headertitle_deprecated_in_5_2(): void {
		$this->assertSame( [ 'version' => '5.2.0', 'replacement' => 'login_headertext' ], self::hooks( '5.2' )['hooks']['login_headertitle']['deprecated'] );
		$this->assertContains( 'login_headertitle', self::diff( '5.1', '5.2' )['deprecated'] );
	}

	public function test_block_filters_renamed_in_5_8(): void {
		$hooks = self::hooks( '5.8' )['hooks'];
		$this->assertSame( [ 'version' => '5.8.0', 'replacement' => 'allowed_block_types_all' ], $hooks['allowed_block_types']['deprecated'] );
		$this->assertSame( [ 'version' => '5.8.0', 'replacement' => 'block_categories_all' ], $hooks['block_categories']['deprecated'] );
		$this->assertSame( '5.8.0', $hooks['allowed_block_types_all']['since'] );
		$diff = self::diff( '5.7', '5.8' );
		$this->assertContains( 'allowed_block_types_all', $diff['added'] );
		$this->assertContains( 'allowed_block_types', $diff['deprecated'] );
		$this->assertContains( 'block_categories', $diff['deprecated'] );
	}

	public function test_wp_after_insert_post_arrived_in_5_6(): void {
		$this->assertSame( '5.6.0', self::hooks( '5.6' )['hooks']['wp_after_insert_post']['since'] );
		$this->assertContains( 'wp_after_insert_post', self::diff( '5.5', '5.6' )['added'] );
	}

	public function test_images_responsive_function_deprecated_in_5_5(): void {
		$this->assertArrayNotHasKey( 'wp_make_content_images_responsive', self::hooks( '5.4' )['deprecated_functions'] );
		$this->assertSame(
			[ 'version' => '5.5.0', 'replacement' => 'wp_filter_content_tags()' ],
			self::hooks( '5.5' )['deprecated_functions']['wp_make_content_images_responsive']
		);
		$this->assertContains( 'wp_make_content_images_responsive', self::diff( '5.4', '5.5' )['deprecated_functions_added'] );
	}

	public function test_dynamic_option_filter_is_normalised(): void {
		$hook = self::hooks( '5.0' )['hooks']['pre_option_{$option}'];
		$this->assertTrue( $hook['dynamic'] );
		$this->assertSame( 'filter', $hook['type'] );
		$this->assertSame( '1.5.0', $hook['since'] );
	}

	public function test_plumbing_is_not_a_hook(): void {
		$this->assertArrayNotHasKey( '{$hook_name}', self::hooks( '5.8' )['hooks'] );
		$this->assertArrayNotHasKey( '{$tag}', self::hooks( '5.0' )['hooks'] );
	}
}

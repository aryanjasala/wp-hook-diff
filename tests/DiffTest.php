<?php

declare( strict_types = 1 );

namespace WpHookDiff\Tests;

use PHPUnit\Framework\TestCase;
use WpHookDiff\Diff;

final class DiffTest extends TestCase {

	/**
	 * @param array<string, string|array{0: string, 1?: bool, 2?: ?array<string, ?string>}> $hooks name => type or [type, dynamic, deprecated].
	 * @param array<string, array<string, ?string>> $functions Deprecated functions.
	 *
	 * @return array{version: string, hooks: array<string, array<string, mixed>>, deprecated_functions: array<string, mixed>}
	 */
	private static function doc( string $version, array $hooks, array $functions = [] ): array {
		$out = [];
		foreach ( $hooks as $name => $spec ) {
			$spec         = (array) $spec;
			$out[ $name ] = [
				'type'       => $spec[0],
				'files'      => [ 'wp-includes/x.php:1' ],
				'dynamic'    => $spec[1] ?? false,
				'since'      => null,
				'deprecated' => $spec[2] ?? null,
			];
		}
		return [ 'version' => $version, 'hooks' => $out, 'deprecated_functions' => $functions ];
	}

	public function test_added_removed_deprecated_changed(): void {
		$from = self::doc(
			'6.7',
			[
				'kept'                 => 'action',
				'gone'                 => 'filter',
				'to_deprecate'         => 'filter',
				'flips'                => 'action',
				'save_post_{$post->post_type}' => [ 'action', true ],
				'old_dynamic_{$x}'     => [ 'filter', true ],
			],
			[ 'old_fn' => [ 'version' => '5.0.0', 'replacement' => null ] ]
		);
		$to   = self::doc(
			'6.8',
			[
				'kept'                     => 'action',
				'to_deprecate'             => [ 'filter', false, [ 'version' => '6.8.0', 'replacement' => 'new_one' ] ],
				'new_one'                  => 'filter',
				'flips'                    => 'filter',
				'save_post_{$post_type}'   => [ 'action', true ],
				'other_dynamic_{$x}'       => [ 'filter', true ],
				'1'                        => 'action',
			],
			[
				'old_fn' => [ 'version' => '5.0.0', 'replacement' => null ],
				'new_fn' => [ 'version' => '6.8.0', 'replacement' => 'x()' ],
			]
		);

		$diff = Diff::compare( $from, $to );

		$this->assertSame( '6.7', $diff['from'] );
		$this->assertSame( '6.8', $diff['to'] );
		$this->assertSame( [ '1', 'new_one', 'other_dynamic_{$x}' ], $diff['added'] );
		$this->assertSame( [ 'gone', 'old_dynamic_{$x}' ], $diff['removed'] );
		$this->assertSame( [ 'to_deprecate' ], $diff['deprecated'] );
		$this->assertSame(
			[
				[ 'name' => 'flips', 'what' => 'action -> filter' ],
				[ 'name' => 'save_post_{$post_type}', 'what' => 'renamed from save_post_{$post->post_type}' ],
			],
			$diff['changed']
		);
		$this->assertSame( [ 'new_fn' ], $diff['deprecated_functions_added'] );
	}

	public function test_same_release_is_empty(): void {
		$doc  = self::doc( '6.8', [ 'a' => 'action' ] );
		$diff = Diff::compare( $doc, $doc );
		$this->assertSame( [], $diff['added'] );
		$this->assertSame( [], $diff['removed'] );
		$this->assertSame( [], $diff['changed'] );
	}
}

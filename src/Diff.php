<?php
/**
 * Difference between two hooks files.
 *
 * @package WpHookDiff
 */

declare( strict_types = 1 );

namespace WpHookDiff;

/**
 * Compares two data/hooks/<version>.json documents. The same rules live in
 * the site's JavaScript picker, so keep them in step:
 *
 * - added / removed: names present on one side only.
 * - A removed and an added dynamic hook with the same shape and type (only the
 *   variable inside the braces changed, such as {$post->post_type} becoming
 *   {$post_type}) are one hook renamed: reported in changed, not as a pair.
 * - deprecated: deprecated in "to" and not deprecated (or absent) in "from".
 * - changed: type changes (action -> filter) and renamed dynamic hooks.
 * - deprecated_functions_added: functions deprecated in "to" but not in "from".
 */
final class Diff {

	/**
	 * @param array{version: string, hooks: array<string, array<string, mixed>>, deprecated_functions: array<string, mixed>} $from From.
	 * @param array{version: string, hooks: array<string, array<string, mixed>>, deprecated_functions: array<string, mixed>} $to   To.
	 *
	 * @return array{from: string, to: string, added: list<string>, removed: list<string>, deprecated: list<string>, changed: list<array{name: string, what: string}>, deprecated_functions_added: list<string>}
	 */
	public static function compare( array $from, array $to ): array {
		$a = $from['hooks'];
		$b = $to['hooks'];

		$added   = array_values( self::names_missing( $b, $a ) );
		$removed = array_values( self::names_missing( $a, $b ) );
		$changed = [];

		// Pair renamed dynamic hooks by shape and type.
		$by_shape = [];
		foreach ( $removed as $name ) {
			if ( ! empty( $a[ $name ]['dynamic'] ) ) {
				$by_shape[ Names::shape( $name ) . '|' . $a[ $name ]['type'] ][] = $name;
			}
		}
		$renamed_added   = [];
		$renamed_removed = [];
		foreach ( $added as $name ) {
			$key = Names::shape( $name ) . '|' . $b[ $name ]['type'];
			if ( ! empty( $b[ $name ]['dynamic'] ) && ! empty( $by_shape[ $key ] ) ) {
				$old                      = array_shift( $by_shape[ $key ] );
				$renamed_added[ $name ]   = true;
				$renamed_removed[ $old ]  = true;
				$changed[]                = [
					'name' => $name,
					'what' => 'renamed from ' . $old,
				];
			}
		}
		$added   = array_values( array_filter( $added, static fn ( string $n ): bool => ! isset( $renamed_added[ $n ] ) ) );
		$removed = array_values( array_filter( $removed, static fn ( string $n ): bool => ! isset( $renamed_removed[ $n ] ) ) );

		$deprecated = [];
		foreach ( $b as $name => $hook ) {
			if ( ! empty( $hook['deprecated'] ) && empty( $a[ $name ]['deprecated'] ) ) {
				$deprecated[] = (string) $name;
			}
			if ( isset( $a[ $name ] ) && $a[ $name ]['type'] !== $hook['type'] ) {
				$changed[] = [
					'name' => (string) $name,
					'what' => $a[ $name ]['type'] . ' -> ' . $hook['type'],
				];
			}
		}

		$functions = array_values( self::names_missing( $to['deprecated_functions'], $from['deprecated_functions'] ) );

		sort( $added, SORT_STRING );
		sort( $removed, SORT_STRING );
		sort( $deprecated, SORT_STRING );
		sort( $functions, SORT_STRING );
		usort( $changed, static fn ( array $x, array $y ): int => strcmp( $x['name'], $y['name'] ) );

		return [
			'from'                       => $from['version'],
			'to'                         => $to['version'],
			'added'                      => $added,
			'removed'                    => $removed,
			'deprecated'                 => $deprecated,
			'changed'                    => $changed,
			'deprecated_functions_added' => $functions,
		];
	}

	/**
	 * Keys of $a missing from $b, as strings (PHP turns numeric keys into ints).
	 *
	 * @param array<array-key, mixed> $a A.
	 * @param array<array-key, mixed> $b B.
	 *
	 * @return list<string>
	 */
	private static function names_missing( array $a, array $b ): array {
		return array_map( 'strval', array_keys( array_diff_key( $a, $b ) ) );
	}
}

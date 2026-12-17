<?php
/**
 * Hook name normalisation.
 *
 * @package WpHookDiff
 */

declare( strict_types = 1 );

namespace WpHookDiff;

use PhpParser\Node;
use PhpParser\PrettyPrinter\Standard;

/**
 * Turns the first argument of a hook call into the name developer.wordpress.org
 * shows: literals as they are, and every non-literal part wrapped in braces,
 * so 'pre_option_' . $option and "pre_option_{$option}" both become
 * pre_option_{$option}.
 */
final class Names {

	private static ?Standard $printer = null;

	/**
	 * Normalise a hook name expression.
	 *
	 * @return array{0: string, 1: bool} Name and whether it is dynamic.
	 */
	public static function normalise( Node\Expr $expr ): array {
		if ( $expr instanceof Node\Scalar\String_ ) {
			return [ $expr->value, false ];
		}

		if ( $expr instanceof Node\Expr\BinaryOp\Concat ) {
			[ $left, $left_dynamic ]   = self::normalise( $expr->left );
			[ $right, $right_dynamic ] = self::normalise( $expr->right );
			return [ $left . $right, $left_dynamic || $right_dynamic ];
		}

		if ( $expr instanceof Node\Scalar\InterpolatedString ) {
			$name    = '';
			$dynamic = false;
			foreach ( $expr->parts as $part ) {
				if ( $part instanceof Node\InterpolatedStringPart ) {
					$name .= $part->value;
				} else {
					$name   .= '{' . self::print( $part ) . '}';
					$dynamic = true;
				}
			}
			return [ $name, $dynamic ];
		}

		return [ '{' . self::print( $expr ) . '}', true ];
	}

	/**
	 * The fixed text of a name: everything outside the {...} placeholders.
	 */
	public static function literal_text( string $name ): string {
		return (string) preg_replace( '/\{[^{}]*\}/', '', $name );
	}

	/**
	 * The shape of a dynamic name with every placeholder replaced by {*}, so
	 * "save_post_{$post->post_type}" and "save_post_{$post_type}" match.
	 */
	public static function shape( string $name ): string {
		return (string) preg_replace( '/\{[^{}]*\}/', '{*}', $name );
	}

	private static function print( Node\Expr $expr ): string {
		self::$printer ??= new Standard();
		return self::$printer->prettyPrintExpr( $expr );
	}
}

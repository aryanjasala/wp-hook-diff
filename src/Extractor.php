<?php
/**
 * Finds hook calls and deprecated functions in one PHP file.
 *
 * @package WpHookDiff
 */

declare( strict_types = 1 );

namespace WpHookDiff;

use PhpParser\Error;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Parses PHP with nikic/php-parser and returns every do_action,
 * do_action_ref_array, do_action_deprecated, apply_filters,
 * apply_filters_ref_array and apply_filters_deprecated call, plus every
 * _deprecated_function() call mapped to the function it sits in.
 */
final class Extractor {

	/**
	 * Hook functions and the hook type each one fires.
	 */
	public const HOOK_FUNCTIONS = [
		'do_action'                => 'action',
		'do_action_ref_array'      => 'action',
		'do_action_deprecated'     => 'action',
		'apply_filters'            => 'filter',
		'apply_filters_ref_array'  => 'filter',
		'apply_filters_deprecated' => 'filter',
	];

	private Parser $parser;

	public function __construct() {
		$this->parser = ( new ParserFactory() )->createForNewestSupportedVersion();
	}

	/**
	 * Extract from source code.
	 *
	 * @return array{hooks: list<array{name: string, type: string, line: int, dynamic: bool, since: ?string, deprecated: ?array{version: ?string, replacement: ?string}}>, deprecated_functions: list<array{name: string, version: ?string, replacement: ?string, line: int}>}
	 */
	public function extract( string $code ): array {
		$empty = [ 'hooks' => [], 'deprecated_functions' => [] ];

		// Most files have no hook calls at all: skip the parse.
		if ( ! preg_match( '/\b(?:do_action|apply_filters|_deprecated_function)\b/', $code ) ) {
			return $empty;
		}

		$errors = new Collecting();

		try {
			$ast = $this->parser->parse( $code, $errors );
		} catch ( Error ) {
			return $empty;
		}

		if ( null === $ast ) {
			return $empty;
		}

		$visitor   = new class() extends NodeVisitorAbstract {
			/** @var list<Node\Expr\FuncCall> */
			public array $calls = [];

			public function enterNode( Node $node ) {
				if ( $node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name ) {
					$this->calls[] = $node;
				}
				return null;
			}
		};
		$traverser = new NodeTraverser( new ParentConnectingVisitor(), $visitor );
		$traverser->traverse( $ast );

		$out = $empty;

		foreach ( $visitor->calls as $call ) {
			$function = strtolower( ltrim( $call->name->toString(), '\\' ) );

			if ( isset( self::HOOK_FUNCTIONS[ $function ] ) ) {
				$hook = $this->hook( $call, $function );
				if ( null !== $hook ) {
					$out['hooks'][] = $hook;
				}
			} elseif ( '_deprecated_function' === $function ) {
				$deprecated = $this->deprecated_function( $call );
				if ( null !== $deprecated ) {
					$out['deprecated_functions'][] = $deprecated;
				}
			}
		}

		return $out;
	}

	/**
	 * One hook call.
	 *
	 * @return array{name: string, type: string, line: int, dynamic: bool, since: ?string, deprecated: ?array{version: ?string, replacement: ?string}}|null
	 */
	private function hook( Node\Expr\FuncCall $call, string $function ): ?array {
		$args = $call->getArgs();

		if ( ! isset( $args[0] ) || $args[0]->unpack ) {
			return null;
		}

		[ $name, $dynamic ] = Names::normalise( $args[0]->value );

		// A name that is only a variable ({$hook_name}) is plumbing, such as
		// do_action_deprecated() passing its argument on, not a hook.
		if ( '' === $name || ( $dynamic && '' === Names::literal_text( $name ) ) ) {
			return null;
		}

		$deprecated = null;

		if ( str_ends_with( $function, '_deprecated' ) ) {
			$deprecated = [
				'version'     => self::string_arg( $args[2] ?? null ),
				'replacement' => self::string_arg( $args[3] ?? null ),
			];
		}

		return [
			'name'       => $name,
			'type'       => self::HOOK_FUNCTIONS[ $function ],
			'line'       => $call->getStartLine(),
			'dynamic'    => $dynamic,
			'since'      => self::since( self::docblock( $call ) ),
			'deprecated' => $deprecated,
		];
	}

	/**
	 * One _deprecated_function() call.
	 *
	 * @return array{name: string, version: ?string, replacement: ?string, line: int}|null
	 */
	private function deprecated_function( Node\Expr\FuncCall $call ): ?array {
		$args = $call->getArgs();

		if ( ! isset( $args[0] ) ) {
			return null;
		}

		$name = self::function_name( $args[0]->value, $call );

		if ( null === $name || '' === $name ) {
			return null;
		}

		return [
			'name'        => $name,
			'version'     => self::string_arg( $args[1] ?? null ),
			'replacement' => self::string_arg( $args[2] ?? null ),
			'line'        => $call->getStartLine(),
		];
	}

	/**
	 * Resolve the first argument of _deprecated_function(): __FUNCTION__,
	 * __METHOD__, __CLASS__ . '::method' or a plain string.
	 */
	private static function function_name( Node\Expr $expr, Node $at ): ?string {
		if ( $expr instanceof Node\Scalar\String_ ) {
			return $expr->value;
		}

		if ( $expr instanceof Node\Expr\BinaryOp\Concat ) {
			$left  = self::function_name( $expr->left, $at );
			$right = self::function_name( $expr->right, $at );
			return null === $left || null === $right ? null : $left . $right;
		}

		[ $class, $function ] = self::enclosing( $at );

		if ( $expr instanceof Node\Scalar\MagicConst\Function_ || $expr instanceof Node\Scalar\MagicConst\Method ) {
			if ( null === $function ) {
				return null;
			}
			return null === $class ? $function : $class . '::' . $function;
		}

		if ( $expr instanceof Node\Scalar\MagicConst\Class_ ) {
			return $class;
		}

		return null;
	}

	/**
	 * The class and function a node sits in. Closures count as no function.
	 *
	 * @return array{0: ?string, 1: ?string}
	 */
	private static function enclosing( Node $node ): array {
		$class    = null;
		$function = null;

		for ( $n = $node->getAttribute( 'parent' ); $n instanceof Node; $n = $n->getAttribute( 'parent' ) ) {
			if ( null === $function && ( $n instanceof Node\Expr\Closure || $n instanceof Node\Expr\ArrowFunction ) ) {
				return [ null, null ];
			}
			if ( null === $function && ( $n instanceof Node\Stmt\Function_ || $n instanceof Node\Stmt\ClassMethod ) ) {
				$function = $n->name->toString();
				if ( $n instanceof Node\Stmt\Function_ ) {
					return [ null, $function ];
				}
			}
			if ( $n instanceof Node\Stmt\ClassLike ) {
				$class = null !== $n->name ? $n->name->toString() : null;
				break;
			}
		}

		return [ $class, $function ];
	}

	/**
	 * A literal string argument, or null (missing, empty or not a literal).
	 */
	private static function string_arg( ?Node\Arg $arg ): ?string {
		if ( null === $arg || ! $arg->value instanceof Node\Scalar\String_ ) {
			return null;
		}
		$value = trim( $arg->value->value );
		return '' === $value ? null : $value;
	}

	/**
	 * The docblock that documents the statement a call sits in: the nearest
	 * doc comment on the call or its parents, up to and including the first
	 * statement, so the docblock of the enclosing function is never used.
	 */
	private static function docblock( Node $node ): ?string {
		for ( $n = $node; $n instanceof Node; $n = $n->getAttribute( 'parent' ) ) {
			$doc = $n->getDocComment();
			if ( null !== $doc ) {
				return $doc->getText();
			}
			if ( $n instanceof Node\Stmt ) {
				break;
			}
		}
		return null;
	}

	/**
	 * The first @since version in a hook docblock, or null. "MU (3.0.0)"
	 * becomes 3.0.0. "This filter is documented in ..." has no @since.
	 */
	public static function since( ?string $doc ): ?string {
		if ( null === $doc || ! preg_match( '/@since\s+([^\r\n]*)/', $doc, $match ) ) {
			return null;
		}

		if ( preg_match( '/\((\d+\.\d+(?:\.\d+)*)\)/', $match[1], $version ) || preg_match( '/^(\d+\.\d+(?:\.\d+)*)/', trim( $match[1] ), $version ) ) {
			return $version[1];
		}

		return null;
	}
}

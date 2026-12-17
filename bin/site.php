<?php
/**
 * Assemble the GitHub Pages site in _site/: data/, schema/ and an index page.
 *
 * @package WpHookDiff
 */

declare( strict_types = 1 );

$root = dirname( __DIR__ );
$site = $argv[1] ?? $root . '/_site';

/**
 * Copy a folder.
 */
function hookdiff_copy( string $from, string $to ): void {
	@mkdir( $to, 0777, true );
	foreach ( scandir( $from ) ?: [] as $name ) {
		if ( '.' === $name || '..' === $name ) {
			continue;
		}
		is_dir( "{$from}/{$name}" ) ? hookdiff_copy( "{$from}/{$name}", "{$to}/{$name}" ) : copy( "{$from}/{$name}", "{$to}/{$name}" );
	}
}

hookdiff_copy( $root . '/data', $site . '/data' );
hookdiff_copy( $root . '/schema', $site . '/schema' );

$versions = json_decode( (string) file_get_contents( $root . '/data/versions.json' ), true ) ?: [];
$diffs    = array_map( 'basename', glob( $root . '/data/diff/*.json' ) ?: [] );
usort(
	$diffs,
	static function ( string $a, string $b ): int {
		[ $a1, $a2 ] = explode( '...', basename( $a, '.json' ) );
		[ $b1, $b2 ] = explode( '...', basename( $b, '.json' ) );
		return version_compare( $a2, $b2 ) ?: version_compare( $a1, $b1 );
	}
);

$e    = static fn ( string $s ): string => htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );
$list = static fn ( array $items ): string => '<ul>' . implode( '', array_map( static fn ( string $href ): string => '<li><a href="' . $e( $href ) . '">' . $e( $href ) . '</a></li>', $items ) ) . '</ul>';

$latest = $versions ? end( $versions )['version'] : '';
$html   = '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
	. '<title>wp-hook-diff data</title><style>body{font:16px/1.5 system-ui,sans-serif;max-width:46rem;margin:2rem auto;padding:0 1rem}code{font-size:.9em}</style>'
	. '<h1>wp-hook-diff data</h1>'
	. '<p>Actions, filters and deprecated functions in every WordPress release from 5.0 to ' . $e( $latest ) . ', as JSON. Code and format: <a href="https://github.com/aryanjasala/wp-hook-diff">github.com/aryanjasala/wp-hook-diff</a>. Data licence: CC BY 4.0.</p>'
	. '<h2>Files</h2>' . $list( [ 'data/versions.json', 'data/meta.json', "data/hooks/{$latest}.json" ] )
	. '<h2>Diffs</h2>' . $list( array_map( static fn ( string $d ): string => 'data/diff/' . $d, $diffs ) )
	. '<h2>Schemas</h2>' . $list( [ 'schema/versions.schema.json', 'schema/hooks.schema.json', 'schema/diff.schema.json' ] )
	. '</html>';

file_put_contents( $site . '/index.html', $html . "\n" );
fwrite( STDERR, sprintf( "site: %d versions, %d diffs in %s\n", count( $versions ), count( $diffs ), $site ) );

<?php
/**
 * Is there a WordPress release that data/ does not have yet?
 *
 * Reads the latest release from api.wordpress.org/core/version-check/1.7/
 * and, to catch security releases on older branches, the tag list of the
 * build repository. Prints latest=<version> and new=true|false, and writes
 * them to $GITHUB_OUTPUT when it is set.
 *
 * @package WpHookDiff
 */

declare( strict_types = 1 );

require dirname( __DIR__ ) . '/vendor/autoload.php';

use WpHookDiff\Source;

$root  = dirname( __DIR__ );
$built = [];
foreach ( json_decode( (string) @file_get_contents( $root . '/data/versions.json' ), true ) ?: [] as $row ) {
	$built[ (string) $row['version'] ] = true;
}

$context = stream_context_create( [ 'http' => [ 'timeout' => 20, 'header' => "User-Agent: wp-hook-diff (+https://github.com/aryanjasala/wp-hook-diff)\r\n" ] ] );
$api     = json_decode( (string) @file_get_contents( 'https://api.wordpress.org/core/version-check/1.7/', false, $context ), true );
$latest  = (string) ( $api['offers'][0]['current'] ?? '' );

$missing = [];
if ( '' !== $latest && ! isset( $built[ $latest ] ) ) {
	$missing[] = $latest;
}

try {
	$source = new Source( $root . '/.cache/wordpress.git' );
	foreach ( $source->remote_tags( '5.0' ) as $tag ) {
		if ( ! isset( $built[ $tag ] ) ) {
			$missing[] = $tag;
		}
	}
} catch ( Throwable $e ) {
	fwrite( STDERR, 'tag list failed: ' . $e->getMessage() . "\n" );
}

$missing = array_values( array_unique( $missing ) );
$output  = sprintf( "latest=%s\nnew=%s\n", $latest, $missing ? 'true' : 'false' );

echo $output; // phpcs:ignore
if ( $missing ) {
	fwrite( STDERR, 'not built yet: ' . implode( ', ', array_slice( $missing, 0, 20 ) ) . ( count( $missing ) > 20 ? ', ...' : '' ) . "\n" );
}
if ( getenv( 'GITHUB_OUTPUT' ) ) {
	file_put_contents( (string) getenv( 'GITHUB_OUTPUT' ), $output, FILE_APPEND );
}

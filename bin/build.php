<?php
/**
 * Build data/ from WordPress release tags.
 *
 *   php bin/build.php [--from=5.0] [--only=6.8,6.9] [--force]
 *                     [--out=data] [--cache=.cache/blobs] [--git-dir=.cache/wordpress.git]
 *
 * @package WpHookDiff
 */

declare( strict_types = 1 );

require dirname( __DIR__ ) . '/vendor/autoload.php';

use WpHookDiff\Builder;
use WpHookDiff\Source;

$root    = dirname( __DIR__ );
$options = getopt( '', [ 'from:', 'only:', 'force', 'out:', 'cache:', 'git-dir:' ] );

$source  = new Source( $options['git-dir'] ?? $root . '/.cache/wordpress.git' );
$builder = new Builder( $source, $options['out'] ?? $root . '/data', $options['cache'] ?? $root . '/.cache/blobs' );

$started = microtime( true );
$result  = $builder->run(
	[
		'from'  => $options['from'] ?? '5.0',
		'only'  => isset( $options['only'] ) ? array_values( array_filter( explode( ',', (string) $options['only'] ) ) ) : [],
		'force' => isset( $options['force'] ),
	]
);

fwrite( STDERR, sprintf( "built %d tags, %d versions, latest %s, %.1fs\n", count( $result['built'] ), $result['versions'], $result['latest'], microtime( true ) - $started ) );

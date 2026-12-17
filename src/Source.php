<?php
/**
 * WordPress source, read from a partial clone of the build repository.
 *
 * @package WpHookDiff
 */

declare( strict_types = 1 );

namespace WpHookDiff;

use RuntimeException;

/**
 * Reads release tags from github.com/WordPress/WordPress without cloning its
 * history: each tag is fetched at depth 1 with no file contents
 * (--filter=blob:none), then only the PHP files that are not yet in the
 * extraction cache are downloaded, in one batch. Files that did not change
 * between releases share a blob, so each one is downloaded and parsed once.
 */
final class Source {

	public const REMOTE = 'https://github.com/WordPress/WordPress';

	/**
	 * Paths never scanned: bundled third-party libraries, scripts, themes
	 * and plugins shipped in wp-content.
	 */
	public const EXCLUDE = [
		'#^wp-content/#',
		'#^wp-includes/(?:ID3|SimplePie|PHPMailer|Requests|sodium_compat|random_compat|Text|js|IXR)/#',
		'#^wp-includes/(?:class-simplepie|class-phpmailer|class-smtp|class-pop3|class-snoopy|class-json|class-phpass|class-requests|class-IXR|atomlib)\.php$#',
		'#^wp-admin/includes/(?:class-pclzip|class-ftp|class-ftp-pure|class-ftp-sockets)\.php$#',
		'#^wp-admin/js/#',
	];

	public function __construct( private string $git_dir, private string $remote = self::REMOTE ) {
		if ( ! is_dir( $this->git_dir . '/objects' ) ) {
			@mkdir( $this->git_dir, 0777, true );
			$this->git( [ 'init', '--quiet', '--bare' ] );
			$this->git( [ 'remote', 'add', 'origin', $this->remote ] );
			$this->git( [ 'config', 'remote.origin.promisor', 'true' ] );
			$this->git( [ 'config', 'remote.origin.partialclonefilter', 'blob:none' ] );
		}
	}

	/**
	 * Release tags from $from on, oldest first. Only plain version tags.
	 *
	 * @return list<string>
	 */
	public function remote_tags( string $from = '5.0' ): array {
		$tags = [];
		foreach ( explode( "\n", $this->git( [ 'ls-remote', '--tags', 'origin' ] ) ) as $line ) {
			if ( preg_match( '#refs/tags/(\d+\.\d+(?:\.\d+)?)$#', trim( $line ), $match ) && version_compare( $match[1], $from, '>=' ) ) {
				$tags[] = $match[1];
			}
		}
		$tags = array_values( array_unique( $tags ) );
		usort( $tags, 'version_compare' );
		return $tags;
	}

	/**
	 * Fetch tags at depth 1 without file contents. Tags already here are skipped.
	 *
	 * @param list<string> $tags Tags.
	 */
	public function fetch_tags( array $tags ): void {
		$missing = array_values( array_filter( $tags, fn ( string $tag ): bool => '' === $this->git( [ 'tag', '--list', $tag ] ) ) );

		foreach ( array_chunk( $missing, 40 ) as $chunk ) {
			$refspecs = array_map( static fn ( string $tag ): string => "refs/tags/{$tag}:refs/tags/{$tag}", $chunk );
			$this->git( array_merge( [ 'fetch', '--quiet', '--no-tags', '--depth=1', '--filter=blob:none', 'origin' ], $refspecs ) );
		}
	}

	/**
	 * Commit date of a tag, YYYY-MM-DD.
	 */
	public function date( string $tag ): string {
		return trim( $this->git( [ 'log', '-1', '--format=%cs', "refs/tags/{$tag}" ] ) );
	}

	/**
	 * The PHP files of a tag that are scanned.
	 *
	 * @return array<string, string> Path => blob id.
	 */
	public function files( string $tag ): array {
		$files = [];
		foreach ( explode( "\n", $this->git( [ 'ls-tree', '-r', '--full-tree', "refs/tags/{$tag}" ] ) ) as $line ) {
			if ( ! preg_match( '/^\d+ blob ([0-9a-f]{40,64})\t(.+\.php)$/', $line, $match ) ) {
				continue;
			}
			if ( self::excluded( $match[2] ) ) {
				continue;
			}
			$files[ $match[2] ] = $match[1];
		}
		ksort( $files, SORT_STRING );
		return $files;
	}

	public static function excluded( string $path ): bool {
		foreach ( self::EXCLUDE as $pattern ) {
			if ( preg_match( $pattern, $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Read blobs, downloading the missing ones in one batch first.
	 *
	 * @param list<string>                    $ids      Blob ids.
	 * @param callable(string, string): void $callback Called with id and contents.
	 */
	public function read( array $ids, callable $callback ): void {
		if ( ! $ids ) {
			return;
		}

		$missing = [];
		$check   = $this->git( [ 'cat-file', '--batch-check' ], implode( "\n", $ids ) . "\n", [ 'GIT_NO_LAZY_FETCH' => '1' ] );
		foreach ( explode( "\n", $check ) as $line ) {
			if ( str_ends_with( $line, ' missing' ) ) {
				$missing[] = strtok( $line, ' ' );
			}
		}

		foreach ( array_chunk( $missing, 5000 ) as $chunk ) {
			$this->git(
				[ '-c', 'fetch.negotiationAlgorithm=noop', 'fetch', '--quiet', 'origin', '--no-tags', '--no-write-fetch-head', '--recurse-submodules=no', '--filter=blob:none', '--stdin' ],
				implode( "\n", $chunk ) . "\n"
			);
		}

		$process = proc_open(
			[ 'git', '--git-dir=' . $this->git_dir, 'cat-file', '--batch' ],
			[ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ],
			$pipes
		);

		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'git cat-file failed to start' );
		}

		foreach ( $ids as $id ) {
			fwrite( $pipes[0], $id . "\n" );
			fflush( $pipes[0] );
			$header = (string) fgets( $pipes[1] );
			if ( ! preg_match( '/^(\S+) blob (\d+)$/', trim( $header ), $match ) ) {
				throw new RuntimeException( "git cat-file: unexpected reply for {$id}: " . trim( $header ) );
			}
			$size    = (int) $match[2];
			$content = '';
			while ( strlen( $content ) < $size ) {
				$chunk = fread( $pipes[1], $size - strlen( $content ) );
				if ( false === $chunk || '' === $chunk ) {
					throw new RuntimeException( "git cat-file: short read for {$id}" );
				}
				$content .= $chunk;
			}
			fgets( $pipes[1] );
			$callback( $id, $content );
		}

		fclose( $pipes[0] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		proc_close( $process );
	}

	/**
	 * Run git and return stdout. Throws on a non-zero exit.
	 *
	 * @param list<string>          $args  Arguments.
	 * @param array<string, string> $env   Extra environment.
	 */
	private function git( array $args, string $stdin = '', array $env = [] ): string {
		$process = proc_open(
			array_merge( [ 'git', '--git-dir=' . $this->git_dir ], $args ),
			[ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ],
			$pipes,
			null,
			$env ? array_merge( getenv(), $env ) : null
		);

		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'git failed to start' );
		}

		// Write stdin and drain stdout together so big outputs cannot block.
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );
		$out     = '';
		$err     = '';
		$offset  = 0;
		$length  = strlen( $stdin );
		$writing = true;
		if ( 0 === $length ) {
			fclose( $pipes[0] );
			$writing = false;
		}

		while ( true ) {
			$read   = [ $pipes[1], $pipes[2] ];
			$write  = $writing ? [ $pipes[0] ] : [];
			$except = null;
			if ( false === stream_select( $read, $write, $except, 5 ) ) {
				break;
			}
			if ( $writing && $write ) {
				$written = fwrite( $pipes[0], substr( $stdin, $offset, 65536 ) );
				$offset += (int) $written;
				if ( $offset >= $length ) {
					fclose( $pipes[0] );
					$writing = false;
				}
			}
			foreach ( $read as $stream ) {
				$data = (string) fread( $stream, 65536 );
				if ( $stream === $pipes[1] ) {
					$out .= $data;
				} else {
					$err .= $data;
				}
			}
			if ( feof( $pipes[1] ) && feof( $pipes[2] ) ) {
				break;
			}
		}

		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $process );

		if ( 0 !== $code ) {
			throw new RuntimeException( 'git ' . implode( ' ', $args ) . " exited {$code}: " . trim( $err ) );
		}

		return $out;
	}
}

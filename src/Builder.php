<?php
/**
 * Builds the data/ folder.
 *
 * @package WpHookDiff
 */

declare( strict_types = 1 );

namespace WpHookDiff;

/**
 * Writes data/versions.json, data/hooks/<version>.json and
 * data/diff/<from>...<to>.json. Incremental: a tag whose hooks file exists is
 * not scanned again unless the extractor changed (data/meta.json records its
 * fingerprint) or --force is given. Each file's extraction is cached by blob
 * id, so a release that changed 30 files parses 30 files.
 */
final class Builder {

	/**
	 * Bump when the output format changes without a code change in src/.
	 */
	public const FORMAT = 1;

	private Extractor $extractor;

	/** @var callable(string): void */
	private $log;

	/**
	 * @param callable(string): void|null $log Progress output.
	 */
	public function __construct(
		private Source $source,
		private string $out,
		private string $cache,
		?callable $log = null
	) {
		$this->extractor = new Extractor();
		$this->log       = $log ?? static function ( string $line ): void {
			fwrite( STDERR, $line . "\n" );
		};
	}

	/**
	 * Fingerprint of the extractor code, so a change to it rebuilds every tag.
	 */
	public static function fingerprint(): string {
		$files = glob( __DIR__ . '/*.php' ) ?: [];
		sort( $files );
		$hash = hash_init( 'sha1' );
		hash_update( $hash, 'format:' . self::FORMAT );
		foreach ( $files as $file ) {
			hash_update( $hash, basename( $file ) . ':' . (string) file_get_contents( $file ) );
		}
		$composer = dirname( __DIR__ ) . '/composer.lock';
		if ( is_readable( $composer ) ) {
			$lock = json_decode( (string) file_get_contents( $composer ), true );
			foreach ( (array) ( $lock['packages'] ?? [] ) as $package ) {
				if ( 'nikic/php-parser' === ( $package['name'] ?? '' ) ) {
					hash_update( $hash, 'php-parser:' . ( $package['version'] ?? '' ) );
				}
			}
		}
		return substr( hash_final( $hash ), 0, 12 );
	}

	/**
	 * Build.
	 *
	 * @param array{from?: string, only?: list<string>, force?: bool} $options Options.
	 *
	 * @return array{built: list<string>, versions: int, latest: string}
	 */
	public function run( array $options = [] ): array {
		$fingerprint = self::fingerprint();
		$meta        = self::read_json( $this->out . '/meta.json' ) ?? [];
		$force       = ! empty( $options['force'] ) || ( $meta['extractor'] ?? '' ) !== $fingerprint;

		$tags = $this->source->remote_tags( $options['from'] ?? '5.0' );
		if ( ! empty( $options['only'] ) ) {
			$tags = array_values( array_intersect( $tags, $options['only'] ) );
		}

		$known = [];
		foreach ( self::read_json( $this->out . '/versions.json' ) ?? [] as $row ) {
			$known[ (string) $row['version'] ] = $row;
		}

		$todo = array_values(
			array_filter(
				$tags,
				fn ( string $tag ): bool => $force || ! isset( $known[ $tag ] ) || ! is_file( $this->hooks_path( $tag ) )
			)
		);

		( $this->log )( sprintf( '%d tags from %s, %d to build%s', count( $tags ), $tags[0] ?? '-', count( $todo ), $force && $todo ? ' (full rebuild)' : '' ) );

		if ( $todo ) {
			$this->source->fetch_tags( $todo );
			$this->extract_all( $todo, $fingerprint );
		}

		foreach ( $todo as $tag ) {
			$document = $this->assemble( $tag, $fingerprint );
			self::write_hooks( $this->hooks_path( $tag ), $document );
			$known[ $tag ] = [
				'version' => $tag,
				'tag'     => $tag,
				'date'    => $this->source->date( $tag ),
				'major'   => self::is_major( $tag ),
			];
			( $this->log )( sprintf( '%s: %d hooks, %d deprecated functions', $tag, count( $document['hooks'] ), count( $document['deprecated_functions'] ) ) );
		}

		// Every tag of this run plus those built before; never drop old ones
		// because a run was limited with --only.
		$versions = array_values( $known );
		usort( $versions, static fn ( array $x, array $y ): int => version_compare( $x['version'], $y['version'] ) );
		self::write_json( $this->out . '/versions.json', $versions, true );

		$this->write_diffs( $versions );

		self::write_json(
			$this->out . '/meta.json',
			[
				// A run limited with --only leaves the other tags as they were.
				'extractor' => empty( $options['only'] ) ? $fingerprint : ( $meta['extractor'] ?? null ),
				'source'    => Source::REMOTE,
				'versions'  => count( $versions ),
				'latest'    => $versions ? end( $versions )['version'] : null,
				'licence'   => 'CC-BY-4.0',
			],
			true
		);

		return [
			'built'    => $todo,
			'versions' => count( $versions ),
			'latest'   => $versions ? (string) end( $versions )['version'] : '',
		];
	}

	public static function is_major( string $version ): bool {
		return 1 === preg_match( '/^\d+\.\d+$/', $version );
	}

	private function hooks_path( string $version ): string {
		return $this->out . '/hooks/' . $version . '.json';
	}

	private function cache_path( string $fingerprint, string $id ): string {
		return $this->cache . '/' . $fingerprint . '/' . substr( $id, 0, 2 ) . '/' . $id . '.json';
	}

	/**
	 * Extract every blob of the tags that is not cached yet.
	 *
	 * @param list<string> $tags Tags.
	 */
	private function extract_all( array $tags, string $fingerprint ): void {
		$ids = [];
		foreach ( $tags as $tag ) {
			foreach ( $this->source->files( $tag ) as $id ) {
				if ( ! is_file( $this->cache_path( $fingerprint, $id ) ) ) {
					$ids[ $id ] = true;
				}
			}
		}

		( $this->log )( sprintf( '%d files to parse', count( $ids ) ) );

		$done = 0;
		$this->source->read(
			array_keys( $ids ),
			function ( string $id, string $code ) use ( $fingerprint, &$done ): void {
				$path = $this->cache_path( $fingerprint, $id );
				if ( ! is_dir( dirname( $path ) ) ) {
					mkdir( dirname( $path ), 0777, true );
				}
				file_put_contents( $path, json_encode( $this->extractor->extract( $code ), JSON_UNESCAPED_SLASHES ) );
				if ( 0 === ++$done % 2000 ) {
					( $this->log )( "  parsed {$done}" );
				}
			}
		);
	}

	/**
	 * Combine the cached per-file results of one tag.
	 *
	 * @return array{version: string, hooks: array<string, array<string, mixed>>, deprecated_functions: array<string, array{version: ?string, replacement: ?string}>}
	 */
	public function assemble( string $tag, string $fingerprint ): array {
		$hooks     = [];
		$types     = [];
		$functions = [];

		foreach ( $this->source->files( $tag ) as $path => $id ) {
			$result = self::read_json( $this->cache_path( $fingerprint, $id ) ) ?? [ 'hooks' => [], 'deprecated_functions' => [] ];

			foreach ( $result['hooks'] as $hook ) {
				$name = (string) $hook['name'];
				$hooks[ $name ] ??= [
					'type'       => $hook['type'],
					'files'      => [],
					'dynamic'    => (bool) $hook['dynamic'],
					'since'      => null,
					'deprecated' => null,
				];
				$types[ $name ][ $hook['type'] ] = ( $types[ $name ][ $hook['type'] ] ?? 0 ) + 1;

				$hooks[ $name ]['files'][] = $path . ':' . $hook['line'];

				if ( null !== $hook['since'] && ( null === $hooks[ $name ]['since'] || version_compare( $hook['since'], $hooks[ $name ]['since'], '<' ) ) ) {
					$hooks[ $name ]['since'] = $hook['since'];
				}
				if ( null !== $hook['deprecated'] && null === $hooks[ $name ]['deprecated'] ) {
					$hooks[ $name ]['deprecated'] = $hook['deprecated'];
				}
			}

			foreach ( $result['deprecated_functions'] as $function ) {
				$name = (string) $function['name'];
				if ( ! isset( $functions[ $name ] ) || ( null !== $function['version'] && null !== $functions[ $name ]['version'] && version_compare( $function['version'], $functions[ $name ]['version'], '<' ) ) ) {
					$functions[ $name ] = [
						'version'     => $function['version'],
						'replacement' => $function['replacement'],
					];
				}
			}
		}

		// A name used as both: the type it is called as most often; filter on a tie.
		foreach ( $types as $name => $count ) {
			if ( count( $count ) > 1 ) {
				$hooks[ $name ]['type'] = ( $count['action'] ?? 0 ) > ( $count['filter'] ?? 0 ) ? 'action' : 'filter';
			}
		}

		uksort( $hooks, static fn ( $x, $y ): int => strcmp( (string) $x, (string) $y ) );
		uksort( $functions, static fn ( $x, $y ): int => strcmp( (string) $x, (string) $y ) );

		return [
			'version'              => $tag,
			'hooks'                => $hooks,
			'deprecated_functions' => $functions,
		];
	}

	/**
	 * Diffs for every consecutive pair of majors and every major against the
	 * latest release.
	 *
	 * @param list<array{version: string}> $versions Oldest first.
	 */
	private function write_diffs( array $versions ): void {
		if ( ! $versions ) {
			return;
		}

		$majors = array_values( array_map( static fn ( array $v ): string => $v['version'], array_filter( $versions, static fn ( array $v ): bool => ! empty( $v['major'] ) ) ) );
		$latest = (string) end( $versions )['version'];
		$pairs  = [];

		for ( $i = 1, $n = count( $majors ); $i < $n; $i++ ) {
			$pairs[] = [ $majors[ $i - 1 ], $majors[ $i ] ];
		}
		foreach ( $majors as $major ) {
			if ( $major !== $latest ) {
				$pairs[] = [ $major, $latest ];
			}
		}

		$cache = [];
		$load  = function ( string $version ) use ( &$cache ): ?array {
			return $cache[ $version ] ??= self::read_json( $this->hooks_path( $version ) );
		};

		$written = [];
		foreach ( $pairs as [ $from, $to ] ) {
			$a = $load( $from );
			$b = $load( $to );
			if ( null === $a || null === $b ) {
				continue;
			}
			$file             = "{$from}...{$to}.json";
			$written[ $file ] = true;
			self::write_json( $this->out . '/diff/' . $file, Diff::compare( $a, $b ), true );
		}

		// Drop diffs against an older "latest".
		foreach ( glob( $this->out . '/diff/*.json' ) ?: [] as $file ) {
			if ( ! isset( $written[ basename( $file ) ] ) ) {
				unlink( $file );
			}
		}
	}

	/**
	 * @return mixed
	 */
	public static function read_json( string $path ) {
		if ( ! is_readable( $path ) ) {
			return null;
		}
		return json_decode( (string) file_get_contents( $path ), true );
	}

	/**
	 * @param mixed $data Data.
	 */
	public static function write_json( string $path, $data, bool $pretty = false ): void {
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0777, true );
		}
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | ( $pretty ? JSON_PRETTY_PRINT : 0 );
		file_put_contents( $path, json_encode( $data, $flags ) . "\n" );
	}

	/**
	 * A hooks file with one hook per line: small, and readable in a git diff.
	 *
	 * @param array{version: string, hooks: array<string, mixed>, deprecated_functions: array<string, mixed>} $document Document.
	 */
	public static function write_hooks( string $path, array $document ): void {
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0777, true );
		}
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
		$lines = static function ( array $map ) use ( $flags ): string {
			if ( ! $map ) {
				return '{}';
			}
			$rows = [];
			foreach ( $map as $key => $value ) {
				$rows[] = json_encode( (string) $key, $flags ) . ':' . json_encode( $value, $flags );
			}
			return "{\n" . implode( ",\n", $rows ) . "\n}";
		};
		$json = '{"version":' . json_encode( $document['version'], $flags )
			. ",\n\"hooks\":" . $lines( $document['hooks'] )
			. ",\n\"deprecated_functions\":" . $lines( $document['deprecated_functions'] )
			. "}\n";
		file_put_contents( $path, $json );
	}
}

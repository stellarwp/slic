<?php
/**
 * Prepended to slic by a test, through PHP_INI_SCAN_DIR, to replay a race deterministically: `slic use` checks the
 * stack registry for a fresh install, finds it empty, and another slic process registers a stack before `use` acts.
 *
 * Until `use` has checked the registry, every read of it returns an empty one, as the stack the test registered
 * beforehand was not there yet; from then on, every file operation goes to the file system.
 */

class Slic_Test_Use_Registry_Race {
	/** @var bool Whether `use` has checked the registry, and the other slic process registered its stack. */
	private static $raced = false;

	/** @var resource|null */
	public $context;

	/** @var resource|null */
	private $handle;

	/** @var resource|null */
	private $dir;

	public static function native( callable $operation ) {
		stream_wrapper_restore( 'file' );
		try {
			return $operation();
		} finally {
			stream_wrapper_unregister( 'file' );
			stream_wrapper_register( 'file', self::class );
		}
	}

	private static function isUseCountCheck(): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			if ( ( $frame['function'] ?? '' ) === 'StellarWP\Slic\slic_stacks_count' ) {
				return str_ends_with( $frame['file'] ?? '', '/commands/use.php' );
			}
		}

		return false;
	}

	public function stream_open( $path, $mode, $options, &$opened_path ) {
		if ( ! self::$raced && basename( $path ) === '.env.slic.stacks' && 'r' === $mode[0] ) {
			self::$raced = self::isUseCountCheck();
			$this->handle = fopen( 'php://memory', 'w+' );
			fwrite( $this->handle, '{}' );
			rewind( $this->handle );

			return true;
		}

		$use_include_path = (bool) ( $options & STREAM_USE_PATH );
		$this->handle     = self::native( static fn() => @fopen( $path, $mode, $use_include_path ) );

		return false !== $this->handle;
	}

	public function stream_read( $count ) {
		return fread( $this->handle, $count );
	}

	public function stream_write( $data ) {
		return fwrite( $this->handle, $data );
	}

	public function stream_eof() {
		return feof( $this->handle );
	}

	public function stream_close() {
		fclose( $this->handle );
	}

	public function stream_flush() {
		return fflush( $this->handle );
	}

	public function stream_tell() {
		return ftell( $this->handle );
	}

	public function stream_seek( $offset, $whence ) {
		return 0 === fseek( $this->handle, $offset, $whence );
	}

	public function stream_stat() {
		return fstat( $this->handle );
	}

	public function stream_lock( $operation ) {
		return flock( $this->handle, $operation );
	}

	public function stream_truncate( $size ) {
		return ftruncate( $this->handle, $size );
	}

	public function stream_set_option( $option, $arg1, $arg2 ) {
		return false;
	}

	public function stream_metadata( $path, $option, $value ) {
		return self::native( static function () use ( $path, $option, $value ) {
			switch ( $option ) {
				case STREAM_META_TOUCH:
					return touch( $path, ...$value );
				case STREAM_META_ACCESS:
					return chmod( $path, $value );
				case STREAM_META_OWNER_NAME:
				case STREAM_META_OWNER:
					return chown( $path, $value );
				default:
					return chgrp( $path, $value );
			}
		} );
	}

	public function url_stat( $path, $flags ) {
		return self::native( static function () use ( $path, $flags ) {
			if ( $flags & STREAM_URL_STAT_LINK ) {
				return @lstat( $path );
			}

			return @stat( $path );
		} );
	}

	public function unlink( $path ) {
		return self::native( static fn() => unlink( $path ) );
	}

	public function rename( $from, $to ) {
		return self::native( static fn() => rename( $from, $to ) );
	}

	public function mkdir( $path, $mode, $options ) {
		return self::native( static fn() => mkdir( $path, $mode, (bool) ( $options & STREAM_MKDIR_RECURSIVE ) ) );
	}

	public function rmdir( $path, $options ) {
		return self::native( static fn() => rmdir( $path ) );
	}

	public function dir_opendir( $path, $options ) {
		$this->dir = self::native( static fn() => @opendir( $path ) );

		return false !== $this->dir;
	}

	public function dir_readdir() {
		return readdir( $this->dir );
	}

	public function dir_rewinddir() {
		rewinddir( $this->dir );

		return true;
	}

	public function dir_closedir() {
		closedir( $this->dir );

		return true;
	}
}

stream_wrapper_unregister( 'file' );
stream_wrapper_register( 'file', Slic_Test_Use_Registry_Race::class );

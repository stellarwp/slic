<?php
/**
 * Completer for the 'use' command.
 *
 * @package StellarWP\Slic\Completions
 */

namespace StellarWP\Slic\Completions;

/**
 * Class UseCompleter
 *
 * Returns the list of valid targets (plugins, themes, site and the allowed plugin subdirectories)
 * for the 'use' command. Results are cached for 5 minutes as the filesystem can change.
 *
 * @package StellarWP\Slic\Completions
 */
class UseCompleter {
	/**
	 * Cache instance.
	 *
	 * @var CompletionCache
	 */
	private CompletionCache $cache;

	/**
	 * Cache TTL in seconds (5 minutes).
	 *
	 * @var int
	 */
	private const CACHE_TTL = 300;

	/**
	 * Cache key for targets.
	 *
	 * @var string
	 */
	private const CACHE_KEY = 'targets';

	/**
	 * UseCompleter constructor.
	 *
	 * @param CompletionCache $cache The cache instance.
	 */
	public function __construct( CompletionCache $cache ) {
		$this->cache = $cache;
	}

	/**
	 * Gets target completions.
	 *
	 * @return array List of targets and subdirectories.
	 */
	public function get_completions(): array {
		return $this->get_targets();
	}

	/**
	 * Gets the list of all available targets and their subdirectories.
	 *
	 * Checks cache first, then scans the filesystem if needed.
	 *
	 * @return array List of target names and subdirectories.
	 */
	private function get_targets(): array {
		// Targets come from the stack the --stack option, SLIC_STACK or the working directory resolves to, so cache them per all three.
		global $SLIC_STACK_OVERRIDE;
		$cache_key = self::CACHE_KEY . '-' . md5( implode( "\n", [ getcwd(), $SLIC_STACK_OVERRIDE, getenv( 'SLIC_STACK' ) ] ) );

		// Try cache first
		$cached = $this->cache->get( $cache_key );
		if ( null !== $cached && is_array( $cached ) ) {
			return $cached;
		}

		// Scan filesystem for targets
		$targets = $this->scan_targets();

		// Cache the results
		$this->cache->set( $cache_key, $targets, self::CACHE_TTL );

		return $targets;
	}

	/**
	 * Scans the filesystem to find the targets `slic use` accepts: plugins, themes, site and the allowed plugin sub-folders.
	 *
	 * @return array List of target names and subdirectories in "plugin/subdir" format.
	 */
	private function scan_targets(): array {
		// Load slic functions and environment, as the slic command does, so targets come from the current stack.
		$slic_root = dirname( dirname( dirname( __DIR__ ) ) );
		require_once $slic_root . '/src/utils.php';
		require_once $slic_root . '/src/includes.php';
		require_once $slic_root . '/version.php';
		// Environment setup can print notices that must not become completions.
		ob_start();
		\StellarWP\Slic\setup_slic_env( $slic_root );
		ob_end_clean();

		// The same list `slic use` validates a target against.
		return \StellarWP\Slic\get_valid_targets( true );
	}
}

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
 * for the 'use' command.
 *
 * @package StellarWP\Slic\Completions
 */
class UseCompleter {
	/**
	 * Gets the targets `slic use` accepts: plugins, themes, site and the allowed plugin sub-folders.
	 *
	 * @return array List of target names and subdirectories in "plugin/subdir" format.
	 */
	public function get_completions(): array {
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

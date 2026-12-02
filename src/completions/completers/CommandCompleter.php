<?php
/**
 * Completer for top-level slic commands.
 *
 * @package StellarWP\Slic\Completions
 */

namespace StellarWP\Slic\Completions;

/**
 * Class CommandCompleter
 *
 * Returns the list of all available slic commands for completion.
 *
 * @package StellarWP\Slic\Completions
 */
class CommandCompleter {
	/**
	 * Gets command completions.
	 *
	 * @return array List of commands.
	 */
	public function get_completions(): array {
		return $this->scan_commands();
	}

	/**
	 * Scans the commands directory to find all available commands.
	 *
	 * @return array List of command names.
	 */
	private function scan_commands(): array {
		// Determine slic root directory
		// This script is in src/completions/completers/, so go up 3 levels
		$slic_root = dirname( dirname( dirname( __DIR__ ) ) );
		$commands_dir = $slic_root . '/src/commands';

		if ( ! is_dir( $commands_dir ) ) {
			return [];
		}

		$files = glob( $commands_dir . '/*.php' );
		if ( false === $files ) {
			return [];
		}

		$commands = [];
		foreach ( $files as $file ) {
			$command = basename( $file, '.php' );
			// Exclude any files that shouldn't be commands (none currently, but good practice)
			if ( ! empty( $command ) && $command[0] !== '.' ) {
				$commands[] = $command;
			}
		}

		// Add command aliases (from slic.php)
		// The 'wp' command is an alias for 'cli', but both are valid for completion
		$aliases = [ 'wp' ];
		$commands = array_merge( $commands, $aliases );

		sort( $commands, SORT_NATURAL );

		return $commands;
	}
}

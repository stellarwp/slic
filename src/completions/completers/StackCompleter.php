<?php
/**
 * Completer for the 'stack' command.
 *
 * @package StellarWP\Slic\Completions
 */

namespace StellarWP\Slic\Completions;

/**
 * Class StackCompleter
 *
 * Returns completions for the 'stack' command:
 * - Subcommands: list, stop, info
 * - Stack IDs for 'stop' and 'info' subcommands
 *
 * @package StellarWP\Slic\Completions
 */
class StackCompleter {
	/**
	 * Available stack subcommands.
	 *
	 * @var array
	 */
	private const SUBCOMMANDS = [ 'list', 'stop', 'info', 'prune' ];

	/**
	 * Gets completions for the 'stack' command.
	 *
	 * @param array  $words        The command words so far.
	 * @param string $current_word The current word being completed.
	 *
	 * @return array List of matching completions.
	 */
	public function get_completions( array $words, string $current_word ): array {
		// Remove 'stack' from the beginning if present
		if ( isset( $words[0] ) && $words[0] === 'stack' ) {
			array_shift( $words );
		}

		// If we're completing the first argument after 'stack'
		// This happens when: no words left, or the first word is empty (trailing space), or we're still typing the first word
		if ( count( $words ) === 0 || empty( $words[0] ) || ( count( $words ) === 1 && $words[0] === $current_word ) ) {
			// Return subcommands
			return self::SUBCOMMANDS;
		}

		// If we have a subcommand, check if it needs stack IDs
		$subcommand = $words[0] ?? '';

		if ( in_array( $subcommand, [ 'stop', 'info' ], true ) ) {
			// Return stack IDs (plus 'all' for stop command)
			$completions = $this->scan_stacks();

			// Add 'all' option for 'stop' command
			if ( $subcommand === 'stop' ) {
				$completions[] = 'all';
			}

			return $completions;
		}

		// No further completions needed
		return [];
	}

	/**
	 * Scans the stack registry for all registered stacks.
	 *
	 * @return array List of stack IDs (directory paths).
	 */
	private function scan_stacks(): array {
		// Load slic stack functions
		$slic_root = dirname( dirname( dirname( __DIR__ ) ) );
		require_once $slic_root . '/src/stacks.php';

		$stacks = \StellarWP\Slic\slic_stacks_list();
		if ( ! is_array( $stacks ) ) {
			return [];
		}

		// Stack IDs are the keys of the registry
		$stack_ids = array_keys( $stacks );

		sort( $stack_ids, SORT_NATURAL );

		return $stack_ids;
	}
}

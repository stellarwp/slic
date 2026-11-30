<?php
/**
 * Handles the `stack` command and its subcommands.
 */

namespace StellarWP\Slic;

require_once __DIR__ . '/../stacks.php';

if ( $is_help ) {
	$help = <<< HELP
	SUMMARY:

		Manage multiple slic stacks.

	USAGE:

		<yellow>{$cli_name} {$subcommand} <subcommand> [<stack>]</yellow>

	SUBCOMMANDS:

		<light_cyan>list</light_cyan>
		Show all registered stacks with their directories, targets, ports, and status.

		<light_cyan>stop [<stack>]</light_cyan>
		Stop a specific stack. If no stack is provided, prompts to choose one.

		<light_cyan>stop all [-y|--yes]</light_cyan>
		Stop all registered stacks with confirmation. Base stacks will be removed along
		with their associated worktrees (cascade behavior).

		<light_cyan>info [<stack>]</light_cyan>
		Show detailed information about a stack. If no stack is provided, uses current stack.

	OPTIONS:

		<light_cyan>-y, --yes</light_cyan>
		Skip confirmation prompt and proceed immediately. Useful for non-interactive
		environments like CI pipelines and automation scripts.

	EXAMPLES:

		<light_cyan>{$cli_name} stack list</light_cyan>
		Show all registered stacks.

		<light_cyan>{$cli_name} stack stop /Users/Alice/project/wp-content/plugins</light_cyan>
		Stop the specified stack.

		<light_cyan>{$cli_name} stack stop all</light_cyan>
		Stop all registered stacks (with confirmation).

		<light_cyan>{$cli_name} stack stop all -y</light_cyan>
		Stop all registered stacks without confirmation.

		<light_cyan>{$cli_name} stack info</light_cyan>
		Show information about the current stack.
	HELP;

	echo colorize( $help );
	return;
}

// Parse subcommand and arguments
$sub_args    = args( [ 'subcommand', 'stack_path', '...' ], $args( '...' ), 0 );
$subcommand  = $sub_args( 'subcommand', 'list' );
$stack_path  = $sub_args( 'stack_path', null );

// Parse all remaining args for flag detection
$all_args = $sub_args( '...', [] );
$force_yes = in_array( '-y', $all_args ) || in_array( '--yes', $all_args );

// Resolve stack path if provided (unless it's 'all' for stop command)
$target_stack_id = null;
if ( null !== $stack_path && ! ( $subcommand === 'stop' && $stack_path === 'all' ) ) {
	$target_stack_id = slic_stacks_resolve_from_path( $stack_path );
	if ( null === $target_stack_id ) {
		echo magenta( "Stack not found: {$stack_path}" . PHP_EOL );
		exit( 1 );
	}
}

switch ( $subcommand ) {
	case 'list':
		command_stack_list();
		break;

	case 'stop':
		if ( $stack_path === 'all' ) {
			command_stack_stop_all( $force_yes );
		} else {
			command_stack_stop( $target_stack_id );
		}
		break;

	case 'info':
		command_stack_info( $target_stack_id );
		break;

	default:
		echo magenta( "Unknown subcommand: {$subcommand}" . PHP_EOL );
		echo "Run '{$cli_name} stack help' for usage information." . PHP_EOL;
		exit( 1 );
}

/**
 * Returns the XDebug port and key a stack's containers get: one the user set wins over the stack's own.
 *
 * @param string      $stack_id      The stack.
 * @param string|null $current_stack The stack slic runs in.
 *
 * @return array{XDP?: string, XDK?: string} The stack's XDebug port and key.
 */
function slic_stack_xdebug_settings( $stack_id, $current_stack ) {
	// The current stack's target was loaded with its settings; another stack's target must be found in its own.
	$target_path = slic_stack_in_environment( $stack_id, $current_stack, static function ( $target_path ) {
		return $target_path;
	} );

	return xdebug_get_env_vars( $stack_id, $target_path );
}

/**
 * Returns whether a stack's containers run, asking Docker with that stack's settings.
 *
 * @param string      $stack_id      The stack.
 * @param string|null $current_stack The stack slic runs in.
 *
 * @return bool Whether the stack's containers run.
 */
function slic_stack_is_running( $stack_id, $current_stack ) {
	// Each stack is always looked up in its own environment, so slic_stacks_is_running() caches the right answer.
	return slic_stack_in_environment( $stack_id, $current_stack, static function () use ( $stack_id ) {
		return slic_stacks_is_running( $stack_id );
	} );
}

/**
 * Runs a callback in a stack's environment, set up as slic sets it up when it runs in that stack.
 *
 * Another stack can reach Docker through its own settings, as a `DOCKER_CONTEXT` in its target's `.env.slic.local`.
 *
 * @param string      $stack_id      The stack.
 * @param string|null $current_stack The stack slic runs in, whose environment is already set up.
 * @param callable    $callback      Called with null in the current stack, else with the directory whose
 *                                   `.env.slic.local` the stack loads, or an empty string if it cannot be found.
 *
 * @return mixed What the callback returns.
 */
function slic_stack_in_environment( $stack_id, $current_stack, callable $callback ) {
	if ( $stack_id === $current_stack ) {
		return $callback( null );
	}

	$stack_env = [];
	foreach ( array_filter( [ root( '/.env.slic.run' ), slic_stacks_get_state_file( $stack_id ) ], 'is_file' ) as $run_file ) {
		$stack_env = array_merge( $stack_env, read_env_file( $run_file ) );
	}

	return slic_stacks_in_environment( $stack_env, $stack_id, $callback );
}

/**
 * Lists all registered stacks.
 */
function command_stack_list() {
	slic_display_stacks_nested();
}

/**
 * Displays stacks in a nested, hierarchical view showing base stacks and their worktrees.
 */
function slic_display_stacks_nested() {
	$current_stack = slic_current_stack();
	$stacks = slic_stacks_list();

	// Separate base stacks and worktrees
	$base_stacks = [];
	$worktree_map = [];

	foreach ( $stacks as $stack_id => $state ) {
		if ( ! empty( $state['is_worktree'] ) ) {
			$base_id = $state['base_stack_id'];
			if ( ! isset( $worktree_map[ $base_id ] ) ) {
				$worktree_map[ $base_id ] = [];
			}
			$worktree_map[ $base_id ][ $stack_id ] = $state;
		} else {
			$base_stacks[ $stack_id ] = $state;
		}
	}

	// Display
	if ( empty( $base_stacks ) ) {
		echo "No stacks registered.\n";
		return;
	}

	foreach ( $base_stacks as $stack_id => $state ) {
		// Check if containers are actually running
		$is_running = slic_stack_is_running( $stack_id, $current_stack );
		$status_icon = $is_running ? green( '●' ) : '○';
		$status_label = $is_running ? green( 'Running' ) : 'Stopped';

		echo "$status_icon $status_label  $stack_id" . ($stack_id === $current_stack ? ' <-current' : '') . "\n";
		echo "    Target: " . ( $state['target'] ?? 'none' ) . "\n";
		echo "    XDebug: " . ( slic_stack_xdebug_settings( $stack_id, $current_stack )['XDP'] ?? $state['xdebug_port'] ) . "\n";

		// Show worktrees if any
		if ( isset( $worktree_map[ $stack_id ] ) ) {
			echo "    Worktrees:\n";

			foreach ( $worktree_map[ $stack_id ] as $wt_id => $wt_state ) {
				$wt_is_running = slic_stack_is_running( $wt_id, $current_stack );
				$wt_status_icon = $wt_is_running ? green( '●' ) : '○';
				$wt_status_label = $wt_is_running ? green( 'Running' ) : 'Stopped';
				echo "      $wt_status_icon $wt_status_label  {$wt_state['worktree_dir']} ({$wt_state['worktree_branch']})" . ($wt_id === $current_stack ? ' <-current' : '') . "\n";
				echo "         XDebug: " . ( slic_stack_xdebug_settings( $wt_id, $current_stack )['XDP'] ?? $wt_state['xdebug_port'] ) . "\n";
			}
		}

		echo "\n";
	}
}

/**
 * Stops a specific stack.
 *
 * @param string|null $stack_id The stack to stop, or null to prompt.
 */
function command_stack_stop( $stack_id = null ) {
	$stacks = slic_stacks_list();

	if ( empty( $stacks ) ) {
		echo magenta( "No stacks registered." . PHP_EOL );
		return;
	}

	// If no stack specified and multiple exist, prompt user
	if ( null === $stack_id && count( $stacks ) > 1 ) {
		echo colorize( "<yellow>Multiple stacks exist. Please specify which stack to stop:</yellow>" . PHP_EOL . PHP_EOL );
		command_stack_list();
		echo colorize( "Usage: <light_cyan>slic stack stop <stack-path></light_cyan>" . PHP_EOL );
		return;
	}

	// If no stack specified and only one exists, use it
	if ( null === $stack_id ) {
		$stack_id = slic_stacks_get_single_id();
	}

	if ( null === $stack_id ) {
		echo magenta( "No stack to stop." . PHP_EOL );
		return;
	}

	// Verify stack exists
	if ( ! isset( $stacks[ $stack_id ] ) ) {
		echo magenta( "Stack not found: {$stack_id}" . PHP_EOL );
		return;
	}

	// A base stack with worktrees cannot be unregistered: refuse before bringing it down.
	$worktrees = slic_stacks_get_worktrees( $stack_id );
	if ( ! empty( $worktrees ) ) {
		echo magenta( "Stack has " . count( $worktrees ) . " worktree(s). Remove them from this stack first:" . PHP_EOL );
		foreach ( $worktrees as $wt_state ) {
			echo colorize( "  <light_cyan>slic worktree remove " . ( $wt_state['worktree_branch'] ?? $wt_state['worktree_dir'] ) . "</light_cyan>" . PHP_EOL );
		}
		exit( 1 );
	}

	echo colorize( "Stopping stack: <yellow>{$stack_id}</yellow>" . PHP_EOL );

	// Call the command_stop function with the specific stack
	$status = command_stop( $stack_id );

	exit( $status );
}

/**
 * Stops all registered stacks with confirmation.
 *
 * This command prompts the user for confirmation before stopping all stacks.
 * It calls command_stop() for each stack without immediately unregistering them,
 * then unregisters only the successfully stopped stacks at the end to avoid
 * modifying the registry during iteration.
 *
 * @param bool $force_yes Whether to skip confirmation prompts.
 * @return void Exits with 0 on success, 1 on failure.
 */
function command_stack_stop_all( $force_yes = false ) {
	// Validate stdin is interactive
	if ( ! $force_yes && ( ! defined( 'STDIN' ) || ! stream_isatty( STDIN ) ) ) {
		echo colorize( "<red>Error: This command requires interactive input or -y flag.</red>" . PHP_EOL );
		exit( 1 );
	}

	$stacks = slic_stacks_list();

	if ( empty( $stacks ) ) {
		echo colorize( "<yellow>No stacks registered.</yellow>" . PHP_EOL );
		return;
	}

	// Count base stacks and worktrees
	$base_count = 0;
	$worktree_count = 0;
	foreach ( $stacks as $stack_id => $stack ) {
		if ( ! empty( $stack['is_worktree'] ) ) {
			$worktree_count++;
		} else {
			$base_count++;
		}
	}

	$count = count( $stacks );
	$stack_word = $count === 1 ? 'stack' : 'stacks';

	echo colorize( "<yellow>The following {$count} {$stack_word} will be stopped and removed:</yellow>" . PHP_EOL );

	if ( $worktree_count > 0 ) {
		$worktree_word = $worktree_count === 1 ? 'worktree' : 'worktrees';
		echo colorize( "<yellow>(includes {$base_count} base stack(s) and {$worktree_count} {$worktree_word})</yellow>" . PHP_EOL );
	}

	echo PHP_EOL;

	foreach ( $stacks as $stack_id => $stack ) {
		$type_label = ! empty( $stack['is_worktree'] ) ? ' [worktree]' : '';
		echo colorize( "  - <light_cyan>{$stack_id}</light_cyan> ({$stack['project_name']}){$type_label}" . PHP_EOL );
	}

	echo PHP_EOL;

	if ( ! $force_yes ) {
		echo colorize( "<yellow>Are you sure you want to stop and remove all stacks? (y/N):</yellow> " );

		// Read user input
		$handle = fopen( "php://stdin", "r" );
		$response = trim( fgets( $handle ) );
		fclose( $handle );

		if ( ! in_array( strtolower( $response ), [ 'y', 'yes' ], true ) ) {
			echo colorize( "<yellow>Operation cancelled.</yellow>" . PHP_EOL );
			exit( 0 );
		}

		echo PHP_EOL;
	}

	$results = [
		'success' => [],
		'failed'  => [],
	];

	// CRITICAL FIX: Store worktree data BEFORE unregistering stacks
	// This also avoids redundant lookups during the stop loop
	$worktree_data = [];
	foreach ( $stacks as $stack_id => $stack ) {
		if ( empty( $stack['is_worktree'] ) ) {
			$worktree_data[ $stack_id ] = slic_stacks_get_worktrees( $stack_id );
		}
	}

	foreach ( $stacks as $stack_id => $stack ) {
		// Skip worktrees as they'll be stopped when we process their base stack
		if ( ! empty( $stack['is_worktree'] ) ) {
			continue;
		}

		echo colorize( "Stopping stack: <yellow>{$stack_id}</yellow>" . PHP_EOL );

		// CRITICAL FIX: For base stacks with worktrees, stop their worktree containers first
		if ( isset( $worktree_data[ $stack_id ] ) && count( $worktree_data[ $stack_id ] ) > 0 ) {
			$worktrees = $worktree_data[ $stack_id ];
			foreach ( array_keys( $worktrees ) as $wt_id ) {
				echo colorize( "  Stopping worktree: <yellow>{$wt_id}</yellow>" . PHP_EOL );
				$wt_status = command_stop( $wt_id, false );
				if ( $wt_status === 0 ) {
					$results['success'][] = $wt_id;
				} else {
					$results['failed'][] = $wt_id;
					echo colorize( "  <yellow>Warning: Failed to stop worktree {$wt_id}</yellow>" . PHP_EOL );
				}
			}
		}

		// Stop the base stack without unregistering to avoid modifying registry during iteration
		$status = command_stop( $stack_id, false );

		if ( $status === 0 ) {
			$results['success'][] = $stack_id;
		} else {
			$results['failed'][] = $stack_id;
		}

		echo PHP_EOL;
	}

	// Unregister the stopped stacks one by one, without cascading: worktrees come before their base stack, which stays
	// registered while a worktree that failed to stop remains.
	// Note: State file cleanup is handled by slic_stacks_unregister()
	$removed = [];
	foreach ( $results['success'] as $stack_id ) {
		if ( slic_stacks_unregister( $stack_id ) ) {
			echo colorize( "Stack unregistered: <yellow>{$stack_id}</yellow>" . PHP_EOL );
			$removed[] = $stack_id;
		}
	}

	// Display summary with breakdown of base stacks and worktrees
	$success_count = count( $removed );
	$failed_count = count( $results['failed'] );

	// Count base stacks and worktrees that were removed
	$base_removed = 0;
	$worktree_removed = 0;
	foreach ( $removed as $stack_id ) {
		$stack_info = $stacks[ $stack_id ] ?? null;
		if ( $stack_info ) {
			if ( ! empty( $stack_info['is_worktree'] ) ) {
				$worktree_removed++;
			} else {
				$base_removed++;
			}
		}
	}

	echo colorize( PHP_EOL . "<light_cyan>Summary:</light_cyan>" . PHP_EOL );

	if ( $success_count > 0 ) {
		$success_word = $success_count === 1 ? 'stack' : 'stacks';
		echo colorize( "  <green>Successfully stopped and removed {$success_count} {$success_word}</green>" . PHP_EOL );

		if ( $base_removed > 0 ) {
			$base_word = $base_removed === 1 ? 'base stack' : 'base stacks';
			echo colorize( "    - {$base_removed} {$base_word}" . PHP_EOL );
		}

		if ( $worktree_removed > 0 ) {
			$worktree_word = $worktree_removed === 1 ? 'worktree' : 'worktrees';
			echo colorize( "    - {$worktree_removed} {$worktree_word}" . PHP_EOL );
		}
	}

	if ( $failed_count > 0 ) {
		$failed_word = $failed_count === 1 ? 'stack' : 'stacks';
		echo colorize( "  <red>Failed to stop {$failed_count} {$failed_word}:</red>" . PHP_EOL );
		foreach ( $results['failed'] as $failed_stack ) {
			echo colorize( "    - <yellow>{$failed_stack}</yellow>" . PHP_EOL );
		}
		exit( 1 );
	}

	exit( 0 );
}

/**
 * Shows detailed information about a stack.
 *
 * @param string|null $stack_id The stack to show info for, or null for current stack.
 */
function command_stack_info( $stack_id = null ) {
	// If no stack specified, use current
	if ( null === $stack_id ) {
		$stack_id = slic_current_stack();
	}

	if ( null === $stack_id ) {
		echo magenta( "No stack specified and no current stack found." . PHP_EOL );
		echo colorize( "Run <light_cyan>slic here</light_cyan> to create a stack or specify a stack path." . PHP_EOL );
		return;
	}

	$stack = slic_stacks_get( $stack_id );

	if ( null === $stack ) {
		echo magenta( "Stack not found: {$stack_id}" . PHP_EOL );
		return;
	}

	echo colorize( "<light_cyan>Stack Information:</light_cyan>" . PHP_EOL . PHP_EOL );
	echo colorize( "<yellow>Stack ID:</yellow> {$stack_id}" . PHP_EOL );
	echo colorize( "<yellow>Project Name:</yellow> {$stack['project_name']}" . PHP_EOL );
	echo colorize( "<yellow>State File:</yellow> {$stack['state_file']}" . PHP_EOL );

	// Show current target if set
	$stack_env_file = slic_stacks_get_state_file( $stack_id );
	if ( file_exists( $stack_env_file ) ) {
		echo colorize( "<yellow>Environment File:</yellow> {$stack_env_file}" . PHP_EOL );

		$env_data = read_env_file( $stack_env_file );
		if ( isset( $env_data['SLIC_CURRENT_PROJECT'] ) && ! empty( $env_data['SLIC_CURRENT_PROJECT'] ) ) {
			$target = $env_data['SLIC_CURRENT_PROJECT'];
			if ( isset( $env_data['SLIC_CURRENT_PROJECT_SUBDIR'] ) && ! empty( $env_data['SLIC_CURRENT_PROJECT_SUBDIR'] ) ) {
				$target .= '/' . $env_data['SLIC_CURRENT_PROJECT_SUBDIR'];
			}
			echo colorize( "<yellow>Current Target:</yellow> {$target}" . PHP_EOL );
		} else {
			echo colorize( "<yellow>Current Target:</yellow> <light_cyan>not set</light_cyan>" . PHP_EOL );
		}

		// Show directories
		if ( isset( $env_data['SLIC_WP_DIR'] ) ) {
			echo colorize( "<yellow>WordPress Dir:</yellow> {$env_data['SLIC_WP_DIR']}" . PHP_EOL );
		}
		if ( isset( $env_data['SLIC_PLUGINS_DIR'] ) ) {
			echo colorize( "<yellow>Plugins Dir:</yellow> {$env_data['SLIC_PLUGINS_DIR']}" . PHP_EOL );
		}
		if ( isset( $env_data['SLIC_THEMES_DIR'] ) ) {
			echo colorize( "<yellow>Themes Dir:</yellow> {$env_data['SLIC_THEMES_DIR']}" . PHP_EOL );
		}
	}

	$current_stack = slic_current_stack();
	slic_stack_in_environment( $stack_id, $current_stack, static function () use ( $stack_id ) {
		return slic_stacks_ensure_ports( $stack_id );
	} );
	$updated_stack = slic_stacks_get( $stack_id );

	// Show XDebug configuration since it's always available and it's not allocated by docker.
	if ( isset( $updated_stack['xdebug_port'], $updated_stack['xdebug_key'] ) ) {
		$xdebug = slic_stack_xdebug_settings( $stack_id, $current_stack );
		$xdebug_port = $xdebug['XDP'] ?? $updated_stack['xdebug_port'];
		$xdebug_key  = $xdebug['XDK'] ?? $updated_stack['xdebug_key'];
		echo colorize( "<yellow>XDebug Port:</yellow> <light_cyan>{$xdebug_port}</light_cyan>" . PHP_EOL );
		echo colorize( "<yellow>XDebug Server:</yellow> <light_cyan>{$xdebug_key}</light_cyan>" . PHP_EOL );
	}

	// Show ports - ensure they're up-to-date from Docker
	echo colorize( PHP_EOL . "<yellow>Ports:</yellow>" . PHP_EOL );
	if ( ! empty( $updated_stack['ports'] ) ) {
		if ( isset( $updated_stack['ports']['wp'] ) ) {
			echo colorize( "  WordPress: <light_cyan>{$updated_stack['ports']['wp']} (http://localhost:{$updated_stack['ports']['wp']})</light_cyan>" . PHP_EOL );
		}
		if ( isset( $updated_stack['ports']['mysql'] ) ) {
			echo colorize( "  MySQL: <light_cyan>{$updated_stack['ports']['mysql']}</light_cyan>" . PHP_EOL );
		}
		if ( isset( $updated_stack['ports']['redis'] ) ) {
			echo colorize( "  Redis: <light_cyan>{$updated_stack['ports']['redis']}</light_cyan>" . PHP_EOL );
		}
	} else {
		echo colorize( "  <yellow>Ports will be available after containers start</yellow>" . PHP_EOL );
	}

	// Show status: the registry only records how the stack was registered, so ask Docker.
	$status       = slic_stack_is_running( $stack_id, $current_stack ) ? 'running' : 'stopped';
	$status_color = $status === 'running' ? 'green' : 'yellow';
	echo colorize( PHP_EOL . "<yellow>Status:</yellow> <{$status_color}>{$status}</{$status_color}>" . PHP_EOL );

	// Show created time
	if ( isset( $stack['created_at'] ) ) {
		$created = date( 'Y-m-d H:i:s', strtotime( $stack['created_at'] ) );
		echo colorize( "<yellow>Created:</yellow> {$created}" . PHP_EOL );
	}

	echo PHP_EOL;
}

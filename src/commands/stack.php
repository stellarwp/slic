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

		<light_cyan>stop [<stack>] [--forget-endpoint]</light_cyan>
		Stop a specific stack. If no stack is provided, prompts to choose one.

		<light_cyan>stop all [-y|--yes] [--forget-endpoint]</light_cyan>
		Stop all registered stacks with confirmation. Base stacks will be removed along
		with their associated worktrees (cascade behavior).

		<light_cyan>info [<stack>]</light_cyan>
		Show detailed information about a stack. If no stack is provided, uses current stack.

		<light_cyan>prune</light_cyan>
		Remove the containers and networks of every stack with no running container, so Docker
		does not run out of networks to create. Volumes and stack settings are kept:
		<light_cyan>{$cli_name} start</light_cyan> recreates a pruned stack.

	OPTIONS:

		<light_cyan>-y, --yes</light_cyan>
		Skip confirmation prompt and proceed immediately. Useful for non-interactive
		environments like CI pipelines and automation scripts.

		<light_cyan>--forget-endpoint</light_cyan>
		When a stack cannot be brought down on the Docker endpoint it was started on, as when
		that endpoint is gone for good, forget it and stop the stack on the current endpoint.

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

		<light_cyan>{$cli_name} stack prune</light_cyan>
		Remove the containers and networks of the stopped stacks.
	HELP;

	echo colorize( $help );
	return;
}

// Parse subcommand and arguments: --forget-endpoint can come anywhere, so it is not taken for the stack.
$stack_args      = $args( '...' );
$forget_endpoint = in_array( '--forget-endpoint', $stack_args, true );
$sub_args        = args( [ 'subcommand', 'stack_path', '...' ], array_values( array_diff( $stack_args, [ '--forget-endpoint' ] ) ), 0 );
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
			command_stack_stop_all( $force_yes, $forget_endpoint );
		} else {
			// With no stack named, stop the one selected with --stack or SLIC_STACK.
			global $SLIC_STACK_OVERRIDE;
			if ( null === $target_stack_id && ( ! empty( $SLIC_STACK_OVERRIDE ) || getenv( 'SLIC_STACK' ) ) ) {
				$target_stack_id = slic_current_stack();
			}
			command_stack_stop( $target_stack_id, $forget_endpoint );
		}
		break;

	case 'info':
		command_stack_info( $target_stack_id );
		break;

	case 'prune':
		command_stack_prune();
		break;

	default:
		echo magenta( "Unknown subcommand: {$subcommand}" . PHP_EOL );
		echo "Run '{$cli_name} stack help' for usage information." . PHP_EOL;
		exit( 1 );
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
	// The current stack can be one a loaded target names; only the loaded stack's settings are already set up.
	$loaded_stack = slic_loaded_stack();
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
		$is_running = slic_stack_is_running( $stack_id, $loaded_stack );
		$status_icon = $is_running ? green( '●' ) : '○';
		$status_label = $is_running ? green( 'Running' ) : 'Stopped';

		echo "$status_icon $status_label  $stack_id" . ($stack_id === $current_stack ? ' <-current' : '') . "\n";
		echo "    Target: " . ( $state['target'] ?? 'none' ) . "\n";
		echo "    XDebug: " . ( slic_stack_xdebug_settings( $stack_id, $loaded_stack )['XDP'] ?? $state['xdebug_port'] ) . "\n";

		// Show worktrees if any
		if ( isset( $worktree_map[ $stack_id ] ) ) {
			echo "    Worktrees:\n";

			foreach ( $worktree_map[ $stack_id ] as $wt_id => $wt_state ) {
				$wt_is_running = slic_stack_is_running( $wt_id, $loaded_stack );
				$wt_status_icon = $wt_is_running ? green( '●' ) : '○';
				$wt_status_label = $wt_is_running ? green( 'Running' ) : 'Stopped';
				echo "      $wt_status_icon $wt_status_label  {$wt_state['worktree_dir']} ({$wt_state['worktree_branch']})" . ($wt_id === $current_stack ? ' <-current' : '') . "\n";
				echo "         XDebug: " . ( slic_stack_xdebug_settings( $wt_id, $loaded_stack )['XDP'] ?? $wt_state['xdebug_port'] ) . "\n";
			}
		}

		echo "\n";
	}
}

/**
 * Stops a specific stack.
 *
 * @param string|null $stack_id        The stack to stop, or null to prompt.
 * @param bool        $forget_endpoint Whether to forget the Docker endpoint the stack was started on.
 */
function command_stack_stop( $stack_id = null, $forget_endpoint = false ) {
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
			echo colorize( "  <light_cyan>slic worktree remove " . escapeshellarg( $wt_state['worktree_branch'] ?? $wt_state['worktree_dir'] ) . "</light_cyan>" . PHP_EOL );
		}
		exit( 1 );
	}

	echo colorize( "Stopping stack: <yellow>{$stack_id}</yellow>" . PHP_EOL );

	// Call the command_stop function with the specific stack
	$status = command_stop( $stack_id, true, $forget_endpoint );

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
 * @param bool $force_yes       Whether to skip confirmation prompts.
 * @param bool $forget_endpoint Whether to forget the Docker endpoint each stack was started on.
 * @return void Exits with 0 on success, 1 on failure.
 */
function command_stack_stop_all( $force_yes = false, $forget_endpoint = false ) {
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
				$wt_status = command_stop( $wt_id, false, $forget_endpoint );
				if ( $wt_status === 0 ) {
					$results['success'][] = $wt_id;
				} else {
					$results['failed'][] = $wt_id;
					echo colorize( "  <yellow>Warning: Failed to stop worktree {$wt_id}</yellow>" . PHP_EOL );
				}
			}
		}

		// Stop the base stack without unregistering to avoid modifying registry during iteration
		$status = command_stop( $stack_id, false, $forget_endpoint );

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
		} else {
			// Brought down, but still registered: the stop did not finish.
			$results['failed'][] = $stack_id;
			echo colorize( "<yellow>Warning: Failed to unregister stack {$stack_id}</yellow>" . PHP_EOL );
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

	// The current stack can be one a loaded target names; only the loaded stack's settings are already set up.
	$loaded_stack = slic_loaded_stack();
	slic_stack_in_environment( $stack_id, $loaded_stack, static function () use ( $stack_id ) {
		return slic_stacks_ensure_ports( $stack_id );
	} );
	$updated_stack = slic_stacks_get( $stack_id );

	// Show XDebug configuration since it's always available and it's not allocated by docker.
	if ( isset( $updated_stack['xdebug_port'], $updated_stack['xdebug_key'] ) ) {
		$xdebug = slic_stack_xdebug_settings( $stack_id, $loaded_stack );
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
	$status       = slic_stack_is_running( $stack_id, $loaded_stack ) ? 'running' : 'stopped';
	$status_color = $status === 'running' ? 'green' : 'yellow';
	echo colorize( PHP_EOL . "<yellow>Status:</yellow> <{$status_color}>{$status}</{$status_color}>" . PHP_EOL );

	// Show created time
	if ( isset( $stack['created_at'] ) ) {
		$created = date( 'Y-m-d H:i:s', strtotime( $stack['created_at'] ) );
		echo colorize( "<yellow>Created:</yellow> {$created}" . PHP_EOL );
	}

	echo PHP_EOL;
}

/**
 * Removes the containers and networks of the slic stacks that have no running container.
 *
 * Each stack has its own network, and a stack whose containers stopped without `slic stop`, as when Docker restarted,
 * keeps it: enough of those use up the networks Docker can create. Volumes, the registry and the stacks' settings stay,
 * so `slic start` recreates a pruned stack.
 */
function command_stack_prune() {
	$label = 'com.docker.compose.project';
	// Rows of the Compose project, then the format's fields, for the slic stacks' resources only.
	$list = static function ( $command, $format ) use ( $label ) {
		exec( docker_command() . " {$command} --filter label={$label} --format '{{.Label \"{$label}\"}} {$format}'", $lines, $status );
		if ( 0 !== $status ) {
			echo magenta( "Could not list the Docker {$command} resources." . PHP_EOL );
			exit( 1 );
		}

		// A slic stack's project is named after its hash; slic 2.x used `slic` and other projects are not slic's.
		return array_values( array_filter( array_map( static function ( $line ) {
			return explode( ' ', $line );
		}, $lines ), static function ( $row ) {
			return (bool) preg_match( '/^slic_[0-9a-f]{8}$/', $row[0] );
		} ) );
	};
	$containers = $list( 'ps -a', '{{.State}} {{.ID}}' );
	$networks   = $list( 'network ls', '{{.ID}}' );

	$running = [];
	foreach ( $containers as [ $project, $state ] ) {
		if ( ! in_array( $state, [ 'exited', 'created', 'dead' ], true ) ) {
			$running[ $project ] = true;
		}
	}
	$stopped = static function ( $row ) use ( $running ) {
		return ! isset( $running[ $row[0] ] );
	};
	$containers = array_filter( $containers, $stopped );
	$networks   = array_filter( $networks, $stopped );
	$projects   = array_unique( array_column( array_merge( $containers, $networks ), 0 ) );

	if ( empty( $projects ) ) {
		echo colorize( "No stopped stacks to prune." . PHP_EOL );
		return;
	}

	$status = 0;
	// Containers first: Docker does not remove a network a container still uses. Without -f, a container started since is kept.
	foreach ( [ 'rm' => array_column( $containers, 2 ), 'network rm' => array_column( $networks, 1 ) ] as $command => $ids ) {
		if ( ! empty( $ids ) ) {
			passthru( docker_command() . " {$command} " . implode( ' ', array_map( 'escapeshellarg', $ids ) ) . ' >/dev/null', $removed );
			$status = $status ?: $removed;
		}
	}

	if ( 0 !== $status ) {
		echo magenta( "Could not remove every container and network of the stopped stacks." . PHP_EOL );
		exit( 1 );
	}

	sort( $projects );
	echo colorize( "Pruned " . count( $projects ) . " stopped stack(s): <yellow>" . implode( ', ', $projects ) . "</yellow>" . PHP_EOL );
	echo colorize( "Their volumes and settings are kept: <light_cyan>slic start</light_cyan> recreates a stack. Running stacks are left as they are." . PHP_EOL );
}

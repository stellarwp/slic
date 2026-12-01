<?php
/**
 * Handles the `reset` command to reset slic to its initial state.
 *
 * @var bool $is_help Whether we're handling an `help` request on this command or not.
 * @var string $cli_name The current name of slic CLI binary.
 * @var \Closure $args The argument map closure, as produced by the `args` function.
 */

namespace StellarWP\Slic;

if ( $is_help ) {
	$help = <<< HELP
	SUMMARY:

		Resets the tool to its initial state configured by the env files.

		Additionally remove the default WP directory if <light_cyan>wp</light_cyan> is provided.

	USAGE:

		<yellow>{$cli_name} reset [wp]</yellow>

	EXAMPLES:

		<light_cyan>{$cli_name} reset</light_cyan>
		Resets {$cli_name} back to its initial state.

		<light_cyan>{$cli_name} reset wp</light_cyan>
		Resets {$cli_name} back to its initial state and removes the default WP directory.
	HELP;

	echo colorize( $help );
	return;
}

$targets = $args( '...' );

$wp_dir = root( '_wordpress' );
if ( in_array( 'wp', $targets, true ) && is_dir( $wp_dir ) ) {
	// The default WordPress directory is shared: removing it would pull it from under every other stack that mounts it.
	$current_stack_id = slic_current_stack();
	$wp_dir_stacks    = [];
	foreach ( array_keys( slic_stacks_list() ) as $other_stack_id ) {
		$other_state_file = slic_stacks_get_state_file( $other_stack_id );
		$other_wp_dir     = ( is_file( $other_state_file ) ? read_env_file( $other_state_file )['SLIC_WP_DIR'] ?? '' : '' ) ?: './_wordpress';
		if ( $other_stack_id !== $current_stack_id && in_array( $other_wp_dir, [ './_wordpress', $wp_dir ], true ) ) {
			$wp_dir_stacks[] = $other_stack_id;
		}
	}

	if ( $wp_dir_stacks ) {
		echo magenta( "The WordPress directory {$wp_dir} is used by other stacks; stop them with 'slic stack stop <stack>' first:" . PHP_EOL );
		echo '  ' . implode( PHP_EOL . '  ', $wp_dir_stacks ) . PHP_EOL;
		exit( 1 );
	}
}

// A stack that cannot be brought down on its recorded endpoint may still run there: deleting its settings, the record with
// them, or the files it mounts would leave those containers with no way back to them.
$stack_id = slic_current_stack();
$recorded = null !== $stack_id ? slic_stacks_recorded_docker_endpoint( $stack_id ) : [];
// The teardown, run quietly, refuses a Docker config directory slic uses only inside the stack: say so, not the endpoint advice.
$config = null !== $stack_id ? slic_stack_docker_config_kept_inside( $stack_id ) : '';
if ( 0 !== quietly_tear_down_stack() && $recorded ) {
	echo magenta( '' !== $config
		? "Nothing was reset: this stack was started with the Docker config directory {$config}, inside a stack's directories, and Docker runs the Compose plugin there: slic uses it only inside the stack. Run `slic reset` inside the stack, or with --stack." . PHP_EOL
		: 'Nothing was reset: this stack could not be brought down on the Docker endpoint it was started on (' . slic_stacks_describe_docker_endpoint( $recorded ) . '), so its containers and volumes may still be there. ' . slic_stacks_docker_endpoint_advice() . ' Then run `slic reset` again.' . PHP_EOL );
	exit( 1 );
}

$run_settings_file = root( '/.env.slic.run' );
echo "Removing {$run_settings_file} ... ";
echo ( ! file_exists( $run_settings_file ) || unlink( $run_settings_file ) ) ?
	light_cyan( 'done' )
	: magenta( 'fail, remove it manually' );
echo PHP_EOL;

if ( null !== $stack_id ) {
	$stack_state_file = slic_stacks_get_state_file( $stack_id );
	$stack            = slic_stacks_get( $stack_id );

	if ( slic_stacks_is_worktree( $stack_id ) && isset( $stack['base_stack_id'], $stack['worktree_target'], $stack['worktree_full_path'] ) ) {
		// A worktree's settings hold its base stack directories and target: put them back as `worktree add` wrote them.
		echo "Resetting {$stack_state_file} ... ";
		slic_stacks_write_worktree_state_file( $stack_id, $stack['base_stack_id'], $stack['worktree_target'], $stack['worktree_full_path'] );
		echo light_cyan( 'done' ) . PHP_EOL;
	} else {
		echo "Removing {$stack_state_file} ... ";
		echo ( ! file_exists( $stack_state_file ) || unlink( $stack_state_file ) ) ?
			light_cyan( 'done' )
			: magenta( 'fail, remove it manually' );
		echo PHP_EOL;

		// The worktree commands and `stack list` read the target from the registry.
		echo "Clearing the target of stack {$stack_id} ... ";
		echo slic_stacks_update( $stack_id, [ 'target' => null ] ) ?
			light_cyan( 'done' )
			: magenta( 'fail, run `slic here` in ' . $stack_id );
		echo PHP_EOL;
	}
}

$cache_dir = cache( '/', false );
echo "Removing cache directory $cache_dir ... ";
echo ( ! is_dir( $cache_dir ) || rrmdir( $cache_dir ) ) ?
	light_cyan( 'done' )
	: magenta( 'fail, remove it manually' );
echo PHP_EOL;

if ( in_array( 'wp', $targets, true ) && is_dir( $wp_dir ) ) {
	// The stack, which would lock the files it mounts, was torn down above.
	echo "Removing the WordPress directory $wp_dir ... ";
	echo ! is_dir( $wp_dir ) || rrmdir( $wp_dir ) ?
		light_cyan( 'done' )
		: magenta( 'fail, remove it manually' );
	echo PHP_EOL;
}

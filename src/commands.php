<?php

/**
 * Commands in function form.
 */

namespace StellarWP\Slic;

/**
 * The slic stop command.
 *
 * @param string|null $stack_id The stack to stop. If null, uses current stack.
 * @param bool        $unregister Whether to unregister the stack after stopping. Default true.
 * @param bool        $forget_endpoint Whether, when the stack cannot be brought down on the Docker endpoint it was
 *                                     started on, to forget that endpoint and bring it down on the current one.
 * @return int
 */
function command_stop( $stack_id = null, $unregister = true, $forget_endpoint = false ) : int {
	// Determine which stack to stop
	$saved_env = null;
	if ( null === $stack_id ) {
		// The stack whose settings slic loaded: a SLIC_STACK its target's files set must not name another one.
		$stack_id = slic_loaded_stack();
	} else {
		// slic loaded the settings of the stack it runs in: a named stack needs its own, such as its worktree mount.
		// Start from the environment slic started with, so no setting of the stack it runs in carries over.
		$saved_env = getenv();
		slic_restore_initial_environment();
		setup_slic_env( root(), true, $stack_id, true );
	}

	if ( null === $stack_id ) {
		// With no stack registered, `start` runs the unnamed project, as 2.x did: stop tears that one down, and has nothing to unregister.
		$unregister = false;
	}

	// Get stack state before stopping (for worktree cleanup message)
	require_once __DIR__ . '/stacks.php';
	$stack_state = null;
	if ( $unregister && slic_stacks_is_worktree( $stack_id ) ) {
		$stack_state = slic_stacks_get( $stack_id );
	}

	$status = teardown_stack( false, $stack_id );

	// Only an endpoint the stack could not be brought down on is forgotten: one that can be reached may hold its containers,
	// as one slic would not use from outside the stack because its Docker config directory is in a checkout.
	$forgettable = 0 !== $status && $forget_endpoint && null !== $stack_id && '' === slic_stack_docker_config_kept_inside( $stack_id );
	$forgotten   = $forgettable ? slic_stacks_recorded_docker_endpoint( $stack_id ) : [];
	if ( $forgotten ) {
		echo magenta( 'Forgetting the Docker endpoint this stack was started on (' . slic_stacks_describe_docker_endpoint( $forgotten ) . '), as --forget-endpoint asks: any containers and volumes left there stay. Stopping the stack on the current endpoint.' . PHP_EOL );
		slic_stacks_forget_docker_endpoint( $stack_id );
		$status = teardown_stack( false, $stack_id );
	}

	if ( $status === 0 ) {
		echo colorize( PHP_EOL . "✅ <green>All services have been stopped.</green>" . PHP_EOL );

		// Unregister the stack if requested
		// Note: State file cleanup is handled by slic_stacks_unregister()
		if ( $unregister ) {
			if ( slic_stacks_unregister( $stack_id ) ) {
				echo colorize( "Stack unregistered: <yellow>{$stack_id}</yellow>" . PHP_EOL );

				// If this was a worktree stack, inform user about cleanup
				if ( $stack_state && slic_stacks_is_worktree( $stack_id ) ) {
					$parsed = slic_stacks_parse_worktree_id( $stack_id );
					if ( $parsed ) {
						echo colorize( PHP_EOL . "<yellow>Note: The git worktree still exists on your filesystem.</yellow>" . PHP_EOL );
						echo colorize( "To remove the worktree and clean up, you can:" . PHP_EOL );

						// Use the branch from state if available, otherwise try to extract it
						$branch_hint = $stack_state['worktree_branch'] ?? null;
						if ( ! $branch_hint ) {
							$worktree_dir = $parsed['worktree_dir'];
							$target = $stack_state['worktree_target'] ?? basename( $parsed['base_path'] );

							$branch_hint = $worktree_dir;
							if ( strpos( $worktree_dir, $target . '-' ) === 0 ) {
								$branch_hint = substr( $worktree_dir, strlen( $target ) + 1 );
								$branch_hint = str_replace( '-', '/', $branch_hint );
							}
						}

						echo colorize( "  • <light_cyan>slic worktree remove " . escapeshellarg( $branch_hint ) . "</light_cyan>" . PHP_EOL );
						echo colorize( "  • <light_cyan>git worktree remove " . escapeshellarg( $stack_state['worktree_full_path'] ) . "</light_cyan>" . PHP_EOL );
					}
				}
			}
		}
	} else {
		echo colorize( PHP_EOL . "❌ <red>Some containers failed to stop.</red> Use <light_cyan>slic ps</light_cyan> to see what is still running." . PHP_EOL );
	}

	slic_cache_flush();

	// Put back the environment of the stack slic runs in: what runs next, as git in `worktree remove`, must not get the named stack's.
	if ( null !== $saved_env ) {
		foreach ( array_diff_key( getenv(), $saved_env ) as $key => $value ) {
			putenv( $key );
		}
		foreach ( $saved_env as $key => $value ) {
			putenv( "{$key}={$value}" );
		}
	}

	return $status;
}

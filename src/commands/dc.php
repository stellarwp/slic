<?php
/**
 * Runs a docker compose command in the stack.
 *
 * @var bool    $is_help  Whether we're handling an `help` request on this command or not.
 * @var Closure $args     The argument map closure, as produced by the `args` function.
 * @var string  $cli_name The current name of the `slic` CLI application.
 */

namespace StellarWP\Slic;

if ( $is_help ) {
	$help = <<< HELP
	SUMMARY:

		Runs a docker compose command in the stack.

	USAGE:

		<yellow>{$cli_name} dc [...<commands>]</yellow>

	EXAMPLES:

		<light_cyan>{$cli_name} dc ps</light_cyan>
		List the containers in the stack.
		
		<light_cyan>{$cli_name} dc up redis</light_cyan>
		Starts the Redis container.

	HELP;

	echo colorize( $help );

	return;
}

$dc_args  = $args( '...' );
// The stack whose settings, and Compose project, the command runs with.
$stack_id = slic_loaded_stack();
$is_down  = 'down' === docker_compose_subcommand( $dc_args );
// slic's own teardown brings a stack down on the endpoint it was started on; a `down` run here must not run on another.
if ( $stack_id && $is_down ) {
	slic_stacks_record_docker_endpoint( $stack_id, false );
}
$status = slic_realtime()( $dc_args );

// A `down` of the whole stack, with no service named, brought it down: it can be started on another endpoint.
if ( $stack_id && $is_down && 0 === $status ) {
	$names = [];
	for ( $i = array_search( 'down', $dc_args, true ) + 1, $count = count( $dc_args ); $i < $count; $i++ ) {
		if ( in_array( $dc_args[ $i ], [ '--rmi', '-t', '--timeout' ], true ) ) {
			$i++;
		} elseif ( 0 !== strpos( $dc_args[ $i ], '-' ) ) {
			$names[] = $dc_args[ $i ];
		}
	}
	if ( ! $names ) {
		slic_stacks_forget_docker_endpoint( $stack_id );
	}
}
exit( $status );

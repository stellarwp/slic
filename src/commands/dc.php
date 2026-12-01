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
$stack_id = slic_current_stack();
// slic's own teardown brings a stack down on the endpoint it was started on; a `down` run here must not run on another.
if ( $stack_id && 'down' === docker_compose_subcommand( $dc_args ) ) {
	slic_stacks_record_docker_endpoint( $stack_id, false );
}
exit( slic_realtime()( $dc_args ) );

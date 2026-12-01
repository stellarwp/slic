<?php

namespace StellarWP\Slic;

if ( $is_help ) {
	$help = <<< HELP
	SUMMARY:

		Stops containers in the stack.

	USAGE:

		<yellow>{$cli_name} {$subcommand} [--forget-endpoint]</yellow>

	OPTIONS:

		<light_cyan>--forget-endpoint</light_cyan>
		Forget the Docker endpoint the stack was started on, when it is gone for good, without
		bringing anything down there; the stack is then stopped on the current endpoint.
	HELP;

	echo colorize( $help );
	return;
}

// Keep the stack and its settings registered; `slic stack stop` is the command that unregisters a stack.
$status = command_stop( null, false, in_array( '--forget-endpoint', $args( '...' ), true ) );

exit( $status );

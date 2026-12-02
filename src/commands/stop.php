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
		When the stack cannot be brought down on the Docker endpoint it was started on, as when
		that endpoint is gone for good, forget it and stop the stack on the current endpoint.
	HELP;

	echo colorize( $help );
	return;
}

// Keep the stack and its settings registered; `slic stack stop` is the command that unregisters a stack.
$status = command_stop( null, false, in_array( '--forget-endpoint', $args( '...' ), true ) );

exit( $status );

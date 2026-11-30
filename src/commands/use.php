<?php

namespace StellarWP\Slic;

if ( $is_help ) {
	$help = <<< HELP
	SUMMARY:

		Sets the plugin to use in the tests.

	USAGE:

		<yellow>{$cli_name} {$subcommand} [<target>[/<subdir>]]</yellow>

		When called without a target argument, displays an interactive selection menu.

	EXAMPLES:

	<light_cyan>{$cli_name} {$subcommand}</light_cyan>
	Open interactive target selection menu.

	<light_cyan>{$cli_name} {$subcommand} the-events-calendar</light_cyan>
	Set the use target to the-events-calendar.

	<light_cyan>{$cli_name} {$subcommand} event-tickets/common</light_cyan>
	Set the use target to the common/ directory within event-tickets.
	HELP;

	echo colorize( $help );
	return;
}

$sub_args = args( [ 'target' ], $args( '...' ), 0 );
$target   = $sub_args( 'target', false );

require_once __DIR__ . '/../tui.php';

// If no target provided, show TUI; outside a terminal, fall back to the current directory below.
if ( $target === false && tui_is_tty() ) {
	// Get all valid targets
	$valid_targets = get_valid_targets( true ); // true = return as array

	if ( empty( $valid_targets ) ) {
		echo colorize( "<red>No valid targets found. Run 'slic here' first.</red>\n" );
		return 1;
	}

	// Get current target (don't require it - may not be set yet)
	$current_target = null;
	$using          = getenv( 'SLIC_CURRENT_PROJECT' );
	$using_subdir   = getenv( 'SLIC_CURRENT_PROJECT_SUBDIR' );
	if ( ! empty( $using ) ) {
		$current_target = $using . ( $using_subdir ? '/' . $using_subdir : '' );
	}

	// Show TUI
	$target = tui_select(
		$valid_targets,
		$current_target,
		'Select target (type to filter, ↑↓ to navigate, Enter to select, ESC to cancel):'
	);

	// If user cancelled, exit gracefully
	if ( $target === null ) {
		return 0;
	}
}

// A fresh install has no stack: set one up for the plugins directory slic is configured with, as slic 2.x needed no `here`.
if ( 0 === slic_stacks_count() ) {
	$stack_id = ( static function ( $cli_name ) {
		$is_help    = false;
		$subcommand = 'here';
		// Not `here reset`: it stops the current stack, and another slic may have registered one since the check.
		$args       = args( [ '...' ], [], 0 );
		$cwd = getcwd();
		// The directory set in .env.slic or .env.slic.local, where a relative one, as `./_plugins`, is in slic, not here.
		chdir( root() );
		$plugins_dir = getenv( 'SLIC_BASE_PLUGINS_DIR' ) ?: './_plugins';
		// slic creates its own default plugins directory, not one it is configured to use.
		if ( in_array( $plugins_dir, [ './_plugins', root( '_plugins' ) ], true ) ) {
			ensure_dir( $plugins_dir );
		}
		if ( ! is_dir( $plugins_dir ) ) {
			echo magenta( "The plugins directory {$plugins_dir}, set in SLIC_PLUGINS_DIR, does not exist." . PHP_EOL );
			exit( 1 );
		}
		chdir( $plugins_dir );
		// Its advice to run `slic use` is noise here; an error still prints, as PHP flushes the buffer on exit.
		ob_start();
		include __DIR__ . '/here.php';
		ob_end_clean();
		chdir( $cwd );

		return $stack_id ?? null;
	} )( $cli_name );
	echo light_cyan( "Created the stack: {$stack_id}" . PHP_EOL );
	// Pin it, as --stack does: since the check, another slic may have registered a stack the working directory resolves to.
	global $SLIC_STACK_OVERRIDE;
	$SLIC_STACK_OVERRIDE = $stack_id;
}

// Determine which stack to use
$stack_id = $stack_id ?? slic_current_stack_or_fail( "Cannot switch target without an active stack." );

// Check if current stack is a worktree - switching targets is not allowed
if ( slic_stacks_is_worktree( $stack_id ) ) {
	$parsed = slic_stacks_parse_worktree_id( $stack_id );

	if ( null === $parsed ) {
		echo magenta( "Cannot switch target: invalid worktree stack format." . PHP_EOL );
		exit( 1 );
	}

	$worktree_dir = $parsed['worktree_dir'];
	$stack_state = slic_stacks_get( $stack_id );

	if ( null === $stack_state ) {
		echo magenta( "Cannot switch target: worktree stack state not found." . PHP_EOL );
		exit( 1 );
	}

	$current_target = $stack_state['target'] ?? 'unknown';
	$base_stack_id = $stack_state['base_stack_id'] ?? null;
	$requested_target = $target ?: '(current directory)';

	echo magenta( "Cannot switch target in a worktree stack." . PHP_EOL );
	echo magenta( "Worktree stacks are tied to a specific target directory." . PHP_EOL );
	echo magenta( "Requested target: {$requested_target}" . PHP_EOL );
	echo magenta( "Current worktree: {$worktree_dir} (target: {$current_target})" . PHP_EOL );
	if ( null !== $base_stack_id ) {
		echo PHP_EOL;
		$use_target = $target ?: '<target>';
		echo colorize( "To switch targets, use the base stack: <light_cyan>cd " . escapeshellarg( $base_stack_id ) . " && slic use {$use_target}</light_cyan>" . PHP_EOL );
	}
	exit( 1 );
}

// Resolve the target (may auto-detect from current directory)
$target = (string) ensure_valid_target( $target );

if ( ! empty( $target ) ) {
	slic_switch_target( $target, $stack_id );
}

// Show which stack is being used
$stack = slic_stacks_get( $stack_id );
echo light_cyan( "Using {$target} in stack: {$stack_id}" . PHP_EOL );
if ( null !== $stack && isset( $stack['ports']['wp'] ) ) {
	echo colorize( "WordPress URL: <yellow>http://localhost:{$stack['ports']['wp']}</yellow>" . PHP_EOL );
}

project_apply_config( get_project_local_path( $target ) );

<?php
/**
 * Handles the `init` command to initialize a plugin to use slic.
 *
 * @var bool     $is_help Whether we're handling an `help` request on this command or not.
 * @var \Closure $args    The argument map closure, as produced by the `args` function.
 */

namespace StellarWP\Slic;

if ( $is_help ) {
	$help = <<< HELP
	SUMMARY:

		Initializes a plugin for use in {$cli_name}.

	USAGE:

		<yellow>{$cli_name} init <plugin> [<branch>]</yellow>

	EXAMPLES:

		<light_cyan>{$cli_name} init the-events-calendar</light_cyan>
		Initializes the-events-calendar plugin for use in {$cli_name}.

		<light_cyan>{$cli_name} init event-tickets release/B20.04</light_cyan>
		Initializes event-tickets plugin for use in {$cli_name} and switches to the release/B20.04 branch.
	HELP;

	echo colorize( $help );
	return;
}

$sub_args = args( [ 'plugin', 'branch' ], $args( '...' ), 0 );
$plugin   = $sub_args( 'plugin', false );
// The default branch might not be `master`.
$branch = $sub_args( 'branch' );

// If a plugin isn't passed as an argument, the target is the current plugin being used.
if ( empty( $plugin ) ) {
	$plugin = slic_target();

	if ( empty( $plugin ) ) {
		echo magenta( "No target to initialize: run `{$cli_name} init <plugin>`, or select one with `{$cli_name} use <target>`." . PHP_EOL );
		exit( 1 );
	}

	echo light_cyan( "Using {$plugin}" . PHP_EOL );
}

// Resolve the stack once, before cloning or writing anything. Only the build switches the stack's target: without it,
// init needs no stack. A fresh install that builds gets its first stack, as `use` does; otherwise the build uses the
// stack whose settings slic loaded, not one a SLIC_STACK in its target's files names.
if ( ! getenv( 'SLIC_BUILD_PROMPT' ) ) {
	$stack_id = slic_current_stack();
} elseif ( 0 === slic_stacks_count() ) {
	$stack_id = slic_create_first_stack( $cli_name );
} else {
	$stack_id = slic_loaded_stack() ?? slic_current_stack_or_fail( "Cannot initialize {$plugin} without an active stack." );
}

// A worktree stack's target is its worktree, which stays on the branch it was registered with.
if ( null !== $branch && $stack_id && slic_stacks_is_worktree( $stack_id ) ) {
	$stack = slic_stacks_get( $stack_id );

	if ( explode( '/', $plugin )[0] === ( $stack['worktree_target'] ?? null ) && $branch !== ( $stack['worktree_branch'] ?? null ) ) {
		echo magenta( "This worktree stack uses the {$stack['worktree_branch']} branch of {$stack['worktree_target']}: run `{$cli_name} init {$plugin}` without a branch, or add a worktree for {$branch}." . PHP_EOL );
		exit( 1 );
	}
}

clone_plugin( $plugin, $branch );

// Since the `init` command is also the one that will rebuild assets, we need to switch branch if required.
if ( null !== $branch ) {
	switch_plugin_branch( $branch, $plugin );
}

setup_plugin_tests( $plugin );

// No building happens without first prompting; therefore, CLI needs to explicitly run its commands separately.
if ( getenv( 'SLIC_BUILD_PROMPT' ) ) {
	$current_target = slic_target();

	if ( $current_target !== $plugin ) {
		slic_switch_target( $plugin, $stack_id );
	}

	$command_pool = maybe_build_install_command_pool( 'composer', $plugin, [ 'common' ] );
	$command_pool = array_merge( $command_pool, maybe_build_install_command_pool( 'npm', $plugin, [ 'common' ] ) );
	execute_command_pool( $command_pool );

	if ( $current_target !== $plugin ) {
		slic_switch_target( $current_target, $stack_id );
	}
}

echo light_cyan( "Finished initializing {$plugin}" . PHP_EOL );

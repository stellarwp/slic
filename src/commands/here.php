<?php
/**
 * Sets the directory target operations directory.
 * The directory could be a WordPress installation directory, the one containing the `wp-config.php` file,
 * a themes directory or a plugins directory.
 *
 * @var string $run_settings_file The absolute path to the file that should be used to load runtime settings.
 */

namespace StellarWP\Slic;

if ( $is_help ) {
	$help = <<< HELP
	SUMMARY:

		Sets the current plugins directory to be the one used by slic.

	USAGE:

		<yellow>{$cli_name} {$subcommand} [reset]</yellow>

	EXAMPLES:

		<light_cyan>{$cli_name} here</light_cyan>
		Sets the current directory to be used within the {$cli_name} stack for selecting targets.

		<light_cyan>{$cli_name} here reset</light_cyan>
		Stops the current stack and unregisters it, with its directory, target and settings.
	HELP;

	echo colorize( $help );
	return;
}

$sub_args    = args( [ 'reset' ], $args( '...' ), 0 );
$reset       = 'reset' === $sub_args( 'reset', false );

if ( ! $reset && null !== $sub_args( 'reset' ) ) {
	echo magenta( "Unknown argument '{$sub_args( 'reset' )}'; usage: {$cli_name} {$subcommand} [reset]" . PHP_EOL );
	exit( 1 );
}

$wp_dir         = SLIC_ROOT_DIR . '/_wordpress';
$plugins_dir    = SLIC_ROOT_DIR . '/_plugins';
$mu_plugins_dir = SLIC_ROOT_DIR . '/_wordpress/wp-content/mu-plugins';
$themes_dir     = SLIC_ROOT_DIR . '/_wordpress/wp-content/themes';

if ( empty( $reset ) ) {
	$here_dir = getcwd();
	if ( false === $here_dir ) {
		echo magenta( "Cannot get the current working directory with 'getcwd'; please make sure it's accessible." );
		exit( 1 );
	}
} else {
	// Each directory has its own stack: reset the selected one as `slic stack stop` does, which drops its target and settings.
	// The stack slic loaded, not one a SLIC_STACK in its target's settings names.
	$stack_id = slic_loaded_stack();
	if ( null !== $stack_id ) {
		if ( ! empty( slic_stacks_get_worktrees( $stack_id ) ) ) {
			echo magenta( "Stack {$stack_id} has worktree stacks; remove them with 'slic worktree remove <branch>' first." . PHP_EOL );
			exit( 1 );
		}

		exit( command_stop( $stack_id ) );
	}

	if ( slic_stacks_count() > 1 ) {
		slic_current_stack_or_fail();
	}

	// With no stack, point slic at its default directories; a fresh install has no default plugins directory until something creates it.
	$here_dir = ensure_dir( $plugins_dir );
}

// Normalize to absolute path
$here_dir = realpath( $here_dir );
if ( false === $here_dir ) {
	echo magenta( "Cannot resolve the directory path." );
	exit( 1 );
}

$has_wp_config = dir_has_wp_config( $here_dir );
$env_values    = [
	'SLIC_BUILD_SUBDIR'             => 1,
	'SLIC_MU_PLUGINS_DIR'           => $mu_plugins_dir,
	'SLIC_SITE_PLUGINS_DIR'         => '',
	'SLIC_SITE_THEMES_DIR'          => '',
	'SLIC_WP_CONTENT_CONTAINER_DIR' => '/var/www/html/wp-content',
];

if ( $has_wp_config ) {
	if ( file_exists( "{$here_dir}/wp-content" ) ) {
		$wp_content_dir = "{$here_dir}/wp-content";
	} elseif ( file_exists( "{$here_dir}/content" ) ) {
		$wp_content_dir = "{$here_dir}/content";
	} else {
		echo magenta( "Cannot locate the WordPress content directory." );
		exit( 1 );
	}

	$env_values['SLIC_HERE_DIR'] = $here_dir;

	$env_values['SLIC_BUILD_SUBDIR']             = 0;
	$env_values['SLIC_MU_PLUGINS_DIR']           = "{$wp_content_dir}/mu-plugins";
	$env_values['SLIC_PLUGINS_DIR']              = "{$wp_content_dir}/plugins";
	$env_values['SLIC_SITE_PLUGINS_DIR']         = "{$wp_content_dir}/plugins";
	$env_values['SLIC_SITE_THEMES_DIR']          = "{$wp_content_dir}/themes";
	$env_values['SLIC_THEMES_DIR']               = "{$wp_content_dir}/themes";
	$env_values['SLIC_WP_DIR']                   = $here_dir;
	$env_values['SLIC_WP_CONTENT_CONTAINER_DIR'] = '/var/www/html/' . basename( $wp_content_dir );
} else {
	$env_values['SLIC_HERE_DIR']     = $here_dir;
	$env_values['SLIC_WP_DIR']       = $wp_dir;

	// Auto-detect a themes directory: the current directory is named `themes`. This covers both standard WordPress
	// (`wp-content/themes` beside `wp-content/plugins`) and Bedrock-style (`content/themes` beside `content/plugins`)
	// layouts.
	// In that case point SLIC_THEMES_DIR at the current directory so SLIC_HERE_DIR === SLIC_THEMES_DIR
	// and get_project_type() resolves theme targets correctly, while SLIC_PLUGINS_DIR points at the sibling plugins
	// directory so dependencies still install into wp-content/plugins.
	$sibling_plugins_dir = dirname( $here_dir ) . '/plugins';
	if ( basename( $here_dir ) === 'themes' ) {
		$env_values['SLIC_PLUGINS_DIR'] = $sibling_plugins_dir;
		$env_values['SLIC_THEMES_DIR']  = $here_dir;
	} else {
		$env_values['SLIC_PLUGINS_DIR'] = $here_dir;
		$env_values['SLIC_THEMES_DIR']  = $themes_dir;
	}
}

foreach ( slic_target_mount_base_keys() as $key => $base_key ) {
	if ( array_key_exists( $key, $env_values ) ) {
		$env_values[ $base_key ] = $env_values[ $key ];
	}
}

// When changing the here target, clear the currently selected project.
$env_values['SLIC_CURRENT_PROJECT']                = '';
$env_values['SLIC_CURRENT_PROJECT_CONTAINER_PATH'] = '';
$env_values['SLIC_CURRENT_PROJECT_RELATIVE_PATH']  = '';
$env_values['SLIC_CURRENT_PROJECT_SUBDIR']         = '';

// Load stacks.php functions
require_once __DIR__ . '/../stacks.php';

// A worktree is a stack of its base stack, registered by `slic worktree add` or when slic detects it.
$worktree_stack_id = slic_stacks_resolve_from_path( $here_dir );
if ( null !== $worktree_stack_id && slic_stacks_is_worktree( $worktree_stack_id ) ) {
	echo colorize( PHP_EOL . "<light_cyan>This directory is the worktree stack <yellow>{$worktree_stack_id}</yellow>.</light_cyan>" . PHP_EOL );
	return;
}

// A worktree of a registered target is a worktree stack or nothing: registration was declined, or there was no terminal to ask in.
$detected_worktree = slic_stacks_detect_worktree( $here_dir );
if ( null !== $detected_worktree ) {
	echo magenta( "This directory is an unregistered git worktree of {$detected_worktree['target']}; slic did not create a stack for it." . PHP_EOL );
	$branch = escapeshellarg( $detected_worktree['branch'] );
	// A detached worktree has no branch to register it with.
	if ( 'HEAD' === $detected_worktree['branch'] ) {
		echo "Its HEAD is detached: check out a named branch in it first, with 'git switch <branch>'. Then," . PHP_EOL;
		$branch = '<branch>';
	}
	echo "To register it as a worktree stack, run 'slic here' here in a terminal and answer yes, or run this from the base stack:" . PHP_EOL;
	echo "  cd " . escapeshellarg( $detected_worktree['base_stack_id'] ) . " && slic worktree add {$branch}" . PHP_EOL;
	exit( 1 );
}

// The directory `slic here` ran in identifies the stack; the plugins and themes directories are only mounted.
$stack_id = $here_dir;

// Check if stack already exists
$existing_stack = slic_stacks_get( $stack_id );

if ( null !== $existing_stack ) {
	// Stack exists, update its state
	echo colorize( PHP_EOL . "<light_cyan>Stack already exists for this directory, updating configuration...</light_cyan>" . PHP_EOL );

	// Note: XDebug configuration is allocated atomically during initial registration.
	// For older stacks that may not have XDebug config, it will be allocated on next register call.

	// Get the stack-specific state file
	$stack_run_file = slic_stacks_get_state_file( $stack_id );

	// Update the state file, and clear the target the worktree commands read from the registry.
	write_env_file( $stack_run_file, $env_values, true );
	if ( ! slic_stacks_update( $stack_id, [ 'target' => null ] ) ) {
		echo magenta( "Could not clear the target of stack {$stack_id} in the stack registry; run 'slic here' again." . PHP_EOL );
		exit( 1 );
	}

	// Reload environment
	setup_slic_env( root(), true, $stack_id );

	echo colorize( PHP_EOL . "<light_cyan>Stack configuration updated.</light_cyan>" . PHP_EOL );
	echo colorize( "Stack ID: <yellow>{$stack_id}</yellow>" . PHP_EOL );

	// Ensure ports are up-to-date from Docker if containers are running
	if ( slic_stacks_ensure_ports( $stack_id ) ) {
		$updated_stack = slic_stacks_get( $stack_id );
		if ( isset( $updated_stack['ports']['wp'] ) ) {
			echo colorize( "WordPress URL: <yellow>http://localhost:{$updated_stack['ports']['wp']}</yellow>" . PHP_EOL );
		}
		if ( isset( $updated_stack['ports']['mysql'] ) ) {
			echo colorize( "MySQL Port: <yellow>{$updated_stack['ports']['mysql']}</yellow>" . PHP_EOL );
		}
		if ( isset( $updated_stack['ports']['redis'] ) ) {
			echo colorize( "Redis Port: <yellow>{$updated_stack['ports']['redis']}</yellow>" . PHP_EOL );
		}
	} else {
		echo colorize( "<yellow>Ports will be available after containers start.</yellow>" . PHP_EOL );
	}
	echo PHP_EOL;
} else {
	// New stack, register without ports (Docker will auto-assign when containers start)
	echo colorize( PHP_EOL . "<light_cyan>Creating new stack...</light_cyan>" . PHP_EOL );

	// Create stack state without ports - they'll be read from Docker after container start
	// XDebug configuration will be allocated atomically inside slic_stacks_register()
	$stack_state = [
		'stack_id'     => $stack_id,
		'project_name' => slic_stacks_get_project_name( $stack_id ),
		'state_file'   => basename( slic_stacks_get_state_file( $stack_id ) ),
		'ports'        => null,
		'created_at'   => date( 'c' ),
		'status'       => 'created',
	];

	// Write the state file before registering, so the registry never points at a missing state file.
	$stack_run_file = slic_stacks_get_state_file( $stack_id );
	write_env_file( $stack_run_file, $env_values, true );

	// Register the stack
	if ( ! slic_stacks_register( $stack_id, $stack_state ) ) {
		unlink( $stack_run_file );
		echo magenta( "Failed to register stack." );
		exit( 1 );
	}

	// Reload environment
	setup_slic_env( root(), true, $stack_id );

	echo colorize( PHP_EOL . "<light_cyan>Stack created successfully!</light_cyan>" . PHP_EOL );
	echo colorize( "Stack ID: <yellow>{$stack_id}</yellow>" . PHP_EOL . PHP_EOL );
	echo colorize( "<yellow>Note:</yellow> Port assignments will be available after containers start." . PHP_EOL );
	echo colorize( "Run <light_cyan>slic using</light_cyan> or <light_cyan>slic stack info</light_cyan> to see port assignments after starting." . PHP_EOL . PHP_EOL );
	echo colorize( "To start using this stack, run: <light_cyan>slic use <plugin></light_cyan>" . PHP_EOL );
}

echo colorize( PHP_EOL . "If this is the first time setting this plugin path, be sure to <light_cyan>slic init <plugin></light_cyan>." );

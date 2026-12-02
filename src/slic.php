<?php
/**
 * slic cli functions.
 */

namespace StellarWP\Slic;

use function StellarWP\Slic\Env\backup_env_var;
use function StellarWP\Slic\Env\env_var_backup;

require_once __DIR__ . '/xdebug.php';

/**
 * Get the CLI header.
 *
 * @param string      $cli_name CLI command name.
 * @param boolean     $full     Should the full heading be returned?
 * @param string|null $extra    Extra message to add to the header.
 *
 * @return string
 */
function cli_header( $cli_name, $full = false, $extra = null ) {
	$compact = ! $full || no_color();

	$header_parts = [
		light_cyan( $cli_name ) . ' version ' . light_cyan( CLI_VERSION ),
		$compact ? ' - ' : PHP_EOL,
		'StellarWP local testing and development tool',
		PHP_EOL,
	];

	if ( $compact ) {
		return implode( '', $header_parts ) . PHP_EOL;
	}

	$header_parts[0] = '                     ' . $header_parts[0];
	$header_parts[2] = '        ' . $header_parts[2];

	$message_start = <<< MESSAGE
	******************************************************************

	                                                 _.oo.
	                         <light_cyan>_.u[[/;:,.</light_cyan>         .odMMMMMM'
	                      <light_cyan>.o888UU[[[/;:-.</light_cyan>  .o@P^    MMM^
	                     <light_cyan>oN88888UU[[[/;::-.</light_cyan>        dP^
	                    <light_cyan>dNMMNN888UU[[[/;:--.</light_cyan>   .o@P^
	                   <light_cyan>,MMMMMMN888UU[[/;::-.</light_cyan> o@^
	                   <light_cyan>NNMMMNN888UU[[[/~.</light_cyan>o@P^
	                   <light_cyan>888888888UU[[[</light_cyan>/o@^<light_cyan>-..</light_cyan>
	                  o<light_cyan>I8888UU[[[</light_cyan>/o@P^<light_cyan>:--..</light_cyan>
	               .@^  <light_cyan>YUU[[[</light_cyan>/o@^<light_cyan>;::---..</light_cyan>
	             oMP     <light_cyan>^</light_cyan>/o@P^<light_cyan>;:::---..</light_cyan>
	          .dMMM    .o@^ ^<light_cyan>;::---...</light_cyan>
	         dMMMMMMM@^`       <light_cyan>`^^^^</light_cyan>
	        YMMMUP^
	         ^^

	MESSAGE;

	if ( $extra ) {
		$message_start = str_replace( 'light_cyan', 'red', $message_start );
	}

	$message_start .= implode( '', $header_parts );

	if ( $extra ) {
		$message_start .= PHP_EOL . $extra . PHP_EOL;
	}

	$message_end = <<< MESSAGE

	******************************************************************
	MESSAGE;

	return colorize( $message_start . $message_end . PHP_EOL . PHP_EOL );
}

/**
 * Returns whether or not the slic here command was done at the site level or not.
 *
 * @return bool
 */
function slic_here_is_site() {
	$here_dir = getenv( 'SLIC_HERE_DIR' );

	if ( empty( $here_dir ) ) {
		return false;
	}

	$here_dir    = realpath( $here_dir );
	$plugins_dir = realpath( getenv( 'SLIC_SITE_PLUGINS_DIR' ) ?: getenv( 'SLIC_PLUGINS_DIR' ) );
	$themes_dir  = realpath( getenv( 'SLIC_SITE_THEMES_DIR' ) ?: getenv( 'SLIC_THEMES_DIR' ) );

	return $here_dir && $here_dir !== $plugins_dir && $here_dir !== $themes_dir;
}

/**
 * Returns whether the complete site root is mounted as WordPress.
 *
 * @return bool
 */
function slic_uses_site_root() {
	return slic_here_is_site()
	       && realpath( getenv( 'SLIC_HERE_DIR' ) ) === realpath( getenv( 'SLIC_WP_DIR' ) );
}

/**
 * Get the current directory name without any slashes or path.
 *
 * @return string Name of the current working directory. Empty string if not a readable directory or other error.
 */
function get_cwd_dir_name() {
	$cwd = getcwd();

	if (
		is_string( $cwd )
		&& is_dir( $cwd )
	) {
		return basename( $cwd );
	}

	return '';
}

/**
 * Returns true when slic here was run from a themes directory (SLIC_HERE_DIR matches SLIC_THEMES_DIR).
 * In this mode themes are valid targets even though slic_here_is_site() is false.
 *
 * @return bool
 */
function slic_here_is_themes() {
	$here_dir   = realpath( getenv( 'SLIC_HERE_DIR' ) );
	$themes_dir = realpath( getenv( 'SLIC_THEMES_DIR' ) );

	return $here_dir && $themes_dir && $here_dir === $themes_dir;
}

/**
 * Gets all valid targets.
 *
 * Valid targets are:
 *   - Anything in the plugins directory.
 *   - If slic here was done at the site level, "site" is also a valid target and themes are included.
 *   - If slic here was done at the themes directory level, themes are also valid targets.
 *
 * @param bool $as_array Whether to output as an array. If falsy, will output as a formatted string, including
 *                       headings, line breaks, and indentation.
 *
 * @return array|string
 */
function get_valid_targets( $as_array = true ) {
	$targets_str = '';

	$plugins = array_keys( dev_plugins() );
	sort( $plugins, SORT_NATURAL );

	$themes = array_keys( dev_themes() );
	sort( $themes, SORT_NATURAL );

	$include_themes = slic_here_is_site() || slic_here_is_themes();

	$targets = $plugins;

	if ( slic_here_is_site() ) {
		$targets     = array_merge( [ 'site' ], $plugins, $themes );
		$targets_str .= PHP_EOL . '  Site:' . PHP_EOL;
		$targets_str .= '    - site';
	} elseif ( slic_here_is_themes() ) {
		$targets = array_merge( $themes, $plugins );
	}

	$targets_str .= PHP_EOL . "  Plugins:" . PHP_EOL;
	$targets_str .= implode(
		PHP_EOL,
		array_map(
			static function ( $target ) {
				return "    - {$target}";
			},
			$plugins
		)
	);

	if ( $include_themes && $themes ) {
		$targets_str .= PHP_EOL . "  Themes:" . PHP_EOL;
		$targets_str .= implode(
			PHP_EOL,
			array_map(
				static function ( $target ) {
					return "    - {$target}";
				},
				$themes
			)
		);
	}

	if ( empty( $as_array ) ) {
		return $targets_str;
	}

	return $targets;
}

/**
 * Checks a specified target is supported as a target.
 *
 * Valid targets are:
 *   - Anything in the plugins directory.
 *   - If slic here was done on the site level, "site" is also a valid target.
 *
 * @param string $target The target to check in the valid list of targets.
 * @param bool   $exit   Whether to exit if the target is invalid, or to return `false`.
 *
 * @return string|false $target The validated target or `false` to indicate the target is not valid if the `$exit`
 *                              parameter is set to `false`.
 */
function ensure_valid_target( $target, $exit = true ) {
	$targets = get_valid_targets();

	$targets_str = get_valid_targets( false );

	if ( empty( $target ) ) {
		$target = get_cwd_dir_name();

		if ( ! in_array( $target, $targets, true ) ) {
			echo magenta( "Detecting the current directory of '{$target}' as the target was not valid." . PHP_EOL . "Available targets are: " . PHP_EOL . "{$targets_str}" . PHP_EOL );
			if ( $exit ) {
				exit( 1 );
			}

			return false;
		}
	}

	if ( ! in_array( $target, $targets, true ) ) {
		echo magenta( "'{$target}' is not a valid target; available targets are:" . PHP_EOL . "{$targets_str}" . PHP_EOL );
		if ( $exit ) {
			exit( 1 );
		}

		return false;
	}

	return $target;
}

/**
 * Get the container relative path to the provided target.
 *
 * @param string $target Target with which to build the relative path from.
 *
 * @return string
 */
function get_target_relative_path( $target ) {
	if ( 'site' === $target ) {
		return '';
	}

	$plugin_dir = slic_plugins_dir();
	$theme_dir  = slic_themes_dir();

	if ( file_exists( "{$plugin_dir}/{$target}" ) ) {
		$parent_path = $plugin_dir;
	} elseif ( file_exists( "{$theme_dir}/{$target}" ) ) {
		$parent_path = $theme_dir;
	} else {
		echo magenta( "Unable to locate a path to the desired target ({$target}). Searched in: " . PHP_EOL . "- {$plugin_dir}" . PHP_EOL . "- {$theme_dir}" );
		exit( 1 );
	}

	$parent_path = str_replace( getenv( 'SLIC_HERE_DIR' ) . '/', '', $parent_path );

	return "{$parent_path}/{$target}";
}

/**
 * Returns whether a command line tears a stack down: `stop`, `down`, `reset`, `stack stop` or `here reset`.
 *
 * @param array<string> $argv The command line, the script name first.
 *
 * @return bool Whether the command tears a stack down.
 */
function slic_is_teardown_command( array $argv ) {
	return in_array( $argv[1] ?? '', [ 'stop', 'down', 'reset' ], true )
		|| in_array( array_slice( $argv, 1, 2 ), [ [ 'stack', 'stop' ], [ 'here', 'reset' ] ], true );
}

/**
 * Whether slic uses a stack from outside it: one neither chosen with --stack or SLIC_STACK nor the one the working directory is in.
 *
 * @param string $stack_id The stack identifier.
 *
 * @return bool Whether the stack is used from outside it.
 */
function slic_stack_is_used_from_outside( $stack_id ) {
	global $SLIC_STACK_OVERRIDE;
	// The SLIC_STACK slic started with: a target's files must not make their own stack an explicit choice.
	$explicit_stack = ! empty( $SLIC_STACK_OVERRIDE ) ? $SLIC_STACK_OVERRIDE : ( slic_initial_environment()['SLIC_STACK'] ?? '' );

	return ( $explicit_stack ? slic_stacks_resolve_from_path( $explicit_stack ) : slic_stacks_resolve_from_cwd() ) !== $stack_id;
}

/**
 * Sets up the environment from the cli tool.
 *
 * @param string      $root_dir The cli tool root directory.
 * @param bool        $reset    Whether to force a reset of the env vars or not, if already set up.
 * @param string|null $stack_id The stack to load environment for. If null, uses current stack or legacy file.
 * @param bool        $teardown Whether the stack is set up to be torn down: its directories need not exist, and are not created.
 */
function setup_slic_env( $root_dir, $reset = false, $stack_id = null, $teardown = false ) {
	static $set;

	if ( ! $reset && $set === true ) {
		return;
	}

	$set = true;

	// Record the environment slic started with before any env file loads into it.
	slic_initial_environment();

	// Keep the shell's XDP before any env file can overwrite it: $_SERVER lacks it when variables_order has no S.
	if ( null === env_var_backup( 'XDP' ) ) {
		backup_env_var( 'XDP' );
	}

	// Attempt legacy migration on first run; completions and `completion show` define SLIC_NO_MIGRATION, as they must not stop 2.x containers or print.
	if ( ! $reset && ! defined( 'SLIC_NO_MIGRATION' ) && is_file( __DIR__ . '/stacks.php' ) ) {
		require_once __DIR__ . '/stacks.php';
		slic_stacks_migrate_legacy();
	}

	// Let's declare we're performing slics.
	putenv( 'STELLAR_SLIC=1' );
	// Backwards compat
	putenv( 'TRIBE_TRIC=1' );

	putenv( 'SLIC_VERSION=' . CLI_VERSION );

	setup_architecture_env();

	backup_env_var( 'COMPOSER_CACHE_DIR' );

	// Back up a SLIC_PHP_VERSION set on the command line; on a reset, it holds the previously loaded stack's version.
	if ( ! $reset && getenv( 'SLIC_PHP_VERSION' ) ) {
		backup_env_var( 'SLIC_PHP_VERSION' );
	}

	// Load the distribution version configuration file, the version-controlled one.
	load_env_file( $root_dir . '/.env.slic' );

	// Load the local overrides, this file is not version controlled.
	if ( file_exists( $root_dir . '/.env.slic.local' ) ) {
		load_env_file( $root_dir . '/.env.slic.local' );
	}

	$configured_mounts = [];
	foreach ( slic_target_mount_base_keys() as $key => $base_key ) {
		$configured_mounts[ $key ] = getenv( $key );
	}
	$configured_mounts['COMPOSER_CACHE_DIR'] = $configured_mounts['COMPOSER_CACHE_DIR'] ?: cache( '/composer' );

	// Start by loading the run file for all stacks, if any.
	$run_file = $root_dir . '/.env.slic.run';
	$staged_php_version = null;

	if ( is_file( $run_file ) ) {
		load_env_file( $run_file );
	}

	// Load the current session configuration file.
	// If a stack_id is provided, load that stack's state file.
	// Otherwise, try to determine the current stack or fall back to .env.slic.run.
	if ( ! function_exists( 'slic_current_stack' ) ) {
		require_once __DIR__ . '/stacks.php';
	}

	if ( ! $stack_id ) {
		$stack_id = slic_current_stack();
	}
	// The only registered stack is used from anywhere, and another stack is torn down from it: from outside a stack, only the settings slic reads apply from its target's file.
	$outside_stack = $stack_id && slic_stack_is_used_from_outside( $stack_id );

	if ( $stack_id ) {
		/*
		 * Set stack-specific configuration.
		 * This needs to happen after loading the run file but before loading target overrides
		 * so that .env.slic.local in the target can still override if needed
		 */
		$stack_run_file = get_stack_env_file( $stack_id );
		// A registered stack whose state file is missing falls back to the global configuration instead of exiting.
		if ( is_file( $stack_run_file ) ) {
			load_env_file( $stack_run_file );
		}
	}

	// Read the staged PHP version before a project's .env.slic.local can overwrite it.
	// The run settings are the global run file's, with the stack's own state file over them, as they were loaded.
	$run_env = is_file( $run_file ) ? read_env_file( $run_file ) : [];
	if ( isset( $stack_run_file ) && is_file( $stack_run_file ) ) {
		$stack_env = read_env_file( $stack_run_file );
		// A mount the stack sets wins over the global run file's base value for it, as a 3.0.0 pre-release left there.
		foreach ( slic_target_mount_base_keys() as $key => $base_key ) {
			if ( isset( $stack_env[ $key ] ) || isset( $stack_env[ $base_key ] ) ) {
				unset( $run_env[ $key ], $run_env[ $base_key ] );
			}
		}
		$run_env = array_merge( $run_env, $stack_env );
	}

	if ( ( $run_env['SLIC_PHP_VERSION_STAGED'] ?? '' ) === '1' && isset( $run_env['SLIC_PHP_VERSION'] ) ) {
		$staged_php_version = $run_env['SLIC_PHP_VERSION'];
	}

	slic_restore_target_mounts( $run_env, $configured_mounts );

	/*
	 * Special handling of the `use` command.
	 *
	 * This has to be detected early to allow for override files in the `use` target to apply.
	 * If the user called `slic use some-plugin`, then this will set the `SLIC_CURRENT_PROJECT` env
	 * var to `some-plugin`. This will, in turn, affect all the functions that use the information of the
	 * project path like the `get_project_local_path()` one in the context of the handling of the `use` command.
	 */
	global $argc, $argv;
	$use_target = null;
	if ( $argc >= 3 && $argv[1] === 'use' && ! empty( $argv[2] ) ) {
		$target     = (string) ensure_valid_target( $argv[2] );
		$use_target = $target;
		putenv( "SLIC_CURRENT_PROJECT={$target}" );
	}

	// Resolving a target that moved or went away exits: teardown goes on without it.
	$skip_target = $teardown && getenv( 'SLIC_CURRENT_PROJECT' ) && ! slic_target_is_resolvable( getenv( 'SLIC_CURRENT_PROJECT' ) );

	if ( slic_here_is_site() && getenv( 'SLIC_CURRENT_PROJECT' ) && ! $skip_target ) {
		slic_site_target_environment( getenv( 'SLIC_CURRENT_PROJECT' ) );
	}

	$target_path = $skip_target ? '' : get_project_local_path( null, $stack_id );
	// A worktree's own settings, such as the Docker endpoint it runs on, still apply when its target is gone: those of
	// the subdirectory it uses, as get_project_local_path() resolves it.
	if ( $skip_target && $stack_id && slic_stacks_is_worktree( $stack_id ) && is_dir( slic_stacks_get( $stack_id )['worktree_full_path'] ?? '' ) ) {
		$subdir      = (string) getenv( 'SLIC_CURRENT_PROJECT_SUBDIR' );
		$target_path = slic_stacks_get( $stack_id )['worktree_full_path'] . ( '' !== $subdir ? "/{$subdir}" : '' );
	}
	if ( ! empty( $target_path ) ) {
		// Load the local overrides from the target.
		if ( file_exists( $target_path . '/.env.slic.local' ) ) {
			// From outside, the stack keeps the host directories its state file recorded, not slic's defaults: those
			// recorded for the saved target only, as `use` can be switching to another one.
			$recorded = $outside_stack && is_file( $stack_run_file ) ? read_env_file( $stack_run_file ) : [];
			$subdir   = $recorded['SLIC_CURRENT_PROJECT_SUBDIR'] ?? '';
			if ( null !== $use_target && $use_target !== ( $recorded['SLIC_CURRENT_PROJECT'] ?? '' ) . ( '' !== $subdir ? "/{$subdir}" : '' ) ) {
				$recorded = [];
			}
			slic_load_target_env_file( $target_path . '/.env.slic.local', $outside_stack, array_intersect_key( $recorded, array_flip( slic_target_mount_keys() ) ) );
		}
	}

	// Load the stack's XDebug configuration after the target's overrides: an XDP set there is the user's, like one in the shell.
	xdebug_setup_env_vars( $stack_id, $target_path ?: '' );

	// SLIC_PHP_VERSION was passed via the command line.
	$target_version = env_var_backup( 'SLIC_PHP_VERSION' );

	if ( $target_version ) {
		putenv( "SLIC_PHP_VERSION=$target_version" );
		putenv( "SLIC_PHP_CLI_VERSION=$target_version" );
	} elseif ( $staged_php_version !== null ) {
		// A PHP version was staged; restore it since the project's .env.slic.local may have overwritten it.
		putenv( "SLIC_PHP_VERSION=$staged_php_version" );
	}

	// All the possible env files have been loaded, time to set the db image depending on the PHP version.
	setup_db_env();

	// Set up XDebug host for Linux
	xdebug_setup_linux_host();

	$default_wp_dir = root( '/_wordpress' );
	$wp_dir         = getenv( 'SLIC_WP_DIR' );

	if ( $wp_dir === './_wordpress' || $wp_dir === $default_wp_dir ) {
		// Default WordPress directory, inside slic.
		$wp_dir = ensure_dir( $default_wp_dir );
		ensure_dir( $wp_dir . '/wp-content' );
	} else if ( ! is_dir( $wp_dir ) && ! $teardown ) {
		// Custom WordPress directory, it falls on the user to have it set up correctly.
		echo magenta( "WordPress directory $wp_dir does not exist; is it initialized?" );
		exit( 1 );
	}

	$wp_themes_dir = $wp_dir . '/wp-content/themes';

	putenv( 'SLIC_WP_DIR=' . $wp_dir );
	// A stack torn down after its directories moved or went away must not recreate them; with no stack selected while
	// stacks exist, the relative defaults would be created in the working directory. A fresh install still creates them.
	$keep_dirs   = $teardown || ( ! $stack_id && slic_stacks_count() > 0 );
	$plugins_dir = getenv( 'SLIC_PLUGINS_DIR' ) ?: root( '_plugins' );
	$themes_dir  = getenv( 'SLIC_THEMES_DIR' ) ?: $wp_themes_dir;
	putenv( 'SLIC_PLUGINS_DIR=' . ( $keep_dirs ? $plugins_dir : ensure_dir( $plugins_dir ) ) );
	putenv( 'SLIC_THEMES_DIR=' . ( $keep_dirs ? $themes_dir : ensure_dir( $themes_dir ) ) );
	putenv( 'SLIC_CACHE=' . cache() );

	if ( getenv( 'SLIC_CURRENT_PROJECT' ) && ! $skip_target ) {
		putenv( 'SLIC_CURRENT_PROJECT_CONTAINER_PATH=' . get_project_container_path() );
	}

	if ( empty( getenv( 'COMPOSER_CACHE_DIR' ) ) ) {
		ensure_dir( root( '.cache' ) );
		putenv( 'COMPOSER_CACHE_DIR=' . cache( '/composer' ) );
	}

	// Docker calls default to the stack loaded here: should another slic unregister it, the working directory, or the
	// only stack left, would resolve to another stack.
	global $SLIC_LOADED_STACK;
	$SLIC_LOADED_STACK = $stack_id ?: null;

	// WORKTREE SUPPORT: Set worktree-specific environment variables
	// These variables are used by slic-stack.worktree.yml to mount the worktree directory
	// into the correct container path, shadowing the base stack's version.
	if ( $stack_id && slic_stacks_is_worktree( $stack_id ) ) {
		$parsed = slic_stacks_parse_worktree_id( $stack_id );

		if ( null !== $parsed ) {
			// The worktree sits beside its target, in the plugins or themes directory, not in the base stack directory.
			$stack              = slic_stacks_get( $stack_id );
			$worktree_full_path = $stack['worktree_full_path'] ?? '';

			// Set the full path to the worktree directory
			putenv( "SLIC_WORKTREE_FULL_PATH={$worktree_full_path}" );
			$_ENV['SLIC_WORKTREE_FULL_PATH'] = $worktree_full_path;

			// Determine container path based on target type (plugin or theme)
			if ( null !== $stack && isset( $stack['target'] ) ) {
				$target = $stack['target'];

				// Check if target is a plugin or theme
				// Plugins are in SLIC_PLUGINS_DIR, themes are in SLIC_THEMES_DIR
                $plugins_dir = getenv( 'SLIC_PLUGINS_DIR' );
				$themes_dir  = getenv( 'SLIC_THEMES_DIR' );

				$container_path = null;

				// Check if target exists in plugins directory
				if ( ! empty( $plugins_dir ) && is_dir( "{$plugins_dir}/{$target}" ) ) {
					$container_path = "plugins/{$target}";
				} elseif ( ! empty( $themes_dir ) && is_dir( "{$themes_dir}/{$target}" ) ) {
					$container_path = "themes/{$target}";
				}

				// Without the path the worktree would be mounted over all of wp-content: only teardown, which leaves the mount out, may go on.
				if ( null === $container_path ) {
					putenv( 'SLIC_WORKTREE_CONTAINER_PATH=' );
					unset( $_ENV['SLIC_WORKTREE_CONTAINER_PATH'] );

					if ( ! $teardown ) {
						echo magenta( "Could not determine the container path for worktree target '{$target}': it is in neither the plugins nor the themes directory." . PHP_EOL );
						echo "To stop and unregister the worktree stack, run: slic stack stop " . escapeshellarg( $stack_id ) . PHP_EOL;
						exit( 1 );
					}
				}

				// Set container path if determined
				if ( null !== $container_path ) {
					putenv( "SLIC_WORKTREE_CONTAINER_PATH={$container_path}" );
					$_ENV['SLIC_WORKTREE_CONTAINER_PATH'] = $container_path;
				}
			}

			// Set flag to indicate this is a worktree context
			putenv( "SLIC_IS_WORKTREE=1" );
			$_ENV['SLIC_IS_WORKTREE'] = '1';
		}
	} else {
		// Not a worktree stack - clear any stale worktree variables
		putenv( 'SLIC_IS_WORKTREE=' );
		putenv( 'SLIC_WORKTREE_FULL_PATH=' );
		putenv( 'SLIC_WORKTREE_CONTAINER_PATH=' );

		unset( $_ENV['SLIC_IS_WORKTREE'] );
		unset( $_ENV['SLIC_WORKTREE_FULL_PATH'] );
		unset( $_ENV['SLIC_WORKTREE_CONTAINER_PATH'] );
	}

	// Most commands are nested shells that should not run with a time limit.
	remove_time_limit();
}

/**
 * Sets the PHP version for the current environment.
 *
 * @param string $version         The PHP version to set.
 * @param bool   $require_confirm Whether to require confirmation before restarting the stack.
 * @param bool   $skip_rebuild    Whether to skip rebuilding the stack.
 */
function slic_set_php_version( $version, $require_confirm = false, $skip_rebuild = false ) {
	$message        = "<yellow>✓</yellow> PHP version set: <yellow>$version</yellow>";
	$staged_message = "<yellow>✓</yellow> PHP version staged for one time use: <yellow>$version</yellow>. " .
	                  "The next <light_green>slic use <project></light_green> will use this version";

	$data = [
		'SLIC_PHP_VERSION' => $version,
	];

	// Store a temporary staged variable for the next `slic use` command.
	if ( $skip_rebuild ) {
		$data = array_merge( $data, [
			'SLIC_PHP_VERSION_STAGED' => 1,
		] );

		$message = $staged_message;
	}

	// The stack whose settings slic loaded: a SLIC_STACK its target's files set must not name another one.
	$stack = slic_loaded_stack();

	if ( $stack !== null ) {
		// We should update the stack settings, not all the stacks.
		$run_settings_file = slic_stacks_get_state_file( $stack );
		$message        .= PHP_EOL . "The PHP version will be set for <yellow>the current</yellow> stack.";
	} else {
		// Apply this version to all the stacks.
		$run_settings_file = root( '/.env.slic.run' );
		$message        .= PHP_EOL . "The PHP version will be set for <yellow>all</yellow> stacks.";
	}

	write_env_file( $run_settings_file, $data, true );

	echo colorize( $message . PHP_EOL );

	$confirm = true;

	if ( ! $skip_rebuild && $require_confirm ) {
		$confirm = ask( "Do you want to restart the stack now? ", 'yes' );
	}

	if ( ! $confirm ) {
		// If the user didn't confirm, stage the change for the next `slic use`.
		write_env_file( $run_settings_file, [ 'SLIC_PHP_VERSION_STAGED' => 1 ], true );

		echo colorize( $staged_message . PHP_EOL );

		return;
	}

	if ( $skip_rebuild ) {
		return;
	}

	// Set the PHP version now to make sure it will take effect immediately during rebuild and restart.
	putenv( "SLIC_PHP_VERSION={$version}" );

	// Rebuild the stack making sure the PHP version used is the one just set.
	rebuild_stack();
	update_stack_images();
	restart_php_services( true );
}

/**
 * Clears the SLIC_PHP_VERSION_STAGED flag from the run file it was staged in to signal to no longer switch
 * PHP versions on the next `slic use <project>`.
 *
 * @return void
 */
function slic_clear_staged_php_flag() {
	// The flag is staged in the current stack's state file, or in .env.slic.run when there is no stack.
	$run_settings_file = slic_toggle_run_file();

	write_env_file( $run_settings_file, [ 'SLIC_PHP_VERSION_STAGED' => false ], true );
}

/**
 * Returns the current `use` target.
 *
 * @param bool $require Whether to require a target, and fail if not set, or not.
 *
 * @return string|string Either the current target or `false` if the target is not set. If `$require` is `true` then the
 *                       return value will always be a non empty string.
 */
function slic_target( $require = true ) {
	$using        = getenv( 'SLIC_CURRENT_PROJECT' );
	$using_subdir = getenv( 'SLIC_CURRENT_PROJECT_SUBDIR' );
	$using_full   = $using . ( $using_subdir ? '/' . $using_subdir : '' );

	if ( $require ) {
		return $using_full;
	}

	if ( empty( $using_full ) ) {
		echo magenta( "Use target not set; use the 'use' sub-command to set it." . PHP_EOL );
		exit( 1 );
	}

	return trim( $using_full );
}

/**
 * Determines the current stack to use.
 *
 * Priority order:
 * 1. Global $SLIC_STACK_OVERRIDE (set by --stack flag)
 * 2. SLIC_STACK environment variable
 * 3. Stack matching current working directory
 * 4. Single stack if only one exists
 * 5. null if no stack can be determined
 *
 * @return string|null The stack ID or null if not found.
 */
function slic_current_stack() {
	// Load stacks.php functions if not already loaded
	if ( ! function_exists( 'slic_stacks_list' ) ) {
		require_once __DIR__ . '/stacks.php';
	}

	// 1. Check global override (set by --stack flag), then 2. the environment variable.
	global $SLIC_STACK_OVERRIDE;
	$explicit_stack = ! empty( $SLIC_STACK_OVERRIDE ) ? $SLIC_STACK_OVERRIDE : getenv( 'SLIC_STACK' );
	if ( ! empty( $explicit_stack ) ) {
		$stack_id = slic_stacks_resolve_from_path( $explicit_stack );
		// A stack asked for by name must not fall back to another one, or to the unnamed project.
		if ( null === $stack_id ) {
			echo magenta( "{$explicit_stack} is not a registered stack. Run 'slic stack list' to see the registered stacks." . PHP_EOL );
			exit( 1 );
		}

		return $stack_id;
	}

	/*
	 * 3. Auto-detect and offer to register an unregistered worktree.
	 * This runs before the working directory match because worktrees live inside their base stack's directory, which
	 * would otherwise always win. Ask once per process, and only in a terminal: completions and scripts must not block.
	 */
	static $worktree_prompted = false;
	$detected = null;
	if ( ! $worktree_prompted && stream_isatty( STDIN ) && stream_isatty( STDOUT ) ) {
		$worktree_prompted = true;
		$detected          = slic_stacks_detect_worktree( getcwd() );
	}

	// `slic interactive off` is stored in the base stack's settings, which are not loaded yet; the base has a state file, or it would not be detected.
	if ( $detected && (
		'0' === getenv( 'SLIC_INTERACTIVE' )
		|| '0' === ( read_env_file( get_stack_env_file( $detected['base_stack_id'] ) )['SLIC_INTERACTIVE'] ?? null )
	) ) {
		$detected = null;
	}

	// A detached worktree has no branch: registered as `HEAD`, `worktree remove` and `merge` could not find it.
	if ( $detected && 'HEAD' !== $detected['branch'] ) {
		echo "Detected unregistered git worktree!\n";
		echo "  Target: {$detected['target']}\n";
		echo "  Directory: {$detected['dir_name']}\n";
		echo "  Branch: {$detected['branch']}\n";
		echo "\nRegister this as a slic worktree stack? [y/N] ";

		$handle       = fopen( 'php://stdin', 'r' );
		$confirmation = trim( fgets( $handle ) );
		fclose( $handle );

		if ( strtolower( $confirmation ) === 'y' ) {
			// Auto-register; the worktree is next to its target's repository, where `slic worktree add` creates it.
			require_once __DIR__ . '/worktree-utils.php';
			$worktree_stack_id = slic_worktree_register(
				$detected['base_stack_id'],
				$detected['target'],
				dirname( $detected['full_path'] ) . '/' . $detected['target'],
				$detected['dir_name'],
				$detected['branch'],
				$detected['full_path'],
				$already_registered
			);

			if ( $worktree_stack_id ) {
				echo $already_registered ? "Already registered by another slic; kept as it is.\n" : "Registered successfully!\n";

				return $worktree_stack_id;
			}

			echo "Failed to register stack.\n";
		}
	}

	// 4. Try to resolve from current working directory
	$cwd_stack = slic_stacks_resolve_from_cwd();
	if ( null !== $cwd_stack ) {
		return $cwd_stack;
	}

	// 5. If only one stack exists, use it (backward compatibility)
	$single_stack_id = slic_stacks_get_single_id();
	if ( null !== $single_stack_id ) {
		return $single_stack_id;
	}

	return null;
}

/**
 * Gets the current stack or exits with an error if not found.
 *
 * @param string|null $reason Optional reason to display if stack not found.
 *
 * @return string The stack ID.
 */
function slic_current_stack_or_fail( $reason = null ) {
	$stack_id = slic_current_stack();

	if ( null === $stack_id ) {
		$message = "No slic stack found.";

		if ( ! empty( $reason ) ) {
			$message .= " " . $reason;
		}

		// Load stacks.php functions if not already loaded
		if ( ! function_exists( 'slic_stacks_count' ) ) {
			require_once __DIR__ . '/stacks.php';
		}

		$stack_count = slic_stacks_count();

		if ( $stack_count === 0 ) {
			$message .= PHP_EOL . "Run 'slic here' in a plugin directory to create a stack.";
		} elseif ( $stack_count > 1 ) {
			$message .= PHP_EOL . "Multiple stacks exist. Use --stack=<path> or cd to the stack directory.";
			$message .= PHP_EOL . "Run 'slic stack list' to see all available stacks.";
		}

		echo magenta( $message . PHP_EOL );
		exit( 1 );
	}

	return $stack_id;
}

/**
 * Returns the stack whose settings slic loaded, the stack its Docker calls default to.
 *
 * @return string|null The stack ID, or the current stack when slic loaded none.
 */
function slic_loaded_stack() {
	global $SLIC_LOADED_STACK;

	if ( empty( $SLIC_LOADED_STACK ) ) {
		return slic_current_stack();
	}

	// Another slic stopped it: the stack the working directory resolves to now would run with this one's settings.
	if ( null === slic_stacks_get( $SLIC_LOADED_STACK ) ) {
		echo magenta( "The stack {$SLIC_LOADED_STACK} is no longer registered: it was stopped while this command ran." . PHP_EOL );
		exit( 1 );
	}

	return $SLIC_LOADED_STACK;
}

/**
 * Returns environment variables whose values determine target-specific bind mounts.
 *
 * @return string[] Bind-mount environment variable names.
 */
function slic_target_mount_keys() {
	return [
		'SLIC_WP_DIR',
		'SLIC_PLUGINS_DIR',
		'SLIC_THEMES_DIR',
		'SLIC_WP_CONTENT_CONTAINER_DIR',
		'COMPOSER_CACHE_DIR',
		'SLIC_COMPOSER_CACHE_IS_EXPLICIT',
		'SLIC_SCRIPTS',
	];
}

/**
 * Returns target-overridable bind mounts that must restore a global value when targets change.
 *
 * @return array<string,string> Effective variable names mapped to their runtime base variable names.
 */
function slic_target_mount_base_keys() {
	return [
		'SLIC_WP_DIR'                   => 'SLIC_BASE_WP_DIR',
		'SLIC_PLUGINS_DIR'              => 'SLIC_BASE_PLUGINS_DIR',
		'SLIC_THEMES_DIR'               => 'SLIC_BASE_THEMES_DIR',
		'SLIC_WP_CONTENT_CONTAINER_DIR' => 'SLIC_BASE_WP_CONTENT_CONTAINER_DIR',
		'COMPOSER_CACHE_DIR'            => 'SLIC_BASE_COMPOSER_CACHE_DIR',
		'SLIC_SCRIPTS'                  => 'SLIC_BASE_SCRIPTS',
	];
}

/**
 * Restores target-overridable mounts to their global values before loading the selected target's overrides.
 *
 * @param array<string,string> $run_env           The run file's values.
 * @param array<string,string> $configured_mounts The mounts as configured once the root `.env.slic.local` loaded.
 */
function slic_restore_target_mounts( array $run_env, array $configured_mounts ) {
	foreach ( slic_target_mount_base_keys() as $key => $base_key ) {
		if ( 'SLIC_SCRIPTS' === $key ) {
			$base_value = $configured_mounts[ $key ];
		} elseif ( 'COMPOSER_CACHE_DIR' === $key ) {
			$legacy_cache = ! isset( $run_env[ $base_key ] )
				&& isset( $run_env[ $key ] )
				&& ! array_key_exists( 'SLIC_COMPOSER_CACHE_IS_EXPLICIT', $run_env );
			$explicit_cache = '1' === ( $run_env['SLIC_COMPOSER_CACHE_IS_EXPLICIT'] ?? '' );
			$base_value = $explicit_cache || $legacy_cache
				? ( $run_env[ $base_key ] ?? $run_env[ $key ] )
				: $configured_mounts[ $key ];
			putenv( 'SLIC_COMPOSER_CACHE_IS_EXPLICIT=' . ( $explicit_cache || $legacy_cache ? '1' : '0' ) );
		} else {
			$base_value = $run_env[ $base_key ] ?? $run_env[ $key ] ?? $configured_mounts[ $key ];
		}
		putenv( "{$base_key}={$base_value}" );
		putenv( "{$key}={$base_value}" );
	}
}

/**
 * Registers the configured plugins directory as the stack on a fresh install, and selects it for the rest of the run.
 *
 * @param string $cli_name The name of the CLI, as `here` needs it.
 *
 * @return string|null The ID of the stack created.
 */
function slic_create_first_stack( $cli_name ) {
	$is_help    = false;
	$subcommand = 'here';
	// Not `here reset`: it stops the current stack, and another slic may have registered one since the check.
	$args       = args( [ '...' ], [], 0 );
	$cwd = getcwd();
	// The configured directory, not a target's override, resolved and created as setup_slic_env() does; empty when it cannot be.
	$plugins_dir = ensure_dir( getenv( 'SLIC_BASE_PLUGINS_DIR' ) ?: root( '_plugins' ) );
	// ensure_dir() returns a regular file's path too: `here` must not register the working directory instead.
	if ( ! $plugins_dir || ! is_dir( $plugins_dir ) || ! chdir( $plugins_dir ) ) {
		echo magenta( 'The plugins directory ' . getenv( 'SLIC_BASE_PLUGINS_DIR' ) . ', set in SLIC_PLUGINS_DIR, does not exist.' . PHP_EOL );
		exit( 1 );
	}
	// Its advice to run `slic use` is noise here; an error still prints, as PHP flushes the buffer on exit.
	ob_start();
	include __DIR__ . '/commands/here.php';
	ob_end_clean();
	chdir( $cwd );

	$stack_id = $stack_id ?? null;
	echo light_cyan( "Created the stack: {$stack_id}" . PHP_EOL );
	// Pin it, as --stack does: since the check, another slic may have registered a stack the working directory resolves to.
	global $SLIC_STACK_OVERRIDE;
	$SLIC_STACK_OVERRIDE = $stack_id;

	return $stack_id;
}

/**
 * Switches the active target and recreates running PHP services when its bind mounts differ.
 *
 * @param string      $target   Target to switch to.
 * @param string|null $stack_id The stack to switch target for. If null, uses current stack.
 */
function slic_switch_target( $target, $stack_id = null ) {
	$root                 = root();
	$target_relative_path = '';
	$subdir               = '';
	$full_target          = $target;
	$mount_keys           = slic_target_mount_keys();
	$previous_mounts      = [];
	$base_mounts          = [];

	// Determine which stack to use
	if ( null === $stack_id ) {
		$stack_id = slic_current_stack_or_fail( "Cannot switch target without an active stack." );
	}

	// Get the stack-specific state file
	$run_settings_file = get_stack_env_file( $stack_id );

	// One switch of the stack at a time, from reading its target to saving the new one: two at once could save one
	// target while the services run with the other's mounts. Not the registry lock: recreating services takes longer than
	// other slic commands wait for that.
	$switch_lock = fopen( $run_settings_file . '.lock', 'c' );
	if ( false === $switch_lock || ! flock( $switch_lock, LOCK_EX ) ) {
		echo magenta( "Could not lock {$run_settings_file}.lock to switch the target." . PHP_EOL );
		exit( 1 );
	}

	$run_environment = is_file( $run_settings_file ) ? read_env_file( $run_settings_file ) : [];

	foreach ( $mount_keys as $key ) {
		$previous_mounts[ $key ] = $run_environment[ $key ] ?? getenv( $key );
	}

	foreach ( slic_target_mount_base_keys() as $key => $base_key ) {
		$base_value = getenv( $base_key );
		if (
			! in_array( $key, [ 'COMPOSER_CACHE_DIR', 'SLIC_SCRIPTS' ], true )
			|| ( 'COMPOSER_CACHE_DIR' === $key && '1' === getenv( 'SLIC_COMPOSER_CACHE_IS_EXPLICIT' ) )
		) {
			$base_mounts[ $base_key ] = $base_value;
			if ( 'COMPOSER_CACHE_DIR' === $key ) {
				$base_mounts['SLIC_COMPOSER_CACHE_IS_EXPLICIT'] = 1;
			}
		}
		putenv( "{$key}={$base_value}" );
	}

	if ( slic_here_is_site() ) {
		$target_relative_path = get_target_relative_path( $target );
	}

	if ( false !== strpos( $target, '/' ) ) {
		list( $target, $subdir ) = explode( '/', $target );
	}

	$env_values = slic_site_target_environment( $target );
	$target_path = get_project_local_path( $full_target );

	// Automatic site-layout values are defaults; target-local configuration remains authoritative.
	if ( file_exists( $target_path . '/.env.slic.local' ) ) {
		// From outside the stack, only the settings slic reads apply, as in setup_slic_env().
		// The host directories recorded for this same target stand in for the ones its file sets; another target's do not.
		$same_target = ( $run_environment['SLIC_CURRENT_PROJECT'] ?? null ) === $target && ( $run_environment['SLIC_CURRENT_PROJECT_SUBDIR'] ?? '' ) === $subdir;
		slic_load_target_env_file( $target_path . '/.env.slic.local', slic_stack_is_used_from_outside( $stack_id ), $same_target ? array_intersect_key( $run_environment, array_flip( $mount_keys ) ) : [] );
	}

	foreach ( $mount_keys as $key ) {
		$env_values[ $key ] = getenv( $key );
	}

	$env_values = array_merge( $env_values, $base_mounts, [
		'SLIC_CURRENT_PROJECT'                => $target,
		'SLIC_CURRENT_PROJECT_CONTAINER_PATH' => get_project_container_path( $target . ( $subdir ? '/' . $subdir : '' ) ),
		'SLIC_CURRENT_PROJECT_RELATIVE_PATH'  => $target_relative_path,
		'SLIC_CURRENT_PROJECT_SUBDIR'         => $subdir,
	] );

	foreach ( $env_values as $key => $value ) {
		putenv( "{$key}={$value}" );
	}

	// The target's .env.slic.local may set XDP: reapply the stack's XDebug values, as setup_slic_env() does, before recreating services.
	xdebug_setup_env_vars( $stack_id, $target_path ?: '' );

	/*
	 * Site, plugin, and theme targets in `wp/` skeletons can require different WordPress and theme bind mounts. Docker
	 * cannot apply those changes with a normal container restart, so recreate only the PHP services that are already
	 * running. `--no-deps` keeps the database and the rest of the stack intact.
	 */
	$current_mounts = [];
	foreach ( $mount_keys as $key ) {
		$current_mounts[ $key ] = getenv( $key );
	}

	if ( $previous_mounts !== $current_mounts ) {
		$running_services = array_values( array_filter( array_keys( php_services() ), static function ( $service ) {
			return service_running( $service );
		} ) );

		if ( $running_services ) {
			if ( 0 !== slic_realtime()( array_merge( [ 'rm', '--stop', '--force' ], $running_services ) ) ) {
				echo magenta( 'Could not remove the PHP services after their bind mounts changed.' . PHP_EOL );
				exit( 1 );
			}

			if ( 0 !== slic_realtime()( array_merge( [ 'up', '--wait', '--no-deps' ], $running_services ) ) ) {
				echo magenta( 'Could not recreate the PHP services with their new bind mounts.' . PHP_EOL );
				exit( 1 );
			}

			if ( in_array( 'wordpress', $running_services, true ) ) {
				restore_content_dirs_owner();
			}
		}
	}

	// Update the state file, and the registry the worktree commands read the target from, under one lock: a concurrent switch must not split them.
	require_once __DIR__ . '/stacks.php';
	$registered = slic_stacks_with_lock( static function () use ( $run_settings_file, $env_values, $stack_id, $target ) {
		$stacks = slic_stacks_list();
		// Another slic stopped the stack: writing its state file would bring back settings for a stack that is gone.
		if ( ! isset( $stacks[ $stack_id ] ) ) {
			return null;
		}
		write_env_file( $run_settings_file, $env_values, true );
		$stacks[ $stack_id ]['target'] = $target;

		return slic_stacks_write_registry( $stacks );
	} );
	fclose( $switch_lock );
	if ( null === $registered ) {
		echo magenta( "The stack {$stack_id} is no longer registered: it was stopped while this command ran." . PHP_EOL );
		exit( 1 );
	}
	if ( ! $registered ) {
		echo magenta( "Warning: Could not update stack registry with target." . PHP_EOL );
		echo magenta( "Worktree commands may not work correctly." . PHP_EOL );
	}

	setup_slic_env( $root, false, $stack_id );
}

/**
 * Selects the WordPress mount used by a site target.
 *
 * Plugins and themes in a site that installs WordPress below its root retain Slic's isolated WordPress installation;
 * their existing WPLoader configurations expect core at `/var/www/html`. The site target still mounts the complete
 * project so its root configuration and custom content directory remain available.
 *
 * @param string $target Target to switch to.
 *
 * @return array<string,string> Environment values to persist.
 */
function slic_site_target_environment( $target ) {
	if ( ! slic_here_is_site() ) {
		return [];
	}

	$site_dir    = realpath( getenv( 'SLIC_HERE_DIR' ) );
	$target_type = get_target_content_type( $target );
	$isolated    = 'site' !== $target_type && site_wordpress_is_in_subdirectory( $site_dir );
	$plugins_dir = getenv( 'SLIC_SITE_PLUGINS_DIR' ) ?: getenv( 'SLIC_PLUGINS_DIR' );
	$themes_dir  = getenv( 'SLIC_SITE_THEMES_DIR' ) ?: dirname( $plugins_dir ) . '/themes';

	if ( $isolated ) {
		$wp_dir         = ensure_dir( root( '/_wordpress' ) );
		$wp_content_dir = ensure_dir( $wp_dir . '/wp-content' );
		$content_path   = '/var/www/html/wp-content';
		$themes_dir     = 'plugin' === $target_type ? ensure_dir( $wp_content_dir . '/themes' ) : $themes_dir;
	} else {
		$wp_dir         = $site_dir;
		$wp_content_dir = dirname( $plugins_dir );
		$content_path   = '/var/www/html/' . basename( $wp_content_dir );
	}

	$env_values = [
		'SLIC_MU_PLUGINS_DIR'           => $wp_content_dir . '/mu-plugins',
		'SLIC_PLUGINS_DIR'              => $plugins_dir,
		'SLIC_WP_CONTENT_CONTAINER_DIR' => $content_path,
		'SLIC_WP_DIR'                   => $wp_dir,
		'SLIC_THEMES_DIR'               => $themes_dir,
	];

	foreach ( $env_values as $key => $value ) {
		putenv( "{$key}={$value}" );
	}

	return $env_values;
}

/**
 * Returns whether a site installs WordPress below its project root.
 *
 * @param string $site_dir Site root directory.
 *
 * @return bool
 */
function site_wordpress_is_in_subdirectory( $site_dir ) {
	if ( file_exists( $site_dir . '/wp-load.php' ) ) {
		return false;
	}

	if ( file_exists( $site_dir . '/wp/wp-load.php' ) ) {
		return true;
	}

	try {
		$composer_json = project_get_composer( $site_dir );
	} catch ( \Exception $e ) {
		return false;
	}

	$requires_wordpress = ! empty( $composer_json['require']['johnpbloch/wordpress-core'] );
	$install_dir        = $composer_json['extra']['wordpress-install-dir'] ?? '';

	return $requires_wordpress && is_string( $install_dir ) && '' !== trim( $install_dir, './\\' );
}

/**
 * Returns a map of the stack PHP services that relates the service to its pretty name.
 *
 * @return array<string,string> A map of the stack PHP services relating each service to its pretty name.
 */
function php_services() {
	return [
		'slic'      => 'slic',
		'wordpress' => 'WordPress',
	];
}

/**
 * Restart the stack PHP services.
 *
 * @param bool $hard Whether to restart the PHP services using the `docker compose restart` command or by using a
 *                   tear-down and up again cycle.
 */
function restart_php_services( bool $hard = false ): void {
	restart_services( php_services(), $hard );
}

/**
 * Concurrently restart multiple services at once.
 *
 * @param array<string, string>|string[] $services    The list of services to restart, e.g. [ 'wordpress', 'slic' ],
 *                                                    or keyed by service => pretty_name, e.g. [ 'wordpress' =>
 *                                                    'WordPress' ]
 * @param bool                           $hard        Whether to restart the service using the `docker compose restart`
 *                                                    command or to use full tear-down and up again cycle.
 */
function restart_services( array $services, bool $hard = false ): void {
	echo colorize( sprintf( PHP_EOL . 'Restarting services %s...' . PHP_EOL, implode( ', ', $services ) ) );

	if ( isset( $services[0] ) ) {
		$service_ids = $services;
	} else {
		$service_ids = array_keys( $services );
	}

	if ( $hard ) {
		slic_realtime()( array_merge( [ 'rm', '--stop', '--force' ], $service_ids ) );
		slic_realtime()( array_merge( [ 'up', '-d' ], $service_ids ) );
	} else {
		slic_realtime()( array_merge( [ 'restart' ], $service_ids ) );
	}

	echo colorize( PHP_EOL .
	               sprintf(
		               "✅ <light_cyan>%s service%s restarted.</light_cyan>",
		               implode( ', ', $services ),
		               count( $services ) > 1 ? 's' : ''
	               ) . PHP_EOL );
}

/**
 * Restarts a stack services if it's running.
 *
 * @param string      $service     The name of the service to restart, e.g. `wordpress`.
 * @param string|null $pretty_name The pretty name to use for the service, or `null` to use the service name.
 * @param bool        $hard        Whether to restart the service using the `docker compose restart` command or to use
 *                                 full tear-down and up again cycle.
 */
function restart_service( $service, $pretty_name = null, $hard = false ) {
	$pretty_name   = $pretty_name ?: $service;
	$slic          = docker_compose( slic_stack_array() );
	$slic_realtime = docker_compose_realtime( slic_stack_array() );

	$service_running = $slic( [ 'ps', '-q', $service ] )( 'string_output' );
	if ( ! empty( $service_running ) ) {
		echo colorize( PHP_EOL . "Restarting {$pretty_name} service..." . PHP_EOL );
		if ( $hard ) {
			$slic_realtime( [ 'rm', '--stop', '--force', $service ] );
			$slic_realtime( [ 'up', '-d', $service ] );
		} else {
			$slic_realtime( [ 'restart', $service ] );
		}
		echo colorize( PHP_EOL . "✅ <light_cyan>{$pretty_name} service restarted.</light_cyan>" . PHP_EOL );
	} else {
		echo colorize( PHP_EOL . "{$pretty_name} service was not running. Starting it." . PHP_EOL );
		$exit_status = ensure_service_running( $service );
		if ( $exit_status === 0 ) {
			echo colorize( "✅ <light_cyan>{$pretty_name} service started.</light_cyan>" . PHP_EOL );
		} else {
			echo colorize( "❌ <red>{$pretty_name} service could not be started.</red>" . PHP_EOL );
		}
	}
}

/**
 * Restarts all services in the stack.
 */
function restart_all_services() {
	command_stop( null, false );
	start_all_services();
}

/**
 * Starts all services in the stack.
 */
function start_all_services() {
	$services = get_services();
	foreach ( $services as $service ) {
		ensure_service_running( $service );
	}
}

/**
 * Returns the absolute path to the current plugins directory slic is using.
 *
 * @param string $path An optional path to append to the current slic plugin directory.
 *
 * @return string The absolute path to the current plugins directory slic is using.
 *
 */
function slic_plugins_dir( $path = '' ) {
	if ( slic_here_is_site() ) {
		$plugins_dir = getenv( 'SLIC_SITE_PLUGINS_DIR' ) ?: slic_content_type_dir( 'plugins' );

		return empty( $path ) ? $plugins_dir : $plugins_dir . '/' . ltrim( $path, '\\/' );
	}

	return slic_content_type_dir( 'plugins', $path );
}

/**
 * Returns the absolute path to the current plugins directory slic is using.
 *
 * @param string $path An optional path to append to the current slic plugin directory.
 *
 * @return string The absolute path to the current plugins directory slic is using.
 *
 */
function slic_themes_dir( $path = '' ) {
	if ( slic_here_is_site() ) {
		$themes_dir = getenv( 'SLIC_SITE_THEMES_DIR' ) ?: dirname( slic_plugins_dir() ) . '/themes';

		return empty( $path ) ? $themes_dir : $themes_dir . '/' . ltrim( $path, '\\/' );
	}

	return slic_content_type_dir( 'themes', $path );
}

/**
 * Returns the absolute path to the current mu-plugins directory slic is using.
 *
 * @param string $path An optional path to append to the current slic mu-plugins directory.
 *
 * @return string The absolute path to the current mu-plugins directory slic is using.
 */
function slic_mu_plugins_dir( $path = '' ) {
	return slic_content_type_dir( 'mu-plugins', $path );
}

/**
 * Returns the absolute path to the current content directory slic is using.
 *
 * @param string $path An optional path to append to the current slic content directory.
 *
 * @return string The absolute path to the current content directory slic is using.
 *
 */
function slic_content_type_dir( $content_type = 'plugins', $path = '' ) {
	$content_type_dir = getenv( 'SLIC_' . str_replace( '-', '_', strtoupper( $content_type ) ) . '_DIR' );
	$root_dir         = root();

	if ( 'plugins' === $content_type ) {
		$default_path = '/_plugins';
	} elseif ( 'themes' === $content_type ) {
		$default_path = '/_wordpress/wp-content/themes';
	} elseif ( 'mu-plugins' === $content_type ) {
		$default_path = '/_wordpress/wp-content/mu-plugins';
	}

	if ( empty( $content_type_dir ) ) {
		// Use the default directory in slic repository.
		$dir = $root_dir . $default_path;
	} elseif ( is_dir( $content_type_dir ) || 0 === strpos( $content_type_dir, '/' ) ) {
		// Use the specified directory.
		$dir = $content_type_dir;
	} else {
		if ( 0 === strpos( $content_type_dir, '.' ) ) {
			// Resolve the './...' paths a relative to the root directory in slic repository.
			$dir = preg_replace( '/^\\./', $root_dir, $content_type_dir );
		} else {
			// Use a directory relative to the root directory in slic reopository.
			$dir = $root_dir . '/' . ltrim( $content_type_dir, '\\/' );
		}
	}

	return empty( $path ) ? $dir : $dir . '/' . ltrim( $path, '\\/' );
}

/**
 * Clones a company plugin in the current plugin root directory.
 *
 * @param string $plugin The plugin name, e.g. `the-events-calendar` or `event-tickets`.
 * @param string $branch The specific branch to clone. If not specified, then the default plugin repository branch
 *                       will be cloned.
 */
function clone_plugin( $plugin, $branch = null ) {
	$plugin_dir  = slic_plugins_dir();
	$plugin_path = slic_plugins_dir( $plugin );

	if ( ! file_exists( $plugin_dir ) ) {
		echo "Creating the plugins directory..." . PHP_EOL;
		if ( ! mkdir( $plugin_dir ) && ! is_dir( $plugin_dir ) ) {
			echo magenta( "Could not create {$plugin_dir} directory; please check the parent directory is writeable." );
			exit( 1 );
		}
	}

	// If the plugin path already exists, don't bother cloning.
	if ( file_exists( $plugin_path ) ) {
		return;
	}

	echo "Cloning {$plugin}..." . PHP_EOL;

	$repository = git_handle() . '/' . $plugin;

	// No shell: the domain, handle, branch and path, which a target's files can set, each reach git as one argument.
	$clone_status = process_argv_realtime( array_merge(
		[ 'git', 'clone' ],
		null !== $branch ? [ '-b', $branch ] : [],
		[ '--recursive', '--', 'git@' . git_domain() . ':' . $repository . '.git', $plugin_path ]
	) );

	if ( 0 !== $clone_status ) {
		echo magenta( "Could not clone the {$repository} repository; please check your access rights to the repository." );
		exit( 1 );
	}
}

/**
 * Sets up the files required to run tests in the plugin using slic stack.
 *
 * @param string $plugin The plugin name, e.g. 'the-events-calendar` or `event-tickets`.
 */
function setup_plugin_tests( $plugin ) {
	$plugin_path    = get_project_local_path( $plugin );
	$relative_paths = [ '' ];

	if ( file_exists( "{$plugin_path}/common" ) ) {
		$relative_paths[] = 'common';
	}

	foreach ( $relative_paths as $relative_path ) {
		$target_path   = "{$plugin_path}/{$relative_path}";
		$relative_path = empty( $relative_path ) ? '' : "{$relative_path}/";

		if ( write_slic_test_config( $target_path ) ) {
			echo colorize( "Created/updated <light_cyan>{$relative_path}test-config.slic.php</light_cyan> " .
			               "in {$plugin}." . PHP_EOL );
		}

		write_slic_env_file( $target_path );
		echo colorize( "Created/updated <light_cyan>{$relative_path}.env.testing.slic</light_cyan> " .
		               "in <light_cyan>{$plugin}</light_cyan>." . PHP_EOL );


		write_codeception_config( $target_path );
		echo colorize( "Created/updated <light_cyan>{$relative_path}codeception.slic.yml</light_cyan> in " .
		               "<light_cyan>{$plugin}</light_cyan>." . PHP_EOL );
	}
}

/**
 * Returns the git domain from which to clone git plugins.
 *
 * Configured using the `SLIC_GIT_DOMAIN` env variable.
 * Examples: gitlab.com, bitbucket.org, git.example.com
 *
 * @return string The git domain from which to clone plugins.
 */
function git_domain() {
	$domain = getenv( 'SLIC_GIT_DOMAIN' );

	return ! empty( $domain ) ? trim( $domain ) : 'github.com';
}

/**
 * Returns the handle (username) of the company from which to clone git plugins.
 *
 * Configured using the `SLIC_GIT_HANDLE` env variable.
 *
 * @return string The git handle from which to clone plugins.
 */
function git_handle() {
	$handle = getenv( 'SLIC_GIT_HANDLE' );

	return ! empty( $handle ) ? trim( $handle ) : 'the-events-calendar';
}

/**
 * Runs a process in passive mode in slic stack and returns the exit status.
 *
 * This approach is used when running commands that can be done in parallel or forked processes.
 *
 * @return \Closure The process closure to start a real-time process using slic stack.
 */
function slic_passive( $stack_id = null ) {
	return docker_compose_passive( slic_stack_array( false, $stack_id ), $stack_id );
}

/**
 * Runs a process in slic stack and returns the exit status.
 *
 * @param string|null $stack_id The stack to run the command for. If null, uses current stack.
 *
 * @return \Closure The process closure to start a real-time process using slic stack.
 */
function slic_realtime( $stack_id = null ) {
	return docker_compose_realtime( slic_stack_array( false, $stack_id ), $stack_id );
}

/**
 * Returns the process Closure to start a real-time process using slic stack.
 *
 * @param string|null $stack_id The stack to run the command for. If null, uses current stack.
 *
 * @return \Closure The process closure to start a real-time process using slic stack.
 */
function slic_process( $stack_id = null ) {
	return docker_compose( slic_stack_array( false, $stack_id ), $stack_id );
}

/**
 * Returns the Docker config directory a stack was started with when slic must not use it here: from outside the stack,
 * one in a stack's directories, where a checkout can change the Compose plugin Docker runs from it.
 *
 * The environment slic runs in naming the same directory is the user's choice, not the checkout's.
 *
 * @param string $stack_id The stack.
 *
 * @return string The directory, as it was recorded; empty when slic can use it.
 */
function slic_stack_docker_config_kept_inside( $stack_id ) {
	$config = slic_stacks_recorded_docker_endpoint( $stack_id )['SLIC_STARTED_DOCKER_CONFIG'] ?? '';
	if ( '' === $config || slic_docker_config_dir( (string) getenv( 'DOCKER_CONFIG' ) ) === $config || ! slic_stack_is_used_from_outside( $stack_id ) ) {
		return '';
	}

	// The path as recorded, as well as where it leads now: the checkout can have put a link there since the start.
	$state_file = slic_stacks_get_state_file( $stack_id );
	$as_written = is_file( $state_file ) ? (string) ( read_env_file( $state_file )['SLIC_STARTED_DOCKER_CONFIG'] ?? '' ) : '';
	foreach ( array_unique( array_filter( [ $as_written, $config ] ) ) as $path ) {
		if ( slic_stacks_path_is_in_a_stack( $path ) ) {
			return $as_written ?: $config;
		}
	}

	return '';
}

/**
 * Tears down slic stack.
 *
 * @param bool        $passive  Whether to run the command passively or in realtime.
 * @param string|null $stack_id The stack to tear down. If null, uses current stack.
 */
function teardown_stack( $passive = false, $stack_id = null ) {
	$recorded_stack_id = $stack_id ?: slic_loaded_stack();
	$recorded          = $recorded_stack_id ? slic_stacks_recorded_docker_endpoint( $recorded_stack_id ) : [];

	$config = $recorded_stack_id ? slic_stack_docker_config_kept_inside( $recorded_stack_id ) : '';
	if ( '' !== $config ) {
		echo magenta( "This stack was started with the Docker config directory {$config}, inside a stack's directories, and Docker runs the Compose plugin there: slic uses it only inside the stack. Run the command inside the stack, or with --stack, to bring the stack down." . PHP_EOL );

		return 1;
	}

	// A stack is torn down on the Docker endpoint its containers were created on, whichever target it uses now.
	$current = [];
	foreach ( array_diff_key( $recorded, [ 'SLIC_STARTED_DOCKER_CONTEXT_HOST' => true ] ) as $started_key => $value ) {
		$key             = substr( $started_key, strlen( 'SLIC_STARTED_' ) );
		$current[ $key ] = getenv( $key );
		// A recorded DOCKER_HOST names the endpoint itself: the context Docker resolved alongside it is only `default`.
		if ( 'DOCKER_CONTEXT' === $key && '' !== ( $recorded['SLIC_STARTED_DOCKER_HOST'] ?? '' ) ) {
			$value = '';
		}
		putenv( '' === $value ? $key : "{$key}={$value}" );
	}

	// A context `docker context update` pointed at another daemon since no longer reaches the stack's containers.
	$started_on = $recorded['SLIC_STARTED_DOCKER_CONTEXT_HOST'] ?? '';
	$now_on     = '' === $started_on ? '' : ( slic_docker_current_endpoint()['SLIC_STARTED_DOCKER_CONTEXT_HOST'] ?? '' );
	$status     = '' !== $now_on && $now_on !== $started_on
		? null
		: ( $passive ? slic_passive( $stack_id ) : slic_realtime( $stack_id ) )( [ 'down', '--volumes', '--remove-orphans' ] );

	// What runs next, as the start of a restart, runs on the endpoint the target names.
	foreach ( $current as $key => $value ) {
		putenv( false === $value ? $key : "{$key}={$value}" );
	}

	if ( null === $status ) {
		echo magenta( "This stack was started on the Docker context {$recorded['SLIC_STARTED_DOCKER_CONTEXT']} when it pointed at {$started_on}; it points at {$now_on} now, so the stack was not brought down there. " . slic_stacks_docker_endpoint_advice() . PHP_EOL );

		return 1;
	}

	if ( $recorded ) {
		// Brought down: the stack can be started on another endpoint. Not brought down: a stopped daemon and a removed
		// context look the same to Docker, so slic keeps the endpoint until the user says to forget it.
		if ( 0 === $status ) {
			slic_stacks_forget_docker_endpoint( $recorded_stack_id );
		} else {
			echo magenta( 'This stack could not be brought down on the Docker endpoint it was started on (' . slic_stacks_describe_docker_endpoint( $recorded ) . '), so its containers and volumes may still be there. ' . slic_stacks_docker_endpoint_advice() . PHP_EOL );
		}
	}

	return $status;
}

/**
 * Rebuilds the slic stack.
 */
function rebuild_stack(): void {
	echo "Building the stack images..." . PHP_EOL . PHP_EOL;

	if ( is_ci() ) {
		// In CI context do NOT build the image with XDebug and waste time on unused features.
		putenv( 'SLIC_WORDPRESS_DOCKERFILE=Dockerfile.base' );
	}

	slic_realtime()( [ 'build' ] );
	write_build_version();
	echo light_cyan( PHP_EOL . "Stack images built." . PHP_EOL . PHP_EOL );
}

/**
 * Write the current CLI_VERSION to the build-version file
 */
function write_build_version() {
	file_put_contents( SLIC_ROOT_DIR . '/.build-version', CLI_VERSION );
}

/**
 * Prints information about slic tool.
 */
function slic_info() {
	$config_vars = array_merge(
		[
			'SLIC_TEST_SUBNET',
			'CLI_VERBOSITY',
			'CI',
			'TRAVIS_CI',
			'COMPOSER_CACHE_DIR',
			'SLIC_BASE_COMPOSER_CACHE_DIR',
			'SLIC_BASE_PLUGINS_DIR',
			'SLIC_BASE_SCRIPTS',
			'SLIC_BASE_THEMES_DIR',
			'SLIC_BASE_WP_CONTENT_CONTAINER_DIR',
			'SLIC_BASE_WP_DIR',
			'CONTINUOUS_INTEGRATION',
			'GITHUB_ACTION',
			'SLIC_PHP_VERSION',
			'SLIC_PHP_VERSION_STAGED',
			'SLIC_COMPOSER_VERSION',
			'SLIC_CURRENT_PROJECT',
			'SLIC_CURRENT_PROJECT_RELATIVE_PATH',
			'SLIC_CURRENT_PROJECT_SUBDIR',
			'SLIC_HOST',
			'SLIC_PLUGINS',
			'SLIC_THEMES',
			'SLIC_GIT_DOMAIN',
			'SLIC_GIT_HANDLE',
			'SLIC_HERE_DIR',
			'SLIC_MU_PLUGINS_DIR',
			'SLIC_SITE_PLUGINS_DIR',
			'SLIC_SITE_THEMES_DIR',
			'SLIC_SCRIPTS',
			'SLIC_WP_CONTENT_CONTAINER_DIR',
			'SLIC_PLUGINS_DIR',
			'SLIC_THEMES_DIR',
			'SLIC_WP_DIR',
			'SLIC_INTERACTIVE',
			'SLIC_BUILD_PROMPT',
			'SLIC_BUILD_SUBDIR',
			'TERM',
			'PCOV_ENABLED',
		],
		xdebug_get_info_vars(),
		[
			'UID',
			'SLIC_UID',
			'GID',
			'SLIC_GID',
			'MYSQL_ROOT_PASSWORD',
			'WORDPRESS_HTTP_PORT',
			'SLIC_DB_LOCALHOST_PORT',
			'SLIC_REDIS_LOCALHOST_PORT',
			'SSH_AUTH_SOCK',
		]
	);

	// Runtime state: the global run file, then the current stack's own settings over it.
	$stack_id      = slic_current_stack();
	$run_env_files = array_filter( [ root( '/.env.slic.run' ), $stack_id ? get_stack_env_file( $stack_id ) : '' ], 'is_file' );
	$run_env       = [];
	foreach ( $run_env_files as $run_env_file ) {
		$run_env = array_merge( $run_env, read_env_file( $run_env_file ) );
	}

	echo colorize( "<yellow>Configuration read from the following files:</yellow>" . PHP_EOL );
	$slic_root   = root();
	$target_path = get_project_local_path();
	echo implode( PHP_EOL, array_filter( [
			file_exists( $slic_root . '/.env.slic' ) ? "  - " . $slic_root . '/.env.slic' : null,
			file_exists( $slic_root . '/.env.slic.local' ) ? "  - " . $slic_root . '/.env.slic.local' : null,
			file_exists( $target_path . '/.env.slic.local' ) ? "  - " . $target_path . '/.env.slic.local' : null,
		] ) ) . PHP_EOL;
	foreach ( $run_env_files as $run_env_file ) {
		echo "  - " . $run_env_file . PHP_EOL;
	}
	echo PHP_EOL;

	// Without a pinned port, a service is published on the port Docker assigned to it.
	$docker_ports = [];
	$stack_ports  = $stack_id && slic_stacks_ensure_ports( $stack_id ) ? ( slic_stacks_get( $stack_id )['ports'] ?? [] ) : [];
	foreach ( [ 'WORDPRESS_HTTP_PORT' => 'wp', 'SLIC_DB_LOCALHOST_PORT' => 'mysql', 'SLIC_REDIS_LOCALHOST_PORT' => 'redis' ] as $key => $port_key ) {
		if ( ! getenv( $key ) && isset( $stack_ports[ $port_key ] ) ) {
			$docker_ports[ $key ] = (string) $stack_ports[ $port_key ];
		}
	}

	echo colorize( "<yellow>Current configuration:</yellow>" . PHP_EOL );
	foreach ( $config_vars as $key ) {
		$effective_value = $docker_ports[ $key ] ?? getenv( $key );
		$runtime_value   = $run_env[ $key ] ?? null;

		// Show runtime value if it exists, otherwise effective value; a runtime `0` is a setting turned off, not a missing one.
		$value = null !== $runtime_value ? print_r( $runtime_value, true ) : print_r( $effective_value, true );

		if ( $key === 'SLIC_PLUGINS_DIR' && $value !== slic_plugins_dir() ) {
			// If the configuration is using a relative path, then expose the absolute path.
			$value .= ' => ' . slic_plugins_dir();
		}

		// Show if there's a mismatch between effective and runtime (something is overriding).
		if ( null !== $runtime_value && $runtime_value !== $effective_value ) {
			$value .= colorize( " [runtime] <yellow>⚠ {$effective_value} [configured]</yellow>" );
		}

		echo colorize( "  - <light_cyan>{$key}</light_cyan>: {$value}" . PHP_EOL );
	}

	echo PHP_EOL;
	echo colorize( "<yellow>Valid Targets:</yellow>" );
	$targets = get_valid_targets( true );
	echo PHP_EOL . implode( ', ', $targets );
}

/**
 * Returns the absolute path to the WordPress Core directory currently used by slic.
 *
 * The function will not check for the directory existence as we might be using this function to get a path to create.
 *
 * @param string $path An optional, relative, path to append to the WordPress Core directory absolute path.
 *
 * @return string The absolute path to the WordPress Core directory currently used by slic.
 */
function slic_wp_dir( $path = '' ) {
	$default = root( '/_wordpress' );

	$wp_dir = getenv( 'SLIC_WP_DIR' );

	if ( ! empty( $wp_dir ) ) {
		if ( ! is_dir( $wp_dir ) ) {
			// Relative path, resolve from root.
			$wp_dir = root( ltrim( preg_replace( '^\\./', '', $wp_dir ), '\\/' ) );
		}
	} else {
		$wp_dir = $default;
	}

	return empty( $path ) ? $wp_dir : $wp_dir . '/' . ltrim( $path, '\\/' );
}

/**
 * Prints the current composer-cache status to screen.
 */
function composer_cache_status() {
	$host_dir = getenv( 'COMPOSER_CACHE_DIR' );

	echo 'Composer cache directory: ' . ( $host_dir ? light_cyan( $host_dir ) : magenta( 'not set' ) ) . PHP_EOL;
}

/**
 * Handles the composer-cache command request.
 *
 * @param callable $args The closure that will produce the current interactive request arguments.
 */
function slic_handle_composer_cache( callable $args ) {
	$run_settings_file = slic_toggle_run_file();
	$toggle            = $args( 'toggle', 'status' );

	if ( 'status' === $toggle ) {
		composer_cache_status();

		return;
	}

	$value = $args( 'value', null );

	if ( 'unset' === $toggle ) {
		// Pick it up from env, if possible, or use the default one.
		$value = env_var_backup( 'COMPOSER_CACHE_DIR', cache( '/composer' ) );
	}
	$explicit = 'unset' !== $toggle;

	write_env_file( $run_settings_file, [
		'COMPOSER_CACHE_DIR'                 => $value,
		'SLIC_BASE_COMPOSER_CACHE_DIR'       => $value,
		'SLIC_COMPOSER_CACHE_IS_EXPLICIT'    => $explicit ? 1 : 0,
	], true );
	putenv( "SLIC_BASE_COMPOSER_CACHE_DIR={$value}" );
	putenv( 'SLIC_COMPOSER_CACHE_IS_EXPLICIT=' . ( $explicit ? '1' : '0' ) );

	echo 'Composer cache directory: ' . ( $value ? light_cyan( $value ) : magenta( 'not set' ) );

	echo PHP_EOL . PHP_EOL;

	// Setting the cache before `slic use` must not start containers with the default PHP version.
	$running_services = array_values( array_filter( array_keys( php_services() ), static function ( string $service ): bool {
		return service_running( $service );
	} ) );

	if ( ! $running_services ) {
		echo 'The cache setting will apply when the PHP services next start.' . PHP_EOL;

		return;
	}

	$restart_services = ask(
		'Would you like to recreate the running PHP services (' . implode( ', ', $running_services ) . ') to apply the cache setting now?',
		'yes'
	);

	if ( $restart_services ) {
		putenv( "COMPOSER_CACHE_DIR={$value}" );

		// Bind mount changes require recreation. Leave stopped services and dependencies alone.
		$status = slic_realtime()( array_merge( [ 'up', '--wait', '--no-deps', '--force-recreate' ], $running_services ) );

		if ( $status !== 0 ) {
			echo magenta( 'Could not recreate the PHP services with the new Composer cache directory.' . PHP_EOL );
			exit( $status );
		}
	} else {
		echo colorize(
			PHP_EOL . 'The cache setting is saved. Recreate the PHP services to apply it.' . PHP_EOL
		);
	}
}

/**
 * Prints the current build-prompt status to screen.
 */
function build_prompt_status() {
	$enabled = getenv( 'SLIC_BUILD_PROMPT' );

	echo 'Interactive status is: ' . ( $enabled ? light_cyan( 'on' ) : magenta( 'off' ) ) . PHP_EOL;
}

/**
 * Handles the build-prompt command request.
 *
 * @param callable $args The closure that will produce the current interactive request arguments.
 */
function slic_handle_build_prompt( callable $args ) {
	$run_settings_file = slic_toggle_run_file();
	$toggle            = $args( 'toggle', 'on' );

	if ( 'status' === $toggle ) {
		build_prompt_status();

		return;
	}

	$value = 'on' === $toggle ? 1 : 0;
	echo 'Build Prompt status: ' . ( $value ? light_cyan( 'on' ) : magenta( 'off' ) );

	if ( slic_toggle_is_saved( $run_settings_file, 'SLIC_BUILD_PROMPT', $value ) ) {
		return;
	}

	write_env_file( $run_settings_file, [ 'SLIC_BUILD_PROMPT' => $value ], true );
}

/**
 * Prints the current interactive status to screen.
 */
function interactive_status() {
	echo 'Interactive status is: ' . ( is_interactive() ? light_cyan( 'on' ) : magenta( 'off' ) ) . PHP_EOL;
}

/**
 * Returns whether the interactive mode is enabled.
 */
function is_interactive() {
	return (bool) getenv( 'SLIC_INTERACTIVE' );
}

/**
 * Handles the interactive command request.
 *
 * @param callable $args The closure that will produce the current interactive request arguments.
 */
function slic_handle_interactive( callable $args ) {
	$run_settings_file = slic_toggle_run_file();
	$toggle            = $args( 'toggle', 'on' );

	if ( 'status' === $toggle ) {
		interactive_status();

		return;
	}

	$value = 'on' === $toggle ? 1 : 0;
	echo 'Interactive status: ' . ( $value ? light_cyan( 'on' ) : magenta( 'off' ) );

	if ( slic_toggle_is_saved( $run_settings_file, 'SLIC_INTERACTIVE', $value ) ) {
		return;
	}

	write_env_file( $run_settings_file, [ 'SLIC_INTERACTIVE' => $value ], true );
}

/**
 * Updates the stack images by pulling the latest version of each.
 */
function update_stack_images() {
	echo "Updating the stack images..." . PHP_EOL . PHP_EOL;
	slic_realtime()( [ 'pull', '--include-deps' ] );
	echo light_cyan( PHP_EOL . PHP_EOL . "Stack images updated." . PHP_EOL );
}

/**
 * Check if a recognized command's required file exists in the specified directory.
 *
 * @param string $base_command Command name, such as 'composer' or 'npm'.
 * @param string $path         The directory path in which to look for relevantly-required files (e.g. 'package.json').
 *
 * @return bool True if the path is a directory and the command doesn't have a known file requirement or the expected
 *              file does exist. False if the path is not a directory or a recognized command didn't find the
 *              relevantly-required file.
 */
function dir_has_req_build_file( $base_command, $path ) {
	// Bail if doesn't exist or is not a directory.
	if ( ! is_dir( $path ) ) {
		return false;
	}

	if ( 'composer' === $base_command ) {
		$req_file = 'composer.json';
	} elseif ( 'npm' === $base_command ) {
		$req_file = 'package.json';
	}

	// We don't know if we should handle so assume we should.
	if ( empty( $req_file ) ) {
		return true;
	}

	return is_file( rtrim( $path, '\\/' ) . '/' . $req_file );
}

/**
 * Maybe run the install process (e.g. Composer, NPM) on a given target.
 *
 * @param string $base_command    Base command to run.
 * @param string $target          Target to potentially run composer install against.
 * @param array  $sub_directories Sub directories to prompt for additional execution.
 *
 * @return array Result of command execution.
 */
function maybe_build_install_command_pool( $base_command, $target, array $sub_directories = [] ) {
	// Only prompt if the target itself has has been identified as available to build. If any subs need to build, will auto-try.
	// Use get_project_local_path() so that theme targets resolve to SLIC_THEMES_DIR instead of SLIC_PLUGINS_DIR.
	if ( dir_has_req_build_file( $base_command, get_project_local_path( $target ) ) ) {
		$run = ask(
			PHP_EOL . yellow( $target . ':' ) . " Would you like to run the {$base_command} install processes for this plugin?",
			'yes'
		);
	}

	if ( empty( $run ) ) {
		// Do not run the command on sub-directories if not running on the target.
		return [];
	}

	$subdirs_to_build = array_reduce( $sub_directories, static function ( array $buffer, $sub_directory ) use (
		$base_command,
		$target
	) {
		$subdir_path = get_project_local_path( "{$target}/{$sub_directory}" );
		if ( dir_has_req_build_file( $base_command, $subdir_path ) ) {
			$buffer[] = $sub_directory;
		}

		return $buffer;
	}, [] );

	return count( $subdirs_to_build ) ? build_command_pool( $base_command, [ 'install' ], $sub_directories, $target ) : [];
}

/**
 * Run a command using the appropriate service.
 *
 * If any subdirectories are provided and are available in the target, then the user will be prompted to run the same
 * command on those subdirectories.
 *
 * @param string        $base_command    The base service command to run, e.g. `npm`, `composer`, etc.
 * @param array<string> $command         The command to run, e.g. `['install','--save-dev']` in array format.
 * @param array<string> $sub_directories Sub directories to prompt for additional execution.
 * @param string        $using           An optional target to use in place of the specified one.
 *
 * @return array The built command pool.
 */
function build_command_pool( $base_command, array $command, array $sub_directories = [], $using = null ) {
	$using_alias = $using;
	$using       = $using ?: slic_target();
	$targets     = [];

	// If applicable, include target plugin before subdirectory plugins.
	// Use get_project_local_path() so that theme targets resolve to SLIC_THEMES_DIR.
	$path = get_project_local_path( $using );
	if ( dir_has_req_build_file( $base_command, $path ) ) {
		$targets[] = 'target';
	}

	// Prompt for execution within subdirectories, if enabled.
	if ( getenv( 'SLIC_BUILD_SUBDIR' ) ) {
		foreach ( $sub_directories as $dir ) {
			$sub_target = $using_alias ? "{$using_alias}/{$dir}" : "{$using}/{$dir}";

			$question = PHP_EOL . yellow( $sub_target . ':' ) . " Would you like to run the {$base_command} command against {$sub_target}?";
			if (
				dir_has_req_build_file( $base_command, get_project_local_path( $sub_target ) )
				&& ask( $question, 'yes' )
			) {
				$targets[] = $dir;
			}
		}
	}

	// Build the command process.
	$command_process = static function ( $target, $subnet = '' ) use ( $using, $using_alias, $base_command, $command ) {
		$target_name = $using_alias ?: $target;
		$workdir_target = $using;

		// If the command is wrapped in a bash -c "", then let's not spit out the bash -c "" part.
		if ( preg_match( '/bash -c "(.*)"/', $base_command, $results ) ) {
			$friendly_base_command = $results[1];
		} else {
			$friendly_base_command = $base_command;
		}

		// If the command is executing a dynamic script in the scripts directory, grab the command name.
		if ( preg_match( '!\. /slic-scripts/(\..*.sh)!', $friendly_base_command, $results ) ) {
			$file                  = escapeshellarg( SLIC_ROOT_DIR . '/' . trim( getenv( 'SLIC_SCRIPTS' ),
					'.' ) . '/' . $results[1] );
			$friendly_base_command = shell_exec( "tail -n 1 {$file}" );
		}

		$prefix = "{$friendly_base_command}:" . light_cyan( $target_name );

		// Execute command as the parent.
		if ( 'target' !== $target ) {
			$workdir_target = "{$using}/{$target}";
			slic_switch_target( $workdir_target );
			$sub_target_name = $using_alias ? "{$using_alias}/{$target}" : $target;
			$prefix          = "{$friendly_base_command}:" . yellow( $sub_target_name );
		}

		putenv( "SLIC_TEST_SUBNET={$subnet}" );

		$status = slic_passive()( array_merge( [
			'exec',
			'-T',
			'--user',
			escapeshellarg( getenv( 'SLIC_UID' ) . ':' . getenv( 'SLIC_GID' ) ),
			'--workdir',
			escapeshellarg( get_project_container_path( $workdir_target ) ),
			'slic',
			$base_command
		], $command ), $prefix );

		if ( 'target' !== $target ) {
			slic_switch_target( $using );
		}

		return $status;
	};

	$pool = [];

	// Build the pool with a target/container/command-specific key.
	foreach ( $targets as $target ) {
		$clean_command = implode( ' ', $command );

		$pool["{$target}:{$base_command}:{$clean_command}"] = [
			'target'    => $target,
			'container' => $base_command,
			'command'   => $command,
			'process'   => $command_process,
		];
	}

	return $pool;
}

/**
 * Executes a pool of commands in parallel.
 *
 * @param array $pool Pool of processes to execute in parallel.
 *                    $pool[] = [
 *                    'target'    => (string) Slic target.
 *                    'container' => (string) Container on which to execute the command.
 *                    'command'   => (array) The command to run, e.g. `['install', '--save-dev']` in array format.
 *                    'process'   => (closure) The function to execute for each Slic target.
 *                    ]
 *
 * @return int Result of combined command execution.
 */
function execute_command_pool( $pool ) {
	if ( ! $pool ) {
		return 0;
	}

	$using = slic_target();

	if ( count( $pool ) > 1 ) {
		$status = parallel_process( $pool );
		slic_switch_target( $using );

		return $status;
	}

	$pool_item = reset( $pool );

	return $pool_item['process']( $pool_item['target'] );
}

/**
 * Returns an array of arguments to correctly run a wp-cli command in the slic stack.
 *
 * @param array<string> $command      The wp-cli command to run, anything after the `wp`; e.g. `['plugin', 'list']`.
 * @param bool          $requirements Whether to ensure the requirements to run a cli command are met or not.
 *
 * @return array<string> The complete command arguments, ready to be used in the `slic` or `slic_realtime` functions.
 */
function cli_command( array $command = [], $requirements = false ) {
	if ( $requirements ) {
		ensure_wordpress_ready();
	}

	return array_merge( [ 'exec', '--workdir', '/var/www/html', 'slic', 'wp', '--allow-root' ], $command );
}

/**
 * Switches a plugin branch.
 *
 * The function will try to pull, and switch to, the branch from the plugin repository remotes if the branch is not
 * locally available.
 * If the branch is locally available, then the function will switch to the local version of th branch; this might not
 * be up-to-date with the remote: this is done by design as the sync of local and remote branches should be a developer
 * concern.
 *
 * @param string      $branch The name of the branch to switch to, e.g. `release/B20.03`.
 * @param string|null $plugin The slug of the plugin to switch branch for; if not specified, then the current slic
 *                            target will be used.
 */
function switch_plugin_branch( $branch, $plugin = null ) {
	$cwd = getcwd();

	if ( false === $cwd ) {
		echo magenta( "Cannot get current working directory; is it accessible?" . PHP_EOL );
		exit( 1 );
	}

	$plugin     = null === $plugin ? slic_target() : $plugin;
	$plugin_dir = get_project_local_path( $plugin );

	echo light_cyan( "Temporarily using {$plugin}" . PHP_EOL );

	$changed = chdir( $plugin_dir );

	if ( false === $changed ) {
		echo magenta( "Cannot change to directory {$plugin_dir}; is it accessible?" . PHP_EOL );
		exit( 1 );
	}

	$current_branch = check_status_or_exit( process( 'git branch --show-current' ) )( 'string_output' );

	if ( $current_branch === $branch ) {
		// Already on the correct branch.
		return;
	}

	$locally_available = check_status_or_exit( process( 'git branch' ) )( 'output' );

	// Clean up the branch names.
	$locally_available = array_map( static function ( $branch ) {
		return trim( preg_replace( '/^\*\\s+/', '', $branch ) );
	}, $locally_available );

	if ( ! in_array( $branch, $locally_available, true ) ) {
		echo "Branch {$branch} not found locally: checking it out from remotes...";
		$status  = 1;
		$remotes = check_status_or_exit( process( 'git remote' ) )( 'output' );
		foreach ( $remotes as $remote ) {
			// Try fetching from each available remote.
			$command = sprintf( 'git checkout -b %1$s --recurse-submodules %2$s/%1$s', $branch, $remote );
			$status  = process_realtime( $command );
			if ( 0 === $status ) {
				// We're done.
				break;
			}
		}

		if ( 0 !== $status ) {
			// If we could not fetch from any remote we failed.
			echo magenta( "Remote branch fetch failed." . PHP_EOL );
			exit( 1 );
		}
	} else {
		echo "Branch {$branch} found locally: checking it out...";
		$command = 'git checkout --recurse-submodules ' . $branch;
		if ( 0 !== process_realtime( $command ) ) {
			echo magenta( "Branch switch failed." . PHP_EOL );
			exit( 1 );
		}
	}

	// Restore the current working directory to the previous value.
	echo light_cyan( 'Using ' . slic_target() . " once again" . PHP_EOL );
	$restored = chdir( $cwd );

	if ( false === $restored ) {
		echo magenta( "Could not restore working directory {$cwd}" . PHP_EOL );
		exit( 1 );
	}
}

/**
 * If slic itself is out of date, prompt to update repo.
 */
function maybe_prompt_for_repo_update() {
	$remote_version = null;
	$check_date     = null;
	$cli_version    = CLI_VERSION;
	$today          = date( 'Y-m-d' );

	if ( is_file( SLIC_ROOT_DIR . '/.remote-version' ) ) {
		list( $check_date, $remote_version ) = explode( ':', file_get_contents( SLIC_ROOT_DIR . '/.remote-version' ) );
	}

	if ( empty( $remote_version ) || empty( $check_date ) || $today > $check_date ) {
		$current_dir = getcwd();
		chdir( SLIC_ROOT_DIR );

		// Run the git on the PATH slic started with, not one a stack's files set.
		$git  = proc_open( 'git ls-remote --tags origin', [ 1 => [ 'pipe', 'w' ] ], $pipes, null, slic_initial_environment() );
		$tags = explode( "\n", is_resource( $git ) ? (string) stream_get_contents( $pipes[1] ) : '' );
		if ( is_resource( $git ) ) {
			fclose( $pipes[1] );
			proc_close( $git );
		}

		chdir( $current_dir );

		foreach ( $tags as &$tag ) {
			$tag_parts = explode( '/', $tag );
			$tag       = array_pop( $tag_parts );
		}

		natsort( $tags );

		$remote_version = array_pop( $tags );

		file_put_contents( SLIC_ROOT_DIR . '/.remote-version', "{$today}:{$remote_version}" );
	}

	// If the version of the CLI is the same as the most recently built version, bail.
	if ( version_compare( $remote_version, $cli_version, '<=' ) ) {
		return;
	}

	echo magenta( PHP_EOL . "****************************************************************" . PHP_EOL . PHP_EOL );
	echo colorize( "<magenta>Version</magenta> <yellow>{$remote_version}</yellow> <magenta>of slic is available! You are currently</magenta>" . PHP_EOL );
	echo magenta( "running version {$cli_version}. To update, execute the following:" . PHP_EOL . PHP_EOL );
	echo yellow( "                         slic upgrade" . PHP_EOL . PHP_EOL );
	echo magenta( "****************************************************************" . PHP_EOL );
}

/**
 * If slic stack is out of date, prompt for an execution of slic update.
 */
function maybe_prompt_for_stack_update() {
	$build_version = '0.0.1';
	$cli_version   = CLI_VERSION;

	if ( is_file( SLIC_ROOT_DIR . '/.build-version' ) ) {
		$build_version = file_get_contents( SLIC_ROOT_DIR . '/.build-version' );
	}

	// If there isn't a .env.slic.run or a stack registry, this is likely a fresh install. Bail.
	if ( ! file_exists( SLIC_ROOT_DIR . '/.env.slic.run' ) && ! file_exists( slic_stacks_registry_file() ) ) {
		return;
	}

	// If the version of the CLI is the same as the most recently built version, bail.
	if ( version_compare( $build_version, $cli_version, '=' ) ) {
		return;
	}

	echo magenta( PHP_EOL . "****************************************************************" . PHP_EOL . PHP_EOL );
	echo yellow( "                  ____________    ____  __" . PHP_EOL );
	echo yellow( "                  |   ____\   \  /   / |  |" . PHP_EOL );
	echo yellow( "                  |  |__   \   \/   /  |  |" . PHP_EOL );
	echo yellow( "                  |   __|   \_    _/   |  |" . PHP_EOL );
	echo yellow( "                  |  |        |  |     |  |" . PHP_EOL );
	echo yellow( "                  |__|        |__|     |__|" . PHP_EOL . PHP_EOL );
	echo magenta( "Your slic containers are not up to date with the latest version." . PHP_EOL );
	echo magenta( "                  To update, please run:" . PHP_EOL . PHP_EOL );
	echo yellow( "                         slic update" . PHP_EOL . PHP_EOL );
	echo magenta( "****************************************************************" . PHP_EOL );
}

/**
 * Handles the build-subdir command request.
 *
 * @param callable $args The closure that will produce the current subdirectories build arguments.
 */
function slic_handle_build_subdir( callable $args ) {
	$run_settings_file = slic_toggle_run_file();
	$toggle            = $args( 'toggle', 'on' );

	if ( 'status' === $toggle ) {
		build_subdir_status();

		return;
	}

	$value = 'on' === $toggle ? 1 : 0;
	echo 'Build Sub-directories status: ' . ( $value ? light_cyan( 'on' ) : magenta( 'off' ) );

	if ( slic_toggle_is_saved( $run_settings_file, 'SLIC_BUILD_SUBDIR', $value ) ) {
		return;
	}

	write_env_file( $run_settings_file, [ 'SLIC_BUILD_SUBDIR' => $value ], true );
}

/**
 * Prints the current build-subdir status to screen.
 */
function build_subdir_status() {
	$enabled = getenv( 'SLIC_BUILD_SUBDIR' );

	echo 'Sub-directories build status is: ' . ( $enabled ? light_cyan( 'on' ) : magenta( 'off' ) ) . PHP_EOL;
}

/**
 * Build a command pool, suitable to be run using the `execute_command_pool` function, for multiple targets.
 *
 * If any subdirectories are provided and are available in the target, then the user will be prompted to run the same
 * command on those subdirectories.
 *
 * @param array<string> $targets         An array of targets for the command pool; note the targets are NOT validated by
 *                                       this function and the validation should be done by the calling code.
 * @param string        $base_command    The base service command to run, e.g. `npm`, `composer`, etc.
 * @param array<string> $command         The command to run, e.g. `['install','--save-dev']` in array format.
 * @param array<string> $sub_directories Sub directories to prompt for additional execution.
 *
 * @return array The built command pool for all the targets.
 */
function build_targets_command_pool( array $targets, $base_command, array $command, array $sub_directories = [] ) {
	$raw_command_pool = array_combine(
		$targets,
		array_map( static function ( $target ) use ( $base_command, $command, $sub_directories ) {
			return build_command_pool( $base_command, $command, $sub_directories, $target );
		}, $targets )
	);

	// Set the keys correctly to have the command prefixes correctly built.
	$command_pool = [];
	foreach ( $raw_command_pool as $target => $target_pool ) {
		foreach ( $target_pool as $target_key => $process ) {
			$key                  = preg_replace(
				[
					// Main target.
					'/^target:/',
					// Sub-directories.
					'/^([\w\d]+):/'
				],
				[
					// Replace with `<target>:`.
					$target . ':',
					// Replace with `<target>/<subdir>:`.
					$target . '/$1:'
				],
				$target_key
			);
			$command_pool[ $key ] = $process;
		}
	}

	return $command_pool;
}

/**
 * Returns the current target or exits if no target is set.
 *
 * @param string|null $reason The colorized reason why the target should be set.
 *
 * @return string The current target, if set, else the function will exit.
 */
function slic_target_or_fail( $reason = null ) {
	$target = slic_target();

	if ( empty( $target ) ) {
		$reason = $reason
			?: magenta( 'This command requires a target set using the ' )
			   . light_cyan( 'use' )
			   . magenta( ' command.' );
		echo colorize( $reason . PHP_EOL );
		exit( 1 );
	}

	return $target;
}

/**
 * Returns the absolute path to the current target.
 *
 * @param null|string $append_path A relative path to append to the target absolute path.
 *
 * @return string The absolute path to the current target.
 */
function target_absolute_path( $append_path = null ) {
	$full_target_path = get_project_local_path();

	if ( empty( $append_path ) ) {
		return $full_target_path;
	}

	return $full_target_path . '/' . ltrim( $append_path, '\\/' );
}

/**
 * Compiles a list of the current target Codeception suites. The available suites are inferred, as Codeception does,
 * from the available suite configuration files.
 *
 * @return array<string> A list of the available target suites.
 */
function collect_target_suites() {
	// If the command is just `run`, without arguments, then collect the available suites and run them separately.
	$dir_iterator = new \DirectoryIterator( target_absolute_path( 'tests' ) );
	$suitesFilter = new \CallbackFilterIterator( $dir_iterator, static function ( \SplFileInfo $file ) {
		return $file->isFile() && preg_match( '/^.*\\.suite(\\.dist)?\\.yml$/', $file->getBasename() );
	} );
	$suites       = [];
	foreach ( $suitesFilter as $f ) {
		$suites[] = preg_replace( '/^([\\w-]+)\\.suite(\\.dist)?\\.yml$/u', '$1', $f->getBasename() );
	}

	return $suites;
}

/**
 * Returns whether the current system is ARM-based or not.
 *
 * The function will, on first run, create a flag file in
 * the `slic` root directory under the reasonable assumption
 * the architecture will not change on the same machine.
 *
 * @return bool Whether the current system is ARM-based, or not.
 */
function is_arm64() {
	$arm64_architecture_file = __DIR__ . '/../.architecture_arm64';
	$x86_architecture_file   = __DIR__ . '/../.architecture_x86';

	if ( is_file( $arm64_architecture_file ) ) {
		return true;
	}

	if ( is_file( $x86_architecture_file ) ) {
		return false;
	}

	$is_64bit = PHP_INT_SIZE === 8;

	$machine_type = strtolower( php_uname( 'm' ) );

	// Non 64bit machines are not supported.
	$is_arm64 = $is_64bit
	            && ( strpos( $machine_type, 'aarch64' ) !== false || strpos( $machine_type, 'arm64' ) !== false );

	if ( $is_arm64 ) {
		touch( $arm64_architecture_file );

		return true;
	}

	touch( $x86_architecture_file );

	return false;
}

/**
 * Depending on the machine architecture, use an x86 or arm64
 * standalone Chrome container.
 *
 * @return void The function does not return any value and will
 *              have the side effect of setting up environment
 *              vars related to the current architecture.
 *
 * @see is_arm64() Used to detect the architecture.
 */
function setup_architecture_env() {
	if ( is_arm64() ) {
		putenv( 'SLIC_ARCHITECTURE=arm64' );
		putenv( 'SLIC_CHROME_IMAGE=seleniarm/standalone-chromium:4.20.0-20240427' );
	} else {
		putenv( 'SLIC_ARCHITECTURE=x86' );
		putenv( 'SLIC_CHROME_IMAGE=selenium/standalone-chrome:3.141.59' );
	}
}

/**
 * Creates and returns the path to the cache directory root or a path in it.
 *
 * Directories part of the path will be recursively created.
 *
 * @param string $path   The path, relative to the cache directory root directory, to return the cache absolute path
 *                       for.
 * @param bool   $create Whether the directory required should be created if not present or not.
 *
 * @return string The absolute path to the created directory or file.
 */
function cache( $path = '/', $create = true ) {
	$cache_root_dir = __DIR__ . '/../.cache';

	if ( ! is_dir( $cache_root_dir ) && ! mkdir( $cache_root_dir, 0755, true ) && ! is_dir( $cache_root_dir ) ) {
		echo magenta( "Failed to create cache root directory {$cache_root_dir}." );
		exit( 1 );
	}

	$cache_root_dir = realpath( $cache_root_dir );

	if ( empty( $cache_root_dir ) ) {
		echo magenta( "Failed to resolve cache root directory real path." );
		exit( 1 );
	}

	$dir_sep   = DIRECTORY_SEPARATOR;
	$full_path = rtrim( realpath( $cache_root_dir ) . $dir_sep . ltrim( $path, $dir_sep ), $dir_sep );
	// If the last dot is closer to the end of the string than the last forward slash, assume it's a file.
	$last_dir_sep_end_offset = strpos( strrev( $full_path ), $dir_sep );
	$is_file                 = strpos( strrev( $full_path ), '.' ) < $last_dir_sep_end_offset;
	$dir_path                = $is_file ? substr( $full_path, 0, - $last_dir_sep_end_offset ) : $full_path;

	if ( ! is_dir( $dir_path ) && ! mkdir( $dir_path ) && ! is_dir( $dir_path ) ) {
		echo magenta( "Failed to create cache directory $dir_path." );
		exit( 1 );
	}

	return $full_path;
}

/**
 * Sets up the environment variables related to the database.
 *
 * Specifically, the function will use MySQL 5.5.62 image when the PHP version used by `slic` is 7.4
 * unless the env var `SLIC_DB_NO_MIN` is set to a non-empty value or the `SLIC_DB_IMAGE` env var
 * is set to point to a specific database image.
 *
 * @since TBD
 *
 * @return void
 */
function setup_db_env() {
	$php_version = getenv( 'SLIC_PHP_VERSION' ) ?: '7.4';

	if ( $php_version !== '7.4' ) {
		// MySQL 5.5 is only used for PHP 7.4.
		return;
	}

	// Was a db image explicitly set?
	$mysql_image = getenv( 'SLIC_DB_IMAGE' ) ?: null;

	if ( $mysql_image ) {
		// The db image was explicitly set, we're not overriding it.
		return;
	}

	$db_no_min = getenv( 'SLIC_DB_NO_MIN' ) ?: false;

	if ( $db_no_min ) {
		// The env var not to use the minimum db image was set, we're not overriding it.
		return;
	}

	/*
	 * Use the latest version of the minimum database version supported by WordPress.
	 * The image only comes in linux/amd64, so we need to use the x86 image.
	 * arm64 machines that cannot run it will fail at the docker level with a message.
	 * The function is not trying to guess what combination of architecture and OS will
	 * support it, and it should not.
	 */
	putenv( 'SLIC_DB_IMAGE=mysql:5.5.62' );
	putenv( 'SLIC_DB_PLATFORM=linux/amd64' );
	// MySQL 5.5 does not have the healthcheck.sh script, use mysqlshow instead.
	$mysql_root_password = getenv( 'MYSQL_ROOT_PASSWORD' ) ?: 'root';
	putenv( 'SLIC_DB_HEALTHCHECK=mysqlshow -u root -p' . $mysql_root_password . ' test' );
}

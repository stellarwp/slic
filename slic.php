<?php

// Load the color functions.
require_once __DIR__ . '/src/utils.php';

// Detect if uopz extension is intercepting exit() calls, which breaks command execution flow.
if ( extension_loaded( 'uopz' ) && ! ini_get( 'uopz.exit' ) ) {
	echo \StellarWP\Slic\red( 'Error: The uopz extension is preventing exit() from working.' . PHP_EOL );
	echo \StellarWP\Slic\red( 'Set uopz.exit=1 in your php.ini or run: php -d uopz.exit=1 slic' . PHP_EOL );
	echo \StellarWP\Slic\red( 'See: https://www.php.net/manual/en/uopz.configuration.php#ini.uopz.exit' . PHP_EOL );

	// Re-enable exit for this process, then terminate.
	if ( PHP_VERSION_ID < 80400 ) {
		uopz_allow_exit( true );
	} else {
		uopz_unset_return( 'exit' );
		uopz_unset_return( 'die' );
	}

	exit( 1 );
}

// Requires the function files we might need.
require_once __DIR__ . '/src/includes.php';

use StellarWP\Slic\Cache; use function StellarWP\Slic\args;
use function StellarWP\Slic\cli_header;
use function StellarWP\Slic\colorize;
use function StellarWP\Slic\maybe_prompt_for_repo_update;
use function StellarWP\Slic\maybe_prompt_for_stack_update;
use function StellarWP\Slic\root;
use function StellarWP\Slic\setup_slic_env;
use function StellarWP\Slic\slic_is_teardown_command;

$cli_name = 'slic';
require_once __DIR__ . '/version.php';

/*
 * Parse global flags BEFORE argument parsing to avoid them being treated as commands.
 *
 * This two-pass loop allows global flags like --stack and -q to appear anywhere in the command line,
 * providing flexibility in command invocation (e.g., both "slic --stack=/path shell" and "slic shell --stack=/path" work).
 *
 * Global flags are removed from $argv before the args() function processes the remaining arguments.
 */
global $SLIC_STACK_OVERRIDE;
$SLIC_STACK_OVERRIDE = null;

// Track indices to remove after iteration
$indices_to_remove = [];
$is_quiet = false;
$stack_flag_count = 0; // Track duplicate --stack flags

foreach ( $argv as $index => $arg ) {
	// Everything after a standalone `--` belongs to the subcommand, as `slic dc run ... -- --stack=x`.
	if ( '--' === $arg ) {
		break;
	}
	// Handle --stack=<path> syntax
	if ( strpos( $arg, '--stack=' ) === 0 ) {
		$stack_flag_count++;
		// Extract the path value after '--stack=' (8 characters: length of '--stack=')
		$SLIC_STACK_OVERRIDE = substr( $arg, 8 );
		if ( empty( $SLIC_STACK_OVERRIDE ) ) {
			echo colorize( "<magenta>Error: --stack requires a path argument</magenta>" . PHP_EOL );
			echo colorize( "Usage: slic --stack=<path> <command> or slic --stack <path> <command>" . PHP_EOL );
			exit( 1 );
		}
		$indices_to_remove[] = $index;
	}
	// Handle --stack <path> syntax (two separate arguments)
	elseif ( $arg === '--stack' ) {
		$stack_flag_count++;
		/*
		 * Check if the next argument exists and is not a flag.
		 * We check for '--' prefix to identify flags, allowing paths that start with a single hyphen
		 * (e.g., "-mypath" is valid, but "--help" is a flag).
		 */
		if ( isset( $argv[ $index + 1 ] ) && strpos( $argv[ $index + 1 ], '--' ) !== 0 ) {
			$SLIC_STACK_OVERRIDE = $argv[ $index + 1 ];
			// Mark both --stack and the path for removal
			$indices_to_remove[] = $index;
			$indices_to_remove[] = $index + 1;
		} else {
			// --stack flag present but no valid path provided
			echo colorize( "<magenta>Error: --stack requires a path argument</magenta>" . PHP_EOL );
			echo colorize( "Usage: slic --stack=<path> <command> or slic --stack <path> <command>" . PHP_EOL );
			exit( 1 );
		}
	}
	// Handle -q (quiet) flag
	elseif ( $arg === '-q' ) {
		$is_quiet = true;
		$indices_to_remove[] = $index;
	}
}

// Warn if duplicate --stack flags were provided
if ( $stack_flag_count > 1 ) {
	// On STDERR: `completion show` prints a script meant to be redirected to a file.
	fwrite( STDERR, colorize( "<yellow>Warning: Multiple --stack flags detected. Using the last one: {$SLIC_STACK_OVERRIDE}</yellow>" . PHP_EOL ) );
}

// Validate the stack path exists if --stack was provided
if ( null !== $SLIC_STACK_OVERRIDE ) {
	// Store the original path for error messages
	$original_stack_path = $SLIC_STACK_OVERRIDE;

	// Expand relative paths and handle tilde (~) expansion
	if ( '~' === $SLIC_STACK_OVERRIDE[0] ) {
		$home = getenv( 'HOME' );
		if ( false !== $home ) {
			$SLIC_STACK_OVERRIDE = $home . substr( $SLIC_STACK_OVERRIDE, 1 );
		}
	}

	// Convert to absolute path if relative: a Windows drive (C:\, C:/) or UNC (\\server) path is absolute too.
	if ( '/' !== $SLIC_STACK_OVERRIDE[0] && ! preg_match( '/^(?:[A-Za-z]:[\\\\\/]|\\\\\\\\)/', $SLIC_STACK_OVERRIDE ) ) {
		$SLIC_STACK_OVERRIDE = getcwd() . '/' . $SLIC_STACK_OVERRIDE;
	}

	// Check if this is a stack ID with @ format (worktree); an existing path whose name contains @ is a regular path.
	$is_stack_id = strpos( $SLIC_STACK_OVERRIDE, '@' ) !== false && false === realpath( $SLIC_STACK_OVERRIDE );

	if ( $is_stack_id ) {
		// Stack ID format: /base/path@worktree-dir; the base path can contain @, a worktree directory name cannot.
		// Whether it is a registered stack is checked when the stack is resolved.
		$at           = strrpos( $SLIC_STACK_OVERRIDE, '@' );
		$base_path    = substr( $SLIC_STACK_OVERRIDE, 0, $at );
		$worktree_dir = substr( $SLIC_STACK_OVERRIDE, $at + 1 );

		// Validate that both components are non-empty
		if ( empty( $base_path ) || empty( $worktree_dir ) ) {
			echo colorize( "<magenta>Error: Invalid stack ID format - both base path and worktree directory are required</magenta>" . PHP_EOL );
			echo colorize( "Stack ID provided: {$original_stack_path}" . PHP_EOL );
			echo colorize( "Expected format: /base/path@worktree-directory" . PHP_EOL );
			echo colorize( "Examples:" . PHP_EOL );
			echo colorize( "  /Users/Alice/project@feature-branch" . PHP_EOL );
			echo colorize( "  ~/work/tec@bugfix-123" . PHP_EOL );
			exit( 1 );
		}
	} else {
		// Regular filesystem path
		// Normalize the path (remove .., ., etc.)
		$real_stack_path = realpath( $SLIC_STACK_OVERRIDE );

		// A registered stack whose directory is gone is named by its ID, so it can still be stopped.
		if ( false === $real_stack_path ) {
			require_once __DIR__ . '/src/stacks.php';
			$stack_path_id   = rtrim( $SLIC_STACK_OVERRIDE, '/' ) ?: '/';
			$real_stack_path = array_key_exists( $stack_path_id, \StellarWP\Slic\slic_stacks_list() ) ? $stack_path_id : false;
		}
		$SLIC_STACK_OVERRIDE = $real_stack_path;
		unset( $real_stack_path, $stack_path_id );

		// Check if the path exists
		if ( false === $SLIC_STACK_OVERRIDE ) {
			echo colorize( "<magenta>Error: The path specified with --stack does not exist</magenta>" . PHP_EOL );
			echo colorize( "Path provided: {$original_stack_path}" . PHP_EOL );
			exit( 1 );
		}
	}
}

// Remove the global flags from argv
foreach ( $indices_to_remove as $index ) {
	unset( $argv[ $index ] );
}
if ( ! empty( $indices_to_remove ) ) {
	$argv = array_values( $argv );
	$argc = count( $argv );
}

// Set up the argument parsing function.
$args = args( [
	'subcommand',
	'...',
] );

// `completion show` prints a script meant to be redirected to a file, so it prints nothing else.
$is_completion_show = array_slice( $argv, 1, 2 ) === [ 'completion', 'show' ];
if ( $is_completion_show ) {
	define( 'SLIC_NO_MIGRATION', true );
}

// If the run-time option `-q`, for "quiet", is specified, then do not print the header.
if (
	$is_quiet
	|| ( in_array( 'exec', $argv, true ) && ! in_array( 'help', $argv, true ) )
	|| $is_completion_show
) {
	// Define a const commands will be able to check for quietness.
	define( 'SLIC_QUIET', true );
} else {
	echo cli_header( $cli_name, $argc < 2 || $argv[1] === 'help', $cli_header_extra ?? null );
}

define( 'SLIC_ROOT_DIR', __DIR__ );

// Stopping must work when the stack slic starts in, such as the only one registered, has lost its directories.
setup_slic_env( SLIC_ROOT_DIR, false, null, slic_is_teardown_command( $argv ) );

// Start the cache.
global $slic_cache;
$slic_cache = new Cache();


$help_message_template = <<< HELP
» Learn how to use <light_cyan>slic</light_cyan> at <yellow>https://github.com/stellarwp/slic</yellow>

Available commands:
-------------------
<yellow>Popular:</yellow>
  <light_cyan>composer</light_cyan>       Runs a Composer command in the stack.
  <light_cyan>help</light_cyan>           Displays this help message.
  <light_cyan>here</light_cyan>           Sets the current plugins directory to be the one used by slic.
  <light_cyan>info</light_cyan>           Displays information about the slic tool.
  <light_cyan>logs</light_cyan>           Displays the current stack logs.
  <light_cyan>npm</light_cyan>            Runs an npm command in the stack using the version of node specified by .nvmrc.
  <light_cyan>phpcbf</light_cyan>         Runs PHP Code Beautifier and Fixer within the current <light_cyan>use</light_cyan> target.
  <light_cyan>phpcs</light_cyan>          Runs PHP_CodeSniffer within the current <light_cyan>use</light_cyan> target.
  <light_cyan>restart</light_cyan>        Restarts containers in the stack.
  <light_cyan>run</light_cyan>            Runs a Codeception test in the stack, the equivalent to <light_cyan>'codecept run ...'</light_cyan>.
  <light_cyan>shell</light_cyan>          Opens a shell in the `slic` container.
  <light_cyan>stack</light_cyan>          Manages multiple slic stacks (list, stop, info).
  <light_cyan>start</light_cyan>          Starts containers in the stack.
  <light_cyan>stop</light_cyan>           Stops containers in the stack.
  <light_cyan>use</light_cyan>            Sets the plugin to use in the tests.
  <light_cyan>using</light_cyan>          Returns the current <light_cyan>use</light_cyan> target.
  <light_cyan>wp</light_cyan>             Runs a wp-cli command or opens a `wp-cli shell` in the stack.
  <light_cyan>xdebug</light_cyan>         Activates and deactivates XDebug in the stack, returns the current XDebug status or sets its values.
  <light_cyan>pcov</light_cyan>           Activates and deactivates PCOV in the stack, or returns the current PCOV status.
  <light_cyan>playwright</light_cyan>     Runs Playwright commands in the stack.

Type <light_cyan>{$cli_name} <command> help</light_cyan> for info about each command.
Global option: <yellow>--stack=<path></yellow> to target a specific stack.
HELP;

$help_advanced_message_template = <<< HELP
<yellow>Advanced:</yellow>
  <light_cyan>airplane-mode</light_cyan>  Activates or deactivates the airplane-mode plugin.
  <light_cyan>build-prompt</light_cyan>   Activates or deactivates whether or not composer/npm build prompts should be provided.
  <light_cyan>build-stack</light_cyan>    Builds the stack containers that require it, or builds a specific service image.
  <light_cyan>build-subdir</light_cyan>   Activates or deactivates whether or not composer/npm build should apply to sub-directories.
  <light_cyan>cache</light_cyan>          Activates and deactivates object cache support, returns the current object cache status.
  <light_cyan>cc</light_cyan>             Runs a Codeception command in the stack, the equivalent of <light_cyan>'codecept ...'</light_cyan>.
  <light_cyan>cli</light_cyan>            Runs a wp-cli command or opens a `wp-cli shell` in the stack; alias of `wp`.
  <light_cyan>completion</light_cyan>     Manage shell completion (install, show).
  <light_cyan>composer-cache</light_cyan> Sets or shows the composer cache directory.
  <light_cyan>config</light_cyan>         Prints the stack configuration as interpolated from the environment.
  <light_cyan>debug</light_cyan>          Activates or deactivates {$cli_name} debug output or returns the current debug status.
  <light_cyan>down</light_cyan>           Tears down the stack; alias of `stop`.
  <light_cyan>dc</light_cyan>             Runs a docker compose command in the stack.
  <light_cyan>exec</light_cyan>           Runs a bash command in the stack.
  <light_cyan>group</light_cyan>          Create or remove group of targets for the current plugins directory.
  <light_cyan>host-ip</light_cyan>        Returns the IP Address of the host machine from the container perspective.
  <light_cyan>init</light_cyan>           Initializes a plugin for use in slic.
  <light_cyan>interactive</light_cyan>    Activates or deactivates interactivity of {$cli_name} commands.
  <light_cyan>mysql</light_cyan>          Opens a mysql shell in the database service.
  <light_cyan>ps</light_cyan>             Lists the containers part of {$cli_name} stack.
  <light_cyan>php-version</light_cyan>    Sets or shows the PHP version of the stack.
  <light_cyan>reset</light_cyan>          Resets {$cli_name} to the initial state as configured by the env files.
  <light_cyan>site-cli</light_cyan>       Waits for WordPress to be correctly set up to run a wp-cli command in the stack.
  <light_cyan>ssh</light_cyan>            Opens a shell in the `slic` container; alias of `shell`.
  <light_cyan>target</light_cyan>         Runs a set of commands on a set of targets.
  <light_cyan>up</light_cyan>             Starts containers in the stack; alias of `start`.
  <light_cyan>update</light_cyan>         Updates the tool and the images used in its services.
  <light_cyan>upgrade</light_cyan>        Upgrades the {$cli_name} repo.
  <light_cyan>update-dump</light_cyan>    Updates a SQL dump.sql for acceptance testing by importing, upgrading, and re-exporting it.
  <light_cyan>worktree</light_cyan>       Manages git worktrees with dedicated stacks.
HELP;

$help_message          = colorize( $help_message_template );
$help_advanced_message = colorize( $help_advanced_message_template );

$is_help = args( [ 'help' ], $args( '...' ), 0 )( 'help', false ) === 'help';

$original_subcommand = $args( 'subcommand' );
$subcommand          = $args( 'subcommand', 'help' );

// Both these variables will be used by commands.
$run_settings_file = root( '/.env.slic.run' );
$cli_name          = basename( $argv[0] );

if ( 'help' !== $subcommand ) {
	if ( ! $is_completion_show ) {
		maybe_prompt_for_repo_update();
	}
} else {
	$help_subcommand = $args( '...' );

	if ( $help_subcommand ) {
		$subcommand = $help_subcommand[0];
		$is_help    = true;
	}
}

if ( ! in_array( $subcommand, [ 'help', 'update' ] ) && ! $is_completion_show ) {
	maybe_prompt_for_stack_update();
}

if ( empty( $subcommand ) || $subcommand === 'help' ) {
	echo $help_message . PHP_EOL;
	if ( $original_subcommand ) {
		echo PHP_EOL . $help_advanced_message;
	} else {
		echo colorize( PHP_EOL . "There are a lot more commands. Use <light_cyan>slic help</light_cyan> to see them all!" . PHP_EOL );
	}
	maybe_prompt_for_repo_update();
	maybe_prompt_for_stack_update();
	echo PHP_EOL;
	exit( 0 );
}

/*
 * Resolve command aliases.
 * A map from the user-facing alias to the command that will be actually called.
 */
$aliases = [
	'wp' => 'cli',
];
if ( isset( $aliases[ $subcommand ] ) ) {
	$subcommand = $aliases[ $subcommand ];
}

$subcommand_file = __DIR__ . '/src/commands/' . $subcommand . '.php';
if ( file_exists( $subcommand_file ) ) {
	include_once $subcommand_file;
} else {
	echo colorize( "<magenta>Unknown command: {$subcommand}</magenta>" . PHP_EOL . PHP_EOL );
	echo $help_message . PHP_EOL;
	maybe_prompt_for_repo_update();
	maybe_prompt_for_stack_update();
	echo PHP_EOL;
	exit( 1 );
}

// Add a break line at the end of each command to avoid dirty terminal issues.
echo PHP_EOL;

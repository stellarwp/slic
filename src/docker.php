<?php
/**
 * docker compose wrapper functions.
 */

namespace StellarWP\Slic;

require_once __DIR__ . '/utils.php';

/**
 * Returns the current Operating System family.
 *
 * @return string The human-readable name of the OS PHP is running on. One of `Linux`, `macOS`, `Windows`, `Solaris`,
 *                `BSD` or `Unknown`.
 */
function os() {
	$map = [
		'win' => 'Windows',
		'dar' => 'macOS',
		'lin' => 'Linux',
		'bsd' => 'BSD',
		'sol' => 'Solaris',
	];

	$key = strtolower( substr( PHP_OS, 0, 3 ) );

	return isset( $map[ $key ] ) ? $map[ $key ] : 'Unknown';
}

/**
 * Curried docker compose wrapper.
 *
 * @param array<string> $options A list of options to initialize the wrapper.
 * @param string|null $stack_id The stack to run docker compose for. If null, uses current stack.
 *
 * @return \Closure A closure to actually call docker compose with more arguments.
 */
function docker_compose( array $options = [], $stack_id = null ) {
	setup_id();

	$is_ci = is_ci();

	// Add project name for stack isolation
	$project_name = get_stack_project_name( $stack_id );
	if ( null !== $project_name ) {
		$options = array_merge( [ '-p', $project_name ], $options );
	}

	$host_ip = false;
	if ( ! $is_ci && 'Linux' === os() ) {
		$linux_overrides = stack( '-linux-override' );
		if ( file_exists( $linux_overrides ) ) {
			$options = array_merge( [ '-f', $linux_overrides ], $options );
		}
		// If we're running on Linux, then try to fetch the host machine IP using a command.
		$host_ip = host_ip( 'Linux' );
	}

	$dc_bin = docker_compose_bin();

	if ( null === $stack_id ) {
		$stack_id = slic_loaded_stack();
	}

	return static function ( array $command = [] ) use ( $dc_bin, $options, $host_ip, $is_ci, $stack_id ) {
		docker_compose_check_endpoint( $stack_id, array_merge( $options, $command ) );
		$command = $dc_bin . ' ' . implode( ' ', $options ) . ' ' . implode( ' ', $command );

		if ( ! empty( $host_ip ) ) {
			// Set the host IP address on Linux machines.
			// Set in the environment the command inherits: a host in a `KEY=value command` prefix could name another command.
			putenv( 'XDH=' . ( (string) getenv( 'XDH' ) ?: host_ip() ) );
		}

		if ( ! empty( $stack_id ) ) {
			// Set in the environment the command inherits: Windows cmd.exe cannot run a `KEY=value command` prefix.
			foreach ( xdebug_get_env_vars( $stack_id ) as $key => $value ) {
				putenv( "{$key}={$value}" );
			}
		}

		if ( ! empty( $is_ci ) ) {
			// Disable XDebug in CI context to speed up the builds.
			$command = 'XDE=0 XDEBUG_DISABLE=1 ' . $command;
		}

		return process( $command );
	};
}

/**
 * Returns the subcommand of a list of Compose arguments, past Compose's global options.
 *
 * @param array<string> $arguments The Compose arguments: global options, then the subcommand.
 *
 * @return string|null The subcommand; null if an option Compose may not know comes first, so the subcommand is unknown.
 */
function docker_compose_subcommand( array $arguments ) {
	$with_value = [ '-f', '--file', '-p', '--project-name', '--profile', '--env-file', '--project-directory', '--ansi', '--progress', '--parallel', '--workdir' ];
	$flags      = [ '--compatibility', '--dry-run', '--all-resources', '--verbose', '--no-ansi' ];

	for ( $i = 0, $count = count( $arguments ); $i < $count; $i++ ) {
		$argument = (string) $arguments[ $i ];
		if ( in_array( $argument, $with_value, true ) ) {
			$i++;
		} elseif ( ! in_array( $argument, $flags, true ) && ! in_array( strstr( $argument, '=', true ), $with_value, true ) && ! preg_match( '/^-[fp]./', $argument ) ) {
			return 0 === strpos( $argument, '-' ) ? null : $argument;
		}
	}

	return null;
}

/**
 * Checks a Compose command against the Docker endpoint recorded for its stack, and records the endpoint when the command
 * creates the stack's containers: the stack is torn down there.
 *
 * Exits when the stack's containers were created on another endpoint than the current one, unless the command only reads
 * or brings the stack down.
 *
 * @param string|null   $stack_id  The stack the command runs for. If null, the stack whose settings slic loaded.
 * @param array<string> $arguments The Compose arguments: global options, then the subcommand.
 */
function docker_compose_check_endpoint( $stack_id, array $arguments ) {
	$subcommand = docker_compose_subcommand( $arguments );
	if ( in_array( $subcommand, [ 'down', 'ps', 'logs', 'config', 'ls', 'version', 'top', 'images', 'port' ], true ) ) {
		return;
	}

	$stack_id = $stack_id ?: slic_loaded_stack();
	if ( $stack_id ) {
		// A subcommand slic cannot read may create containers: recording where they are is what lets them be brought down.
		slic_stacks_record_docker_endpoint( $stack_id, null === $subcommand || in_array( $subcommand, [ 'up', 'run', 'create', 'scale', 'watch' ], true ) );
	}
}

/**
 * Returns the file path of the WordPress root directory in the WordPress container.
 *
 * @param string $path The path to append to the WordPress root directory path.
 *
 * @return string The absolute path to a directory or file in the WordPress container.
 */
function wordpress_container_root_dir( $path = '/' ) {
	return '/var/www/html/' . ltrim( $path, '\\/' );
}

/**
 * Sets up and returns a wp-cli pre-process, ready to run wp-cli commands in the stack.
 *
 * @return \Closure The wp-cli pre-process, ready to accept an array of commands to run, the `wp` command is not
 *                 required.
 */
function cli() {
	$service     = is_ci() ? 'cli' : 'cli_debug';
	$stack_array = slic_stack_array();

	return docker_compose( array_merge( $stack_array, [ 'run', $service, '--allow-root' ] ) );
}

/**
 * Returns the URL at which the `wordpress` service will be reachable on localhost.
 *
 * Depending on whether the current context is a CI one or not, the URL will vary.
 *
 * @return string The URL at which the `wordpress` service can be reached.
 */
function wordpress_url() {
	if ( is_ci() ) {
		return 'http://tec.test';
	}

	$config = check_status_or_exit( docker_compose( slic_stack_array() )( [ 'config' ] ) )( 'string_output' );

	preg_match( '/wordpress_debug:.*?ports:.*?(?<port>\\d+):80\\/tcp/us', $config, $m );

	if ( ! isset( $m['port'] ) ) {
		echo PHP_EOL . "❌ <red>Could not read the 'wordpress_debug' service localhost port from the stack " .
		     "configuration:" . PHP_EOL . $config;
		exit( 1 );
	}

	return 'http://localhost:' . (int) $m['port'];
}

/**
 * Returns the stack to run depending on the current run context.
 *
 * @param string $postfix      A postfix to use for the stack file, it will be inserted between the file base name and
 *                             the `.yml` file extension.
 *
 * @return string The path to the docker compose stack file to run, depending on the run context.
 */
function stack( $postfix = '' ) {
	$root_dir     = dirname( __DIR__ );
	$test_dir    = $root_dir . '/test';
	$run_context = run_context();
	switch ( $run_context ) {
		case 'slic':
			$stack = $root_dir . '/slic-stack' . $postfix . '.yml';
			break;
		default:
		case 'default':
		case 'ci':
			$stack = $test_dir . '/activation-stack' . $postfix . '.yml';
			break;
	}

	return $stack;
}

/**
 * Builds a collection of docker compose yaml files for spinning up a stack.
 *
 * Typically, this would be slic-stack.yml for plugin-only setups, but if running in site mode, it adds slic-stack.site.yml.
 *
 * @param bool $filenames_only Return only the files part of the stack, without including option flags.
 * @param string|null $stack_id The stack identifier to use. If null, uses current stack.
 *
 * @return string[] Array of docker compose arguments indicating the files that should be used to initialize the stack.
 */
function slic_stack_array( $filenames_only = false, $stack_id = null ) {
	$file_prefix = $filenames_only ? '' : '-f';
	$quote       = $filenames_only ? '' : '"';
	$base_stack  = stack();
	$stack_array = [ $file_prefix, $quote . $base_stack . $quote ];

	if ( slic_uses_site_root() ) {
		$stack_array[] = $file_prefix;
		$stack_array[] = $quote . stack( '.site' ) . $quote;
	}

	// Load stacks.php if needed for worktree detection
	if ( ! function_exists( 'slic_stacks_is_worktree' ) ) {
		require_once __DIR__ . '/stacks.php';
	}

	// Add worktree override if current stack is a worktree
	if ( ! function_exists( 'slic_current_stack' ) ) {
		require_once __DIR__ . '/slic.php';
	}

	// Use provided stack_id or fall back to current stack
	if ( null === $stack_id ) {
		$stack_id = slic_loaded_stack();
	}

	// Without a container path, which only teardown goes on without, the worktree would be mounted over all of wp-content.
	if ( $stack_id && slic_stacks_is_worktree( $stack_id ) && getenv( 'SLIC_WORKTREE_CONTAINER_PATH' ) ) {
		$stack_array[] = $file_prefix;
		$stack_array[] = $quote . stack( '.worktree' ) . $quote;
	}

	return array_values( array_filter( $stack_array ) );
}

/**
 * Executes a docker compose command in real time, printing the output as produced by the command.
 *
 * @param array<string> $options A list of options to initialize the wrapper.
 * @param bool $is_realtime Whether the command should be run in real time (true) or passively (false).
 * @param string|null $stack_id The stack to run docker compose for. If null, uses current stack.
 *
 * @return \Closure A closure that will run the process in real time and return the process exit status.
 */
function docker_compose_process( array $options = [], $is_realtime = true, $stack_id = null ) {
	setup_id();

	$is_ci = is_ci();

	// Add project name for stack isolation
	$project_name = get_stack_project_name( $stack_id );
	if ( null !== $project_name ) {
		$options = array_merge( [ '-p', $project_name ], $options );
	}

	$host_ip = false;
	if ( ! $is_ci && 'Linux' === os() ) {
		$linux_override = stack( '-linux-override' );
		if ( file_exists( $linux_override ) ) {
			$options = array_merge( [ '-f', $linux_override ], $options );
		}
		// If we're running on Linux, then try to fetch the host machine IP using a command.
		$host_ip = host_ip( 'Linux' );
	}

	return static function ( array $command = [], $prefix = null ) use ( $options, $host_ip, $is_ci, $is_realtime, $stack_id ) {
		if ( $is_ci || ! is_interactive() ) {
			$no_tty_map = [
				'exec' => [ '-T' ],
				'logs' => [ '--no-color' ],
				'run'  => [ '-T' ],
			];
			/*
			 * In CI context, or if the command is not interactive, we want to disable pseudo-TTY allocation and set
			 * some other options for some commands.
			 */
			$subcommand = array_shift( $command );
			$var = $no_tty_map[ $subcommand ] ?? [];
			$command = array_unique( array_merge( [ $subcommand ], $var, $command ) );
		}

		docker_compose_check_endpoint( $stack_id, array_merge( $options, $command ) );
		$command = docker_compose_bin() . ' ' . implode( ' ', $options ) . ' ' . implode( ' ', $command );

		if ( ! empty( $host_ip ) ) {
			// Set the host IP address on Linux machines.
			// Set in the environment the command inherits: a host in a `KEY=value command` prefix could name another command.
			putenv( 'XDH=' . ( (string) getenv( 'XDH' ) ?: host_ip() ) );
		}

		if ( ! empty( $stack_id ) ) {
			// Set in the environment the command inherits: Windows cmd.exe cannot run a `KEY=value command` prefix.
			foreach ( xdebug_get_env_vars( $stack_id ) as $key => $value ) {
				putenv( "{$key}={$value}" );
			}
		}

		if ( ! empty( $is_ci ) ) {
			// Disable XDebug in CI context to speed up the builds.
			$command = 'XDE=0 ' . $command;
		}

		return $is_realtime ? process_realtime( $command ) : process_passive( $command, $prefix );
	};
}

/**
 * Executes a docker compose command in passive mode, printing the output as produced by the command.
 *
 * This approach is used for commands that can be run in a parallel or forked process without interactivity.
 *
 * @param array<string> $options A list of options to initialize the wrapper.
 * @param string|null $stack_id The stack to run docker compose for. If null, uses current stack.
 *
 * @return \Closure A closure that will run the process in real time and return the process exit status.
 */
function docker_compose_passive( array $options = [], $stack_id = null ) {
	return docker_compose_process( $options, false, $stack_id );
}

/**
 * Executes a docker compose command in real time, printing the output as produced by the command.
 *
 * @param array<string> $options A list of options to initialize the wrapper.
 * @param string|null $stack_id The stack to run docker compose for. If null, uses current stack.
 *
 * @return \Closure A closure that will run the process in real time and return the process exit status.
 */
function docker_compose_realtime( array $options = [], $stack_id = null ) {
	return docker_compose_process( $options, true, $stack_id );
}

/**
 * Returns the path to the docker binary.
 *
 * Unless the `SLIC_DOCKER_BIN` environment variable is set, we'll use the default `docker` command.
 *
 * @return string
 */
function docker_bin(): string {
	return (string) getenv( 'SLIC_DOCKER_BIN' ) ?: 'docker';
}

/**
 * Returns the path to the docker compose binary.
 *
 * Newer versions of Docker include the `docker compose` command instead of a separate `docker-compose`.
 * Most CIs have the newer version of Docker that includes the `docker compose` command, but will also include the
 * outdated `docker-compose` command for back-compatibility.
 * Unless the `SLIC_DOCKER_COMPOSE_BIN` environment variable is set, we'll use the newer `docker compose` command.
 *
 * @return string
 */
function docker_compose_bin(): string {
	return (string) getenv( 'SLIC_DOCKER_COMPOSE_BIN' ) ?: docker_bin() . ' compose';
}

/**
 * Gets the Docker Compose project name for a stack.
 *
 * @param string|null $stack_id The stack identifier. If null, uses current stack.
 * @return string|null The project name or null if no stack.
 */
function get_stack_project_name( $stack_id = null ) {
	// Load stacks.php functions if not already loaded
	if ( ! function_exists( 'slic_stacks_get_project_name' ) ) {
		require_once __DIR__ . '/stacks.php';
	}

	// If no stack_id provided, try to determine current stack
	if ( null === $stack_id ) {
		if ( ! function_exists( 'slic_current_stack' ) ) {
			require_once __DIR__ . '/slic.php';
		}
		$stack_id = slic_loaded_stack();
	}

	if ( null === $stack_id ) {
		// With several stacks, the unnamed Compose project can be slic 2.x's, which the upgrade leaves alone: refuse it.
		if ( slic_stacks_count() > 1 ) {
			slic_current_stack_or_fail();
		}

		return null;
	}

	return slic_stacks_get_project_name( $stack_id );
}



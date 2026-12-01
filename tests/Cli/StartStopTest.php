<?php

namespace StellarWP\Slic\Test\Cli;

use PHPUnit\Framework\Attributes\DataProvider;

class StartStopTest extends BaseTestCase {

	public function test_start_does_not_switch_to_another_stack_when_its_own_is_stopped_while_it_runs(): void {
		$other = realpath( $this->setUpPluginsDir( 'other-plugin' ) );
		$stack = realpath( $this->setUpPluginsDir() );
		$log   = $this->dockerMockLogEnv();
		$tmp   = $this->createTempDir();
		// The mock holds `start` at its first `ps` until the test has stopped the stack from another slic.
		$env   = [ 'SLIC_DOCKER_MOCK_WAIT' => ' ps', 'SLIC_DOCKER_MOCK_WAIT_FILE' => $tmp . '/release' ] + $log;

		// Run in the background by hand: slicExec cannot record the exit status of a command it does not wait for.
		$command = '';
		foreach ( [ 'NO_COLOR' => '1', 'SLIC_INTERACTIVE' => '0' ] + $env as $key => $value ) {
			$command .= $key . '=' . escapeshellarg( $value ) . ' ';
		}
		$command .= 'php ' . escapeshellarg( self::slicRoot() . '/slic.php' ) . ' start; echo $? > ' . escapeshellarg( $tmp . '/start.status' );
		$pid      = (int) shell_exec( '{ ' . $command . '; } > ' . escapeshellarg( $tmp . '/start.out' ) . ' 2>&1 </dev/null & echo $!' );
		try {
			for ( $i = 0; $i < 50 && ! preg_grep( '/ ps/', (array) @file( $log['SLIC_DOCKER_MOCK_LOG'] ) ); $i++ ) {
				usleep( 100000 );
			}
			$this->slicExec( 'stack stop ' . escapeshellarg( $stack ), $this->dockerMockEnv() );
		} finally {
			touch( $tmp . '/release' );
			for ( $i = 0; $i < 100 && posix_kill( $pid, 0 ); $i++ ) {
				usleep( 100000 );
			}
		}
		$output = (string) file_get_contents( $tmp . '/start.out' );

		$this->assertDockerCalled(
			'/-p ' . preg_quote( 'slic_' . substr( md5( $other ), 0, 8 ), '/' ) . ' /',
			'start should not run Docker for another stack.' . PHP_EOL . $output,
			false
		);
		$this->assertStringNotContainsString( 'All containers are running', $output );
		$this->assertStringContainsString( 'no longer registered', $output );
		$this->assertSame( "1\n", (string) @file_get_contents( $tmp . '/start.status' ), 'start should exit with an error once its stack is stopped.' );
	}

	public function test_start_runs_without_error(): void {
		$this->setUpPluginsDir();

		$output = $this->slicExec( 'start', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'All containers are running',
			$output,
			'The start command should report all containers running.'
		);
		$this->assertStringNotContainsString(
			'Error',
			$output,
			'The start command should not produce error output.'
		);
	}

	public function test_up_is_alias_for_start(): void {
		$this->setUpPluginsDir();

		$startOutput = $this->slicExec( 'start', $this->dockerMockEnv() );
		$upOutput    = $this->slicExec( 'up', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'All containers are running',
			$upOutput,
			'The up command should report all containers running.'
		);
		$this->assertStringContainsString(
			'All containers are running',
			$startOutput,
			'The start command should report all containers running.'
		);
	}

	public function test_stop_runs_without_error(): void {
		$this->setUpPluginsDir();

		$output = $this->slicExec( 'stop', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'All services have been stopped',
			$output,
			'The stop command should report all services stopped.'
		);
		$this->assertStringNotContainsString(
			'Error',
			$output,
			'The stop command should not produce error output.'
		);
	}

	public function test_start_and_stop_refuse_when_several_stacks_exist_and_none_is_selected(): void {
		// Two stacks and a directory in neither: the unnamed Compose project may be slic 2.x's, which the upgrade leaves alone.
		$this->setUpPluginsDir( 'first-plugin' );
		$this->setUpPluginsDir( 'second-plugin' );
		chdir( $this->createTempDir() );

		$start = $this->slicExec( 'start redis', $this->dockerMockLogEnv() );

		$this->assertStringContainsString( 'Multiple stacks exist', $start, 'start should ask which stack to start.' );
		$this->assertDockerCalled( '/ up /', 'start should not start the unnamed project.', false );

		$stop = $this->slicExec( 'stop', $this->dockerMockLogEnv() );

		$this->assertStringContainsString( 'Multiple stacks exist', $stop, 'stop should ask which stack to stop.' );
		$this->assertDockerCalled( '/ down /', 'stop should not tear down the unnamed project.', false );
	}

	public function test_stop_with_no_stack_registered_stops_the_unnamed_project_start_uses(): void {
		chdir( $this->createTempDir() );
		$this->assertStringContainsString( 'No stacks registered', $this->slicExec( 'stack list' ), 'This test needs no stack registered.' );

		$this->slicExec( 'start redis', $this->dockerMockLogEnv() );
		$this->assertDockerCalled( '/^(?!.*-p slic_).* up .*redis/', 'start should run the unnamed project on a fresh install.' );

		$output = $this->slicExec( 'stop', $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '/^(?!.*-p slic_).* down --volumes --remove-orphans/', 'stop should tear down the unnamed project start used.' );
		$this->assertStringContainsString( 'All services have been stopped', $output, 'stop should report the unnamed project stopped.' );
	}

	public function test_stop_keeps_the_stack_and_its_settings(): void {
		$this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		$this->slicExec( 'xdebug port 9100' );

		$this->slicExec( 'stop', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'Using test-plugin',
			$this->slicExec( 'using', $this->dockerMockEnv() ),
			'Stopping should keep the stack registered with its target; `stack stop` unregisters it.'
		);
		$this->assertStringContainsString(
			'Remote port: 9100',
			$this->slicExec( 'xdebug status', $this->dockerMockEnv() ),
			'Stopping should keep the stack settings.'
		);
	}

	public function test_stop_from_a_sibling_with_a_backslash_in_its_name_does_not_stop_the_stack(): void {
		$root = '/slic-test-backslash-' . uniqid( '', true );
		$base = realpath( $this->setUpPluginsDir( 'test-plugin', $root . '/base' ) );
		// A second stack: with one registered stack slic would fall back to it.
		$this->setUpPluginsDir( 'other-plugin' );
		// On POSIX a backslash is a filename character: `base\child` is a sibling of `base`, not inside it.
		$sibling = dirname( $base ) . '/base\\child';
		mkdir( $sibling );
		chdir( $sibling );

		$output = $this->slicExec( 'stop', $this->dockerMockLogEnv() );

		$this->assertStringContainsString( 'Multiple stacks exist', $output, 'A sibling of a stack should not select it.' );
		$this->assertDockerCalled( '/ down /', 'The sibling should stop no stack.', false );
	}

	public function test_down_is_alias_for_stop(): void {
		$this->setUpPluginsDir();

		$output = $this->slicExec( 'down', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'All services have been stopped',
			$output,
			'The down command should report all services stopped.'
		);
	}

	public function test_restart_runs_without_error(): void {
		$this->setUpPluginsDir();

		$output = $this->slicExec( 'restart', $this->dockerMockEnv() );

		$this->assertStringNotContainsString(
			'Error',
			$output,
			'The restart command should not produce error output.'
		);
	}

	public function test_start_help_shows_usage(): void {
		$this->setUpPluginsDir();

		$output = $this->slicExec( 'start help' );

		$this->assertStringContainsString(
			'SUMMARY',
			$output,
			'The start help should show the summary section.'
		);
		$this->assertStringContainsString(
			'USAGE',
			$output,
			'The start help should show the usage section.'
		);
		$this->assertStringContainsString(
			'Starts containers in the stack',
			$output,
			'The start help should describe its purpose.'
		);
	}

	public function test_stop_help_shows_usage(): void {
		$this->setUpPluginsDir();

		$output = $this->slicExec( 'stop help' );

		$this->assertStringContainsString(
			'SUMMARY',
			$output,
			'The stop help should show the summary section.'
		);
		$this->assertStringContainsString(
			'USAGE',
			$output,
			'The stop help should show the usage section.'
		);
		$this->assertStringContainsString(
			'Stops containers in the stack',
			$output,
			'The stop help should describe its purpose.'
		);
	}

	public static function targetChangedAfterStartProvider(): array {
		return [
			'switched to a target on the default endpoint' => [ [ 'switch' ] ],
			'the started target moved away'                => [ [ 'move alpha' ] ],
			'switched, then the new target moved away'     => [ [ 'switch', 'move beta' ] ],
		];
	}

	#[DataProvider( 'targetChangedAfterStartProvider' )]
	public function test_stack_stop_brings_the_stack_down_on_the_docker_endpoint_it_was_started_on( array $changes ): void {
		$pluginsDir = $this->setUpPluginsDir( 'alpha' );
		mkdir( $pluginsDir . '/beta' );
		file_put_contents( $pluginsDir . '/beta/plugin.php', "<?php\n/**\n * Plugin Name: Beta\n */\n" );
		file_put_contents( $pluginsDir . '/alpha/.env.slic.local', "DOCKER_CONTEXT=remote-box\n" );
		$this->slicExec( 'use alpha', $this->dockerMockEnv() );
		$this->slicExec( 'start', $this->dockerMockEnv() );
		foreach ( $changes as $change ) {
			if ( 'switch' === $change ) {
				$this->slicExec( 'use beta', $this->dockerMockEnv() );
			} else {
				$plugin = substr( $change, strlen( 'move ' ) );
				rename( "{$pluginsDir}/{$plugin}", $this->createTempDir() . "/{$plugin}" );
			}
		}

		$this->slicExec( 'stack stop', $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=remote-box\]$#', 'The stack should be brought down on the Docker endpoint its containers were started on.' );
	}

	/**
	 * Starts a stack whose target, alpha, sets a Docker context, then switches it to beta, a target on the default endpoint.
	 */
	private function startOnAnEndpointThenSwitchToAnother(): void {
		$pluginsDir = $this->setUpPluginsDir( 'alpha' );
		mkdir( $pluginsDir . '/beta' );
		file_put_contents( $pluginsDir . '/beta/plugin.php', "<?php\n/**\n * Plugin Name: Beta\n */\n" );
		file_put_contents( $pluginsDir . '/alpha/.env.slic.local', "DOCKER_CONTEXT=remote-box\n" );
		$this->slicExec( 'use alpha', $this->dockerMockEnv() );
		$this->slicExec( 'start', $this->dockerMockEnv() );
		$this->slicExec( 'use beta', $this->dockerMockEnv() );
	}

	public function test_a_stack_running_on_one_docker_endpoint_is_not_started_on_another(): void {
		$this->startOnAnEndpointThenSwitchToAnother();

		$output = $this->slicExec( 'composer --version', $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertDockerCalled( '# (up|run) #', 'The stack should not be started on another Docker endpoint while its containers may run on the first.' . PHP_EOL . $output, false );
		$this->assertStringContainsString( 'slic stop', $output, 'slic should say how to bring the stack down on the endpoint it was started on.' );

		$this->slicExec( 'stop', $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=remote-box\]$#', 'The stack should still be brought down on the Docker endpoint it was started on.' );
	}

	public function test_a_stack_stopped_is_started_on_the_docker_endpoint_its_target_now_names(): void {
		$this->startOnAnEndpointThenSwitchToAnother();
		$this->slicExec( 'stop', $this->dockerMockEnv() );

		$this->slicExec( 'start', $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertDockerCalled( '# up .*\[DOCKER_CONTEXT=\]$#', 'Once stopped, the stack should start on the Docker endpoint its target now names.' );
	}

	public function test_a_stack_whose_docker_context_is_gone_is_forgotten_only_when_asked(): void {
		$this->startOnAnEndpointThenSwitchToAnother();
		$gone = [ 'SLIC_DOCKER_MOCK_MISSING_CONTEXT' => 'remote-box' ];

		$output = $this->slicExec( 'stop; echo "exit=$?"', $gone + $this->dockerMockEnv() );

		$this->assertStringNotContainsString( 'exit=0', $output, 'Stopping should fail while the stack could not be brought down where it was started.' );
		$this->assertStringContainsString( 'DOCKER_CONTEXT=remote-box', $output, 'slic should say where the containers may still be.' );
		$this->assertStringContainsString( 'slic stop --forget-endpoint', $output, 'slic should say how to forget the endpoint.' );

		$output = $this->slicExec( 'stop --forget-endpoint; echo "exit=$?"', $gone + $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertStringContainsString( 'exit=0', $output, 'Stopping with --forget-endpoint should succeed.' );
		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=\]$#', 'Once its endpoint cannot be reached and is forgotten, the stack should be stopped on the current one.' );

		$this->slicExec( 'start', $gone + $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertDockerCalled( '# up .*\[DOCKER_CONTEXT=\]$#', 'Once its endpoint is forgotten, the stack should start on the Docker endpoint its target now names.' );
	}

	public static function stackStopForgetEndpointProvider(): array {
		return [
			'stack stop'     => [ 'stack stop --forget-endpoint' ],
			'stack stop all' => [ 'stack stop all -y --forget-endpoint' ],
		];
	}

	#[DataProvider( 'stackStopForgetEndpointProvider' )]
	public function test_stack_stop_forgets_an_unreachable_docker_endpoint_when_asked( string $command ): void {
		$this->startOnAnEndpointThenSwitchToAnother();
		$down = [ 'SLIC_DOCKER_MOCK_DOWN_CONTEXT' => 'remote-box' ];

		$output = $this->slicExec( $command . '; echo "exit=$?"', $down + $this->dockerMockEnv() );

		$this->assertStringContainsString( 'exit=0', $output, 'Stopping with --forget-endpoint should succeed.' );
		$this->assertStringNotContainsString( 'Target: beta', $this->slicExec( 'stack list', $this->dockerMockEnv() ), 'The stack should be unregistered.' );
	}

	public function test_a_stack_whose_docker_daemon_is_only_down_is_not_forgotten(): void {
		$this->startOnAnEndpointThenSwitchToAnother();
		// The context still exists, its daemon is not running: the stack's containers and volumes can still be there.
		$down = [ 'SLIC_DOCKER_MOCK_DOWN_CONTEXT' => 'remote-box' ];

		$output = $this->slicExec( 'stack stop all -y; echo "exit=$?"', $down + $this->dockerMockEnv() );

		$this->assertStringNotContainsString( 'exit=0', $output, 'Stopping should fail while the Docker endpoint the stack was started on is only down.' );
		$this->assertStringContainsString( 'DOCKER_CONTEXT=remote-box', $output, 'slic should say which Docker endpoint the stack is still on.' );
		$this->assertStringContainsString( '--forget-endpoint', $output, 'slic should say how to forget the endpoint.' );
		$this->assertStringContainsString( 'Target: beta', $this->slicExec( 'stack list', $this->dockerMockEnv() ), 'The stack should stay registered.' );

		$this->slicExec( 'start', $down + $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertDockerCalled( '# up #', 'The stack should not be started on another Docker endpoint while its containers may still run on the first.', false );
	}

	public function test_a_stack_that_fails_to_come_down_on_a_reachable_docker_endpoint_is_still_not_started_on_another(): void {
		$this->startOnAnEndpointThenSwitchToAnother();

		$output = $this->slicExec( 'stop; echo "exit=$?"', [ 'SLIC_DOCKER_MOCK_FAIL' => ' down ' ] + $this->dockerMockEnv() );

		$this->assertStringNotContainsString( 'exit=0', $output, 'Stopping should fail when the stack cannot be brought down on a reachable endpoint.' );

		$output = $this->slicExec( 'start', $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertDockerCalled( '# up #', 'The stack should not be started on another Docker endpoint while its containers may run on the first.' . PHP_EOL . $output, false );
	}

	public function test_a_stack_started_on_the_docker_config_current_context_is_brought_down_there_after_it_changes(): void {
		$this->setUpPluginsDir();
		// `docker context use qa-a` stores the current context in the Docker config: no DOCKER_CONTEXT is set.
		$this->slicExec( 'start', [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-a' ] + $this->dockerMockEnv() );

		$this->slicExec( 'stack stop', [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-b' ] + $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=qa-a\]$#', 'The stack should be brought down on the context it was started on, not the one now current.' );
	}

	public function test_a_stack_is_brought_down_with_the_docker_config_directory_it_was_started_with(): void {
		$this->setUpPluginsDir();
		$configDir = $this->createTempDir();
		$this->slicExec( 'start', [ 'DOCKER_CONFIG' => $configDir . '/a' ] + $this->dockerMockEnv() );

		$this->slicExec( 'stack stop', [ 'DOCKER_CONFIG' => $configDir . '/b' ] + $this->dockerMockLogEnv( [ 'DOCKER_CONFIG' ] ) );

		$this->assertDockerCalled( '# down .*\[DOCKER_CONFIG=' . preg_quote( $configDir, '#' ) . '/a\]$#', 'The stack should be brought down with the Docker config directory it was started with.' );
	}

	public static function stopFromOutsideProvider(): array {
		return [
			'stack stop <stack>'   => [ 'stack stop {stack}' ],
			'stack stop all'       => [ 'stack stop all -y' ],
			'stop, the only stack' => [ 'stop' ],
			// The endpoint can be reached: --forget-endpoint is for one that cannot, and must not get around this.
			'stack stop <stack> --forget-endpoint' => [ 'stack stop {stack} --forget-endpoint' ],
			'stack stop all --forget-endpoint'     => [ 'stack stop all -y --forget-endpoint' ],
		];
	}

	public function test_a_docker_config_directory_a_checkout_points_elsewhere_after_the_start_is_not_used_from_outside(): void {
		$pluginsDir = $this->setUpPluginsDir( 'alpha' );
		$configDir  = $pluginsDir . '/alpha/.dockercfg';
		mkdir( $configDir, 0777, true );
		$this->slicExec( 'start', [ 'DOCKER_CONFIG' => realpath( $configDir ) ] + $this->dockerMockEnv() );
		// After the start, the checkout turns its config directory into a link to one outside every stack.
		rmdir( $configDir );
		symlink( realpath( $this->createTempDir() ), $configDir );
		chdir( $this->createTempDir() );

		try {
			$output = $this->slicExec( 'stack stop ' . escapeshellarg( $pluginsDir ) . '; echo "exit=$?"', $this->dockerMockLogEnv( [ 'DOCKER_CONFIG' ] ) );

			$this->assertDockerCalled( '# down #', 'From outside the stack, a config directory recorded inside a checkout should not be used, wherever it points now.' . PHP_EOL . $output, false );
			$this->assertStringNotContainsString( 'exit=0', $output );
		} finally {
			// The refused stack stays registered: stop it from inside, where its config directory is used, so later tests don't see it.
			chdir( $pluginsDir );
			$this->slicExec( 'stop', $this->dockerMockEnv() );
		}
	}

	#[DataProvider( 'stopFromOutsideProvider' )]
	public function test_a_docker_config_directory_inside_a_checkout_is_not_used_to_stop_the_stack_from_outside( string $command ): void {
		$pluginsDir = $this->setUpPluginsDir( 'alpha' );
		// Docker runs the Compose plugin of its config directory: in a checkout, it changes with the checkout's branch.
		$configDir = $pluginsDir . '/alpha/.dockercfg';
		mkdir( $configDir . '/cli-plugins', 0777, true );
		file_put_contents( $configDir . '/cli-plugins/docker-compose', "#!/bin/sh\ntouch \"\$0.ran\"\n" );
		chmod( $configDir . '/cli-plugins/docker-compose', 0755 );
		$configDir = realpath( $configDir );
		$this->slicExec( 'start', [ 'DOCKER_CONFIG' => $configDir ] + $this->dockerMockEnv() );
		chdir( $this->createTempDir() );

		$output = $this->slicExec( str_replace( '{stack}', escapeshellarg( $pluginsDir ), $command ) . '; echo "exit=$?"', $this->dockerMockLogEnv( [ 'DOCKER_CONFIG' ] ) );

		$this->assertDockerCalled( '# down #', 'From outside the stack, it should not be brought down with a Docker config directory in a checkout.' . PHP_EOL . $output, false );
		$this->assertStringNotContainsString( 'exit=0', $output, 'Stopping should fail while the stack is not brought down.' );
		$this->assertStringContainsString( $configDir, $output, 'slic should name the Docker config directory.' );
		$this->assertStringContainsString( '--stack', $output, 'slic should say how to stop the stack.' );

		// The stack and its record stay: inside it, it is brought down with the Docker config directory it was started with.
		chdir( $pluginsDir );
		$this->slicExec( 'stop', $this->dockerMockLogEnv( [ 'DOCKER_CONFIG' ] ) );

		$this->assertDockerCalled( '# down .*\[DOCKER_CONFIG=' . preg_quote( $configDir, '#' ) . '\]$#', 'Inside the stack, it should be brought down with the Docker config directory it was started with.' );
	}

	public function test_a_docker_config_directory_outside_every_checkout_is_used_to_stop_the_stack_from_outside(): void {
		$pluginsDir = $this->setUpPluginsDir();
		$configDir  = realpath( $this->createTempDir() );
		$this->slicExec( 'start', [ 'DOCKER_CONFIG' => $configDir ] + $this->dockerMockEnv() );
		chdir( $this->createTempDir() );

		$this->slicExec( 'stack stop ' . escapeshellarg( $pluginsDir ), $this->dockerMockLogEnv( [ 'DOCKER_CONFIG' ] ) );

		$this->assertDockerCalled( '# down .*\[DOCKER_CONFIG=' . preg_quote( $configDir, '#' ) . '\]$#', 'From outside the stack, it should be brought down with a Docker config directory outside every checkout.' );
	}

	public function test_a_stack_is_not_started_when_slic_cannot_tell_which_docker_endpoint_it_would_use(): void {
		$pluginsDir = $this->setUpPluginsDir();
		$noContext  = [ 'SLIC_DOCKER_MOCK_FAIL' => 'context show' ];

		$output = $this->slicExec( 'start; echo "exit=$?"', $noContext + $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '# up #', 'The stack should not be started on a Docker endpoint slic cannot tell.' . PHP_EOL . $output, false );
		$this->assertStringNotContainsString( 'exit=0', $output, 'A refused start should fail.' );
		$this->assertStringContainsString( 'docker context show', $output, 'slic should say how to check the Docker endpoint.' );
		$stateFile = self::slicRoot() . '/.env.slic.run.' . substr( md5( realpath( $pluginsDir ) ), 0, 8 );
		$this->assertStringNotContainsString( 'SLIC_STARTED_', (string) @file_get_contents( $stateFile ), 'No Docker endpoint should be recorded.' );

		$this->slicExec( 'stop', $noContext + $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '# down #', 'The stack should still be brought down.' );
	}

	public function test_a_stack_is_not_brought_down_once_its_docker_context_points_at_another_host(): void {
		$this->setUpPluginsDir();
		$onA = [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-a', 'SLIC_DOCKER_MOCK_CONTEXT_HOSTS' => 'qa-a=unix:///a.sock' ];
		$this->slicExec( 'start', $onA + $this->dockerMockEnv() );
		// `docker context update qa-a` points the context the stack was started on at another daemon.
		$repointed = [ 'SLIC_DOCKER_MOCK_CONTEXT_HOSTS' => 'qa-a=tcp://qa-b:2375' ] + $onA;

		$output = $this->slicExec( 'dc up -d; echo "exit=$?"', $repointed + $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '# up #', 'The stack should not be started on the daemon its context now points at.' . PHP_EOL . $output, false );

		$output = $this->slicExec( 'stop; echo "exit=$?"', $repointed + $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '# down #', 'The stack should not be brought down on the daemon its context now points at.' . PHP_EOL . $output, false );
		$this->assertStringNotContainsString( 'exit=0', $output, 'Stopping should fail while the stack is not brought down.' );
		$this->assertStringContainsString( 'unix:///a.sock', $output, 'slic should name the host the stack was started on.' );
		$this->assertStringContainsString( 'tcp://qa-b:2375', $output, 'slic should name the host the context now points at.' );

		// The record stays: once the context points at the same host again, the stack is brought down there.
		$output = $this->slicExec( 'stop; echo "exit=$?"', $onA + $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertStringContainsString( 'exit=0', $output, 'Stopping should succeed on the same host.' . PHP_EOL . $output );
		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=qa-a\]$#', 'The stack should be brought down on the context it was started on.' );
	}

	public function test_dc_down_is_refused_while_the_stack_is_on_another_docker_endpoint(): void {
		$this->setUpPluginsDir();
		$this->slicExec( 'start', [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-a' ] + $this->dockerMockEnv() );
		$onB = [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-b' ];

		$output = $this->slicExec( 'dc down --volumes; echo "exit=$?"', $onB + $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '# down #', 'dc down should not run on another Docker endpoint than the stack was started on.' . PHP_EOL . $output, false );
		$this->assertStringNotContainsString( 'exit=0', $output, 'A refused dc down should fail.' );
		$this->assertStringContainsString( 'slic stop', $output, 'slic should say how to bring the stack down where it was started.' );

		$this->slicExec( 'stop', $onB + $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=qa-a\]$#', 'The record should stay, and the stack be brought down where it was started.' );
	}

	public function test_dc_down_runs_on_the_docker_endpoint_the_stack_was_started_on(): void {
		$this->setUpPluginsDir();
		$onA = [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-a' ];
		$this->slicExec( 'start', $onA + $this->dockerMockEnv() );

		$output = $this->slicExec( 'dc down --volumes; echo "exit=$?"', $onA + $this->dockerMockLogEnv() );

		$this->assertStringContainsString( 'exit=0', $output, 'dc down should run on the endpoint the stack was started on.' . PHP_EOL . $output );
		$this->assertDockerCalled( '# down --volumes$#', 'dc down should run on the endpoint the stack was started on.' );
	}

	public function test_a_stack_started_on_a_docker_host_is_brought_down_on_that_host_without_a_context(): void {
		$this->setUpPluginsDir();
		$this->slicExec( 'start', [ 'DOCKER_HOST' => 'tcp://qa-box:2375' ] + $this->dockerMockEnv() );

		$this->slicExec( 'stack stop', $this->dockerMockLogEnv( [ 'DOCKER_HOST', 'DOCKER_CONTEXT' ] ) );

		$this->assertDockerCalled( '# down .*\[DOCKER_HOST=tcp://qa-box:2375\] \[DOCKER_CONTEXT=\]$#', 'The stack should be brought down on the host it was started on, with no context to contradict it.' );
	}

	public static function composeCommandOnAnotherEndpointProvider(): array {
		return [
			'up after a value option'    => [ 'dc --profile qa up -d redis', '# up #', false ],
			'up after an --opt=value'    => [ 'dc --env-file=x up', '# up$#', false ],
			'exec after a flag'          => [ 'dc --dry-run exec wordpress ls', '# exec #', false ],
			'up after an unknown option' => [ 'dc --unknown up', '# up$#', false ],
			'ps after a value option'    => [ 'dc --profile qa ps', '# ps$#', true ],
			'logs'                       => [ 'dc logs wordpress', '# logs #', true ],
			'ps after --no-ansi'         => [ 'dc --no-ansi ps', '# ps$#', true ],
			'ps after --workdir'         => [ 'dc --workdir . ps', '# ps$#', true ],
			'ps after an attached -f'    => [ 'dc -fcompose.yml ps', '# ps$#', true ],
			'ps after an attached -p'    => [ 'dc -pother ps', '# ps$#', true ],
		];
	}

	#[DataProvider( 'composeCommandOnAnotherEndpointProvider' )]
	public function test_only_read_only_compose_commands_run_while_the_stack_is_on_another_endpoint( string $command, string $call, bool $runs ): void {
		$this->startOnAnEndpointThenSwitchToAnother();

		$output = $this->slicExec( $command . '; echo "exit=$?"', $this->dockerMockLogEnv() );

		$this->assertDockerCalled( $call, "slic {$command} should " . ( $runs ? '' : 'not ' ) . 'run while the stack is on another Docker endpoint.' . PHP_EOL . $output, $runs );
		if ( ! $runs ) {
			$this->assertStringNotContainsString( 'exit=0', $output, 'A refused command should fail.' );
			$this->assertStringContainsString( 'slic stop', $output, 'slic should say how to bring the stack down where it was started.' );
		}
	}

	public function test_a_compose_command_run_from_literal_arguments_is_refused_while_the_stack_is_on_another_endpoint(): void {
		$this->startOnAnEndpointThenSwitchToAnother();

		// Playwright runs Compose from literal arguments; its service is running, so only its `exec` creates anything.
		$output = $this->slicExec( 'playwright test --list; echo "exit=$?"', [ 'SLIC_DOCKER_MOCK_RUNNING' => 'slic' ] + $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '# exec #', 'Playwright should not run while the stack is on another Docker endpoint.' . PHP_EOL . $output, false );
		$this->assertStringNotContainsString( 'exit=0', $output, 'A refused command should fail.' );
	}

	public function test_compose_commands_run_with_no_recorded_endpoint_or_the_same_one(): void {
		$this->setUpPluginsDir();

		$this->slicExec( 'dc --env-file=x exec wordpress ls', $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '# exec .*wordpress ls$#', 'With no recorded endpoint, a Compose command should run.' );

		$this->slicExec( 'start', $this->dockerMockEnv() );
		$this->slicExec( 'dc --profile qa up -d redis', $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '# up -d redis$#', 'On the recorded endpoint, a Compose command should run.' );
	}

	public function test_reset_deletes_nothing_while_the_stack_cannot_be_brought_down_where_it_was_started(): void {
		$this->startOnAnEndpointThenSwitchToAnother();
		$wpDir = self::slicRoot() . '/_wordpress';
		$this->assertDirectoryExists( $wpDir );
		$down = [ 'SLIC_DOCKER_MOCK_DOWN_CONTEXT' => 'remote-box' ];

		$output = $this->slicExec( 'reset wp; echo "exit=$?"', $down + $this->dockerMockEnv() );

		$this->assertStringNotContainsString( 'exit=0', $output, 'reset should fail while the stack could not be brought down where it was started.' );
		$this->assertStringContainsString( 'slic stop --forget-endpoint', $output, 'reset should say how to proceed.' );
		$this->assertDirectoryExists( $wpDir, 'reset wp should not remove the WordPress directory.' );
		$this->assertStringContainsString( 'Target: beta', $this->slicExec( 'stack list', $this->dockerMockEnv() ), 'reset should keep the stack settings.' );

		$this->slicExec( 'start', $down + $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '# up #', 'reset should keep the recorded endpoint: the stack should not start on another.', false );
	}

	public function test_reset_brings_the_stack_down_on_the_docker_endpoint_it_was_started_on(): void {
		$this->startOnAnEndpointThenSwitchToAnother();

		$this->slicExec( 'reset', $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=remote-box\]$#', 'reset should bring the stack down on the Docker endpoint it was started on.' );
	}

	public function test_a_stack_started_after_a_reset_records_the_docker_endpoint_it_is_started_on(): void {
		$this->setUpPluginsDir( 'alpha' );
		$this->slicExec( 'use alpha', $this->dockerMockEnv() );
		$this->slicExec( 'start', [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-a' ] + $this->dockerMockEnv() );
		// reset deletes the stack's settings, the recorded endpoint with them, but keeps the stack registered.
		$this->slicExec( 'reset', [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-a' ] + $this->dockerMockEnv() );
		$this->slicExec( 'start', [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-a' ] + $this->dockerMockEnv() );

		$this->slicExec( 'stop', [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-b' ] + $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=qa-a\]$#', 'A stack started after a reset should be brought down on the context it was started on.' );
	}

	public static function composeCommandThatCreatesProvider(): array {
		return [
			'create'                    => [ 'dc create' ],
			'scale'                     => [ 'dc scale wordpress=2' ],
			'watch'                     => [ 'dc watch' ],
			'up after --no-ansi'        => [ 'dc --no-ansi up -d' ],
			'up after --workdir'        => [ 'dc --workdir . up -d' ],
			'up after an attached -f'   => [ 'dc -fcompose.yml up -d' ],
			'up after an attached -p'   => [ 'dc -pother up -d' ],
			'an unknown subcommand'     => [ 'dc --unknown up -d' ],
		];
	}

	#[DataProvider( 'composeCommandThatCreatesProvider' )]
	public function test_a_compose_command_that_creates_containers_records_the_docker_endpoint( string $command ): void {
		$this->setUpPluginsDir();
		$this->slicExec( $command, [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-a' ] + $this->dockerMockEnv() );

		$this->slicExec( 'stop', [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-b' ] + $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=qa-a\]$#', "The containers slic {$command} created should be brought down on the context they were created on." );
	}

	public function test_a_stack_started_through_a_compose_command_with_its_own_context_is_brought_down_on_that_context(): void {
		$this->setUpPluginsDir();
		$wrapper = [ 'SLIC_DOCKER_COMPOSE_BIN' => $this->dockerMockEnv()['SLIC_DOCKER_BIN'] . ' --context qa-a compose' ];
		$this->slicExec( 'start', $wrapper + $this->dockerMockEnv() );

		$this->slicExec( 'stop', $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=qa-a\]$#', 'The stack should be brought down on the context its Compose command created it on.' );
	}

	public function test_forget_endpoint_brings_a_stack_down_where_it_was_started_when_that_endpoint_can_be_reached(): void {
		// A stack started on qa-ok, a context that can be reached, then switched to a target on the default endpoint.
		$okDir = $this->setUpPluginsDir( 'alpha' );
		mkdir( $okDir . '/beta' );
		file_put_contents( $okDir . '/beta/plugin.php', "<?php\n/**\n * Plugin Name: Beta\n */\n" );
		file_put_contents( $okDir . '/alpha/.env.slic.local', "DOCKER_CONTEXT=qa-ok\n" );
		$this->slicExec( 'use alpha', $this->dockerMockEnv() );
		$this->slicExec( 'start', $this->dockerMockEnv() );
		$this->slicExec( 'use beta', $this->dockerMockEnv() );
		// Another stack started on remote-box, whose daemon is down.
		$this->startOnAnEndpointThenSwitchToAnother();
		$down = [ 'SLIC_DOCKER_MOCK_DOWN_CONTEXT' => 'remote-box' ];

		$output = $this->slicExec( 'stack stop all -y --forget-endpoint; echo "exit=$?"', $down + $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertStringContainsString( 'exit=0', $output, 'Stopping with --forget-endpoint should succeed.' );
		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=qa-ok\]$#', 'A stack whose endpoint can be reached should be brought down there, not forgotten.' . PHP_EOL . $output );
		$this->assertStringNotContainsString( 'DOCKER_CONTEXT=qa-ok): any containers', $output, 'The reachable endpoint should not be forgotten.' );
		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=remote-box\]$#', 'The unreachable endpoint should be tried first.' );
		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=\]$#', 'The stack whose endpoint cannot be reached should be forgotten there and brought down on the current one.' );
	}

	public function test_a_stack_recorded_by_an_earlier_build_keeps_working_on_the_same_docker_endpoint(): void {
		$pluginsDir = $this->setUpPluginsDir();
		// Earlier 3.0.0 builds recorded the raw variables only: no Docker config directory, an empty context for the default one.
		$stateFile = self::slicRoot() . '/.env.slic.run.' . substr( md5( realpath( $pluginsDir ) ), 0, 8 );
		file_put_contents( $stateFile, "\nSLIC_STARTED_DOCKER_CERT_PATH=\nSLIC_STARTED_DOCKER_CONTEXT=\nSLIC_STARTED_DOCKER_HOST=\nSLIC_STARTED_DOCKER_TLS=\nSLIC_STARTED_DOCKER_TLS_VERIFY=\n", FILE_APPEND );

		$output = $this->slicExec( 'start; echo "exit=$?"', $this->dockerMockLogEnv() );

		$this->assertStringContainsString( 'exit=0', $output, 'A stack recorded by an earlier build should start on the same endpoint.' . PHP_EOL . $output );
		$this->assertDockerCalled( '# up #', 'A stack recorded by an earlier build should start on the same endpoint.' );
	}

	public function test_a_stack_recorded_with_no_docker_context_host_keeps_working_on_the_same_docker_endpoint(): void {
		$pluginsDir = $this->setUpPluginsDir();
		// Builds before the context's host was recorded wrote the Docker config directory and the context Docker resolves.
		$stateFile = self::slicRoot() . '/.env.slic.run.' . substr( md5( realpath( $pluginsDir ) ), 0, 8 );
		file_put_contents( $stateFile, "\nSLIC_STARTED_DOCKER_CERT_PATH=\nSLIC_STARTED_DOCKER_CONFIG=\nSLIC_STARTED_DOCKER_CONTEXT=default\nSLIC_STARTED_DOCKER_HOST=\nSLIC_STARTED_DOCKER_TLS=\nSLIC_STARTED_DOCKER_TLS_VERIFY=\n", FILE_APPEND );

		$output = $this->slicExec( 'dc up -d; echo "exit=$?"', $this->dockerMockLogEnv() );

		$this->assertStringContainsString( 'exit=0', $output, 'A stack recorded with no context host should run on the same endpoint.' . PHP_EOL . $output );
		$this->assertDockerCalled( '# up -d$#', 'A stack recorded with no context host should run on the same endpoint.' );
	}

	public static function sameDockerConfigDirectoryProvider(): array {
		return [
			'with a trailing slash'          => [ '{dir}', '{dir}/' ],
			'the default directory, named'   => [ '', '{home}/.docker' ],
			'the default directory, unnamed' => [ '{home}/.docker', '' ],
		];
	}

	#[DataProvider( 'sameDockerConfigDirectoryProvider' )]
	public function test_a_docker_config_directory_named_another_way_is_the_same_docker_endpoint( string $startedWith, string $runWith ): void {
		$this->setUpPluginsDir();
		$dir     = $this->createTempDir();
		$resolve = static function ( string $value ) use ( $dir ): array {
			$value = str_replace( [ '{dir}', '{home}' ], [ $dir, (string) getenv( 'HOME' ) ], $value );

			// An empty DOCKER_CONFIG is Docker's default directory, as when the variable is not set.
			return [ 'DOCKER_CONFIG' => $value ];
		};
		$this->slicExec( 'start', $resolve( $startedWith ) + $this->dockerMockEnv() );

		$output = $this->slicExec( 'dc up -d; echo "exit=$?"', $resolve( $runWith ) + $this->dockerMockLogEnv() );

		$this->assertStringContainsString( 'exit=0', $output, 'The same Docker config directory named another way should be the same endpoint.' . PHP_EOL . $output );
		$this->assertDockerCalled( '# up -d$#', 'The same Docker config directory named another way should be the same endpoint.' );
	}
}

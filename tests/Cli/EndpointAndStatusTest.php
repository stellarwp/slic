<?php

namespace StellarWP\Slic\Test\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use StellarWP\Slic\Test\Support\Factories\Directory;

/**
 * The Docker endpoint a stack is recorded on, and what slic reports about a stack's containers.
 */
class EndpointAndStatusTest extends BaseTestCase {

	private function stateFile( string $stackDir ): string {
		return self::slicRoot() . '/.env.slic.run.' . substr( md5( realpath( $stackDir ) ), 0, 8 );
	}

	/**
	 * Writes an executable script to a temporary directory.
	 */
	private function script( string $body ): string {
		$path = $this->createTempDir() . '/docker-wrapper';
		file_put_contents( $path, "#!/bin/bash\n{$body}\n" );
		chmod( $path, 0755 );

		return $path;
	}

	public function test_a_compose_command_naming_a_context_records_that_context_host_even_with_docker_host_set(): void {
		$this->setUpPluginsDir();
		// `docker --context qa-a compose`: the explicit --context outranks DOCKER_HOST.
		$onA = [
			'SLIC_DOCKER_COMPOSE_BIN'        => $this->dockerMockEnv()['SLIC_DOCKER_BIN'] . ' --context qa-a compose',
			'DOCKER_HOST'                    => 'tcp://env-host:2375',
			'SLIC_DOCKER_MOCK_CONTEXT_HOSTS' => 'qa-a=unix:///a.sock',
		];
		$this->slicExec( 'start', $onA + $this->dockerMockEnv() );
		// `docker context update qa-a` points the context at another daemon.
		$repointed = [ 'SLIC_DOCKER_MOCK_CONTEXT_HOSTS' => 'qa-a=tcp://qa-b:2375' ] + $onA;

		$output = $this->slicExec( 'stop; echo "exit=$?"', $repointed + $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '# down #', 'The stack should not be brought down once the context its Compose command names points elsewhere.' . PHP_EOL . $output, false );
		$this->assertStringNotContainsString( 'exit=0', $output );

		$this->slicExec( 'stop', $onA + $this->dockerMockEnv() );
	}

	public function test_a_stack_started_through_a_compose_command_naming_a_context_is_stopped_there_without_that_command(): void {
		$this->setUpPluginsDir();
		// `docker --context qa-a compose` reaches qa-a even with DOCKER_HOST set: the explicit --context outranks it.
		$hosts = [ 'DOCKER_HOST' => 'tcp://env-host:2375', 'SLIC_DOCKER_MOCK_CONTEXT_HOSTS' => 'qa-a=unix:///a.sock' ];
		$this->slicExec( 'start', $hosts + [ 'SLIC_DOCKER_COMPOSE_BIN' => $this->dockerMockEnv()['SLIC_DOCKER_BIN'] . ' --context qa-a compose' ] + $this->dockerMockEnv() );

		// Stopped with the plain Compose command, DOCKER_HOST still set: the containers are on qa-a, not on that host.
		$this->slicExec( 'stop', $hosts + $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT', 'DOCKER_HOST' ] ) );

		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=qa-a\] \[DOCKER_HOST=\]$#', 'The stack should be brought down on the context its Compose command named.' );
	}

	/**
	 * A docker that, called with `--context remote-qa`, reports a running stack, and otherwise reports none.
	 */
	private function remoteContextEnv(): array {
		$supportBin = dirname( __DIR__ ) . '/_support/bin';
		$wrapper    = $this->script(
			'if [ "$1" = --context ] && [ "$2" = remote-qa ] && [ "$3" != context ]; then exec ' . escapeshellarg( $supportBin . '/docker-ports-mock' ) . ' "${@:3}"; fi' . "\n"
			. 'exec ' . escapeshellarg( $supportBin . '/docker-mock' ) . ' "$@"'
		);

		return [
			'SLIC_DOCKER_COMPOSE_BIN' => $wrapper . ' --context remote-qa compose',
			'SLIC_DOCKER_MOCK_PORTS'  => 'wordpress=44444',
		] + $this->dockerMockEnv();
	}

	public function test_stack_info_asks_the_context_the_compose_command_names(): void {
		$this->setUpPluginsDir();

		$output = $this->slicExec( 'stack info', $this->remoteContextEnv() );

		$this->assertStringContainsString( 'Status: running', $output, 'The stack runs on the context the Compose command names.' );
		$this->assertStringContainsString( 'WordPress: 44444', $output, 'The ports should be read from the context the Compose command names.' );
	}

	public static function dockerExecCommandProvider(): array {
		return [
			'host-ip'       => [ 'host-ip' ],
			'shell'         => [ 'shell' ],
			'ssh'           => [ 'ssh' ],
			'npm --pretty'  => [ 'npm install --pretty' ],
		];
	}

	#[DataProvider( 'dockerExecCommandProvider' )]
	public function test_docker_exec_runs_on_the_context_the_compose_command_names( string $command ): void {
		$this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin' );
		$env = [
			'SLIC_DOCKER_COMPOSE_BIN'  => $this->dockerMockEnv()['SLIC_DOCKER_BIN'] . ' --context remote-qa compose',
			'SLIC_DOCKER_MOCK_RUNNING' => 'wordpress,slic',
		] + $this->dockerMockLogEnv();

		$this->slicExec( $command, $env );

		$this->assertDockerCalled( '#^--context remote-qa ps #', 'The container should be looked up on the context the Compose command names.' );
		$this->assertDockerCalled( '#^--context remote-qa exec #', 'docker exec should run on the context the Compose command names.' );
		$this->assertDockerCalled( '#^(ps|exec) #', 'No container command should run on the default context.', false );
	}

	public function test_a_full_dc_down_forgets_the_endpoint_and_a_partial_one_keeps_it(): void {
		$this->setUpPluginsDir();
		$onA = [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-a' ];
		$onB = [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-b' ];
		$this->slicExec( 'start', $onA + $this->dockerMockEnv() );

		$this->slicExec( 'dc down redis', $onA + $this->dockerMockEnv() );
		$output = $this->slicExec( 'dc up -d', $onB + $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '# up -d$#', 'After a partial dc down, the stack should still not start on another endpoint.' . PHP_EOL . $output, false );

		$this->slicExec( 'dc down', $onA + $this->dockerMockEnv() );
		$output = $this->slicExec( 'dc up -d', $onB + $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '# up -d$#', 'After a full dc down, the stack should start on another endpoint.' . PHP_EOL . $output );
	}

	/**
	 * Sets up stack B, then stack A whose target names B with SLIC_STACK, so B is current but A's settings are loaded.
	 *
	 * @param array<string,string> $startEnv When set, the environment stack A is started in before its target names B.
	 *
	 * @return string[] Stack A's and stack B's directories.
	 */
	private function setUpStackWhoseTargetNamesAnother( array $startEnv = [] ): array {
		$bDir = $this->setUpPluginsDir( 'other-plugin' );
		$aDir = $this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin' );
		if ( $startEnv ) {
			$this->slicExec( 'start', $startEnv + $this->dockerMockEnv() );
		}
		file_put_contents( $aDir . '/test-plugin/.env.slic.local', 'SLIC_STACK=' . realpath( $bDir ) . "\n" );

		return [ $aDir, $bDir ];
	}

	public function test_dc_up_records_the_endpoint_for_the_loaded_stack(): void {
		[ $aDir, $bDir ] = $this->setUpStackWhoseTargetNamesAnother();

		$this->slicExec( 'dc up -d', [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-a' ] + $this->dockerMockEnv() );

		$this->assertStringNotContainsString( 'SLIC_STARTED_', (string) @file_get_contents( $this->stateFile( $bDir ) ), 'The stack whose project did not run should record no endpoint.' );
		$this->assertStringContainsString( 'SLIC_STARTED_DOCKER_CONTEXT=qa-a', (string) @file_get_contents( $this->stateFile( $aDir ) ), 'The stack whose project ran should record the endpoint.' );
	}

	public function test_dc_down_is_checked_against_the_loaded_stack_endpoint(): void {
		// A is started on qa-a before its target names B: B records no endpoint.
		[ $aDir ] = $this->setUpStackWhoseTargetNamesAnother( [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-a' ] );

		$output = $this->slicExec( 'dc down; echo "exit=$?"', [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-b' ] + $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '# down$#', 'dc down should not run on another endpoint than the loaded stack was started on.' . PHP_EOL . $output, false );
		$this->assertStringNotContainsString( 'exit=0', $output );

		unlink( $aDir . '/test-plugin/.env.slic.local' );
		$this->slicExec( 'stop', [ 'SLIC_DOCKER_MOCK_CURRENT_CONTEXT' => 'qa-a' ] + $this->dockerMockEnv() );
	}

	public function test_reset_says_why_a_stack_with_a_docker_config_directory_in_a_checkout_was_not_brought_down(): void {
		$pluginsDir = $this->setUpPluginsDir( 'alpha' );
		$configDir  = $pluginsDir . '/alpha/.dockercfg';
		mkdir( $configDir, 0777, true );
		$configDir = realpath( $configDir );
		$this->slicExec( 'start', [ 'DOCKER_CONFIG' => $configDir ] + $this->dockerMockEnv() );
		chdir( $this->createTempDir() );

		try {
			$output = $this->slicExec( 'reset; echo "exit=$?"', $this->dockerMockEnv() );
		} finally {
			chdir( $pluginsDir );
			$this->slicExec( 'stop', $this->dockerMockEnv() );
		}

		$this->assertStringNotContainsString( 'exit=0', $output );
		$this->assertStringContainsString( $configDir, $output, 'reset should name the Docker config directory.' . PHP_EOL . $output );
		$this->assertStringContainsString( 'inside the stack, or with --stack', $output, 'reset should say how to bring the stack down.' );
		$this->assertStringNotContainsString( '--forget-endpoint', $output, 'Forgetting the endpoint does not get around a Docker config directory in a checkout.' );
	}

	public function test_stack_stop_all_fails_when_a_stopped_stack_cannot_be_unregistered(): void {
		if ( function_exists( 'posix_getuid' ) && 0 === posix_getuid() ) {
			$this->markTestSkipped( 'root can write to a read-only directory.' );
		}
		$this->slicExec( 'stack stop all -y' );
		$this->setUpPluginsDir();
		$root  = self::slicRoot();
		$perms = fileperms( $root ) & 0777;
		// The stack is brought down, then the slic root turns read-only, so the registry cannot be written.
		$compose = $this->script(
			'case " $* " in *" down "*) chmod 555 ' . escapeshellarg( $root ) . ' ;; esac' . "\n"
			. 'exec ' . escapeshellarg( $this->dockerMockEnv()['SLIC_DOCKER_BIN'] ) . ' "$@"'
		);

		try {
			$output = $this->slicExec( 'stack stop all -y; echo "exit=$?"', [ 'SLIC_DOCKER_COMPOSE_BIN' => $compose ] + $this->dockerMockEnv() );
		} finally {
			chmod( $root, $perms );
		}

		$this->assertStringContainsString( 'Failed to stop 1 stack', $output, 'A stack left registered should count as a failure.' . PHP_EOL . $output );
		$this->assertStringNotContainsString( 'exit=0', $output );
	}

	public function test_using_labels_the_ports_of_a_stopped_stack_as_last_known(): void {
		$this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin' );
		$running = [
			'SLIC_DOCKER_BIN'        => dirname( __DIR__ ) . '/_support/bin/docker-ports-mock',
			'SLIC_DOCKER_MOCK_PORTS' => 'wordpress=44444',
		] + $this->dockerMockEnv();

		$output = $this->slicExec( 'using', $running );

		$this->assertStringContainsString( 'WordPress URL: http://localhost:44444', $output );
		$this->assertStringNotContainsString( 'last known', $output, 'A running stack\'s ports are live.' );

		$output = $this->slicExec( 'using', $this->dockerMockEnv() );

		$this->assertStringContainsString( 'not running', $output, 'A stopped stack\'s ports should be labelled.' . PHP_EOL . $output );
		$this->assertStringContainsString( 'last known', $output, 'A stopped stack\'s ports should be labelled.' . PHP_EOL . $output );
	}

	public function test_the_2x_notice_shows_the_compose_command_the_target_set(): void {
		$rootFiles = [ '.env.slic.stacks', '.env.slic.run', '.env.slic.run.backup', '.build-version', '.env.slic.local' ];
		$saved     = [];
		foreach ( $rootFiles as $file ) {
			$path           = self::slicRoot() . '/' . $file;
			$saved[ $file ] = is_file( $path ) ? file_get_contents( $path ) : null;
			if ( is_file( $path ) ) {
				unlink( $path );
			}
		}
		$pluginsDir = realpath( Directory::createTemp()->createPlugin( 'test-plugin' )->getAbsolutePath() );
		$this->createdStackIds[] = $pluginsDir;
		chdir( $pluginsDir );
		file_put_contents( self::slicRoot() . '/.env.slic.run', "SLIC_PLUGINS_DIR={$pluginsDir}\nSLIC_CURRENT_PROJECT=test-plugin\n" );
		file_put_contents( self::slicRoot() . '/.build-version', '2.5.1' );
		// The marker command would fail the test if slic ran it: the notice only shows it.
		file_put_contents( $pluginsDir . '/test-plugin/.env.slic.local', "SLIC_DOCKER_COMPOSE_BIN=docker --context target-qa compose\n" );

		try {
			$output = $this->slicExec( 'using', $this->dockerMockEnv() );
		} finally {
			chdir( $this->initialDir );
			$this->slicExec( 'stack stop all -y' );
			$stateFile = self::slicRoot() . '/.env.slic.run.' . substr( md5( $pluginsDir ), 0, 8 );
			if ( is_file( $stateFile ) ) {
				unlink( $stateFile );
			}
			foreach ( $saved as $file => $contents ) {
				$path = self::slicRoot() . '/' . $file;
				if ( null !== $contents ) {
					file_put_contents( $path, $contents );
				} elseif ( is_file( $path ) ) {
					unlink( $path );
				}
			}
		}

		$this->assertStringContainsString( "\n  SLIC_DOCKER_COMPOSE_BIN=docker --context target-qa compose\n", $output, 'The Compose command the 2.x target set should be shown.' . PHP_EOL . $output );
	}

	public function test_here_in_a_worktree_suggests_its_branch_with_an_absolute_git_dir_inherited(): void {
		$pluginDir = $this->setUpPluginsDir() . '/test-plugin';
		$git       = 'git -C ' . escapeshellarg( $pluginDir ) . ' -c user.name=slic -c user.email=slic@example.com -c commit.gpgsign=false';
		shell_exec( "{$git} init -q && {$git} add -A && {$git} commit -q -m init" );
		$this->slicExec( 'use test-plugin' );
		$worktreeDir = dirname( $pluginDir ) . '/test-plugin-feature-x';
		shell_exec( 'git -C ' . escapeshellarg( $pluginDir ) . ' worktree add -q ' . escapeshellarg( $worktreeDir ) . ' -b feature-x 2>&1' );
		chdir( $worktreeDir );

		$output = $this->slicExec( 'here', [ 'GIT_DIR' => realpath( $pluginDir . '/.git' ) ] );

		// The suggested command quotes the branch, as every hint that prints one does.
		$this->assertStringContainsString( 'slic worktree add ' . escapeshellarg( 'feature-x' ), $output, 'The worktree\'s own branch should be suggested.' . PHP_EOL . $output );
	}
}

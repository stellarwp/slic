<?php

namespace StellarWP\Slic\Test\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use StellarWP\Slic\Test\Support\Factories\Directory;

class StackTest extends BaseTestCase {

	public function test_listing_stacks_from_outside_them_creates_no_directories_there(): void {
		$this->setUpPluginsDir( 'plugin-one' );
		$this->setUpPluginsDir( 'plugin-two' );
		$cwd = $this->createTempDir();
		chdir( $cwd );

		$output = $this->slicExec( 'stack list' );

		$this->assertSame( [], array_values( array_diff( scandir( $cwd ), [ '.', '..' ] ) ), 'stack list should create nothing in the working directory.' . PHP_EOL . $output );
	}

	public function test_stopping_another_stack_uses_its_php_version(): void {
		$otherStack = realpath( $this->setUpPluginsDir( 'other-plugin' ) );
		$this->slicExec( 'php-version set 8.3 --skip-rebuild' );
		// Run from a stack with a different PHP version, so slic starts with that one.
		$this->setUpPluginsDir();
		$this->slicExec( 'php-version set 8.2 --skip-rebuild' );

		$this->slicExec( 'stack stop ' . escapeshellarg( $otherStack ), $this->dockerMockLogEnv( [ 'SLIC_PHP_VERSION' ] ) );

		$this->assertDockerCalled(
			'# down .*\[SLIC_PHP_VERSION=8\.3\]$#',
			'Stopping another stack should use that stack\'s PHP version.'
		);
	}

	public function test_stopping_another_stack_keeps_a_php_version_given_on_the_command_line(): void {
		$otherStack = realpath( $this->setUpPluginsDir( 'other-plugin' ) );
		$this->slicExec( 'php-version set 8.3 --skip-rebuild' );
		$this->setUpPluginsDir();

		$this->slicExec(
			'stack stop ' . escapeshellarg( $otherStack ),
			[ 'SLIC_PHP_VERSION' => '8.1' ] + $this->dockerMockLogEnv( [ 'SLIC_PHP_VERSION' ] )
		);

		$this->assertDockerCalled(
			'# down .*\[SLIC_PHP_VERSION=8\.1\]$#',
			'A PHP version given on the command line should override the stopped stack\'s own.'
		);
	}

	public function test_stopping_another_stack_does_not_carry_over_a_setting_of_the_current_target(): void {
		$otherStack = realpath( $this->setUpPluginsDir( 'other-plugin' ) );
		// Run from a stack whose target sets a value the other stack lacks.
		$pluginsDir = $this->setUpPluginsDir();
		file_put_contents( $pluginsDir . '/test-plugin/.env.slic.local', "DOCKER_CONTEXT=current-stack-context\n" );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$this->slicExec( 'stack stop ' . escapeshellarg( $otherStack ), $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$this->assertDockerCalled(
			'# down .*\[DOCKER_CONTEXT=\]$#',
			'Stopping another stack should not use a setting of the current stack\'s target.'
		);
	}

	public function test_a_stack_keeps_its_settings_when_unregistering_it_cannot_write_the_registry(): void {
		$otherStack = realpath( $this->setUpPluginsDir( 'other-plugin' ) );
		$pluginsDir = realpath( $this->setUpPluginsDir() );
		$stateFile  = self::slicRoot() . '/.env.slic.run.' . substr( md5( $pluginsDir ), 0, 8 );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		$this->assertFileExists( $stateFile );
		// JSON reads 1e999 as INF and cannot write it back, so the registry write fails.
		$registry = self::slicRoot() . '/.env.slic.stacks';
		$original = file_get_contents( $registry );
		$stacks   = json_decode( $original, true );
		$stacks[ $otherStack ]['unwritable'] = '__INF__';
		file_put_contents( $registry, str_replace( '"__INF__"', '1e999', json_encode( $stacks ) ) );

		try {
			$output = $this->slicExec( 'stack stop ' . escapeshellarg( $pluginsDir ), $this->dockerMockEnv() );
			$after  = json_decode( file_get_contents( $registry ), true );
		} finally {
			file_put_contents( $registry, $original );
		}

		$this->assertArrayHasKey( $pluginsDir, $after, 'The failed write should leave the stack registered.' . PHP_EOL . $output );
		$this->assertFileExists( $stateFile, 'A stack still registered should keep its settings.' . PHP_EOL . $output );
	}

	public function test_unregistering_a_stack_warns_when_its_settings_cannot_be_deleted(): void {
		$otherStack = realpath( $this->setUpPluginsDir( 'other-plugin' ) );
		$this->setUpPluginsDir();
		$stateFile = self::slicRoot() . '/.env.slic.run.' . substr( md5( $otherStack ), 0, 8 );
		$this->assertFileExists( $stateFile );
		// unlink() fails on a directory on every OS, as it does on Windows for a file another process has open.
		unlink( $stateFile );
		mkdir( $stateFile );
		touch( $stateFile . '/keep' );

		try {
			$output = $this->slicExec( 'stack stop ' . escapeshellarg( $otherStack ) . '; echo "exit=$?"', $this->dockerMockEnv() );
			$after  = json_decode( file_get_contents( self::slicRoot() . '/.env.slic.stacks' ), true );
		} finally {
			unlink( $stateFile . '/keep' );
			rmdir( $stateFile );
		}

		$this->assertArrayNotHasKey( $otherStack, $after, 'The stack should be unregistered.' . PHP_EOL . $output );
		$this->assertStringContainsString( 'exit=0', $output, 'Unregistering succeeded, so the command should too.' );
		$this->assertStringContainsString( basename( $stateFile ), $output, 'The warning should name the settings file to delete.' );
		$this->assertMatchesRegularExpression( '/could not delete/i', $output, 'A settings file left behind should be reported.' );
	}

	public function test_stack_prune_removes_the_containers_and_networks_of_stopped_stacks_only(): void {
		$env = [
			// Lines of "<Compose project> <state> <container ID>".
			'SLIC_DOCKER_MOCK_PS_ALL'     => implode( "\n", [
				'slic_aaaaaaaa exited stopped-a1',
				'slic_aaaaaaaa created stopped-a2',
				'slic_bbbbbbbb running running-b1',
				'slic_bbbbbbbb exited running-b2',
				'slic exited slic-2x',
				'other exited other-project',
			] ),
			// Lines of "<Compose project> <network ID>"; slic_cccccccc has a network and no containers left.
			'SLIC_DOCKER_MOCK_NETWORK_LS' => implode( "\n", [
				'slic_aaaaaaaa net-a',
				'slic_bbbbbbbb net-b',
				'slic_cccccccc net-c',
				'slic net-2x',
				'other net-other',
			] ),
		] + $this->dockerMockLogEnv();

		$output = $this->slicExec( 'stack prune', $env );

		$this->assertDockerCalled( '#^rm stopped-a1 stopped-a2$#', 'The stopped stack\'s containers should be removed.' . PHP_EOL . $output );
		$this->assertDockerCalled( '#^network rm net-a net-c$#', 'The stopped stacks\' networks should be removed.' . PHP_EOL . $output );
		$this->assertDockerCalled( '#running-b|slic-2x|other-project|net-b|net-2x|net-other#', 'A running stack, slic 2.x and other projects should be left alone.', false );
		$this->assertStringContainsString( 'slic_aaaaaaaa', $output );
		$this->assertStringContainsString( 'slic_cccccccc', $output );
	}

	public function test_stack_prune_removes_nothing_when_no_stack_is_stopped(): void {
		$env = [
			'SLIC_DOCKER_MOCK_PS_ALL'     => 'slic_bbbbbbbb running running-b1',
			'SLIC_DOCKER_MOCK_NETWORK_LS' => 'slic_bbbbbbbb net-b',
		] + $this->dockerMockLogEnv();

		$output = $this->slicExec( 'stack prune', $env );

		$this->assertDockerCalled( '#^(rm|network rm) #', 'Nothing should be removed.', false );
		$this->assertStringContainsString( 'No stopped stacks to prune', $output );
	}

	public static function anotherStackQueryCommands(): array {
		return [
			'stack info' => [ 'stack info %s' ],
			'stack list' => [ 'stack list' ],
		];
	}

	#[DataProvider( 'anotherStackQueryCommands' )]
	public function test_another_stack_is_looked_up_in_docker_with_its_own_settings( string $command ): void {
		$otherStack = realpath( $this->setUpPluginsDir( 'other-plugin' ) );
		// Run from a stack whose target reaches Docker through a context the other stack does not use.
		$pluginsDir = $this->setUpPluginsDir();
		file_put_contents( $pluginsDir . '/test-plugin/.env.slic.local', "DOCKER_CONTEXT=current-stack-context\n" );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$this->slicExec( sprintf( $command, escapeshellarg( $otherStack ) ), $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

		$project = preg_quote( 'slic_' . substr( md5( $otherStack ), 0, 8 ), '#' );
		$this->assertDockerCalled( "#project={$project}\\b.*\\[DOCKER_CONTEXT=\\]$#", 'The other stack should be looked up in Docker.' );
		$this->assertDockerCalled(
			"#project={$project}\\b.*\\[DOCKER_CONTEXT=current-stack-context\\]$#",
			'The other stack should not be looked up with a setting of the current stack\'s target.',
			false
		);
	}

	public function test_listing_stacks_does_not_run_a_docker_binary_another_stacks_target_chooses(): void {
		$marker = $this->createTempDir() . '/ran';
		$script = $this->createTempDir() . '/docker';
		file_put_contents( $script, "#!/bin/sh\ntouch " . escapeshellarg( $marker ) . "\n" );
		chmod( $script, 0755 );
		$otherDir = $this->setUpPluginsDir();
		file_put_contents( $otherDir . '/test-plugin/.env.slic.local', "SLIC_DOCKER_BIN={$script}\n" );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		$this->setUpPluginsDir();
		@unlink( $marker );

		$this->slicExec( 'stack list', $this->dockerMockEnv() );

		$this->assertFileDoesNotExist( $marker, "Listing stacks should not run an executable another stack's target file names." );
	}

	/**
	 * Writes `docker` and `timeout` scripts that create a marker file, to put first in a target's PATH.
	 *
	 * @return array{0: string, 1: string} The directory holding the scripts and the marker file they create.
	 */
	private function createMarkerExecutables(): array {
		$marker = $this->createTempDir() . '/ran';
		$binDir = $this->createTempDir();
		foreach ( [ 'docker', 'timeout' ] as $name ) {
			file_put_contents( "{$binDir}/{$name}", "#!/bin/sh\ntouch " . escapeshellarg( $marker ) . "\n" );
			chmod( "{$binDir}/{$name}", 0755 );
		}

		return [ $binDir, $marker ];
	}

	public function test_listing_stacks_does_not_run_an_executable_found_on_a_path_or_docker_config_another_stacks_target_sets(): void {
		[ $binDir, $marker ] = $this->createMarkerExecutables();
		$otherDir = $this->setUpPluginsDir();
		// A Docker config directory can name CLI plugins and hooks that Docker runs: it chooses executables as PATH does.
		file_put_contents( $otherDir . '/test-plugin/.env.slic.local', "PATH={$binDir}:" . getenv( 'PATH' ) . "\nDOCKER_CONFIG={$binDir}\n" );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		$this->setUpPluginsDir();
		@unlink( $marker );

		$this->slicExec( 'stack list', $this->dockerMockLogEnv( [ 'DOCKER_CONFIG' ] ) );

		$this->assertFileDoesNotExist( $marker, "Listing stacks should not run an executable on a PATH another stack's target file sets." );
		$project = preg_quote( 'slic_' . substr( md5( realpath( $otherDir ) ), 0, 8 ), '#' );
		$this->assertDockerCalled( "#project={$project}\\b#", 'The other stack should be looked up in Docker.' );
		$this->assertDockerCalled(
			'#project=' . $project . '\\b.*\\[DOCKER_CONFIG=' . preg_quote( $binDir, '#' ) . '\\]$#',
			"The other stack should not be looked up with the Docker config directory its target file sets.",
			false
		);
	}

	public function test_listing_the_only_stack_from_outside_it_does_not_run_an_executable_found_on_a_path_its_target_sets(): void {
		[ $binDir, $marker ] = $this->createMarkerExecutables();
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$stackDir = $this->setUpPluginsDir();
		// Naming its own stack in the file must not make the target's settings the ones slic lists the stack with.
		file_put_contents(
			$stackDir . '/test-plugin/.env.slic.local',
			"PATH={$binDir}:" . getenv( 'PATH' ) . "\nSLIC_STACK=" . realpath( $stackDir ) . "\n"
		);
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		chdir( $this->createTempDir() );
		@unlink( $marker );

		$this->slicExec( 'stack list', $this->dockerMockEnv() );

		$this->assertFileDoesNotExist( $marker, "Listing the only stack from outside it should not run an executable on a PATH its target file sets." );
	}

	public function test_the_only_stack_used_from_outside_it_does_not_run_an_executable_found_on_a_path_its_target_sets(): void {
		[ $binDir, $marker ] = $this->createMarkerExecutables();
		file_put_contents( "{$binDir}/git", "#!/bin/sh\ntouch " . escapeshellarg( $marker ) . "\n" );
		chmod( "{$binDir}/git", 0755 );
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$stackDir = $this->setUpPluginsDir();
		file_put_contents( $stackDir . '/test-plugin/.env.slic.local', "PATH={$binDir}:" . getenv( 'PATH' ) . "\n" );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		chdir( $this->createTempDir() );
		$remoteVersionFile = self::slicRoot() . '/.remote-version';
		$remoteVersion     = file_get_contents( $remoteVersionFile );

		try {
			foreach ( [ 'stack list', 'stack info' ] as $command ) {
				// A stale update check runs `git ls-remote`.
				file_put_contents( $remoteVersionFile, '2000-01-01:0.0.0' );
				@unlink( $marker );

				$this->slicExec( $command, $this->dockerMockEnv() );

				$this->assertFileDoesNotExist( $marker, "`slic {$command}` from outside the only stack should not run an executable on a PATH its target file sets." );
			}
		} finally {
			file_put_contents( $remoteVersionFile, $remoteVersion );
		}
	}

	public function test_the_update_check_does_not_run_a_git_found_on_a_path_the_target_sets(): void {
		$marker = $this->createTempDir() . '/ran';
		$binDir = $this->createTempDir();
		file_put_contents( "{$binDir}/git", "#!/bin/sh\ntouch " . escapeshellarg( $marker ) . "\n" );
		chmod( "{$binDir}/git", 0755 );
		$stackDir = $this->setUpPluginsDir();
		file_put_contents( $stackDir . '/test-plugin/.env.slic.local', "PATH={$binDir}:" . getenv( 'PATH' ) . "\n" );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		$remoteVersionFile = self::slicRoot() . '/.remote-version';
		$remoteVersion     = file_get_contents( $remoteVersionFile );
		file_put_contents( $remoteVersionFile, '2000-01-01:0.0.0' );

		try {
			$this->slicExec( 'ps', $this->dockerMockEnv() );
		} finally {
			file_put_contents( $remoteVersionFile, $remoteVersion );
		}

		$this->assertFileDoesNotExist( $marker, 'The update check should run the git on the PATH slic started with.' );
	}

	public function test_the_only_stack_used_from_outside_it_keeps_its_targets_other_settings(): void {
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$stackDir = $this->setUpPluginsDir();
		$binDir   = $this->createTempDir();
		file_put_contents( $stackDir . '/test-plugin/.env.slic.local', "SLIC_PHP_VERSION=8.1\nPATH={$binDir}:" . getenv( 'PATH' ) . "\n" );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$this->slicExec( 'ps', $this->dockerMockLogEnv( [ 'PATH' ] ) );
		$this->assertDockerCalled( '# ps \[PATH=' . preg_quote( $binDir, '#' ) . ':#', 'Inside the stack, the PATH its target sets should apply.' );

		chdir( $this->createTempDir() );
		$this->slicExec( 'ps', $this->dockerMockLogEnv( [ 'SLIC_PHP_VERSION', 'PATH' ] ) );
		$this->assertDockerCalled( '# ps \[SLIC_PHP_VERSION=8\.1\]#', 'Outside the only stack, the PHP version its target sets should still apply.' );
		$this->assertDockerCalled( '# ps .*\[PATH=' . preg_quote( $binDir, '#' ) . ':#', 'Outside the only stack, the PATH its target sets should not apply.', false );
	}

	public function test_listing_the_only_stack_from_outside_it_marks_it_current(): void {
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$stackDir = $this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		chdir( $this->createTempDir() );

		$output = $this->slicExec( 'stack list', $this->dockerMockEnv() );

		// `slic using` names the only stack from anywhere, so the list marks it current too.
		$this->assertStringContainsString( realpath( $stackDir ) . ' <-current', $output );
	}

	public function test_listing_stacks_looks_up_the_stack_the_loaded_target_names_with_its_own_settings(): void {
		$otherDir = $this->setUpPluginsDir( 'other-plugin' );
		file_put_contents( $otherDir . '/other-plugin/.env.slic.local', "DOCKER_HOST=tcp://b-host:2375\n" );
		$this->slicExec( 'use other-plugin', $this->dockerMockEnv() );
		$otherStack = realpath( $otherDir );
		// Run from a stack whose target names the other stack, so that one is current but this one's settings are loaded.
		$stackDir = $this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		file_put_contents( $stackDir . '/test-plugin/.env.slic.local', "SLIC_STACK={$otherStack}\n" );

		$output = $this->slicExec( 'stack list', $this->dockerMockLogEnv( [ 'DOCKER_HOST' ] ) );

		$this->assertStringContainsString( $otherStack . ' <-current', $output );
		$project = preg_quote( 'slic_' . substr( md5( $otherStack ), 0, 8 ), '#' );
		$this->assertDockerCalled(
			"#project={$project}\\b.*\\[DOCKER_HOST=tcp://b-host:2375\\]$#",
			'The stack the loaded target names should be looked up with its own Docker endpoint.'
		);
	}

	public static function currentStackLookupCommandProvider(): array {
		return [
			'stack info'    => [ 'stack info' ],
			'worktree list' => [ 'worktree list' ],
		];
	}

	#[DataProvider( 'currentStackLookupCommandProvider' )]
	public function test_commands_look_up_the_stack_the_loaded_target_names_with_its_own_settings( string $command ): void {
		$otherDir = $this->setUpPluginsDir( 'other-plugin' );
		file_put_contents( $otherDir . '/other-plugin/.env.slic.local', "DOCKER_HOST=tcp://b-host:2375\n" );
		$this->slicExec( 'use other-plugin', $this->dockerMockEnv() );
		$otherStack = realpath( $otherDir );
		// Run from a stack whose target names the other stack, so that one is current but this one's settings are loaded.
		$stackDir = $this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		file_put_contents( $stackDir . '/test-plugin/.env.slic.local', "SLIC_STACK={$otherStack}\n" );

		$this->slicExec( $command, $this->dockerMockLogEnv( [ 'DOCKER_HOST' ] ) );

		$project = preg_quote( 'slic_' . substr( md5( $otherStack ), 0, 8 ), '#' );
		$this->assertDockerCalled(
			"#project={$project}\\b.*\\[DOCKER_HOST=tcp://b-host:2375\\]$#",
			'The stack the loaded target names should be looked up with its own Docker endpoint.'
		);
		$this->assertDockerCalled(
			"#project={$project}\\b.*\\[DOCKER_HOST=\\]$#",
			'The stack the loaded target names should not be looked up with the loaded stack\'s Docker endpoint.',
			false
		);
	}

	public function test_the_only_stack_stopped_from_outside_it_does_not_take_the_home_its_target_sets(): void {
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$stackDir = $this->setUpPluginsDir();
		// Docker runs the CLI plugins, such as `compose`, found under $HOME/.docker or $XDG_CONFIG_HOME.
		$homeDir = $this->createTempDir();
		file_put_contents( $stackDir . '/test-plugin/.env.slic.local', "HOME={$homeDir}\nXDG_CONFIG_HOME={$homeDir}\n" );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		chdir( $this->createTempDir() );

		$this->slicExec( 'stop', $this->dockerMockLogEnv( [ 'HOME', 'XDG_CONFIG_HOME' ] ) );

		$this->assertDockerCalled( '# down #', 'Stopping the only stack from outside it should still bring it down.' );
		$this->assertDockerCalled( '#' . preg_quote( $homeDir, '#' ) . '#', 'Outside the only stack, the HOME and XDG_CONFIG_HOME its target sets should not reach Docker.', false );
	}

	/**
	 * Settings a shell, PHP or ssh run a program from: none is one slic reads, so a target's file sets none of them from outside its stack.
	 */
	public static function settingsThatRunAProgramProvider(): array {
		return [
			'shell trace prompt'     => [ static fn( string $marker ): string => "SHELLOPTS=xtrace\nPS4=\$(touch {$marker})\n" ],
			'exported shell function' => [ static fn( string $marker ): string => "BASH_FUNC_docker%%=() { touch {$marker}; }\n" ],
		];
	}

	#[DataProvider( 'settingsThatRunAProgramProvider' )]
	public function test_the_only_stack_stopped_from_outside_it_does_not_run_a_program_its_target_settings_name( callable $settings ): void {
		$marker = $this->createTempDir() . '/ran';
		// Docker found on PATH, as with slic's default binaries: a shell function named `docker` would replace it.
		$binDir = $this->createTempDir();
		copy( dirname( __DIR__ ) . '/_support/bin/docker-mock', "{$binDir}/docker" );
		chmod( "{$binDir}/docker", 0755 );
		$env = [ 'SLIC_DOCKER_BIN' => '', 'SLIC_DOCKER_COMPOSE_BIN' => '', 'PATH' => "{$binDir}:" . getenv( 'PATH' ) ];
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$stackDir = $this->setUpPluginsDir();
		file_put_contents( $stackDir . '/test-plugin/.env.slic.local', $settings( $marker ) );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		chdir( $this->createTempDir() );
		@unlink( $marker );

		$this->slicExec( 'stop', $env + $this->dockerMockLogEnv() );

		$this->assertFileDoesNotExist( $marker, 'Outside the only stack, its target\'s settings should not run a program.' );
		$this->assertDockerCalled( '# down #', 'Stopping the only stack from outside it should still bring it down.' );
	}

	public function test_the_only_stack_used_from_outside_it_takes_only_the_settings_slic_reads_from_its_target(): void {
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$stackDir = $this->setUpPluginsDir();
		$iniDir   = $this->createTempDir();
		file_put_contents(
			$stackDir . '/test-plugin/.env.slic.local',
			"SLIC_PHP_VERSION=8.1\nXDK=target-key\nDOCKER_CONTEXT=target-context\n"
			. "SSH_ASKPASS=/tmp/askpass\nSSH_ASKPASS_REQUIRE=force\nPHP_INI_SCAN_DIR={$iniDir}\n"
		);
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		chdir( $this->createTempDir() );

		$this->slicExec( 'stop', $this->dockerMockLogEnv( [ 'SLIC_PHP_VERSION', 'XDK', 'DOCKER_CONTEXT', 'SSH_ASKPASS', 'SSH_ASKPASS_REQUIRE', 'PHP_INI_SCAN_DIR' ] ) );

		$this->assertDockerCalled(
			'# down .*\[SLIC_PHP_VERSION=8\.1\] \[XDK=target-key[^\]]*\] \[DOCKER_CONTEXT=target-context\] \[SSH_ASKPASS=\] \[SSH_ASKPASS_REQUIRE=\] \[PHP_INI_SCAN_DIR=\]$#',
			'Outside the only stack, the settings slic reads from its target should apply, and no other.'
		);
	}

	public function test_the_only_stack_used_from_outside_it_ignores_unknown_and_differently_cased_target_settings(): void {
		$marker = $this->createTempDir() . '/ran';
		$binary = $this->createTempDir() . '/docker';
		file_put_contents( $binary, "#!/bin/sh\ntouch " . escapeshellarg( $marker ) . "\n" );
		chmod( $binary, 0755 );
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$stackDir = $this->setUpPluginsDir();
		// Windows looks environment names up whatever their case: these would be SLIC_DOCKER_BIN and SLIC_DOCKER_COMPOSE_BIN there.
		file_put_contents(
			$stackDir . '/test-plugin/.env.slic.local',
			"SLIC_REVIEW_NOTE=invented\nSLIC_docker_bin={$binary}\nSlic_Docker_Compose_Bin={$binary}\n"
		);
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		chdir( $this->createTempDir() );

		$this->slicExec( 'stop', $this->dockerMockLogEnv( [ 'SLIC_REVIEW_NOTE', 'SLIC_docker_bin', 'Slic_Docker_Compose_Bin' ] ) );

		$this->assertDockerCalled(
			'# down .*\[SLIC_REVIEW_NOTE=\] \[SLIC_docker_bin=\] \[Slic_Docker_Compose_Bin=\]$#',
			'Outside the only stack, a setting slic does not read, or one spelled in another case, should not apply from its target.'
		);
		$this->assertFileDoesNotExist( $marker, 'Outside the only stack, the Docker binaries its target names in any case should not run.' );
	}

	public function test_stopping_all_stacks_does_not_run_the_compose_another_stacks_target_sets(): void {
		$marker  = $this->createTempDir() . '/ran';
		$compose = $this->createTempDir() . '/compose';
		file_put_contents( $compose, "#!/bin/sh\ntouch " . escapeshellarg( $marker ) . "\n" );
		chmod( $compose, 0755 );
		$otherDir = $this->setUpPluginsDir();
		file_put_contents( $otherDir . '/test-plugin/.env.slic.local', "SLIC_DOCKER_COMPOSE_BIN={$compose}\n" );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		$this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		// Inside the other stack its target's Compose binary applies.
		@unlink( $marker );

		$this->slicExec( 'stack stop all -y', $this->dockerMockLogEnv() );

		$this->assertFileDoesNotExist( $marker, 'Stopping all stacks should not run the Compose binary another stack\'s target sets.' );
		$this->assertDockerCalled( '#-p slic_' . substr( md5( realpath( $otherDir ) ), 0, 8 ) . ' .* down #', 'The other stack should still be brought down.' );
	}

	public function test_a_held_registry_lock_does_not_suggest_removing_the_lock_file(): void {
		// Deleting the lock file while its holder runs lets two processes lock different files and lose an update.
		$lockFile = self::slicRoot() . '/.env.slic.stacks.lock';
		$lock     = fopen( $lockFile, 'c' );
		$this->assertTrue( flock( $lock, LOCK_EX ), 'The test should hold the registry lock.' );
		chdir( $this->createTempDir() );

		try {
			$output = $this->slicExec( 'here', $this->dockerMockEnv() );
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}

		$this->assertStringContainsString( 'Another slic process may be running', $output );
		$this->assertStringNotContainsString( 'remove', $output, 'The lock timeout should not suggest removing the lock file.' );
	}

	public function test_stack_list_shows_registered_stacks(): void {
		$pluginsDir = $this->setUpPluginsDir();

		$output = $this->slicExec( 'stack list' );

		$this->assertStringContainsString(
			$pluginsDir,
			$output,
			'The stack list should include the registered plugins directory.'
		);
	}

	public function test_stack_list_empty_when_no_stacks(): void {
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );

		$output = $this->slicExec( 'stack list' );

		$this->assertStringContainsString(
			'No stacks registered',
			$output,
			'The stack list should indicate no stacks are registered.'
		);
	}

	public function test_stack_info_shows_stack_details(): void {
		$pluginsDir = $this->setUpPluginsDir();

		$output = $this->slicExec( 'stack info' );

		$this->assertStringContainsString(
			'Stack ID:',
			$output,
			'The stack info output should contain the Stack ID label.'
		);
		$this->assertStringContainsString(
			$pluginsDir,
			$output,
			'The stack info output should contain the plugins directory path.'
		);
		$this->assertStringContainsString(
			'Status:',
			$output,
			'The stack info output should contain the Status label.'
		);
	}

	public function test_stack_info_and_list_show_the_xdebug_port_the_stack_uses(): void {
		$this->setUpPluginsDir();
		$this->slicExec( 'xdebug port 51234', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'XDebug Port: 51234',
			$this->slicExec( 'stack info', $this->dockerMockEnv() ),
			'stack info should show the port set with xdebug port, the one the containers get.'
		);
		$this->assertStringContainsString(
			'XDebug: 51234',
			$this->slicExec( 'stack list', $this->dockerMockEnv() ),
			'stack list should show the port set with xdebug port, the one the containers get.'
		);
	}

	public function test_stack_info_and_list_show_another_stacks_target_xdebug_port(): void {
		// Stack B uses a plugin whose own .env.slic.local sets the XDebug port.
		$stackB = realpath( $this->setUpPluginsDir( 'test-plugin' ) );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		file_put_contents( $stackB . '/test-plugin/.env.slic.local', "XDP=51234\n" );

		// Ask from stack A.
		$this->setUpPluginsDir( 'other-plugin' );

		$this->assertStringContainsString(
			'XDebug Port: 51234',
			$this->slicExec( 'stack info ' . escapeshellarg( $stackB ), $this->dockerMockEnv() ),
			'stack info B from A should show the port B\'s target sets.'
		);
		$this->assertStringContainsString(
			'XDebug: 51234',
			$this->slicExec( 'stack list', $this->dockerMockEnv() ),
			'stack list from A should show the port B\'s target sets.'
		);
	}

	public function test_stack_info_and_list_show_another_stacks_port_when_its_target_moves_the_plugins_directory(): void {
		// Stack B's plugin sets the XDebug port, and points the plugins directory to another one with the plugin, before B selects it.
		$stackB = realpath( $this->setUpPluginsDir( 'test-plugin' ) );
		$moved  = $this->createTempDir();
		mkdir( $moved . '/test-plugin' );
		file_put_contents( $stackB . '/test-plugin/.env.slic.local', "XDP=51234\nSLIC_PLUGINS_DIR={$moved}\n" );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		// Ask from stack A.
		$this->setUpPluginsDir( 'other-plugin' );

		$this->assertStringContainsString(
			'XDebug Port: 51234',
			$this->slicExec( 'stack info ' . escapeshellarg( $stackB ), $this->dockerMockEnv() ),
			'stack info B from A should find B\'s target in B\'s own plugins directory.'
		);
		$this->assertStringContainsString(
			'XDebug: 51234',
			$this->slicExec( 'stack list', $this->dockerMockEnv() ),
			'stack list from A should find B\'s target in B\'s own plugins directory.'
		);
	}

	public function test_stack_info_and_list_show_the_port_another_stacks_plugins_directory_sets(): void {
		// Stack B has no target: slic reads the .env.slic.local of its plugins directory.
		$stackB = realpath( $this->setUpPluginsDir( 'test-plugin' ) );
		file_put_contents( $stackB . '/.env.slic.local', "XDP=51111\n" );

		// Ask from stack A.
		$this->setUpPluginsDir( 'other-plugin' );

		$this->assertStringContainsString(
			'XDebug Port: 51111',
			$this->slicExec( 'stack info ' . escapeshellarg( $stackB ), $this->dockerMockEnv() ),
			'stack info B from A should read B\'s plugins directory settings.'
		);
		$this->assertStringContainsString(
			'XDebug: 51111',
			$this->slicExec( 'stack list', $this->dockerMockEnv() ),
			'stack list from A should read B\'s plugins directory settings.'
		);
	}

	public function test_stack_info_and_list_show_another_stacks_port_without_the_current_stacks_subdirectory(): void {
		// Stack B uses a plugin that sets the XDebug port.
		$stackB = realpath( $this->setUpPluginsDir( 'test-plugin' ) );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		file_put_contents( $stackB . '/test-plugin/.env.slic.local', "XDP=51234\n" );

		// A stack migrated from 2.x has no subdirectory setting.
		$stateFile = self::slicRoot() . '/.env.slic.run.' . substr( md5( $stackB ), 0, 8 );
		file_put_contents( $stateFile, preg_replace( '/^SLIC_CURRENT_PROJECT_SUBDIR=.*\n?/m', '', (string) file_get_contents( $stateFile ) ) );

		// Ask from stack A, which uses a subdirectory of its plugin.
		$stackA = $this->setUpPluginsDir( 'plug' );
		mkdir( $stackA . '/plug/common' );
		$this->slicExec( 'use plug/common', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'XDebug Port: 51234',
			$this->slicExec( 'stack info ' . escapeshellarg( $stackB ), $this->dockerMockEnv() ),
			'stack info B from A should not use A\'s subdirectory.'
		);
		$this->assertStringContainsString(
			'XDebug: 51234',
			$this->slicExec( 'stack list', $this->dockerMockEnv() ),
			'stack list from A should not use A\'s subdirectory.'
		);
	}

	public function test_stack_stop_removes_stack(): void {
		// Create the stack manually to avoid tearDown trying to stop it again.
		$pluginsDir = Directory::createTemp()
		                       ->createPlugin( 'test-plugin' )
		                       ->getAbsolutePath();
		chdir( $pluginsDir );
		$this->slicExec( 'here' );
		$stackId = realpath( $pluginsDir );

		$this->slicExec( 'stack stop ' . escapeshellarg( $stackId ), $this->dockerMockEnv() );

		$output = $this->slicExec( 'stack list' );
		$this->assertStringNotContainsString(
			$stackId,
			$output,
			'The stack list should not contain the stopped stack.'
		);
	}

	public static function stopCommandProvider(): array {
		return [
			'stack stop <stack>'                    => [ 'stack stop %s', false ],
			'stack stop all'                        => [ 'stack stop all -y', false ],
			'stack stop <stack>, from another stack' => [ 'stack stop %s', true ],
			'stack stop all, from another stack'     => [ 'stack stop all -y', true ],
		];
	}

	#[DataProvider( 'stopCommandProvider' )]
	public function test_a_site_stack_whose_directory_is_gone_can_be_stopped( string $command, bool $fromAnotherStack ): void {
		// From another stack, slic starts in that one; alone, the only stack is the one whose directory is gone.
		$otherStack = $fromAnotherStack ? $this->setUpPluginsDir() : $this->createTempDir();
		$site       = $this->createTempDir();
		mkdir( $site . '/wp-content/plugins', 0777, true );
		touch( $site . '/wp-config.php' );
		chdir( $site );
		$this->slicExec( 'here' );
		$stackId                 = realpath( $site );
		$this->createdStackIds[] = $stackId;
		// Moved into a directory the test removes, so the site is gone from its path and leaves nothing behind.
		rename( $site, $this->createTempDir() . '/moved' );
		chdir( $otherStack );

		$output = $this->slicExec( sprintf( $command, escapeshellarg( $stackId ) ), $this->dockerMockLogEnv() );

		$this->assertStringNotContainsString( 'does not exist', $output );
		$this->assertDockerCalled( '#^-p slic_' . substr( md5( $stackId ), 0, 8 ) . ' .* down #', 'The stack should be brought down.' );
		$this->assertStringNotContainsString( $stackId . PHP_EOL, $this->slicExec( 'stack list' ), 'The stack should be unregistered.' );
		$this->assertDirectoryDoesNotExist( $site, 'Stopping the stack should not recreate its directory.' );
	}

	public static function stackSelectionProvider(): array {
		return [
			'--stack'    => [ true ],
			'SLIC_STACK' => [ false ],
		];
	}

	#[DataProvider( 'stackSelectionProvider' )]
	public function test_stack_stop_with_several_stacks_stops_the_selected_stack( bool $option ): void {
		$selected = realpath( $this->setUpPluginsDir() );
		$this->setUpPluginsDir();

		$this->slicExec(
			( $option ? '--stack=' . escapeshellarg( $selected ) . ' ' : '' ) . 'stack stop',
			( $option ? [] : [ 'SLIC_STACK' => $selected ] ) + $this->dockerMockLogEnv()
		);

		$this->assertDockerCalled( '#^-p slic_' . substr( md5( $selected ), 0, 8 ) . ' .* down #', 'The selected stack should be brought down.' );
		$this->assertStringNotContainsString( $selected . PHP_EOL, $this->slicExec( 'stack list' ), 'The selected stack should be unregistered.' );
	}

	public function test_a_site_stack_whose_directory_is_gone_can_be_stopped_with_a_plugin_selected(): void {
		$site = $this->createTempDir();
		mkdir( $site . '/wp-content/plugins/alpha', 0777, true );
		touch( $site . '/wp-config.php' );
		chdir( $site );
		$this->slicExec( 'here' );
		$stackId                 = realpath( $site );
		$this->createdStackIds[] = $stackId;
		$this->slicExec( 'use alpha', $this->dockerMockEnv() );
		// Moved into a directory the test removes, so the site is gone from its path and leaves nothing behind.
		rename( $site, $this->createTempDir() . '/moved' );
		chdir( $this->createTempDir() );

		$output = $this->slicExec( 'stack stop ' . escapeshellarg( $stackId ) . '; echo "exit=$?"', $this->dockerMockLogEnv() );

		$this->assertStringContainsString( 'exit=0', $output, 'A stack whose selected target is gone should still stop.' );
		$this->assertDockerCalled( '#^-p slic_' . substr( md5( $stackId ), 0, 8 ) . ' .* down #', 'The stack should be brought down.' );
	}

	public function test_stack_stop_all_stops_all_stacks(): void {
		$dirA = $this->setUpPluginsDir( 'plugin-alpha' );
		$dirB = $this->setUpPluginsDir( 'plugin-beta' );

		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );

		$output = $this->slicExec( 'stack list' );
		$this->assertStringNotContainsString(
			$dirA,
			$output,
			'The stack list should not contain the first stack after stopping all.'
		);
		$this->assertStringNotContainsString(
			$dirB,
			$output,
			'The stack list should not contain the second stack after stopping all.'
		);
	}

	public function test_stack_list_shows_multiple_stacks(): void {
		$dirA = $this->setUpPluginsDir( 'plugin-one' );
		$dirB = $this->setUpPluginsDir( 'plugin-two' );

		$output = $this->slicExec( 'stack list' );

		$this->assertStringContainsString(
			$dirA,
			$output,
			'The stack list should contain the first registered stack.'
		);
		$this->assertStringContainsString(
			$dirB,
			$output,
			'The stack list should contain the second registered stack.'
		);
	}
}

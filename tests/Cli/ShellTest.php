<?php

namespace StellarWP\Slic\Test\Cli;

class ShellTest extends BaseTestCase {

	public function test_shell_requires_use_target(): void {
		$output = $this->slicExec( 'shell' );

		$this->assertStringContainsString(
			'This command requires a target set using the use command.',
			$output,
			'Running shell without a use target should show an error.'
		);
	}

	public function test_shell_with_target_runs(): void {
		$this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$output = $this->slicExec( 'shell', $this->dockerMockLogEnv() );

		$this->assertStringContainsString(
			'Using test-plugin',
			$output,
			'The shell command should show the current target.'
		);
		$this->assertDockerCalled( '#^exec -it .*--workdir \S*/test-plugin slic-test-container bash$#', 'The shell command should open bash in the target directory.' );
	}

	public static function docker_exec_commands(): array {
		return [
			'shell'    => [ 'shell' ],
			'ssh'      => [ 'ssh' ],
			'cli'      => [ 'cli' ],
			'site-cli' => [ 'site-cli bash' ],
			'npm'      => [ 'npm test --pretty' ],
			'host-ip'  => [ 'host-ip' ],
		];
	}

	/**
	 * @dataProvider docker_exec_commands
	 */
	public function test_a_percent_sign_in_the_docker_path_reaches_docker( string $command ): void {
		$this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		$dockerDir = $this->createTempDir() . '/docker%q';
		mkdir( $dockerDir );
		copy( $this->dockerMockEnv()['SLIC_DOCKER_BIN'], $dockerDir . '/docker' );
		chmod( $dockerDir . '/docker', 0755 );

		$output = $this->slicExec( $command . ' </dev/null', [ 'SLIC_DOCKER_BIN' => $dockerDir . '/docker' ] + $this->dockerMockLogEnv() );

		$this->assertStringNotContainsString( 'ValueError', $output );
		$this->assertDockerCalled( '#^exec #', "The {$command} command should run docker exec." );
	}

	public function test_ssh_is_alias_for_shell(): void {
		$this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$output = $this->slicExec( 'ssh', $this->dockerMockEnv() );

		$this->assertStringNotContainsString(
			'not a valid command',
			$output,
			'The ssh command should be a recognized command.'
		);
	}

	public function test_shell_help_shows_usage(): void {
		$output = $this->slicExec( 'shell help' );

		$this->assertStringContainsString(
			'USAGE',
			$output,
			'The shell help should display usage information.'
		);

		$this->assertStringContainsString(
			'shell',
			$output,
			'The shell help should reference the shell command.'
		);
	}
}

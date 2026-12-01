<?php

namespace StellarWP\Slic\Test\Cli;

class RunTest extends BaseTestCase {

	public function test_run_requires_use_target(): void {
		$output = $this->slicExec( 'run' );

		$this->assertStringContainsString(
			'This command requires a target set using the use command.',
			$output,
			'Running run without a use target should show an error.'
		);
	}

	public function test_run_passes_commands_to_container(): void {
		$pluginsDir = $this->setUpPluginsDir();

		// Create a codeception.dist.yml so the run command does not bail for missing config.
		file_put_contents(
			$pluginsDir . '/test-plugin/codeception.dist.yml',
			"paths:\n  tests: tests\n"
		);

		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$output = $this->slicExec( 'run wpunit', $this->dockerMockLogEnv() );

		$this->assertStringContainsString(
			'Using test-plugin',
			$output,
			'The run command should report the current use target.'
		);
		$this->assertDockerCalled( '#--workdir \S*/test-plugin slic bash -c vendor/bin/codecept run wpunit$#', 'The run command should run the suite with Codeception.' );
	}

	public function test_run_passes_the_user_its_target_sets_as_one_argument(): void {
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$pluginsDir = $this->setUpPluginsDir();
		file_put_contents( $pluginsDir . '/test-plugin/codeception.dist.yml', "paths:\n  tests: tests\n" );
		$uid = '1000" --privileged --env "INJ=1';
		file_put_contents( $pluginsDir . '/test-plugin/.env.slic.local', "SLIC_UID={$uid}\nSLIC_GID=20\n" );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		// Inside the stack the whole target file applies, so the user is that value, as one argument.
		$user = $this->runUserArgument( 'run wpunit' );
		$this->assertStringStartsWith( '1000', $user );
		$this->assertStringEndsWith( '--privileged --env \"INJ=1:20', $user, 'The whole value should arrive as one argument.' );

		// Outside the only stack a user that is not a number does not apply at all.
		chdir( $this->createTempDir() );
		$user = $this->runUserArgument( 'run wpunit' );
		$this->assertStringNotContainsString( 'privileged', $user );
		$this->assertDoesNotMatchRegularExpression( '/\s/', $user, 'The user should arrive as one argument.' );
	}

	public static function userCommandProvider(): array {
		return [
			'run'                   => [ 'run wpunit' ],
			'cc'                    => [ 'cc' ],
			'exec'                  => [ 'exec "whoami"' ],
			'phpcs'                 => [ 'phpcs' ],
			'phpcbf'                => [ 'phpcbf' ],
			'site-cli'              => [ 'site-cli plugin list' ],
			'composer, in parallel' => [ 'composer install' ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'userCommandProvider' )]
	public function test_commands_pass_the_user_their_target_sets_as_one_argument( string $command ): void {
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$pluginsDir = $this->setUpPluginsDir();
		file_put_contents( $pluginsDir . '/test-plugin/codeception.dist.yml', "paths:\n  tests: tests\n" );
		// A plugin with a `common` directory makes `composer install` run through the parallel command pool.
		mkdir( $pluginsDir . '/test-plugin/common' );
		file_put_contents( $pluginsDir . '/test-plugin/composer.json', '{}' );
		file_put_contents( $pluginsDir . '/test-plugin/common/composer.json', '{}' );
		file_put_contents( $pluginsDir . '/test-plugin/.env.slic.local', "SLIC_UID=1000\" --privileged --env \"INJ=1\nSLIC_GID=20\n" );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		$this->slicExec( 'interactive off' );
		$this->slicExec( 'build-prompt off' );

		// Inside the stack the whole target file applies: the odd value must still be one argument.
		$user = $this->runUserArgument( $command );

		$this->assertStringEndsWith( '--privileged --env \"INJ=1:20', $user, 'The whole value should arrive as one argument.' );
	}

	/**
	 * Runs a slic command and returns the argument Docker got after `--user`, failing if it got `--privileged`.
	 */
	private function runUserArgument( string $command ): string {
		$argvLog = $this->createTempDir() . '/argv.log';
		$this->slicExec( $command, [ 'SLIC_DOCKER_MOCK_ARGV_LOG' => $argvLog ] + $this->dockerMockEnv() );
		$argv = file( $argvLog, FILE_IGNORE_NEW_LINES );

		$this->assertNotContains( '--privileged', $argv, 'A setting should not add options to the Docker command.' );
		$user = array_search( '--user', $argv, true );
		$this->assertNotFalse( $user, 'Docker should get a --user.' );

		return $argv[ $user + 1 ];
	}
}

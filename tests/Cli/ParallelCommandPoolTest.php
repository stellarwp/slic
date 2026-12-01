<?php

namespace StellarWP\Slic\Test\Cli;

class ParallelCommandPoolTest extends BaseTestCase {

	public function test_composer_install_runs_in_the_slic_service_for_the_plugin_and_its_subdirectory(): void {
		$pluginsDir = $this->setUpPluginsDir( 'test-plugin' );
		mkdir( $pluginsDir . '/test-plugin/common' );
		file_put_contents( $pluginsDir . '/test-plugin/composer.json', '{}' );
		file_put_contents( $pluginsDir . '/test-plugin/common/composer.json', '{}' );
		$this->slicExec( 'use test-plugin' );
		$this->slicExec( 'interactive off' );
		$this->slicExec( 'build-prompt off' );
		$dockerLog = tempnam( sys_get_temp_dir(), 'slic-docker-log-' );

		$this->slicExec( 'composer install', array_merge( $this->dockerMockEnv(), [
			'SLIC_DOCKER_MOCK_LOG' => $dockerLog,
		] ) );

		$calls = file( $dockerLog, FILE_IGNORE_NEW_LINES );
		$execs = [];
		foreach ( $calls as $call ) {
			if ( preg_match( '/ exec .* --workdir (\S+) (\S+) composer install$/', $call, $matches ) ) {
				$execs[ $matches[1] ] = $matches[2];
			}
		}
		ksort( $execs );

		$this->assertSame(
			[
				'/var/www/html/wp-content/plugins/test-plugin'        => 'slic',
				'/var/www/html/wp-content/plugins/test-plugin/common' => 'slic',
			],
			$execs,
			'Composer should run in the slic service for both the plugin and its common directory.'
		);
		$this->assertSame(
			[],
			preg_grep( '/^network rm /', $calls ),
			'No per-target networks are created, so none should be removed.'
		);
	}

	public function test_composer_install_runs_in_every_directory_and_reports_a_failure_without_process_control(): void {
		$pluginsDir = $this->setUpPluginsDir( 'test-plugin' );
		mkdir( $pluginsDir . '/test-plugin/common' );
		file_put_contents( $pluginsDir . '/test-plugin/composer.json', '{}' );
		file_put_contents( $pluginsDir . '/test-plugin/common/composer.json', '{}' );
		$this->slicExec( 'use test-plugin' );
		$this->slicExec( 'interactive off' );
		$this->slicExec( 'build-prompt off' );
		// PHP reads this ini file after its own, as it would on a build without pcntl, so slic runs the pool serially.
		$iniDir = $this->createTempDir();
		file_put_contents( $iniDir . '/no-pcntl.ini', "disable_functions=pcntl_fork,pcntl_waitpid\n" );
		$noPcntlEnv = [ 'PHP_INI_SCAN_DIR' => PATH_SEPARATOR . $iniDir ];
		$dockerLog  = tempnam( sys_get_temp_dir(), 'slic-docker-log-' );

		$output = $this->slicExec( 'composer install; echo "slic-exit:$?"', $noPcntlEnv + [
			'SLIC_DOCKER_MOCK_LOG' => $dockerLog,
		] );

		$this->assertStringContainsString( 'slic-exit:0', $output );
		$this->assertSame(
			[
				'/var/www/html/wp-content/plugins/test-plugin',
				'/var/www/html/wp-content/plugins/test-plugin/common',
			],
			$this->composerInstallWorkdirs( $dockerLog ),
			'Without process control, Composer should still run in the plugin and then its common directory.'
		);

		file_put_contents( $dockerLog, '' );
		$output = $this->slicExec( 'composer install; echo "slic-exit:$?"', $noPcntlEnv + [
			'SLIC_DOCKER_MOCK_LOG'  => $dockerLog,
			'SLIC_DOCKER_MOCK_FAIL' => '/common slic composer install$',
		] );

		$this->assertStringContainsString( 'slic-exit:1', $output, 'A failing directory should fail the command.' );
		$this->assertCount( 2, $this->composerInstallWorkdirs( $dockerLog ) );
	}

	public static function forkedCommandProvider(): array {
		return [
			'composer' => [ 'composer install', '/common slic composer install$' ],
			// slic runs npm through a script, `bash -c ". <script>"`, in the directory.
			'npm'      => [ 'npm install', '/common slic bash -c ' ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'forkedCommandProvider' )]
	public function test_a_failing_directory_fails_the_command_with_process_control( string $command, string $failingCall ): void {
		if ( ! function_exists( 'pcntl_fork' ) ) {
			$this->markTestSkipped( 'The PHP running the tests has no process control.' );
		}
		$pluginsDir = $this->setUpPluginsDir( 'test-plugin' );
		mkdir( $pluginsDir . '/test-plugin/common' );
		foreach ( [ '', '/common' ] as $dir ) {
			file_put_contents( $pluginsDir . "/test-plugin{$dir}/composer.json", '{}' );
			file_put_contents( $pluginsDir . "/test-plugin{$dir}/package.json", '{}' );
		}
		$this->slicExec( 'use test-plugin' );
		$this->slicExec( 'interactive off' );
		$this->slicExec( 'build-prompt off' );

		$output = $this->slicExec( $command . '; echo "slic-exit:$?"', [ 'SLIC_DOCKER_MOCK_FAIL' => $failingCall ] + $this->dockerMockEnv() );

		$this->assertStringNotContainsString( 'slic-exit:0', $output, 'A directory that fails in a forked child should fail the command.' . PHP_EOL . $output );
	}

	/**
	 * Returns the working directories `composer install` ran in, in order, from a docker mock log.
	 */
	private function composerInstallWorkdirs( string $dockerLog ): array {
		preg_match_all( '/ exec .* --workdir (\S+) slic composer install$/m', file_get_contents( $dockerLog ), $matches );

		return $matches[1];
	}
}

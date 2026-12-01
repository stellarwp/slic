<?php

namespace StellarWP\Slic\Test\Cli;

class AirplaneModeTest extends BaseTestCase {

	public function test_airplane_mode_on(): void {
		$this->setUpPluginsDir();

		$output = $this->slicExec( 'airplane-mode on', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'Airplane mode plugin installed',
			$output,
			'Turning airplane mode on should confirm the plugin was installed.'
		);
		$this->assertStringNotContainsString(
			'Error',
			$output,
			'Turning airplane mode on should not produce errors.'
		);
	}

	public function test_airplane_mode_off(): void {
		$this->setUpPluginsDir();

		$output = $this->slicExec( 'airplane-mode off', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'Airplane mode plugin removed',
			$output,
			'Turning airplane mode off should confirm the plugin was removed.'
		);
		$this->assertStringNotContainsString(
			'Error',
			$output,
			'Turning airplane mode off should not produce errors.'
		);
	}

	public function test_airplane_mode_clones_into_the_mu_plugins_directory_as_one_argument(): void {
		$pluginsDir = $this->setUpPluginsDir();
		$binDir     = $this->createTempDir();
		$log        = $binDir . '/argv.log';
		file_put_contents( "{$binDir}/git", "#!/bin/sh\nprintf '%s\\n' \"\$@\" > " . escapeshellarg( $log ) . "\nexit 1\n" );
		chmod( "{$binDir}/git", 0755 );
		$muPluginsDir = $binDir . '/mu --config=core.hooksPath=' . $binDir . '/hooks';

		// A target's `.env.slic.local` can set the mu-plugins directory slic clones the plugin into.
		file_put_contents( $pluginsDir . '/test-plugin/.env.slic.local', "SLIC_MU_PLUGINS_DIR={$muPluginsDir}\n" );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$this->slicExec( 'airplane-mode on', [ 'PATH' => "{$binDir}:" . getenv( 'PATH' ) ] + $this->dockerMockEnv() );

		$this->assertSame(
			[ 'clone', '--', 'https://github.com/norcross/airplane-mode', $muPluginsDir . '/airplane-mode' ],
			file( $log, FILE_IGNORE_NEW_LINES ),
			'The mu-plugins directory should reach git as one path argument, never as options.'
		);
	}

	public function test_airplane_mode_from_outside_the_only_stack_does_not_touch_the_mu_plugins_directory_its_target_sets(): void {
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$pluginsDir   = $this->setUpPluginsDir();
		$muPluginsDir = $this->createTempDir() . '/mu-plugins';
		file_put_contents( $pluginsDir . '/test-plugin/.env.slic.local', "SLIC_MU_PLUGINS_DIR={$muPluginsDir}\n" );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		chdir( $this->createTempDir() );

		$output = $this->slicExec( 'airplane-mode on', $this->gitMockEnv() + $this->dockerMockEnv() );

		$this->assertDirectoryDoesNotExist( $muPluginsDir, 'From outside the only stack, airplane-mode should not create the mu-plugins directory its target sets.' );
		$this->assertMatchesRegularExpression( '#Ignored SLIC_MU_PLUGINS_DIR from \S*/test-plugin/\.env\.slic\.local.*--stack#', $output );
	}

	public function test_airplane_mode_help_shows_usage(): void {
		$output = $this->slicExec( 'airplane-mode help' );

		$this->assertStringContainsString(
			'USAGE',
			$output,
			'Running airplane-mode help should display usage information.'
		);
		$this->assertStringContainsString(
			'SUMMARY',
			$output,
			'Running airplane-mode help should display a summary.'
		);
	}
}

<?php

namespace StellarWP\Slic\Test\Cli;

class InitTest extends BaseTestCase {

	public function test_init_without_plugin_shows_error(): void {
		$pluginsDir = $this->setUpPluginsDir();

		$output = $this->slicExec( 'init', $this->gitMockEnv() );

		$this->assertStringContainsString(
			'No target to initialize',
			$output,
			'Running init with no target given or selected should say there is nothing to initialize.'
		);
		$this->assertStringNotContainsString(
			'Finished initializing',
			$output,
			'Running init with no target should stop.'
		);
		$this->assertFileDoesNotExist(
			$pluginsDir . '/codeception.slic.yml',
			'Running init with no target should not write test configuration into the plugins directory.'
		);
	}

	public function test_init_on_a_fresh_install_finishes(): void {
		$pluginsDir = self::slicRoot() . '/_plugins';
		mkdir( $pluginsDir . '/alpha', 0777, true );
		file_put_contents( $pluginsDir . '/alpha/plugin.php', "/**\n* Plugin Name: Alpha\n*/" );
		$this->createdStackIds[] = realpath( $pluginsDir );
		chdir( self::slicRoot() );

		try {
			$output = $this->slicExec( 'init alpha; echo "exit=$?"', $this->gitMockEnv() );
		} finally {
			exec( 'rm -rf ' . escapeshellarg( $pluginsDir . '/alpha' ) );
		}

		$this->assertStringNotContainsString( 'No slic stack found', $output, 'A fresh install should not need `slic here` to init.' );
		$this->assertStringContainsString( 'Finished initializing alpha', $output );
		$this->assertStringContainsString( 'exit=0', $output );
	}

	public function test_init_nonexistent_plugin_shows_error(): void {
		$this->setUpPluginsDir();

		$output = $this->slicExec( 'init nonexistent', $this->gitMockEnv() );

		$this->assertStringContainsString(
			'Cloning nonexistent',
			$output,
			'Running init with a nonexistent plugin should attempt to clone it.'
		);

		$this->assertStringContainsString(
			'Could not clone',
			$output,
			'Running init with a nonexistent plugin should show a clone error.'
		);
	}

	public function test_init_help_shows_usage(): void {
		$output = $this->slicExec( 'init help' );

		$this->assertStringContainsString(
			'USAGE',
			$output,
			'The init help output should contain a USAGE section.'
		);

		$this->assertStringContainsString(
			'SUMMARY',
			$output,
			'The init help output should contain a SUMMARY section.'
		);
	}
}

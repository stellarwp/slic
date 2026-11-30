<?php

namespace StellarWP\Slic\Test\Cli;

class UpdateTest extends BaseTestCase {

	public function test_update_help_shows_usage(): void {
		$output = $this->slicExec( 'update help' );

		$this->assertStringContainsString(
			'USAGE',
			$output,
			'The update help output should contain a USAGE section.'
		);

		$this->assertStringContainsString(
			'SUMMARY',
			$output,
			'The update help output should contain a SUMMARY section.'
		);
	}

	public function test_upgrade_help_shows_usage(): void {
		$output = $this->slicExec( 'upgrade help' );

		$this->assertStringContainsString(
			'USAGE',
			$output,
			'The upgrade help output should contain a USAGE section.'
		);

		$this->assertStringContainsString(
			'SUMMARY',
			$output,
			'The upgrade help output should contain a SUMMARY section.'
		);
	}

	public function test_update_keeps_the_stack_and_its_settings(): void {
		$this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		$this->slicExec( 'xdebug port 9100' );

		// Not interactive, so update takes the default answer and stops the stack first.
		$this->slicExec( 'update', $this->dockerMockLogEnv() );
		$this->assertDockerCalled( '/ down --volumes --remove-orphans$/', 'Updating should stop the stack first.' );

		$this->assertStringContainsString(
			'Using test-plugin',
			$this->slicExec( 'using', $this->dockerMockEnv() ),
			'Updating should keep the stack registered with its target.'
		);
		$this->assertStringContainsString(
			'Remote port: 9100',
			$this->slicExec( 'xdebug status', $this->dockerMockEnv() ),
			'Updating should keep the stack settings.'
		);
	}

	public function test_a_fresh_install_does_not_ask_for_an_update(): void {
		$rootFiles = [ '.env.slic.stacks', '.env.slic.run', '.build-version' ];
		$saved     = [];
		foreach ( $rootFiles as $file ) {
			$path           = self::slicRoot() . '/' . $file;
			$saved[ $path ] = is_file( $path ) ? file_get_contents( $path ) : null;
			if ( is_file( $path ) ) {
				unlink( $path );
			}
		}

		try {
			$this->setUpPluginsDir();
			$output       = $this->slicExec( 'using', $this->dockerMockEnv() );
			$buildVersion = (string) @file_get_contents( self::slicRoot() . '/.build-version' );
		} finally {
			foreach ( $saved as $path => $contents ) {
				if ( null !== $contents ) {
					file_put_contents( $path, $contents );
				} elseif ( is_file( $path ) ) {
					unlink( $path );
				}
			}
		}

		$this->assertStringNotContainsString( 'not up to date', $output, 'A fresh install has nothing to update.' );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+\.\d+/', $buildVersion, 'The first stack should record the CLI version as built.' );
	}
}

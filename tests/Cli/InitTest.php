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

	public function test_init_with_stacks_and_none_selected_fails_before_writing_anything(): void {
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$this->setUpPluginsDir();
		$this->setUpPluginsDir();
		$pluginDir = self::slicRoot() . '/_plugins/alpha';
		mkdir( $pluginDir, 0777, true );
		file_put_contents( $pluginDir . '/plugin.php', "/**\n* Plugin Name: Alpha\n*/" );
		chdir( $this->createTempDir() );

		try {
			$output = $this->slicExec( 'init alpha; echo "exit=$?"', $this->gitMockEnv() );
			$written = array_values( array_diff( scandir( $pluginDir ), [ '.', '..', 'plugin.php' ] ) );
		} finally {
			exec( 'rm -rf ' . escapeshellarg( $pluginDir ) );
		}

		$this->assertStringContainsString( 'No slic stack found', $output );
		$this->assertStringContainsString( 'Multiple stacks exist', $output );
		$this->assertStringContainsString( 'exit=1', $output );
		$this->assertSame( [], $written, 'init should not write into a plugin before it knows the stack.' );
	}

	public function test_init_without_building_finishes_with_stacks_and_none_selected(): void {
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$this->setUpPluginsDir();
		$this->setUpPluginsDir();
		$pluginDir = self::slicRoot() . '/_plugins/alpha';
		mkdir( $pluginDir, 0777, true );
		file_put_contents( $pluginDir . '/plugin.php', "/**\n* Plugin Name: Alpha\n*/" );
		$localEnv = self::slicRoot() . '/.env.slic.local';
		$saved    = is_file( $localEnv ) ? file_get_contents( $localEnv ) : null;
		file_put_contents( $localEnv, "SLIC_BUILD_PROMPT=0\n", FILE_APPEND );
		chdir( $this->createTempDir() );

		try {
			$output = $this->slicExec( 'init alpha; echo "exit=$?"', $this->gitMockEnv() );
			$written = array_values( array_diff( scandir( $pluginDir ), [ '.', '..', 'plugin.php' ] ) );
		} finally {
			null === $saved ? unlink( $localEnv ) : file_put_contents( $localEnv, $saved );
			exec( 'rm -rf ' . escapeshellarg( $pluginDir ) );
		}

		$this->assertStringContainsString( 'Finished initializing alpha', $output, 'Without building, init needs no stack.' );
		$this->assertStringContainsString( 'exit=0', $output );
		$this->assertSame( [ '.env.testing.slic', 'codeception.slic.yml' ], $written );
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

	public function test_init_clones_the_repository_its_git_domain_names_as_one_argument(): void {
		$pluginsDir = $this->setUpPluginsDir();
		$binDir     = $this->createTempDir();
		$log        = $binDir . '/argv.log';
		file_put_contents( "{$binDir}/git", "#!/bin/sh\nprintf '%s\\n' \"\$@\" > " . escapeshellarg( $log ) . "\nexit 1\n" );
		chmod( "{$binDir}/git", 0755 );
		$domain = 'x:y -c core.sshCommand="touch ' . $binDir . '/ran" -c a.b=c';

		// The root `.env.slic` sets the domain: a target's `.env.slic.local` is where another one comes from.
		file_put_contents( $pluginsDir . '/test-plugin/.env.slic.local', "SLIC_GIT_DOMAIN={$domain}\n" );
		$this->slicExec( 'use test-plugin' );

		$this->slicExec( "init nonexistent 'some branch'", [ 'PATH' => "{$binDir}:" . getenv( 'PATH' ) ] );

		$this->assertSame(
			[ 'clone', '-b', 'some branch', '--recursive', '--', "git@{$domain}:stellarwp/nonexistent.git" ],
			array_slice( file( $log, FILE_IGNORE_NEW_LINES ), 0, 6 ),
			'The git domain should reach git as part of the one repository argument, never as options.'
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

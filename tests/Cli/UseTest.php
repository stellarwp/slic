<?php

namespace StellarWP\Slic\Test\Cli;

class UseTest extends BaseTestCase {

	public function test_use_sets_target_plugin(): void {
		$this->setUpPluginsDir();

		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$output = $this->slicExec( 'using' );

		$this->assertStringContainsString(
			'Using test-plugin',
			$output,
			'The using command should report the set target.'
		);
	}

	public function test_use_on_a_fresh_install_uses_a_plugin_in_the_default_plugins_directory(): void {
		$pluginDir = self::slicRoot() . '/_plugins/fresh-plugin';
		mkdir( $pluginDir, 0777, true );
		file_put_contents( $pluginDir . '/plugin.php', "/**\n* Plugin Name: Fresh Plugin\n*/" );
		$this->createdStackIds[] = realpath( self::slicRoot() . '/_plugins' );
		// `./_plugins` in .env.slic is relative to the directory slic runs in.
		chdir( self::slicRoot() );

		try {
			$output = $this->slicExec( 'use fresh-plugin', $this->dockerMockEnv() );
		} finally {
			unlink( $pluginDir . '/plugin.php' );
			rmdir( $pluginDir );
		}

		$this->assertStringNotContainsString( 'No slic stack found', $output, 'A fresh install should not need `slic here` to use a plugin in _plugins.' );
		$this->assertStringContainsString( 'Using fresh-plugin', $output, 'A fresh install should use a plugin in the default _plugins directory.' );
	}

	public function test_use_on_a_fresh_install_leaves_a_stack_registered_after_its_check_alone(): void {
		// Another slic process registers this stack after `use` found no stack; it has the plugin too, so `use` can act on it.
		$otherStackId = realpath( $this->setUpPluginsDir( 'fresh-plugin' ) );
		$pluginDir    = self::slicRoot() . '/_plugins/fresh-plugin';
		mkdir( $pluginDir, 0777, true );
		file_put_contents( $pluginDir . '/plugin.php', "/**\n* Plugin Name: Fresh Plugin\n*/" );
		$this->createdStackIds[] = realpath( self::slicRoot() . '/_plugins' );
		chdir( self::slicRoot() );
		// The prepended file shows `use`'s check an empty registry: the stack registered after it.
		$iniDir = $this->createTempDir();
		file_put_contents( $iniDir . '/race.ini', 'auto_prepend_file=' . dirname( __DIR__ ) . '/_support/use-registry-race.php' );
		$env = [ 'PHP_INI_SCAN_DIR' => PATH_SEPARATOR . $iniDir ] + $this->dockerMockLogEnv();

		try {
			$output = $this->slicExec( 'use fresh-plugin', $env );
		} finally {
			unlink( $pluginDir . '/plugin.php' );
			rmdir( $pluginDir );
		}

		$this->assertDockerCalled( '/\bdown\b/', 'Creating the first stack must not stop any stack.', false );
		$stacks = json_decode( (string) file_get_contents( self::slicRoot() . '/.env.slic.stacks' ), true );
		$this->assertArrayHasKey( $otherStackId, $stacks, 'Creating the first stack must not unregister another stack.' );
		$this->assertStringContainsString( 'Using fresh-plugin', $output, 'use should use the plugin in the stack it created.' );
	}

	public function test_use_on_a_fresh_install_configures_the_stack_it_created_not_one_registered_after_its_check(): void {
		$pluginDir = self::slicRoot() . '/_plugins/fresh-plugin';
		mkdir( $pluginDir, 0777, true );
		file_put_contents( $pluginDir . '/plugin.php', "/**\n* Plugin Name: Fresh Plugin\n*/" );
		file_put_contents( $pluginDir . '/slic.json', json_encode( [ 'phpVersion' => '8.1' ] ) );
		$stackId = realpath( self::slicRoot() . '/_plugins' );
		$this->createdStackIds[] = $stackId;
		// Another slic process registers `use`'s working directory as a stack after `use` found no stack.
		chdir( self::slicRoot() );
		$this->slicExec( 'here' );
		$otherStackId            = realpath( self::slicRoot() );
		$this->createdStackIds[] = $otherStackId;
		$iniDir = $this->createTempDir();
		file_put_contents( $iniDir . '/race.ini', 'auto_prepend_file=' . dirname( __DIR__ ) . '/_support/use-registry-race.php' );
		$env = [ 'PHP_INI_SCAN_DIR' => PATH_SEPARATOR . $iniDir ] + $this->dockerMockLogEnv();

		try {
			$output = $this->slicExec( 'use fresh-plugin', $env );
		} finally {
			unlink( $pluginDir . '/slic.json' );
			unlink( $pluginDir . '/plugin.php' );
			rmdir( $pluginDir );
		}

		$this->assertStringContainsString( "Using fresh-plugin in stack: {$stackId}", $output );
		$stateFile = static fn( string $id ) => self::slicRoot() . '/.env.slic.run.' . substr( md5( $id ), 0, 8 );
		$this->assertStringContainsString( 'SLIC_PHP_VERSION=8.1', (string) file_get_contents( $stateFile( $stackId ) ), 'The PHP version should be set on the stack use created.' );
		$this->assertStringNotContainsString( 'SLIC_PHP_VERSION=8.1', (string) file_get_contents( $stateFile( $otherStackId ) ), 'The PHP version must not be set on another stack.' );
		$composeCalls = preg_grep( '/-p slic_/', file( $env['SLIC_DOCKER_MOCK_LOG'], FILE_IGNORE_NEW_LINES ) );
		$this->assertNotEmpty( $composeCalls, 'Applying the PHP version should run Compose.' );
		$this->assertSame(
			[],
			preg_grep( '/-p slic_' . substr( md5( $stackId ), 0, 8 ) . ' /', $composeCalls, PREG_GREP_INVERT ),
			'Every Compose call should run against the stack use created.'
		);
	}

	public function test_use_on_a_fresh_install_uses_a_plugin_in_the_configured_plugins_directory(): void {
		$pluginsDir = realpath( $this->createTempDir() );
		mkdir( $pluginsDir . '/custom-plugin' );
		file_put_contents( $pluginsDir . '/custom-plugin/plugin.php', "/**\n* Plugin Name: Custom Plugin\n*/" );
		$this->createdStackIds[] = $pluginsDir;
		// slic 2.x used the plugins directory set in the root .env.slic.local, wherever it ran.
		file_put_contents( self::slicRoot() . '/.env.slic.local', "SLIC_PLUGINS_DIR={$pluginsDir}\n" );
		chdir( $this->createTempDir() );

		try {
			$output = $this->slicExec( 'use custom-plugin', $this->dockerMockEnv() );
			$using  = $this->slicExec( 'using' );
		} finally {
			unlink( self::slicRoot() . '/.env.slic.local' );
		}

		$this->assertStringContainsString( 'Using custom-plugin', $output, 'A fresh install should use a plugin in the configured plugins directory.' );
		$this->assertStringContainsString( 'Using custom-plugin', $using, 'The stack should be the configured plugins directory one.' );
	}

	public function test_use_on_a_fresh_install_uses_a_relative_configured_plugins_directory_in_the_working_directory(): void {
		$cwd = realpath( $this->createTempDir() );
		mkdir( $cwd . '/plugins/relative-plugin', 0777, true );
		file_put_contents( $cwd . '/plugins/relative-plugin/plugin.php', "/**\n* Plugin Name: Relative Plugin\n*/" );
		$this->createdStackIds[] = $cwd . '/plugins';
		// slic 2.x resolved a relative SLIC_PLUGINS_DIR from the directory it ran in.
		file_put_contents( self::slicRoot() . '/.env.slic.local', "SLIC_PLUGINS_DIR=./plugins\n" );
		chdir( $cwd );

		try {
			$output = $this->slicExec( 'use relative-plugin', $this->dockerMockEnv() );
			$using  = $this->slicExec( 'using' );
		} finally {
			unlink( self::slicRoot() . '/.env.slic.local' );
		}

		$this->assertStringContainsString( "Using relative-plugin in stack: {$cwd}/plugins", $output );
		$this->assertStringContainsString( 'Using relative-plugin', $using );
	}

	public function test_use_on_a_fresh_install_fails_when_the_configured_plugins_directory_cannot_exist(): void {
		// A file is in the way, so not even slic can create the directory.
		$file = $this->createTempDir() . '/file';
		touch( $file );
		file_put_contents( self::slicRoot() . '/.env.slic.local', "SLIC_PLUGINS_DIR={$file}/plugins\n" );
		chdir( $this->createTempDir() );

		try {
			$output = $this->slicExec( 'use', $this->dockerMockEnv() );
		} finally {
			unlink( self::slicRoot() . '/.env.slic.local' );
		}

		$this->assertStringContainsString( "The plugins directory {$file}/plugins, set in SLIC_PLUGINS_DIR, does not exist.", $output );
		$registry = self::slicRoot() . '/.env.slic.stacks';
		$this->assertEmpty( is_file( $registry ) ? json_decode( (string) file_get_contents( $registry ), true ) : [], 'No stack should be registered.' );
	}

	public function test_use_invalid_target_shows_error(): void {
		$this->setUpPluginsDir();

		$output = $this->slicExec( 'use nonexistent-plugin', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'is not a valid target',
			$output,
			'Using a nonexistent plugin should show an invalid target error.'
		);
	}

	public function test_use_lists_available_targets(): void {
		$this->setUpPluginsDir();

		$output = $this->slicExec( 'use nonexistent-plugin', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'test-plugin',
			$output,
			'The error output should list available targets.'
		);
	}

	public function test_use_with_subdir_target(): void {
		$pluginsDir = $this->setUpPluginsDir( 'my-plugin' );

		// Add a subdirectory target inside the plugin.
		mkdir( $pluginsDir . '/my-plugin/common', 0777, true );
		file_put_contents(
			$pluginsDir . '/my-plugin/common/plugin.php',
			"/**\n* Plugin Name: Common\n*/"
		);

		$this->slicExec( 'use my-plugin/common', $this->dockerMockEnv() );

		$output = $this->slicExec( 'using' );

		$this->assertStringContainsString(
			'Using my-plugin/common',
			$output,
			'The using command should report the subdirectory target.'
		);
	}

	public function test_use_changes_target(): void {
		$pluginsDir = $this->setUpPluginsDir( 'first-plugin' );

		// Add a second plugin to the plugins directory.
		mkdir( $pluginsDir . '/second-plugin', 0777, true );
		file_put_contents(
			$pluginsDir . '/second-plugin/plugin.php',
			"/**\n* Plugin Name: Second Plugin\n*/"
		);

		$this->slicExec( 'use first-plugin', $this->dockerMockEnv() );
		$this->slicExec( 'use second-plugin', $this->dockerMockEnv() );

		$output = $this->slicExec( 'using' );

		$this->assertStringContainsString(
			'Using second-plugin',
			$output,
			'The using command should report the most recently set target.'
		);
	}

	public function test_use_without_here_shows_error(): void {
		// Set up a plugins directory without running 'here' to register it.
		$tempDir = sys_get_temp_dir() . '/slic-no-here-' . uniqid( '', true );
		mkdir( $tempDir, 0777, true );
		mkdir( $tempDir . '/test-plugin', 0777, true );
		file_put_contents(
			$tempDir . '/test-plugin/plugin.php',
			"/**\n* Plugin Name: Test Plugin\n*/"
		);
		chdir( $tempDir );

		$output = $this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'is not a valid target',
			$output,
			'Using a plugin without a configured here directory should show an error.'
		);

		chdir( $this->initialDir );
		exec( 'rm -rf ' . escapeshellarg( $tempDir ) );
	}

	public function test_use_without_target_outside_a_terminal_uses_the_current_directory(): void {
		$pluginsDir = $this->setUpPluginsDir( 'first-plugin' );
		mkdir( $pluginsDir . '/second-plugin', 0777, true );
		file_put_contents(
			$pluginsDir . '/second-plugin/plugin.php',
			"/**\n* Plugin Name: Second Plugin\n*/"
		);
		$this->slicExec( 'use first-plugin', $this->dockerMockEnv() );

		chdir( $pluginsDir . '/second-plugin' );
		$this->slicExec( 'use', $this->dockerMockEnv() );
		chdir( $pluginsDir );

		$this->assertStringContainsString(
			'Using second-plugin',
			$this->slicExec( 'using' ),
			'Without a target and a terminal, use should switch to the current directory, as in slic 2.'
		);
	}

	public function test_use_without_target_outside_a_terminal_fails_when_the_current_directory_is_no_target(): void {
		$this->setUpPluginsDir();

		// slicExec() returns only the output, so the shell reports the exit status.
		$output = $this->slicExec( 'use </dev/null || echo use-failed', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'Detecting the current directory',
			$output,
			'Without a target and a terminal, use should say the current directory is not a target.'
		);
		$this->assertStringContainsString(
			'use-failed',
			$output,
			'Without a target and a terminal, use should exit with an error when the current directory is not a target.'
		);
	}
}

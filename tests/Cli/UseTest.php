<?php

namespace StellarWP\Slic\Test\Cli;

use PHPUnit\Framework\Attributes\DataProvider;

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

	public static function freshInstallPluginsDirProvider(): array {
		return [
			// `./_plugins` in .env.slic is relative to the directory slic runs in.
			'default ./_plugins, run from the slic root' => [ 'default', false ],
			// slic 2.x used the plugins directory set in the root .env.slic.local, wherever it ran.
			'absolute configured directory'              => [ 'absolute', false ],
			// slic 2.x resolved a relative SLIC_PLUGINS_DIR from the directory it ran in.
			'relative configured directory ./plugins'    => [ 'relative', false ],
			// A target's .env.slic.local mounts its own plugins directory; the stack is still the configured one.
			'target overrides SLIC_PLUGINS_DIR'          => [ 'absolute', true ],
		];
	}

	#[DataProvider( 'freshInstallPluginsDirProvider' )]
	public function test_use_on_a_fresh_install_registers_the_configured_plugins_directory( string $configured, bool $targetOverride ): void {
		$cwd        = 'default' === $configured ? self::slicRoot() : realpath( $this->createTempDir() );
		$pluginsDir = [
			'default'  => self::slicRoot() . '/_plugins',
			'absolute' => realpath( $this->createTempDir() ),
			'relative' => $cwd . '/plugins',
		][ $configured ];
		$plugins    = [ $pluginsDir . '/example', $pluginsDir . '/sibling' ];
		if ( $targetOverride ) {
			// The override directory has `example` only, so `sibling` is a valid target only in the configured one.
			$overrideDir = realpath( $this->createTempDir() );
			$plugins[]   = $overrideDir . '/example';
		}
		foreach ( $plugins as $plugin ) {
			mkdir( $plugin, 0777, true );
			file_put_contents( $plugin . '/plugin.php', "/**\n* Plugin Name: " . basename( $plugin ) . "\n*/" );
		}
		if ( $targetOverride ) {
			file_put_contents( $pluginsDir . '/example/.env.slic.local', "SLIC_PLUGINS_DIR={$overrideDir}\n" );
		}
		$stackId                 = realpath( $pluginsDir );
		$this->createdStackIds[] = $stackId;
		$localEnv                = self::slicRoot() . '/.env.slic.local';
		if ( 'default' !== $configured ) {
			file_put_contents( $localEnv, 'SLIC_PLUGINS_DIR=' . ( 'relative' === $configured ? './plugins' : $pluginsDir ) . "\n" );
		}
		chdir( $cwd );

		try {
			$useExample = $this->slicExec( 'use example', $this->dockerMockEnv() );
			$useSibling = $this->slicExec( 'use sibling', $this->dockerMockEnv() );
			$using      = $this->slicExec( 'using' );
			$registry   = json_decode( (string) file_get_contents( self::slicRoot() . '/.env.slic.stacks' ), true );
		} finally {
			if ( is_file( $localEnv ) ) {
				unlink( $localEnv );
			}
			if ( 'default' === $configured ) {
				exec( 'rm -rf ' . escapeshellarg( $pluginsDir . '/example' ) . ' ' . escapeshellarg( $pluginsDir . '/sibling' ) );
			}
		}

		$this->assertStringNotContainsString( 'No slic stack found', $useExample, 'A fresh install should not need `slic here`.' );
		$this->assertStringContainsString( "Using example in stack: {$stackId}", $useExample, 'The first use should register the configured plugins directory.' );
		$this->assertStringContainsString( "Using sibling in stack: {$stackId}", $useSibling, 'Another plugin in the configured plugins directory should be a valid target.' );
		$this->assertStringContainsString( 'Using sibling', $using );
		$this->assertSame( [ $stackId ], array_keys( (array) $registry ), 'The configured plugins directory should be the only stack.' );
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

	/**
	 * Configured plugins directories that cannot be a directory, relative to a temporary directory holding a regular file.
	 *
	 * @return array<string,array{string}>
	 */
	public static function unusablePluginsDirProvider(): array {
		return [
			// A file is in the way, so not even slic can create the directory.
			'a file in the way of the directory' => [ 'file/plugins' ],
			'the directory is a file'            => [ 'file' ],
		];
	}

	#[DataProvider( 'unusablePluginsDirProvider' )]
	public function test_use_on_a_fresh_install_fails_when_the_configured_plugins_directory_cannot_exist( string $relative_dir ): void {
		$tempDir = $this->createTempDir();
		touch( $tempDir . '/file' );
		$pluginsDir = "{$tempDir}/{$relative_dir}";
		file_put_contents( self::slicRoot() . '/.env.slic.local', "SLIC_PLUGINS_DIR={$pluginsDir}\n" );
		chdir( $this->createTempDir() );

		try {
			$output = $this->slicExec( 'use; echo "exit=$?"', $this->dockerMockEnv() );
		} finally {
			unlink( self::slicRoot() . '/.env.slic.local' );
		}

		$this->assertStringContainsString( "The plugins directory {$pluginsDir}, set in SLIC_PLUGINS_DIR, does not exist.", $output );
		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'The command should fail.' );
		$registry = self::slicRoot() . '/.env.slic.stacks';
		$this->assertEmpty( is_file( $registry ) ? json_decode( (string) file_get_contents( $registry ), true ) : [], 'No stack should be registered.' );
	}

	public function test_use_switches_the_target_in_the_state_file_and_registry_together(): void {
		$pluginsDir = realpath( $this->setUpPluginsDir( 'first-plugin' ) );
		mkdir( $pluginsDir . '/second-plugin' );
		file_put_contents( $pluginsDir . '/second-plugin/plugin.php', "<?php\n/**\n * Plugin Name: Second Plugin\n */" );
		$this->slicExec( 'use first-plugin', $this->dockerMockEnv() );
		$stateFile = self::slicRoot() . '/.env.slic.run.' . substr( md5( $pluginsDir ), 0, 8 );
		$registry  = self::slicRoot() . '/.env.slic.stacks';
		$target    = static fn() => json_decode( (string) file_get_contents( $registry ), true )[ $pluginsDir ]['target'] ?? null;
		// Holding the registry lock, as another `slic use` would, must keep this one from switching only the state file.
		$lock = fopen( $registry . '.lock', 'c' );
		flock( $lock, LOCK_EX );

		try {
			$this->slicExec( 'use second-plugin >/dev/null 2>&1 &', $this->dockerMockEnv() );
			for ( $i = 0; $i < 20 && ! str_contains( (string) file_get_contents( $stateFile ), 'SLIC_CURRENT_PROJECT=second-plugin' ); $i++ ) {
				usleep( 100000 );
			}
			$stateWhileLocked = (string) file_get_contents( $stateFile );
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
		for ( $i = 0; $i < 50 && 'second-plugin' !== $target(); $i++ ) {
			usleep( 100000 );
		}

		$this->assertStringContainsString( 'SLIC_CURRENT_PROJECT=first-plugin', $stateWhileLocked, 'The state file must not change apart from the registry.' );
		$this->assertSame( 'second-plugin', $target() );
		$this->assertStringContainsString( 'SLIC_CURRENT_PROJECT=second-plugin', (string) file_get_contents( $stateFile ) );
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

	public function test_using_a_target_of_the_only_stack_from_outside_it_does_not_run_the_docker_its_target_sets(): void {
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$marker = $this->createTempDir() . '/ran';
		$docker = $this->createTempDir() . '/docker';
		file_put_contents( $docker, "#!/bin/sh\ntouch " . escapeshellarg( $marker ) . "\n" );
		chmod( $docker, 0755 );
		$stackDir = $this->setUpPluginsDir();
		// A PHP version other than the stack's makes `use` restart it.
		file_put_contents( $stackDir . '/test-plugin/slic.json', json_encode( [ 'phpVersion' => '8.1' ] ) );
		file_put_contents( $stackDir . '/test-plugin/.env.slic.local', "SLIC_DOCKER_BIN={$docker}\nSLIC_DOCKER_COMPOSE_BIN={$docker}\n" );
		chdir( $this->createTempDir() );

		$this->slicExec( 'use test-plugin', $this->dockerMockLogEnv() );

		$this->assertFileDoesNotExist( $marker, '`use` from outside the only stack should not run the Docker binaries its target sets.' );
		$this->assertDockerCalled( '#-p slic_#', '`use` should apply the target PHP version with Compose.' );
	}

	public function test_use_from_outside_the_stack_keeps_the_wordpress_directory_use_recorded_inside_it(): void {
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$pluginsDir = $this->setUpPluginsDir();
		$wpDir      = $this->createTempDir();
		mkdir( $wpDir . '/wp-content' );
		file_put_contents( $pluginsDir . '/test-plugin/.env.slic.local', "SLIC_WP_DIR={$wpDir}\n" );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		$stateFile = self::slicRoot() . '/.env.slic.run.' . substr( md5( realpath( $pluginsDir ) ), 0, 8 );
		$this->assertStringContainsString( "SLIC_WP_DIR={$wpDir}", (string) file_get_contents( $stateFile ) );
		chdir( $this->createTempDir() );

		$this->slicExec( 'use test-plugin', [ 'SLIC_DOCKER_MOCK_RUNNING' => 'slic,wordpress' ] + $this->dockerMockLogEnv() );

		$this->assertStringContainsString( "SLIC_WP_DIR={$wpDir}", (string) file_get_contents( $stateFile ), '`use` from outside should keep the WordPress directory recorded inside the stack.' );
		$this->assertDockerCalled( '#rm --stop#', '`use` from outside should not recreate the services on another WordPress directory.', false );
	}

	public function test_a_php_version_with_a_line_break_does_not_add_settings_to_the_stack_state_file(): void {
		$marker   = $this->createTempDir() . '/ran';
		$stackDir = $this->setUpPluginsDir();
		$version  = "8.1\nSLIC_DOCKER_BIN=touch " . $marker . '; docker';
		file_put_contents( $stackDir . '/test-plugin/composer.json', json_encode( [ 'config' => [ 'platform' => [ 'php' => $version ] ] ] ) );

		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$stateFile = self::slicRoot() . '/.env.slic.run.' . substr( md5( realpath( $stackDir ) ), 0, 8 );
		$this->assertStringNotContainsString( 'SLIC_DOCKER_BIN', (string) file_get_contents( $stateFile ), 'A PHP version from composer.json must not write other settings to the state file.' );

		$this->setUpPluginsDir( 'other-plugin' );
		$this->slicExec( 'stack list', $this->dockerMockEnv() );

		$this->assertFileDoesNotExist( $marker, 'Listing stacks must not run a command a PHP version wrote to a state file.' );
	}
}

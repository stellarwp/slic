<?php

namespace StellarWP\Slic\Test\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use StellarWP\Slic\Test\Support\Factories\Directory;

/**
 * Upgrading from slic 2.x, which kept all its state in one global `.env.slic.run`.
 */
class MigrationTest extends BaseTestCase {
	/**
	 * The slic root files the migration reads or writes, set aside so each test starts as a 2.x install.
	 */
	private const ROOT_FILES = [ '.env.slic.stacks', '.env.slic.run', '.env.slic.run.backup', '.build-version', '.env.slic.local' ];

	/**
	 * @var array<string,string|null>
	 */
	private array $savedRootFiles = [];

	private string $pluginsDir = '';

	public function setUp(): void {
		parent::setUp();

		foreach ( self::ROOT_FILES as $file ) {
			$path                          = self::slicRoot() . '/' . $file;
			$this->savedRootFiles[ $file ] = is_file( $path ) ? file_get_contents( $path ) : null;
			if ( is_file( $path ) ) {
				unlink( $path );
			}
		}

		$this->pluginsDir = realpath( Directory::createTemp()->createPlugin( 'test-plugin' )->getAbsolutePath() );
		chdir( $this->pluginsDir );

		// A 2.x install: debug on, Composer 1, a target in use and images built by 2.x.
		file_put_contents(
			self::slicRoot() . '/.env.slic.run',
			"SLIC_PLUGINS_DIR={$this->pluginsDir}\nSLIC_CURRENT_PROJECT=test-plugin\nCLI_VERBOSITY=1\nSLIC_COMPOSER_VERSION=1\n"
		);
		file_put_contents( self::slicRoot() . '/.build-version', '2.5.1' );
	}

	public function tearDown(): void {
		// Stops the stacks the test created while its registry is still in place.
		parent::tearDown();

		$stateFile = self::slicRoot() . '/.env.slic.run.' . substr( md5( $this->pluginsDir ), 0, 8 );
		if ( is_file( $stateFile ) ) {
			unlink( $stateFile );
		}

		foreach ( $this->savedRootFiles as $file => $contents ) {
			$path = self::slicRoot() . '/' . $file;
			if ( null !== $contents ) {
				file_put_contents( $path, $contents );
			} elseif ( is_file( $path ) ) {
				unlink( $path );
			}
		}
	}

	public function test_migration_registers_the_2x_target(): void {
		$output = $this->slicExec( 'worktree list', $this->dockerMockEnv() );

		$this->assertStringContainsString( 'Migrated existing slic configuration', $output );
		$this->assertStringContainsString(
			'Worktree Status for Target: test-plugin',
			$output,
			'The migrated stack should keep the target 2.x was using.'
		);
	}

	public function test_migration_keys_a_2x_site_on_its_here_directory(): void {
		$site = realpath( Directory::createTemp()->createPlugin( 'wp-content/plugins/test-plugin' )->getAbsolutePath() );
		mkdir( $site . '/wp-content/themes' );
		touch( $site . '/wp-config.php' );
		file_put_contents(
			self::slicRoot() . '/.env.slic.run',
			"SLIC_HERE_DIR={$site}\nSLIC_PLUGINS_DIR={$site}/wp-content/plugins\nSLIC_THEMES_DIR={$site}/wp-content/themes\n"
		);
		$this->createdStackIds[] = $site;
		chdir( $site );

		$this->assertStringContainsString(
			"Stack ID: {$site}\n",
			$this->slicExec( 'stack info', $this->dockerMockEnv() ),
			'A 2.x site should be migrated to a stack keyed on the directory slic here ran in.'
		);
	}

	public function test_a_missing_2x_site_target_does_not_stop_the_migration(): void {
		$site = realpath( Directory::createTemp()->createPlugin( 'wp-content/plugins/test-plugin' )->getAbsolutePath() );
		mkdir( $site . '/wp-content/themes' );
		touch( $site . '/wp-config.php' );
		file_put_contents(
			self::slicRoot() . '/.env.slic.run',
			"SLIC_HERE_DIR={$site}\nSLIC_PLUGINS_DIR={$site}/wp-content/plugins\nSLIC_THEMES_DIR={$site}/wp-content/themes\nSLIC_CURRENT_PROJECT=gone\n"
		);
		$this->createdStackIds[] = $site;
		chdir( $site );

		// Switching away from the removed target is how a 2.x user recovers, so the migration must not exit first.
		$output = $this->slicExec( 'use test-plugin', $this->dockerMockLogEnv() );

		$this->assertStringNotContainsString( 'Unable to resolve target', $output, 'A removed 2.x target should not stop the command.' );
		$this->assertStringContainsString( 'Using test-plugin', $output, 'The command should run after the migration.' );
		$this->assertStringContainsString( 'Migrated existing slic configuration', $output, 'The migration itself should still succeed.' );
		$this->assertStringContainsString( "ps -a --filter label=com.docker.compose.project\n", $output, 'The user should be told how to find the 2.x containers.' );
		$this->assertDockerCalled( '/ (down|rm) /', 'The migration should not stop or remove any container.', false );
	}

	public function test_a_fresh_install_global_setting_is_not_migrated_as_a_2x_stack(): void {
		// A fresh 3.x install: no 2.x run file, no stacks.
		unlink( self::slicRoot() . '/.env.slic.run' );

		// `debug` writes the global run file before any stack exists.
		$this->slicExec( 'debug off', $this->dockerMockEnv() );
		$output = $this->slicExec( 'stack list', $this->dockerMockEnv() );

		$this->assertStringNotContainsString( 'Migrated existing slic configuration', $output, 'A run file of global settings only is not a 2.x stack.' );
		$this->assertStringContainsString( 'No stacks registered', $output, 'No stack should be registered for global settings.' );
	}

	public function test_a_fresh_install_that_cannot_create_the_registry_writes_no_run_file(): void {
		// A fresh 3.x install whose registry cannot be written: a directory is in its place.
		$runFile  = self::slicRoot() . '/.env.slic.run';
		$registry = self::slicRoot() . '/.env.slic.stacks';
		unlink( $runFile );
		mkdir( $registry );

		$output = $this->slicExec( 'debug off', $this->dockerMockEnv() );
		rmdir( $registry );

		$this->assertStringContainsString( 'Could not create the stack registry', $output, 'debug should say it could not mark the install as 3.x.' );
		$this->assertFileDoesNotExist( $runFile, 'Without a registry, a run file would be migrated as a 2.x stack on the next run.' );
	}

	public function test_a_migration_that_cannot_back_up_the_2x_file_stops_the_command_and_retries(): void {
		// A directory where the backup goes makes copying the 2.x file fail.
		$backup = self::slicRoot() . '/.env.slic.run.backup';
		mkdir( $backup );

		// `here` registers a stack, which would mark the migration done if the command went on.
		$other = realpath( Directory::createTemp()->createPlugin( 'other-plugin' )->getAbsolutePath() );
		chdir( $other );
		$first = $this->slicExec( 'here', $this->dockerMockEnv() );
		chdir( $this->pluginsDir );
		rmdir( $backup );

		$this->assertStringContainsString( 'Could not back up', $first, 'The migration should say why it failed.' );
		$this->assertStringNotContainsString( 'Migrated existing slic configuration', $first, 'A migration that could not back up the 2.x file should not report success.' );

		$second = $this->slicExec( 'stack list', $this->dockerMockEnv() );

		$this->assertStringContainsString( 'Migrated existing slic configuration', $second, 'The next run should migrate once the backup can be written.' );
		$this->assertStringNotContainsString( $other, $second, 'The command the failed migration stopped should register no stack.' );
		$this->assertFileExists( $backup, 'The next run should back up the 2.x file.' );
		$this->assertFileExists(
			self::slicRoot() . '/.env.slic.run.' . substr( md5( $this->pluginsDir ), 0, 8 ),
			'The next run should write the migrated stack\'s settings.'
		);
	}

	public function test_a_migration_that_cannot_lock_the_registry_keeps_the_2x_settings_for_the_retry(): void {
		// Another slic process holds the registry lock past slic's five-second wait.
		$lock = fopen( self::slicRoot() . '/.env.slic.stacks.lock', 'c' );
		flock( $lock, LOCK_EX );
		$first = $this->slicExec( 'stack list', $this->dockerMockEnv() );
		flock( $lock, LOCK_UN );
		fclose( $lock );

		$this->assertStringNotContainsString( 'Migrated existing slic configuration', $first, 'A migration that could not lock the registry should not report success.' );

		$second = $this->slicExec( 'stack list', $this->dockerMockEnv() );

		$this->assertStringContainsString( 'Migrated existing slic configuration', $second, 'The next run should migrate once the lock is free.' );
		$this->assertStringContainsString( "  {$this->pluginsDir}", $second, 'The next run should register the 2.x stack.' );
		$this->assertStringNotContainsString( '/_plugins', $second, 'The next run should not register the default plugins directory.' );
		$this->assertStringContainsString(
			'SLIC_CURRENT_PROJECT=test-plugin',
			(string) file_get_contents( self::slicRoot() . '/.env.slic.run.backup' ),
			'The backup should keep the 2.x settings.'
		);
	}

	public function test_a_migration_interrupted_while_backing_up_the_2x_file_retries_from_the_whole_file(): void {
		// A 2.x file longer than the file size limit below, with the target after the part a cut copy would keep.
		$runFile  = self::slicRoot() . '/.env.slic.run';
		$padding  = implode( '', array_map( static function ( $i ) {
			return "SLIC_TEST_PADDING_{$i}=" . str_repeat( 'x', 40 ) . "\n";
		}, range( 1, 300 ) ) );
		$original = $padding . "SLIC_PLUGINS_DIR={$this->pluginsDir}\nSLIC_CURRENT_PROJECT=test-plugin\n";
		file_put_contents( $runFile, $original );

		// The operating system stops slic once it writes past 4 blocks, partway through copying the backup.
		$env = '';
		foreach ( [ 'NO_COLOR' => '1', 'SLIC_INTERACTIVE' => '0' ] + $this->dockerMockEnv() as $key => $value ) {
			$env .= $key . '=' . escapeshellarg( $value ) . ' ';
		}
		$status = shell_exec( 'ulimit -f 4; ' . $env . 'php ' . escapeshellarg( self::slicRoot() . '/slic.php' ) . ' stack list </dev/null >/dev/null 2>&1; echo $?' );

		$this->assertNotSame( '0', trim( (string) $status ), 'The file size limit should have stopped the first run.' );
		$this->assertFileDoesNotExist( $runFile . '.backup', 'The first run should have been stopped before the backup was in place.' );
		$this->assertFileExists( $runFile . '.backup.tmp', 'The first run should have started copying the backup.' );
		$this->assertGreaterThan( 0, filesize( $runFile . '.backup.tmp' ), 'The first run should have copied part of the backup.' );
		$this->assertLessThan( strlen( $original ), filesize( $runFile . '.backup.tmp' ), 'The first run should have been stopped partway through copying the backup.' );

		$retry = $this->slicExec( 'stack list', $this->dockerMockEnv() );

		$this->assertStringContainsString( "  {$this->pluginsDir}", $retry, 'The retry should register the 2.x stack.' );
		$this->assertStringNotContainsString( '/_plugins', $retry, 'The retry should not register the default plugins directory.' );
		$this->assertSame( $original, file_get_contents( $runFile . '.backup' ), 'The backup should be the whole 2.x file.' );
	}

	public function test_a_migration_that_cannot_rewrite_the_2x_file_registers_nothing_and_retries(): void {
		// Root writes a read-only file, and nothing else fails this write alone: a directory in its place is read first and fails earlier.
		if ( 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Running as root, which can write the read-only 2.x file this test needs the rewrite to fail on.' );
		}
		$runFile = self::slicRoot() . '/.env.slic.run';
		chmod( $runFile, 0444 );

		$first = $this->slicExec( 'stack list', $this->dockerMockEnv() );
		chmod( $runFile, 0644 );

		$this->assertStringNotContainsString( 'Migrated existing slic configuration', $first, 'A migration that could not rewrite the 2.x file should not report success.' );
		$this->assertFileDoesNotExist( self::slicRoot() . '/.env.slic.stacks', 'A migration that could not rewrite the 2.x file should register no stack.' );

		$second = $this->slicExec( 'stack list', $this->dockerMockEnv() );

		$this->assertStringContainsString( 'Migrated existing slic configuration', $second, 'The next run should migrate once the 2.x file can be rewritten.' );
		$this->assertStringNotContainsString( 'SLIC_CURRENT_PROJECT', (string) file_get_contents( $runFile ), 'The target should move from the global file to the stack\'s.' );
	}

	public function test_debug_off_sticks_after_migration(): void {
		$this->slicExec( 'debug off', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'Debug status is: off',
			$this->slicExec( 'debug status', $this->dockerMockEnv() ),
			'The debug setting is global, so the migrated stack should not override it.'
		);
	}

	public function test_composer_version_set_sticks_after_migration(): void {
		$this->slicExec( 'composer set-version 2', $this->dockerMockEnv() );

		$this->slicExec( 'composer get-version', $this->dockerMockLogEnv() );

		$this->assertDockerCalled(
			// In CI slic runs exec without a terminal, with -T.
			'/ exec (-T )?slic composer --version$/',
			'The Composer version is global, so the migrated stack should not override it.'
		);
	}

	public function test_update_prompt_shows_after_migration(): void {
		$this->slicExec( 'using', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'Your slic containers are not up to date',
			$this->slicExec( 'using', $this->dockerMockEnv() ),
			'Images built by 2.x should still prompt for an update after the migration.'
		);
	}

	public function test_update_prompt_shows_after_migrating_a_2x_install_with_no_build_version(): void {
		// Older 2.x installs did not record the version their images were built with.
		unlink( self::slicRoot() . '/.build-version' );
		$this->slicExec( 'using', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'Your slic containers are not up to date',
			$this->slicExec( 'using', $this->dockerMockEnv() ),
			'Images built by a 2.x that recorded no build version should still prompt for an update after the migration.'
		);
	}

	public function test_migration_stops_no_containers_and_says_how_to(): void {
		// A default install: docker is `docker`, found on the PATH, and no Docker endpoint is configured.
		$bin = $this->createTempDir();
		symlink( $this->dockerMockEnv()['SLIC_DOCKER_BIN'], $bin . '/docker' );
		$env = [ 'SLIC_DOCKER_BIN' => 'docker', 'SLIC_DOCKER_COMPOSE_BIN' => '', 'PATH' => $bin . PATH_SEPARATOR . getenv( 'PATH' ) ]
			+ $this->dockerMockLogEnv();

		$output = $this->slicExec( 'using', $env );

		// Docker cannot tell which project is the 2.x one, so stopping one automatically could stop someone else's.
		$this->assertDockerCalled( '/ (down|rm|stop|kill) /', 'The migration should not stop or remove any container.', false );
		$this->assertStringContainsString( "\n  docker ps -a --filter label=com.docker.compose.project\n", $output, 'The user should be told how to list the Compose containers.' );
		$this->assertStringContainsString( "\n  docker rm -f <container ID> [<container ID> ...]\n", $output, 'The user should be told how to remove the 2.x containers.' );
		$this->assertStringNotContainsString( 'reached Docker with', $output, 'With no Docker endpoint configured there is no setting to show.' );
		$this->assertStringContainsString( 'Migrated existing slic configuration', $output, 'The migration itself should still succeed.' );
	}

	/**
	 * The Docker settings slic 2.x was configured with, in the root and in the target `.env.slic.local`, that the notice
	 * shows as they are, since rewriting them into a docker command got one case or another wrong.
	 */
	public static function legacyDockerSettingsProvider(): array {
		return [
			'context in the Compose executable, with options after compose' => [ [ 'SLIC_DOCKER_COMPOSE_BIN' => 'docker --context remote-qa compose --ansi never', 'DOCKER_CONTEXT' => 'other' ], [] ],
			'attached short context option'                                   => [ [ 'SLIC_DOCKER_COMPOSE_BIN' => 'docker -corbstack compose', 'DOCKER_HOST' => 'tcp://127.0.0.1:2375' ], [] ],
			'short option group'                                              => [ [ 'SLIC_DOCKER_COMPOSE_BIN' => 'docker -Dc orbstack compose', 'DOCKER_HOST' => 'tcp://127.0.0.1:2375' ], [] ],
			'option value that looks like an option'                          => [ [ 'SLIC_DOCKER_COMPOSE_BIN' => "docker --config '/tmp/fixture -config' compose" ], [ 'DOCKER_HOST' => 'tcp://127.0.0.1:2375' ] ],
			'context named compose'                                           => [ [ 'SLIC_DOCKER_COMPOSE_BIN' => 'docker --context compose compose' ], [] ],
			'docker command with its own options'                             => [ [ 'SLIC_DOCKER_BIN' => 'docker --context orbstack' ], [] ],
			'Compose v1'                                                      => [ [ 'SLIC_DOCKER_COMPOSE_BIN' => 'docker-compose' ], [] ],
			'endpoint set by the target'                                      => [ [ 'DOCKER_CONTEXT' => 'root-endpoint' ], [ 'DOCKER_CONTEXT' => 'plugin-endpoint', 'DOCKER_CONFIG' => '/plugin/docker-config' ] ],
			// Either TLS variable moves Docker's default endpoint to tcp://localhost:2376.
			'TLS verification set by the target'                              => [ [], [ 'DOCKER_TLS_VERIFY' => '1', 'DOCKER_CERT_PATH' => '/certs' ] ],
			'TLS set by the target'                                           => [ [], [ 'DOCKER_TLS' => '1' ] ],
		];
	}

	/**
	 * @param array<string,string> $rootSettings   The root `.env.slic.local` settings.
	 * @param array<string,string> $targetSettings The target `.env.slic.local` settings, which 2.x loaded last.
	 */
	#[DataProvider( 'legacyDockerSettingsProvider' )]
	public function test_the_2x_notice_shows_the_docker_settings_2x_used_as_they_are( array $rootSettings, array $targetSettings ): void {
		$toEnvFile = static function ( array $settings ): string {
			return implode( '', array_map( static function ( $key, $value ) {
				return "{$key}={$value}\n";
			}, array_keys( $settings ), $settings ) );
		};
		file_put_contents( self::slicRoot() . '/.env.slic.local', $toEnvFile( $rootSettings ) );
		file_put_contents( $this->pluginsDir . '/test-plugin/.env.slic.local', $toEnvFile( $targetSettings ) );
		$env = $this->dockerMockLogEnv();
		// Only the settings under test: the mock stands in for docker unless a setting names the executable.
		$env = array_diff_key( $env, $rootSettings );

		$output = $this->slicExec( 'using', $env );

		$this->assertStringContainsString( "\n  docker ps -a --filter label=com.docker.compose.project\n", $output, 'The listing should be the plain docker command.' );
		$this->assertStringContainsString( "\n  docker rm -f <container ID> [<container ID> ...]\n", $output, 'The removal should be the plain docker command.' );
		$this->assertStringContainsString( 'reached Docker with', $output, 'The user should be told which Docker settings 2.x used.' );
		foreach ( array_merge( $rootSettings, $targetSettings ) as $key => $value ) {
			$this->assertStringContainsString( "\n  {$key}={$value}\n", $output, "The {$key} 2.x used should be shown as it was configured." );
		}
		$this->assertDockerCalled( '/ (down|rm|stop|kill) /', 'The migration should not stop or remove any container.', false );
	}

	public function test_a_missing_2x_target_still_says_how_to_stop_the_containers(): void {
		file_put_contents( self::slicRoot() . '/.env.slic.run', "SLIC_PLUGINS_DIR={$this->pluginsDir}\nSLIC_CURRENT_PROJECT=missing-plugin\n" );

		$output = $this->slicExec( 'using', $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '/ (down|rm) /', 'The migration should not stop or remove any container.', false );
		$this->assertStringContainsString( "docker ps -a --filter label=com.docker.compose.project\n", $output, 'The user should be told how to find the 2.x containers.' );
		$this->assertStringContainsString( 'Migrated existing slic configuration', $output, 'The migration itself should still succeed.' );
	}

	public function test_the_2x_target_settings_do_not_outlive_the_migration(): void {
		// A staged PHP version wins over the target's unless the target's leaks in looking like a command-line one.
		file_put_contents( self::slicRoot() . '/.env.slic.run', "SLIC_PHP_VERSION=8.1\nSLIC_PHP_VERSION_STAGED=1\n", FILE_APPEND );
		file_put_contents( $this->pluginsDir . '/test-plugin/.env.slic.local', "SLIC_PHP_VERSION=8.0\n" );

		$this->assertStringContainsString(
			'PHP version is staged to switch to 8.1',
			$this->slicExec( 'php-version', $this->dockerMockEnv() ),
			'The 2.x environment the migration reads should be restored afterwards.'
		);
	}

	public function test_completing_a_command_does_not_migrate(): void {
		$env     = $this->dockerMockLogEnv();
		$command = '';
		foreach ( $env as $key => $value ) {
			$command .= $key . '=' . escapeshellarg( $value ) . ' ';
		}
		$command .= 'php ' . escapeshellarg( self::slicRoot() . '/src/completions/complete.php' )
		            . ' --words=' . escapeshellarg( "slic\nuse\n" ) . ' --cword=2';

		// Pressing Tab must not take down the 2.x containers the user may be running.
		$this->assertContains( 'test-plugin', explode( "\n", (string) shell_exec( $command . ' 2>&1' ) ), 'The 2.x target should still complete.' );
		$this->assertDockerCalled( '/ down /', 'Completion should not bring down the 2.x Compose project.', false );
		$this->assertFileDoesNotExist( self::slicRoot() . '/.env.slic.stacks', 'Completion should leave the migration to the next command.' );
	}

	public function test_completion_show_prints_only_the_script_before_the_migration(): void {
		$this->assertStringStartsWith(
			'#compdef slic',
			$this->slicExec( 'completion show zsh', $this->dockerMockEnv() ),
			'The migration notice should not precede the completion script.'
		);
	}

	public function test_a_new_stack_does_not_mark_the_images_as_built(): void {
		$this->slicExec( 'using', $this->dockerMockEnv() );
		$this->setUpPluginsDir();

		$this->assertSame(
			'2.5.1',
			file_get_contents( self::slicRoot() . '/.build-version' ),
			'Creating a stack state file should not record a build that did not happen.'
		);
	}
}

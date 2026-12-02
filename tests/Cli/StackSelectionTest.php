<?php

namespace StellarWP\Slic\Test\Cli;

/**
 * Commands act on the stack whose settings slic loaded, not on one a target's files name, and teardown and target
 * switches hold up when directories are gone or another slic runs at the same time.
 */
class StackSelectionTest extends BaseTestCase {

	public function test_stop_tears_down_the_stack_it_loaded_not_the_one_its_target_names(): void {
		$other    = realpath( $this->setUpPluginsDir( 'other-plugin' ) );
		$stackDir = $this->setUpPluginsDir();
		$stack    = realpath( $stackDir );
		$this->slicExec( 'use test-plugin' );
		file_put_contents( $stackDir . '/test-plugin/.env.slic.local', "SLIC_STACK={$other}\n" );

		$output = $this->slicExec( 'stop', $this->dockerMockLogEnv() );

		$this->assertDockerCalled( '#-p ' . preg_quote( $this->project( $stack ), '#' ) . ' .*down#', 'stop should bring down the stack it loaded.' . PHP_EOL . $output );
		$this->assertDockerCalled( '#-p ' . preg_quote( $this->project( $other ), '#' ) . ' .*down#', 'stop should not bring down the stack the target names.', false );
	}

	public function test_use_switches_the_target_of_the_stack_it_loaded_not_the_one_the_target_names(): void {
		$other    = realpath( $this->setUpPluginsDir( 'other-plugin' ) );
		$stackDir = $this->setUpPluginsDir( 'pa' );
		$stack    = realpath( $stackDir );
		file_put_contents( $stackDir . '/pa/.env.slic.local', "SLIC_STACK={$other}\n" );

		$output = $this->slicExec( 'use pa' );

		$this->assertStringContainsString( "Using pa in stack: {$stack}", $output );
		$this->assertStringContainsString( 'SLIC_CURRENT_PROJECT=pa', $this->stateFile( $stack ) );
		$this->assertStringNotContainsString( 'SLIC_CURRENT_PROJECT=pa', $this->stateFile( $other ), 'use should not switch the target of the stack the target names.' );
	}

	public function test_init_builds_in_the_stack_it_loaded_not_the_one_the_target_names(): void {
		$other    = realpath( $this->setUpPluginsDir( 'other-plugin' ) );
		$stackDir = $this->setUpPluginsDir();
		mkdir( $stackDir . '/alpha' );
		file_put_contents( $stackDir . '/alpha/plugin.php', "/**\n* Plugin Name: Alpha\n*/" );
		$this->slicExec( 'use test-plugin' );
		file_put_contents( $stackDir . '/test-plugin/.env.slic.local', "SLIC_STACK={$other}\n" );
		$otherState = $this->stateFile( $other );

		$output = $this->slicExec( 'init alpha; echo "exit=$?"', $this->gitMockEnv() );

		$this->assertStringContainsString( 'Finished initializing alpha', $output );
		$this->assertStringContainsString( 'exit=0', $output );
		$this->assertSame( $otherState, $this->stateFile( $other ), 'init should not switch the target of the stack the target names.' );
	}

	public function test_php_version_set_writes_the_stack_it_loaded_not_the_one_the_target_names(): void {
		$other    = realpath( $this->setUpPluginsDir( 'other-plugin' ) );
		$stackDir = $this->setUpPluginsDir();
		$stack    = realpath( $stackDir );
		$this->slicExec( 'use test-plugin' );
		file_put_contents( $stackDir . '/test-plugin/.env.slic.local', "SLIC_STACK={$other}\n" );

		$this->slicExec( 'php-version set 8.1 --skip-rebuild' );

		$this->assertStringContainsString( 'SLIC_PHP_VERSION=8.1', $this->stateFile( $stack ) );
		$this->assertStringNotContainsString( 'SLIC_PHP_VERSION=8.1', $this->stateFile( $other ), 'The PHP version should not be set on the stack the target names.' );
	}

	public function test_php_version_shows_the_version_of_the_stack_it_loaded_not_the_one_the_target_names(): void {
		$other    = realpath( $this->setUpPluginsDir( 'other-plugin' ) );
		$stackDir = $this->setUpPluginsDir();
		$stack    = realpath( $stackDir );
		$this->slicExec( 'use test-plugin' );
		file_put_contents( $this->stateFilePath( $stack ), "\nSLIC_PHP_VERSION=8.1\n", FILE_APPEND );
		file_put_contents( $this->stateFilePath( $other ), "\nSLIC_PHP_VERSION=8.3\n", FILE_APPEND );
		file_put_contents( $stackDir . '/test-plugin/.env.slic.local', "SLIC_STACK={$other}\n" );

		$output = $this->slicExec( 'php-version' );

		$this->assertStringContainsString( 'PHP version currently set to 8.1', $output, 'php-version should show the version of the stack it loaded.' . PHP_EOL . $output );
		$this->assertStringNotContainsString( '8.3', $output, 'php-version should not read the stack the target names.' );
	}

	public function test_reset_resets_the_stack_it_loaded_not_the_one_the_target_names(): void {
		$other    = realpath( $this->setUpPluginsDir( 'other-plugin' ) );
		$stackDir = $this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin' );
		file_put_contents( $this->stateFilePath( $other ), "\nSLIC_PHP_VERSION=8.3\n", FILE_APPEND );
		file_put_contents( $stackDir . '/test-plugin/.env.slic.local', "SLIC_STACK={$other}\n" );

		$this->slicExec( 'reset', $this->dockerMockEnv() );

		$this->assertFileExists( $this->stateFilePath( $other ), 'reset should not remove the settings of the stack the target names.' );
		$this->assertStringContainsString( 'SLIC_PHP_VERSION=8.3', $this->stateFile( $other ) );
	}

	public function test_use_does_not_take_the_php_version_of_the_stack_the_target_names(): void {
		$other    = realpath( $this->setUpPluginsDir( 'other-plugin' ) );
		$stackDir = $this->setUpPluginsDir( 'pa' );
		$stack    = realpath( $stackDir );
		file_put_contents( $this->stateFilePath( $other ), "\nSLIC_PHP_VERSION=8.2\n", FILE_APPEND );
		file_put_contents( $stackDir . '/pa/.env.slic.local', "SLIC_STACK={$other}\n" );

		$output = $this->slicExec( 'use pa' );

		$this->assertStringNotContainsString( "from stack's file", $output, 'use should not read the PHP version of the stack the target names.' );
		$this->assertStringNotContainsString( 'SLIC_PHP_VERSION=8.2', $this->stateFile( $stack ) );
	}

	public function test_here_reset_stops_a_stack_whose_wordpress_directory_is_gone(): void {
		$stackDir = $this->setUpPluginsDir();
		$stack    = realpath( $stackDir );
		$this->slicExec( 'use test-plugin' );
		file_put_contents( $stackDir . '/test-plugin/.env.slic.local', 'SLIC_WP_DIR=' . $this->createTempDir() . "/gone\n" );

		$output = $this->slicExec( 'here reset; echo "exit=$?"', $this->dockerMockLogEnv() );

		$this->assertStringNotContainsString( 'does not exist', $output );
		$this->assertStringContainsString( 'exit=0', $output );
		$this->assertDockerCalled( '#-p ' . preg_quote( $this->project( $stack ), '#' ) . ' .*down#', 'here reset should bring the stack down.' . PHP_EOL . $output );
	}

	public function test_reset_tears_down_a_theme_stack_whose_target_is_gone(): void {
		$site = $this->createTempDir();
		mkdir( $site . '/wp-content/plugins', 0777, true );
		mkdir( $site . '/wp-content/themes/test-theme', 0777, true );
		touch( $site . '/wp-config.php' );
		file_put_contents( $site . '/wp-content/themes/test-theme/style.css', "/*\nTheme Name: Test Theme\n*/" );
		chdir( $site );
		$this->slicExec( 'here' );
		$this->createdStackIds[] = realpath( $site );
		$this->slicExec( 'use test-theme' );
		rename( $site . '/wp-content/themes/test-theme', $site . '/test-theme-moved' );

		$output = $this->slicExec( 'reset; echo "exit=$?"', $this->dockerMockLogEnv() );

		$this->assertStringNotContainsString( 'Unable to resolve target', $output );
		$this->assertStringContainsString( 'exit=0', $output );
		$this->assertDockerCalled( '#-p ' . preg_quote( $this->project( realpath( $site ) ), '#' ) . ' .*down#', 'reset should bring the stack down.' . PHP_EOL . $output );
	}

	public function test_reset_wp_still_removes_the_default_wordpress_directory(): void {
		$this->slicExec( 'stack stop all -y' );
		$this->setUpPluginsDir();
		$wpDir = self::slicRoot() . '/_wordpress';
		@mkdir( $wpDir . '/wp-content', 0777, true );

		$output = $this->slicExec( 'reset wp' );

		$this->assertDirectoryDoesNotExist( $wpDir, $output );
	}

	public function test_use_from_outside_does_not_give_a_new_target_the_directories_recorded_for_the_saved_one(): void {
		$this->slicExec( 'stack stop all -y' );
		$stackDir = $this->setUpPluginsDir( 'pa' );
		mkdir( $stackDir . '/pb2' );
		// Inside the stack, pa mounts its plugins from another directory, which the stack's state file records.
		$paPlugins = $this->createTempDir();
		mkdir( $paPlugins . '/pa' );
		file_put_contents( $stackDir . '/pa/.env.slic.local', "SLIC_PLUGINS_DIR={$paPlugins}\n" );
		$this->slicExec( 'use pa' );
		file_put_contents( $stackDir . '/pb2/.env.slic.local', 'SLIC_PLUGINS_DIR=' . $this->createTempDir() . "\n" );

		chdir( $this->createTempDir() );
		$output = $this->slicExec( 'use pb2 2>&1; echo "exit=$?"' );

		$this->assertStringContainsString( 'exit=0', $output );
		$this->assertStringContainsString( 'Using pb2', $output );
	}

	public function test_concurrent_switches_leave_the_services_on_the_saved_target(): void {
		$stackDir = $this->setUpPluginsDir( 'pa' );
		$stack    = realpath( $stackDir );
		mkdir( $stackDir . '/pb' );
		$wpA = $this->createTempDir();
		$wpB = $this->createTempDir();
		file_put_contents( $stackDir . '/pa/.env.slic.local', "SLIC_WP_DIR={$wpA}\n" );
		file_put_contents( $stackDir . '/pb/.env.slic.local', "SLIC_WP_DIR={$wpB}\n" );
		$log = $this->dockerMockLogEnv( [ 'SLIC_WP_DIR' ] ) + [ 'SLIC_DOCKER_MOCK_RUNNING' => 'wordpress' ];
		$tmp = $this->createTempDir();

		// The first switch is held as it recreates the services, while the second runs.
		$first  = (int) $this->slicExec( 'use pa > ' . escapeshellarg( $tmp . '/a.out' ) . ' 2>&1 & echo $!', [ 'SLIC_DOCKER_MOCK_WAIT' => 'up --wait', 'SLIC_DOCKER_MOCK_WAIT_FILE' => $tmp . '/release' ] + $log );
		$second = 0;
		try {
			$this->waitFor( fn() => (bool) preg_grep( '/up --wait/', (array) @file( $log['SLIC_DOCKER_MOCK_LOG'] ) ) );
			$second = (int) $this->slicExec( 'use pb > ' . escapeshellarg( $tmp . '/b.out' ) . ' 2>&1 & echo $!', $log );
			$this->waitFor( fn() => ! posix_kill( $second, 0 ), 30 );
		} finally {
			touch( $tmp . '/release' );
			$this->waitFor( fn() => ! posix_kill( $first, 0 ) && ( ! $second || ! posix_kill( $second, 0 ) ), 150 );
		}

		$ups = preg_grep( '/up --wait/', file( $log['SLIC_DOCKER_MOCK_LOG'], FILE_IGNORE_NEW_LINES ) );
		preg_match( '/\[SLIC_WP_DIR=(.*)\]$/', end( $ups ), $match );
		$this->assertStringContainsString(
			'SLIC_WP_DIR=' . $match[1] . "\n",
			$this->stateFile( $stack ),
			'The saved target should be the one the services last ran with.' . PHP_EOL . file_get_contents( $tmp . '/a.out' ) . file_get_contents( $tmp . '/b.out' )
		);
	}

	public function test_use_fails_and_writes_no_settings_for_a_stack_stopped_while_it_switches(): void {
		$stackDir = $this->setUpPluginsDir( 'pa' );
		$stack    = realpath( $stackDir );
		$wp       = $this->createTempDir();
		file_put_contents( $stackDir . '/pa/.env.slic.local', "SLIC_WP_DIR={$wp}\n" );
		$log = $this->dockerMockLogEnv();
		$tmp = $this->createTempDir();
		$out = $tmp . '/use.out';

		// `use` is held as it looks for running services, after it read the stack, until the stack is stopped.
		$pid = (int) $this->slicExec(
			'use pa > ' . escapeshellarg( $out ) . ' 2>&1 & echo $!',
			[ 'SLIC_DOCKER_MOCK_WAIT' => ' ps', 'SLIC_DOCKER_MOCK_WAIT_FILE' => $tmp . '/release' ] + $log
		);
		try {
			$this->waitFor( fn() => (bool) preg_grep( '/ ps/', (array) @file( $log['SLIC_DOCKER_MOCK_LOG'] ) ) );
			$this->slicExec( 'stack stop ' . escapeshellarg( $stack ) );
		} finally {
			touch( $tmp . '/release' );
			$this->waitFor( fn() => ! posix_kill( $pid, 0 ), 150 );
		}
		$output = (string) file_get_contents( $out ) . PHP_EOL . 'Docker calls:' . PHP_EOL . @file_get_contents( $log['SLIC_DOCKER_MOCK_LOG'] );

		$this->assertFileDoesNotExist( $this->stateFilePath( $stack ), 'use should not write settings for a stack that is no longer registered.' . PHP_EOL . $output );
		$this->assertStringContainsString( 'no longer registered', $output );
		$this->assertStringNotContainsString( 'Using pa in stack', $output );
	}

	public function test_a_duplicate_stack_flag_warning_does_not_reach_the_completion_script(): void {
		$stack = realpath( $this->setUpPluginsDir() );
		$tmp   = $this->createTempDir();

		$this->slicExec( sprintf(
			'--stack %1$s --stack %1$s completion show bash 2>%2$s >%3$s </dev/null; true',
			escapeshellarg( $stack ),
			escapeshellarg( $tmp . '/err' ),
			escapeshellarg( $tmp . '/out' )
		) );

		$this->assertStringStartsWith( '#!/usr/bin/env bash', (string) file_get_contents( $tmp . '/out' ), (string) file_get_contents( $tmp . '/err' ) );
		$this->assertStringContainsString( 'Multiple --stack flags', (string) file_get_contents( $tmp . '/err' ) );
	}

	public function test_the_stack_flag_names_a_registered_stack_whose_directory_is_gone(): void {
		$stackDir = $this->setUpPluginsDir();
		$stack    = realpath( $stackDir );
		rename( $stackDir, $stackDir . '-moved' );
		chdir( $this->createTempDir() );

		try {
			$output = $this->slicExec( '--stack ' . escapeshellarg( $stack . '/' ) . ' stop; echo "exit=$?"', $this->dockerMockLogEnv() );
		} finally {
			rename( $stackDir . '-moved', $stackDir );
		}

		$this->assertStringNotContainsString( 'does not exist', $output );
		$this->assertStringContainsString( 'exit=0', $output );
		$this->assertDockerCalled( '#-p ' . preg_quote( $this->project( $stack ), '#' ) . ' .*down#', '--stack should bring that stack down.' . PHP_EOL . $output );
	}

	public function test_a_worktree_whose_target_is_gone_is_stopped_on_the_docker_endpoint_its_subdirectory_names(): void {
		$pluginDir = $this->setUpPluginsDir() . '/test-plugin';
		mkdir( $pluginDir . '/common' );
		touch( $pluginDir . '/common/common.php' );
		$git = 'git -C ' . escapeshellarg( $pluginDir ) . ' -c user.name=slic -c user.email=slic@example.com -c commit.gpgsign=false';
		shell_exec( "{$git} init -q && {$git} add -A && {$git} commit -q -m init" );
		$this->slicExec( 'use test-plugin/common' );
		$this->slicExec( 'worktree add feature-x -y' );
		file_put_contents( $pluginDir . '-feature-x/common/.env.slic.local', "DOCKER_CONTEXT=worktree-qa\n" );
		rename( $pluginDir, $pluginDir . '-moved' );

		chdir( $pluginDir . '-feature-x' );
		try {
			$this->slicExec( 'stop', $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );
		} finally {
			chdir( dirname( $pluginDir ) );
			rename( $pluginDir . '-moved', $pluginDir );
			unlink( $pluginDir . '-feature-x/common/.env.slic.local' );
			$this->slicExec( 'worktree remove feature-x -y' );
		}

		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=worktree-qa\]$#', 'The worktree stack should be brought down on the Docker endpoint its subdirectory names.' );
	}

	/**
	 * Returns the Docker Compose project name of a stack.
	 */
	private function project( string $stackId ): string {
		return 'slic_' . substr( md5( $stackId ), 0, 8 );
	}

	/**
	 * Returns the path of a stack's state file.
	 */
	private function stateFilePath( string $stackId ): string {
		return self::slicRoot() . '/.env.slic.run.' . substr( md5( $stackId ), 0, 8 );
	}

	/**
	 * Returns the contents of a stack's state file, empty when there is none.
	 */
	private function stateFile( string $stackId ): string {
		return (string) @file_get_contents( $this->stateFilePath( $stackId ) );
	}

	/**
	 * Waits, a tenth of a second at a time, for a condition to hold.
	 */
	private function waitFor( callable $condition, int $tries = 50 ): void {
		for ( $i = 0; $i < $tries && ! $condition(); $i++ ) {
			usleep( 100000 );
		}
	}
}

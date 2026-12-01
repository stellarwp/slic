<?php

namespace StellarWP\Slic\Test\Cli;

use StellarWP\Slic\Test\Support\Factories\Directory;

class HereTest extends BaseTestCase {

	public function test_here_sets_plugins_directory(): void {
		$pluginsDir = $this->setUpPluginsDir();

		$output = $this->slicExec( 'stack list' );

		$this->assertStringContainsString(
			realpath( $pluginsDir ),
			$output,
			'The stack list should contain the plugins directory.'
		);
	}

	public function test_here_writes_the_stack_state_before_registering_it(): void {
		$pluginsDir              = realpath( Directory::createTemp()->createPlugin( 'test-plugin' )->getAbsolutePath() );
		$this->createdStackIds[] = $pluginsDir;
		chdir( $pluginsDir );
		$stateFile = self::slicRoot() . '/.env.slic.run.' . substr( md5( $pluginsDir ), 0, 8 );
		$registry  = self::slicRoot() . '/.env.slic.stacks';
		// Holding the registry lock stops `here` where it registers the stack, as another slic would.
		$lock = fopen( $registry . '.lock', 'c' );
		flock( $lock, LOCK_EX );

		try {
			$this->slicExec( 'here >/dev/null 2>&1 &' );
			for ( $i = 0; $i < 30 && ! is_file( $stateFile ); $i++ ) {
				usleep( 100000 );
			}
			$stateWritten = is_file( $stateFile );
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
		// Let `here` finish registering before tearDown stops the stack.
		for ( $i = 0; $i < 50 && ! str_contains( (string) @file_get_contents( $registry ), $pluginsDir ); $i++ ) {
			usleep( 100000 );
		}

		$this->assertTrue( $stateWritten, 'Another slic must not find the stack registered without its state.' );
	}

	public function test_here_output_confirms_directory(): void {
		$pluginsDir = $this->setUpPluginsDir();

		chdir( $pluginsDir );
		$output = $this->slicExec( 'here' );

		$this->assertStringContainsString(
			realpath( $pluginsDir ),
			$output,
			'The here output should contain the set directory path.'
		);
	}

	public function test_here_reset_stops_the_current_stack_and_clears_its_target(): void {
		$stack = realpath( $this->setUpPluginsDir() );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$output = $this->slicExec( 'here reset', $this->dockerMockLogEnv() );

		$this->assertStringNotContainsString(
			'Using test-plugin',
			$this->slicExec( 'using', $this->dockerMockEnv() ),
			'here reset should clear the stack target.' . PHP_EOL . $output
		);
		$list = $this->slicExec( 'stack list' );
		$this->assertStringNotContainsString( $stack, $list, 'here reset should unregister the stack.' . PHP_EOL . $list );
		$this->assertStringNotContainsString( '/_plugins', $list, 'here reset should not register a stack for the default plugins directory.' );
		$this->assertDockerCalled( '/ down /', 'here reset should stop the stack.' );
	}

	public function test_here_in_a_new_directory_does_not_create_the_default_directories_there(): void {
		$this->setUpPluginsDir( 'plugin-one' );
		$this->setUpPluginsDir( 'plugin-two' );
		$pluginsDir              = realpath( Directory::createTemp()->createPlugin( 'new-plugin' )->getAbsolutePath() );
		$this->createdStackIds[] = $pluginsDir;
		chdir( $pluginsDir );

		$output = $this->slicExec( 'here' );

		$this->assertSame( [ 'new-plugin' ], array_values( array_diff( scandir( $pluginsDir ), [ '.', '..' ] ) ), 'here should not create the default directories in the new stack directory.' . PHP_EOL . $output );
	}

	public function test_here_rejects_an_argument_other_than_reset(): void {
		$stack = realpath( $this->setUpPluginsDir() );

		$output = $this->slicExec( 'here . ; echo "exit:$?"', $this->dockerMockLogEnv() );

		$this->assertStringContainsString( 'exit:1', $output, 'here should reject an unknown argument.' );
		$this->assertStringContainsString( $stack, $this->slicExec( 'stack list' ), 'here with an unknown argument should keep the stack registered.' . PHP_EOL . $output );
		$this->assertDockerCalled( '/ down /', 'here with an unknown argument should not stop the stack.', false );
	}

	public function test_here_reset_keeps_a_stack_that_failed_to_stop(): void {
		$stack = realpath( $this->setUpPluginsDir() );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$output = $this->slicExec( 'here reset', [ 'SLIC_DOCKER_MOCK_FAIL' => ' down ' ] + $this->dockerMockEnv() );

		$this->assertStringContainsString( 'failed to stop', $output, 'here reset should report the failure.' );
		$this->assertStringContainsString( 'Using test-plugin', $this->slicExec( 'using', $this->dockerMockEnv() ), 'A stack that failed to stop should keep its target.' );
		$this->assertStringContainsString( $stack, $this->slicExec( 'stack list' ), 'A stack that failed to stop should stay registered.' );
	}

	public function test_here_from_subdirectory(): void {
		$pluginsDir = $this->setUpPluginsDir();

		chdir( $pluginsDir . '/test-plugin' );
		$output                  = $this->slicExec( 'here' );
		$this->createdStackIds[] = realpath( $pluginsDir . '/test-plugin' );

		$this->assertStringContainsString(
			realpath( $pluginsDir . '/test-plugin' ),
			$output,
			'Running here from a plugin subdirectory should set that subdirectory as the stack ID.'
		);
	}

	public function test_here_in_non_plugin_directory_still_creates_stack(): void {
		// First set up a valid plugins dir so we have a registered stack context.
		$this->setUpPluginsDir();

		$emptyDir = $this->createTempDir();
		chdir( $emptyDir );

		$output                  = $this->slicExec( 'here' );
		$this->createdStackIds[] = realpath( $emptyDir );

		$this->assertStringContainsString(
			'Stack created successfully',
			$output,
			'Running here in a directory without plugins should still create a stack.'
		);

		$this->assertStringContainsString(
			realpath( $emptyDir ),
			$output,
			'The stack ID should reference the empty directory.'
		);
	}

	public function test_a_site_stack_is_found_from_the_site_root_and_its_themes(): void {
		$this->setUpPluginsDir( 'other-plugin' );
		$site = realpath( Directory::createTemp( '/slic-test-site-' . uniqid( '', true ) )
		                           ->createPlugin( 'wp-content/plugins/test-plugin' )
		                           ->getAbsolutePath() );
		mkdir( $site . '/wp-content/themes/test-theme', 0777, true );
		touch( $site . '/wp-config.php' );
		chdir( $site );
		$this->slicExec( 'here' );
		$this->createdStackIds[] = $site;

		foreach ( [ $site, $site . '/wp-content/themes/test-theme' ] as $dir ) {
			chdir( $dir );
			$this->assertStringContainsString(
				"Stack ID: {$site}",
				$this->slicExec( 'stack info', $this->dockerMockEnv() ),
				"A site stack should be found from {$dir} when another stack exists."
			);
		}
	}

	public function test_here_in_sibling_themes_and_plugins_directories_creates_two_stacks(): void {
		$content = realpath( Directory::createTemp()->createPlugin( 'plugins/test-plugin' )->getAbsolutePath() );
		mkdir( $content . '/themes' );
		foreach ( [ 'themes', 'plugins' ] as $dir ) {
			chdir( $content . '/' . $dir );
			$this->slicExec( 'here' );
			$this->createdStackIds[] = $content . '/' . $dir;
		}

		$output = $this->slicExec( 'stack list', $this->dockerMockEnv() );

		foreach ( [ 'themes', 'plugins' ] as $dir ) {
			$this->assertMatchesRegularExpression(
				'#  ' . preg_quote( $content . '/' . $dir, '#' ) . '( <-current)?$#m',
				$output,
				"The {$dir} directory should keep its own stack."
			);
		}
	}

	public function test_here_again_clears_the_target_of_the_stack(): void {
		$pluginsDir = realpath( $this->setUpPluginsDir() );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$this->slicExec( 'here' );

		$this->assertMatchesRegularExpression(
			'#  ' . preg_quote( $pluginsDir, '#' ) . '( <-current)?\n    Target: none\n#',
			$this->slicExec( 'stack list', $this->dockerMockEnv() ),
			'Running here again should clear the target the worktree commands read.'
		);
	}

	public function test_a_subdirectory_of_a_nested_stack_resolves_to_the_nearest_stack(): void {
		$pluginsDir = realpath( $this->setUpPluginsDir() );
		$inner      = $pluginsDir . '/test-plugin';
		chdir( $inner );
		$this->slicExec( 'here' );
		$this->createdStackIds[] = $inner;
		mkdir( $inner . '/src' );

		chdir( $inner . '/src' );
		$this->assertStringContainsString(
			"Stack ID: {$inner}\n",
			$this->slicExec( 'stack info', $this->dockerMockEnv() ),
			'The working directory should resolve to the nearest enclosing stack.'
		);

		chdir( $pluginsDir );
		$this->assertStringContainsString(
			"Stack ID: {$inner}\n",
			$this->slicExec( 'stack info ' . escapeshellarg( $inner . '/src' ), $this->dockerMockEnv() ),
			'A path should resolve to the nearest enclosing stack.'
		);
	}
}

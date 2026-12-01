<?php

namespace StellarWP\Slic\Test\Cli;

class ResetTest extends BaseTestCase {

	public function test_reset_clears_use_target(): void {
		$this->setUpPluginsDir();

		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$usingBefore = $this->slicExec( 'using' );
		$this->assertStringContainsString(
			'Using test-plugin',
			$usingBefore,
			'The target should be set before reset.'
		);

		$this->slicExec( 'reset', $this->dockerMockEnv() );
		$this->slicExec( 'here' );

		$usingAfter = $this->slicExec( 'using' );
		$this->assertStringContainsString(
			'Currently not using any target',
			$usingAfter,
			'The target should be cleared after reset and re-initialization.'
		);
	}

	public function test_reset_clears_the_target_the_stack_list_shows(): void {
		$this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$this->slicExec( 'reset', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'Target: none',
			$this->slicExec( 'stack list', $this->dockerMockEnv() ),
			'The stack list and worktree commands should not keep the target reset cleared.'
		);
	}

	public function test_reset_wp_keeps_the_wordpress_directory_another_stack_uses(): void {
		$other = realpath( $this->setUpPluginsDir() );
		$this->setUpPluginsDir();
		$wpDir = self::slicRoot() . '/_wordpress';

		$output = $this->slicExec( 'reset wp; echo "exit:$?"', $this->dockerMockEnv() );

		$this->assertDirectoryExists( $wpDir, 'reset wp should not remove the WordPress directory another stack uses.' . PHP_EOL . $output );
		$this->assertStringNotContainsString( 'exit:0', $output, 'reset wp should fail when another stack uses the WordPress directory.' );
		$this->assertStringContainsString( $other, $output, 'reset wp should name the stack that uses the WordPress directory.' );
	}

	public function test_reset_wp_removes_the_wordpress_directory_only_the_current_stack_uses(): void {
		$this->setUpPluginsDir();
		$wpDir = self::slicRoot() . '/_wordpress';
		$this->assertDirectoryExists( $wpDir );

		$output = $this->slicExec( 'reset wp; echo "exit:$?"', $this->dockerMockEnv() );

		$this->assertDirectoryDoesNotExist( $wpDir, 'reset wp should remove the WordPress directory.' . PHP_EOL . $output );
		$this->assertStringContainsString( 'exit:0', $output );
	}

	public function test_reset_restores_default_php_version(): void {
		$this->setUpPluginsDir();

		$this->slicExec( 'php-version set 8.1 --skip-rebuild' );

		$phpVersionBefore = $this->slicExec( 'php-version' );
		$this->assertStringContainsString(
			'8.1',
			$phpVersionBefore,
			'The PHP version should be staged to 8.1 before reset.'
		);

		$this->slicExec( 'reset', $this->dockerMockEnv() );

		$phpVersionAfter = $this->slicExec( 'php-version' );
		$this->assertStringContainsString(
			'7.4',
			$phpVersionAfter,
			'The PHP version should be restored to 7.4 after reset.'
		);
	}

	public function test_reset_output_confirms(): void {
		$this->setUpPluginsDir();

		$output = $this->slicExec( 'reset', $this->dockerMockEnv() );

		$this->assertStringContainsString(
			'Removing',
			$output,
			'The reset output should mention removing files.'
		);
		$this->assertStringContainsString(
			'.env.slic.run',
			$output,
			'The reset output should mention the run settings file.'
		);
		$this->assertStringContainsString(
			'done',
			$output,
			'The reset output should confirm completion.'
		);
	}

	public function test_reset_clears_xdebug_settings(): void {
		$this->setUpPluginsDir();

		$setOutput = $this->slicExec( 'xdebug port 9009' );
		$this->assertStringContainsString(
			'XDP=9009',
			$setOutput,
			'The xdebug port command should confirm setting XDP=9009.'
		);

		$this->slicExec( 'reset', $this->dockerMockEnv() );
		$this->slicExec( 'here' );

		$xdebugAfter = $this->slicExec( 'xdebug status', $this->dockerMockEnv() );
		$this->assertStringContainsString(
			'Remote port:',
			$xdebugAfter,
			'The xdebug status command should report the stack settings.'
		);
		$this->assertStringNotContainsString(
			'9009',
			$xdebugAfter,
			'The xdebug port should no longer be 9009 after reset and re-initialization.'
		);
	}

	public function test_compose_commands_refuse_when_several_stacks_exist_and_none_is_selected(): void {
		// Two stacks and a directory in neither: the unnamed Compose project may be slic 2.x's, which the upgrade leaves alone.
		$this->setUpPluginsDir( 'first-plugin' );
		$this->setUpPluginsDir( 'second-plugin' );
		chdir( $this->createTempDir() );

		$reset = $this->slicExec( 'reset', $this->dockerMockLogEnv() );

		$this->assertStringContainsString( 'Multiple stacks exist', $reset, 'reset should ask which stack to reset.' );
		$this->assertStringNotContainsString( 'Removing', $reset, 'reset should remove nothing before refusing.' );
		$this->assertDockerCalled( '/ down /', 'reset should not tear down the unnamed project.', false );

		$logs = $this->slicExec( 'logs', $this->dockerMockLogEnv() );

		$this->assertStringContainsString( 'Multiple stacks exist', $logs, 'logs should ask which stack to read.' );
		$this->assertDockerCalled( '/compose|up|logs/', 'logs should not run Compose on the unnamed project.', false );
	}
}

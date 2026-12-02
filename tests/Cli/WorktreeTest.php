<?php

namespace StellarWP\Slic\Test\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use StellarWP\Slic\Test\Support\Factories\Directory;

class WorktreeTest extends BaseTestCase {

	public static function invalidBranchProvider(): array {
		return [
			'leading dash'                => [ '-x' ],
			'component starting with dot' => [ 'foo/.bar' ],
			'trailing dot'                => [ 'foo.' ],
			'component ending in .lock'   => [ 'foo/bar.lock/baz' ],
			'reflog syntax'               => [ 'a@{b' ],
		];
	}

	#[DataProvider( 'invalidBranchProvider' )]
	public function test_worktree_add_rejects_a_branch_name_git_does_not_allow( string $branch ): void {
		$this->setUpGitPluginStack();

		$this->assertStringContainsString(
			"Error: Invalid branch name: {$branch}",
			$this->slicExec( 'worktree add ' . escapeshellarg( $branch ) . ' -y', $this->dockerMockEnv() ),
			'Branch names git rejects should fail validation before any git command runs.'
		);
	}

	public function test_worktree_remove_stops_the_worktree_stack_with_its_own_xdebug_port(): void {
		$this->setUpGitPluginStack();
		preg_match( '/XDebug Port: (\d+)/', $this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() ), $matches );
		$this->assertNotEmpty( $matches[1] ?? null, 'Adding a worktree should report its XDebug port.' );
		$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockLogEnv( [ 'XDP' ] ) );

		$this->assertDockerCalled(
			"/ down .*\\[XDP={$matches[1]}\\]$/",
			'Stopping the worktree stack should use the worktree XDebug port.'
		);
	}

	public function test_a_relative_worktree_stack_id_selects_the_worktree_stack(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$stackId   = realpath( dirname( $pluginDir ) ) . '@test-plugin-feature-x';
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );

		try {
			chdir( dirname( $pluginDir ) );
			$this->assertStringContainsString(
				'Stack ID: ' . $stackId,
				$this->slicExec( '--stack ./@test-plugin-feature-x stack info', $this->dockerMockEnv() ),
				'A worktree stack ID relative to the current directory should select the worktree stack.'
			);

			chdir( $pluginDir );
			$this->assertStringContainsString(
				'Stack ID: ' . $stackId,
				$this->slicExec( 'stack info ' . escapeshellarg( '../../' . basename( dirname( $pluginDir ) ) . '@test-plugin-feature-x' ), $this->dockerMockEnv() ),
				'A worktree stack ID with .. should name the same worktree stack.'
			);
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}
	}

	public function test_worktree_add_accepts_a_branch_name_with_dots(): void {
		$this->setUpGitPluginStack();

		try {
			$output = $this->slicExec( 'worktree add release/3.0.0 -y', $this->dockerMockEnv() );
		} finally {
			// A base stack with worktrees is not unregistered on stop, so remove the worktree stack first.
			$this->slicExec( 'worktree remove release/3.0.0 -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString(
			'Worktree stack registered successfully!',
			$output,
			'A valid git branch name with dots should get a worktree.'
		);
	}

	public function test_an_added_worktree_stack_knows_where_its_target_is(): void {
		$pluginsDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );

		chdir( dirname( $pluginsDir ) . '/test-plugin-feature-x' );
		try {
			$output = $this->slicExec( 'stack info', $this->dockerMockEnv() );
		} finally {
			chdir( dirname( $pluginsDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringNotContainsString(
			'Could not determine container path',
			$output,
			'A worktree stack should inherit the directories of its base stack.'
		);
	}

	public function test_a_worktree_of_a_site_stack_mounts_plugins_where_its_base_stack_does(): void {
		$site = Directory::createTemp( '/slic-test-site-' . uniqid( '', true ) )
		                 ->createPlugin( 'content/plugins/test-plugin' )
		                 ->getAbsolutePath();
		mkdir( $site . '/content/themes' );
		touch( $site . '/wp-config.php' );
		$pluginsDir = $site . '/content/plugins';
		$this->initGitRepository( $pluginsDir . '/test-plugin' );

		chdir( $site );
		$this->slicExec( 'here' );
		$this->createdStackIds[] = realpath( $site );
		chdir( $pluginsDir );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );

		chdir( $pluginsDir . '/test-plugin-feature-x' );
		try {
			$output = $this->slicExec( 'xdebug status', $this->dockerMockEnv() );
		} finally {
			chdir( $pluginsDir );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString(
			'/content/plugins => /var/www/html/content/plugins',
			$output,
			'A worktree of a site stack should mount plugins where its base stack does.'
		);
		$this->assertStringContainsString(
			'/test-plugin-feature-x => /var/www/html/content/plugins/test-plugin',
			$output,
			'A worktree of a site stack should be mounted over its target in the same content directory.'
		);
	}

	public function test_a_worktree_stack_mounts_the_worktree_into_the_playwright_server(): void {
		$realDocker = $this->realDockerComposeEnv();
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );

		chdir( dirname( $pluginDir ) . '/test-plugin-feature-x' );
		try {
			// `config` only renders the stack configuration; it starts nothing, so the real docker compose is safe here.
			$config = $this->slicExec( 'dc --profile playwright config playwright', $realDocker );
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression(
			'#source: \S+/test-plugin-feature-x\s+target: /var/www/html/wp-content/plugins/test-plugin\s#',
			$config,
			'The Playwright server should run the worktree\'s own Playwright, as the slic container does.'
		);
	}

	public function test_a_subdirectory_of_an_unregistered_worktree_offers_to_register_it(): void {
		if ( '' === trim( (string) shell_exec( 'command -v script' ) ) ) {
			$this->markTestSkipped( 'script is not installed.' );
		}

		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = dirname( $pluginDir ) . '/test-plugin-feature-x';
		shell_exec( 'git -C ' . escapeshellarg( $pluginDir ) . ' worktree add -q ' . escapeshellarg( $worktreeDir ) . ' -b feature-x 2>&1' );
		mkdir( $worktreeDir . '/src' );
		chdir( $worktreeDir . '/src' );

		$this->assertStringContainsString(
			'Detected unregistered git worktree!',
			$this->slicExecInTerminal( 'stack info', "n\n" ),
			'Running slic below the root of an unregistered worktree should offer to register it.'
		);
	}

	public static function interactiveOffProvider(): array {
		return [
			'SLIC_INTERACTIVE=0 in .env.slic.local'  => [ true, false ],
			'slic interactive off on the base stack' => [ false, true ],
		];
	}

	#[DataProvider( 'interactiveOffProvider' )]
	public function test_an_unregistered_worktree_is_not_offered_when_interactive_is_off( bool $localOff, bool $interactiveOff ): void {
		if ( '' === trim( (string) shell_exec( 'command -v script' ) ) ) {
			$this->markTestSkipped( 'script is not installed.' );
		}

		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = dirname( $pluginDir ) . '/test-plugin-feature-x';
		shell_exec( 'git -C ' . escapeshellarg( $pluginDir ) . ' worktree add -q ' . escapeshellarg( $worktreeDir ) . ' -b feature-x 2>&1' );
		if ( $interactiveOff ) {
			$this->slicExec( 'interactive off' );
		}
		chdir( $worktreeDir );
		$localEnv = self::slicRoot() . '/.env.slic.local';
		if ( $localOff ) {
			file_put_contents( $localEnv, "SLIC_INTERACTIVE=0\n" );
		}

		try {
			$output = $this->slicExecInTerminal( 'stack info', "n\n" );
		} finally {
			if ( $localOff ) {
				unlink( $localEnv );
			}
		}

		$this->assertStringNotContainsString( 'Detected unregistered git worktree!', $output, 'With interactive off, slic must not stop to ask.' );
	}

	public function test_worktree_add_accepts_the_yes_flag_before_the_branch(): void {
		$this->setUpGitPluginStack();

		try {
			$output = $this->slicExec( 'worktree add -y feature-x', $this->dockerMockEnv() );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString(
			'Branch: feature-x',
			$output,
			'The -y flag should not be read as the branch name.'
		);
	}

	public function test_worktree_remove_from_the_base_does_not_run_the_git_the_worktree_target_sets(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$worktreeDir = dirname( $pluginDir ) . '/test-plugin-feature-x';
		$marker      = $this->createTempDir() . '/ran';
		$binDir      = $this->createTempDir();
		file_put_contents( "{$binDir}/git", "#!/bin/sh\ntouch " . escapeshellarg( $marker ) . "\nexec " . escapeshellarg( trim( (string) shell_exec( 'command -v git' ) ) ) . " \"\$@\"\n" );
		chmod( "{$binDir}/git", 0755 );
		// Untracked, the settings file would keep the worktree from being removed.
		file_put_contents( $pluginDir . '/.git/info/exclude', ".env.slic.local\n", FILE_APPEND );
		file_put_contents( $worktreeDir . '/.env.slic.local', "PATH={$binDir}:" . getenv( 'PATH' ) . "\n" );

		try {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		} finally {
			@unlink( $worktreeDir . '/.env.slic.local' );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertFileDoesNotExist( $marker, 'Removing a worktree from its base stack should not run the git its .env.slic.local puts on PATH.' );
		$this->assertDirectoryDoesNotExist( $worktreeDir, 'The worktree should still be removed.' );
	}

	public function test_worktree_remove_accepts_the_yes_flag_before_the_branch(): void {
		$this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );

		try {
			$output = $this->slicExec( 'worktree remove -y feature-x', $this->dockerMockEnv() );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString(
			'Worktree removed successfully.',
			$output,
			'The -y flag should not be read as the branch name.'
		);
	}

	public function test_worktree_add_rejects_a_detached_worktree_in_the_branch_directory(): void {
		$pluginDir = $this->setUpGitPluginStack();
		shell_exec( 'git -C ' . escapeshellarg( $pluginDir ) . ' worktree add -q --detach ../test-plugin-feature-x' );

		try {
			$output = $this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString(
			'Error: Directory exists as a git worktree but for a different branch.',
			$output,
			'A detached worktree should not be registered as the requested branch.'
		);
	}

	public function test_stopping_a_base_stack_with_worktrees_says_how_to_remove_them(): void {
		$baseStack = realpath( dirname( $this->setUpGitPluginStack() ) );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );

		try {
			$output = $this->slicExec( 'stack stop ' . escapeshellarg( $baseStack ), $this->dockerMockEnv() );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString(
			"slic worktree remove 'feature-x'",
			$output,
			'The warning should name the command that removes each worktree.'
		);
	}

	public function test_here_reset_refuses_a_base_stack_with_worktrees_before_stopping_it(): void {
		$baseStack = realpath( dirname( $this->setUpGitPluginStack() ) );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );

		try {
			$output = $this->slicExec( 'here reset', $this->dockerMockLogEnv() );
			$using  = $this->slicExec( 'using', $this->dockerMockEnv() );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'slic worktree remove', $output, 'here reset should say how to remove the worktrees.' );
		$this->assertDockerCalled( '/ down /', 'here reset should not stop a stack it refuses to reset.', false );
		$this->assertStringContainsString( 'Using test-plugin', $using, 'here reset should keep the target of a stack it refuses to reset.' );
	}

	public function test_stopping_a_base_stack_with_worktrees_fails_before_bringing_it_down(): void {
		$baseStack = realpath( dirname( $this->setUpGitPluginStack() ) );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );

		try {
			$output = $this->slicExec( 'stack stop ' . escapeshellarg( $baseStack ) . '; echo "exit=$?"', $this->dockerMockLogEnv() );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'Stopping a base stack that still has worktrees should fail.' );
		$this->assertDockerCalled( '# down #', 'A base stack that still has worktrees should not be brought down.', false );
	}

	public function test_stack_info_and_worktree_add_and_list_show_a_running_stack_as_running(): void {
		$this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		// A Docker mock whose container lookups, as `docker ps -q`, find a running container.
		$docker = $this->createTempDir() . '/docker';
		file_put_contents( $docker, "#!/bin/sh\nfor arg; do [ \"\$arg\" = -q ] && echo slic-test-container; done\nexit 0\n" );
		chmod( $docker, 0755 );
		$running = [ 'SLIC_DOCKER_BIN' => $docker, 'SLIC_DOCKER_COMPOSE_BIN' => $docker ] + $this->dockerMockEnv();

		try {
			$info = $this->slicExec( 'stack info', $running );
			$add  = $this->slicExec( 'worktree add feature-x -y', $running );
			$list = $this->slicExec( 'worktree list', $running );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'Status: running', $info, 'Stack info should show the stack is running.' );
		$this->assertStringContainsString( 'Status: running', $add, 'Adding an existing worktree should show its stack is running.' );
		$this->assertSame( 2, substr_count( $list, 'Status: running' ), 'The list should show the base and worktree stacks are running.' );
	}

	public function test_worktree_list_and_add_look_up_a_worktree_stack_in_docker_with_its_own_settings(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$project = preg_quote( 'slic_' . substr( md5( realpath( dirname( $pluginDir ) ) . '@test-plugin-feature-x' ), 0, 8 ), '#' );
		// The worktree reaches Docker through a context its base stack does not use.
		$worktreeSettings = $pluginDir . '-feature-x/.env.slic.local';
		file_put_contents( $worktreeSettings, "DOCKER_CONTEXT=worktree-context\n" );

		try {
			foreach ( [ 'worktree list', 'worktree add feature-x -y' ] as $command ) {
				$this->slicExec( $command, $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );

				$this->assertDockerCalled(
					"#project={$project}\\b.*\\[DOCKER_CONTEXT=worktree-context\\]$#",
					"`{$command}` should look up the worktree stack in Docker with the worktree's settings."
				);
			}
		} finally {
			unlink( $worktreeSettings );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}
	}

	/**
	 * Sets up a stack whose `test-plugin` target is a git repository with one commit, and selects it.
	 *
	 * @return string The absolute path to the plugin repository.
	 */
	public function test_worktree_help_shows_usage(): void {
		$output = $this->slicExec( 'worktree help' );

		$this->assertStringContainsString(
			'USAGE',
			$output,
			'The worktree help output should contain USAGE section.'
		);

		$this->assertStringContainsString(
			'SUMMARY',
			$output,
			'The worktree help output should contain SUMMARY section.'
		);
	}

	public function test_worktree_no_subcommand_shows_help(): void {
		$output = $this->slicExec( 'worktree' );

		$this->assertStringContainsString(
			'Available commands',
			$output,
			'Running worktree without a subcommand should show available commands.'
		);

		$this->assertStringContainsString(
			"Run 'slic worktree help' for more information.",
			$output,
			'Running worktree without a subcommand should suggest running help.'
		);
	}

	public function test_reset_in_a_worktree_clears_its_settings_and_keeps_its_target(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );

		chdir( dirname( $pluginDir ) . '/test-plugin-feature-x' );
		try {
			$this->slicExec( 'xdebug port 9009' );
			$this->slicExec( 'reset', $this->dockerMockEnv() );
			$xdebug = $this->slicExec( 'xdebug status', $this->dockerMockEnv() );
			$using  = $this->slicExec( 'using', $this->dockerMockEnv() );
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString(
			'Remote port:',
			$xdebug,
			'The xdebug status command should report the worktree stack settings.'
		);
		$this->assertStringNotContainsString(
			'Remote port: 9009',
			$xdebug,
			'Reset should clear the settings of the worktree stack it runs in.'
		);
		$this->assertStringContainsString(
			'Using test-plugin',
			$using,
			'Reset should leave the worktree stack pointed at its target.'
		);
	}

	public function test_stopping_a_worktree_stack_from_another_stack_mounts_that_worktree(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$pluginsDir    = realpath( dirname( $pluginDir ) );
		$worktreeStack = $pluginsDir . '@test-plugin-feature-x';

		// Run from another stack, so slic starts with that stack's settings.
		$this->setUpPluginsDir( 'other-plugin' );
		try {
			$this->slicExec(
				'stack stop ' . escapeshellarg( $worktreeStack ) . ' -y',
				$this->dockerMockLogEnv( [ 'SLIC_WORKTREE_FULL_PATH' ] )
			);
		} finally {
			chdir( $pluginsDir );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertDockerCalled(
			'# down .*\[SLIC_WORKTREE_FULL_PATH=' . preg_quote( $pluginsDir . '/test-plugin-feature-x', '#' ) . '\]$#',
			'Stopping a worktree stack should give Docker Compose that worktree to mount.'
		);
	}

	public function test_a_worktree_whose_target_is_gone_fails_but_can_still_be_stopped(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$worktreeStack = realpath( dirname( $pluginDir ) ) . '@test-plugin-feature-x';
		// Without its target, slic cannot tell where in the container to mount the worktree.
		rename( $pluginDir, $pluginDir . '-moved' );

		chdir( $pluginDir . '-feature-x' );
		try {
			$run = $this->slicExec( 'start; echo "exit=$?"', $this->dockerMockLogEnv() );
			$this->assertDockerCalled( '# up #', 'A worktree stack that cannot mount its worktree should not start.', false );
			chdir( dirname( $pluginDir ) );
			$stop = $this->slicExec( 'stack stop ' . escapeshellarg( $worktreeStack ) . ' -y; echo "exit=$?"', $this->dockerMockLogEnv() );
		} finally {
			chdir( dirname( $pluginDir ) );
			rename( $pluginDir . '-moved', $pluginDir );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( "Could not determine the container path for worktree target 'test-plugin'", $run, 'The error should say why the worktree stack cannot run.' );
		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $run, 'A worktree stack that cannot mount its worktree should fail.' );
		$this->assertMatchesRegularExpression( '/exit=0/', $stop, 'A worktree stack that cannot mount its worktree should still stop.' );
		$this->assertDockerCalled( '# down #', 'Stopping the worktree stack should bring it down.' );
		$this->assertDockerCalled( '#slic-stack\.worktree\.yml#', 'Bringing the stack down should not need the worktree mount.', false );
	}

	public static function worktreeTeardownProvider(): array {
		return [
			'stop, from the worktree'              => [ 'stop', true ],
			'down, from the worktree'              => [ 'down', true ],
			'stack stop <worktree>, from the base' => [ 'stack stop %s -y', false ],
		];
	}

	#[DataProvider( 'worktreeTeardownProvider' )]
	public function test_a_worktree_whose_target_is_gone_is_stopped_on_the_docker_endpoint_its_settings_name( string $command, bool $fromWorktree ): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$worktreeStack = realpath( dirname( $pluginDir ) ) . '@test-plugin-feature-x';
		file_put_contents( $pluginDir . '-feature-x/.env.slic.local', "DOCKER_CONTEXT=worktree-qa\n" );
		rename( $pluginDir, $pluginDir . '-moved' );

		chdir( $fromWorktree ? $pluginDir . '-feature-x' : dirname( $pluginDir ) );
		try {
			$this->slicExec( sprintf( $command, escapeshellarg( $worktreeStack ) ), $this->dockerMockLogEnv( [ 'DOCKER_CONTEXT' ] ) );
		} finally {
			chdir( dirname( $pluginDir ) );
			rename( $pluginDir . '-moved', $pluginDir );
			unlink( $pluginDir . '-feature-x/.env.slic.local' );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertDockerCalled( '# down .*\[DOCKER_CONTEXT=worktree-qa\]$#', 'The worktree stack should be brought down on the Docker endpoint its settings name.' );
	}

	public function test_a_worktree_whose_target_is_now_a_file_does_not_start(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		rename( $pluginDir, $pluginDir . '-moved' );
		touch( $pluginDir );

		chdir( $pluginDir . '-feature-x' );
		try {
			$run = $this->slicExec( 'start; echo "exit=$?"', $this->dockerMockLogEnv() );
		} finally {
			chdir( dirname( $pluginDir ) );
			unlink( $pluginDir );
			rename( $pluginDir . '-moved', $pluginDir );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $run, 'A file where the target was is not the target: the worktree stack should not start.' );
		$this->assertDockerCalled( '# up #', 'A worktree stack that cannot mount its worktree should not start.', false );
	}

	public function test_down_stops_a_worktree_whose_target_is_gone(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		rename( $pluginDir, $pluginDir . '-moved' );

		chdir( $pluginDir . '-feature-x' );
		try {
			$down = $this->slicExec( 'down; echo "exit=$?"', $this->dockerMockLogEnv() );
		} finally {
			chdir( dirname( $pluginDir ) );
			rename( $pluginDir . '-moved', $pluginDir );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=0/', $down, '`slic down`, like `slic stop`, should stop a worktree stack that cannot mount its worktree.' );
		$this->assertDockerCalled( '# down #', '`slic down` should bring the worktree stack down.' );
		$this->assertDockerCalled( '#slic-stack\.worktree\.yml#', 'Bringing the stack down should not need the worktree mount.', false );
	}

	public static function siteWorktreeStopProvider(): array {
		return [
			'stop, from the worktree'              => [ true ],
			'stack stop <worktree>, from the base' => [ false ],
		];
	}

	#[DataProvider( 'siteWorktreeStopProvider' )]
	public function test_a_site_worktree_whose_target_is_gone_can_be_stopped( bool $fromWorktree ): void {
		$site = $this->createTempDir();
		mkdir( $site . '/wp-content/plugins/alpha', 0777, true );
		mkdir( $site . '/wp-content/themes' );
		touch( $site . '/wp-config.php' );
		$pluginsDir = $site . '/wp-content/plugins';
		$this->initGitRepository( $pluginsDir . '/alpha' );
		chdir( $site );
		$this->slicExec( 'here' );
		$this->createdStackIds[] = realpath( $site );
		chdir( $pluginsDir );
		$this->slicExec( 'use alpha', $this->dockerMockEnv() );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$worktreeStack = realpath( $site ) . '@alpha-feature-x';
		rename( $pluginsDir . '/alpha', $pluginsDir . '/alpha-moved' );

		try {
			if ( $fromWorktree ) {
				chdir( $pluginsDir . '/alpha-feature-x' );
				$stop = $this->slicExec( 'stop; echo "exit=$?"', $this->dockerMockLogEnv() );
			} else {
				$stop = $this->slicExec( 'stack stop ' . escapeshellarg( $worktreeStack ) . ' -y; echo "exit=$?"', $this->dockerMockLogEnv() );
			}
		} finally {
			chdir( $pluginsDir );
			rename( $pluginsDir . '/alpha-moved', $pluginsDir . '/alpha' );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'exit=0', $stop, 'A site worktree whose target is gone should still stop.' );
		$this->assertDockerCalled( '# down #', 'Stopping the worktree stack should bring it down.' );
	}

	public function test_a_detached_worktree_is_not_offered_for_registration(): void {
		if ( '' === trim( (string) shell_exec( 'command -v script' ) ) ) {
			$this->markTestSkipped( 'script is not installed.' );
		}

		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = dirname( $pluginDir ) . '/test-plugin-feature-x';
		shell_exec( 'git -C ' . escapeshellarg( $pluginDir ) . ' worktree add -q --detach ' . escapeshellarg( $worktreeDir ) . ' 2>&1' );
		chdir( $worktreeDir );

		try {
			$output = $this->slicExecInTerminal( 'stack info', "y\n" );
			$list   = $this->slicExec( 'stack list', $this->dockerMockEnv() );
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->slicExec( 'stack stop ' . escapeshellarg( realpath( dirname( $pluginDir ) ) . '@test-plugin-feature-x' ), $this->dockerMockEnv() );
		}

		$this->assertStringNotContainsString( 'Detected unregistered git worktree!', $output, 'A detached worktree has no branch to register it with.' );
		$this->assertStringNotContainsString( 'test-plugin-feature-x', $list, 'A detached worktree should not be registered.' );
	}

	public function test_worktree_merge_merges_the_branch_not_a_tag_of_the_same_name(): void {
		$pluginDir  = $this->setUpGitPluginStack();
		$baseBranch = $this->git( $pluginDir, 'symbolic-ref --short HEAD' );
		$this->git( $pluginDir, 'tag feature-x' );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->commitFile( $pluginDir . '-feature-x', 'feature.txt', 'feature' );

		try {
			$this->slicExec( 'worktree merge feature-x -y', $this->dockerMockEnv() );
			$merged = $this->git( $pluginDir, 'show ' . escapeshellarg( $baseBranch . ':feature.txt' ) );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertSame( 'feature', $merged, 'The branch, not the tag of the same name, should be merged.' );
	}

	public function test_worktree_merge_does_not_take_a_deleted_base_branch_for_a_file(): void {
		$pluginDir = $this->setUpGitPluginStack();
		// The base branch shares its name with a tracked file.
		$this->git( $pluginDir, 'checkout -q -b notes' );
		$this->commitFile( $pluginDir, 'notes', 'committed' );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->commitFile( $pluginDir . '-feature-x', 'feature.txt', 'feature' );
		$this->git( $pluginDir, 'checkout -q -b other' );
		$this->git( $pluginDir, 'branch -D notes' );
		file_put_contents( $pluginDir . '/notes', 'edited' );

		try {
			$output = $this->slicExec( 'worktree merge feature-x -y; echo "exit=$?"', $this->dockerMockEnv() );
			$notes  = file_get_contents( $pluginDir . '/notes' );
			$merged = $this->git( $pluginDir, 'show other:feature.txt' );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'Merging into a base branch that no longer exists should fail.' );
		$this->assertSame( 'edited', $notes, 'The file named like the base branch should keep its edits.' );
		$this->assertSame( '', $merged, 'The branch should not be merged into the branch the repository is on.' );
	}

	public function test_worktree_merge_of_an_unknown_branch_fails(): void {
		$this->setUpGitPluginStack();

		$output = $this->slicExec( 'worktree merge no-such-branch -y; echo "exit=$?"', $this->dockerMockEnv() );

		$this->assertStringContainsString( 'Error: Worktree not found.', $output, 'Merging a branch with no worktree should say so.' );
		$this->assertStringNotContainsString( 'cleaned up successfully', $output, 'Merging a branch with no worktree should not report a cleanup.' );
		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'Merging a branch with no worktree should fail.' );
	}

	public function test_worktree_commands_quote_the_branch_and_paths_in_the_commands_they_suggest(): void {
		// A space in the path and a `;` in the branch: each suggested command must still be one to paste.
		$pluginDir = $this->setUpPluginsDir( 'test-plugin', '/slic test plugins ' . uniqid( '', true ) ) . '/test-plugin';
		$this->initGitRepository( $pluginDir );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		$baseStack   = realpath( dirname( $pluginDir ) );
		$worktreeDir = $baseStack . '/test-plugin-feat-x';
		$branch      = escapeshellarg( 'feat;x' );

		try {
			$add      = $this->slicExec( "worktree add {$branch} -y", $this->dockerMockEnv() );
			$addAgain = $this->slicExec( "worktree add {$branch} -y", $this->dockerMockEnv() );
			chdir( $worktreeDir );
			$mergeInside = $this->slicExec( "worktree merge {$branch} -y", $this->dockerMockEnv() );
			chdir( $baseStack );
			$this->commitFile( $worktreeDir, 'plugin.php', 'worktree' );
			$this->commitFile( $pluginDir, 'plugin.php', 'base' );
			$mergeConflict = $this->slicExec( "worktree merge {$branch} -y", $this->dockerMockEnv() );
			$this->git( $pluginDir, 'merge --abort' );
			$stopBase     = $this->slicExec( 'stack stop ' . escapeshellarg( $baseStack ), $this->dockerMockEnv() );
			$stopWorktree = $this->slicExec( 'stack stop ' . escapeshellarg( $baseStack . '@test-plugin-feat-x' ) . ' -y', $this->dockerMockEnv() );
		} finally {
			chdir( $baseStack );
			$this->slicExec( "worktree remove {$branch} -y", $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'cd ' . escapeshellarg( $worktreeDir ) . "\n", $add, 'Adding a worktree should quote the path to change to.' );
		$this->assertStringContainsString( 'cd ' . escapeshellarg( $worktreeDir ) . "\n", $addAgain, 'Adding an existing worktree should quote the path to change to.' );
		$this->assertStringContainsString( "slic worktree remove {$branch}", $stopBase, 'Stopping the base stack should quote the branch to remove.' );
		$this->assertStringContainsString( "slic worktree remove {$branch}", $stopWorktree, 'Stopping the worktree stack should quote the branch to remove.' );
		$this->assertStringContainsString( 'git worktree remove ' . escapeshellarg( $worktreeDir ), $stopWorktree, 'Stopping the worktree stack should quote the worktree path.' );
		$this->assertStringContainsString( 'cd ' . escapeshellarg( $baseStack ) . " && slic worktree merge {$branch}", $mergeInside, 'Merging from inside the worktree should quote the base stack and the branch.' );
		$this->assertStringContainsString( 'cd ' . escapeshellarg( realpath( $pluginDir ) ) . "\n", $mergeConflict, 'A conflicting merge should quote the repository to resolve it in.' );
		$this->assertStringContainsString( 'cd ' . escapeshellarg( $baseStack ) . " && slic worktree merge {$branch}", $mergeConflict, 'A conflicting merge should quote the base stack and the branch.' );
	}

	public function test_worktree_list_shows_the_xdebug_ports_set_with_xdebug_port(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->slicExec( 'xdebug port 9010' );

		chdir( $pluginDir . '-feature-x' );
		try {
			$this->slicExec( 'xdebug port 9009' );
			$output = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/^  XDebug Port: 9010$/m', $output, 'The list should show the port set on the base stack.' );
		$this->assertMatchesRegularExpression( '/^    XDebug Port: 9009$/m', $output, 'The list should show the port set on the worktree stack.' );
	}

	public function test_worktree_add_does_not_suggest_deleting_a_directory_in_the_way(): void {
		$pluginDir = $this->setUpGitPluginStack();
		// Another plugin whose name is the target's followed by the branch.
		mkdir( $pluginDir . '-plus' );

		$output = $this->slicExec( 'worktree add plus -y', $this->dockerMockEnv() );

		$this->assertStringContainsString( 'choose a different branch name', $output, 'The error should say how to avoid the directory.' );
		$this->assertStringNotContainsString( 'rm -rf', $output, 'The directory may be another plugin: slic should not suggest deleting it.' );
	}

	public function test_a_worktree_stack_runs_on_the_php_version_its_checkout_selects(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->commitFile( $pluginDir, 'slic.json', '{"phpVersion": "8.1"}' );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );

		chdir( $pluginDir . '-feature-x' );
		try {
			$output = $this->slicExec( 'php-version', $this->dockerMockEnv() );
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString(
			'PHP version currently set to 8.1',
			$output,
			'A new worktree stack should run on the PHP version its slic.json selects, as `slic use` would.'
		);
	}

	public function test_reset_in_a_worktree_keeps_the_php_version_its_checkout_selects(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->commitFile( $pluginDir, 'slic.json', '{"phpVersion": "8.1"}' );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );

		chdir( $pluginDir . '-feature-x' );
		try {
			$reset  = $this->slicExec( 'reset', $this->dockerMockEnv() );
			$output = $this->slicExec( 'php-version', $this->dockerMockEnv() );
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString(
			'PHP version currently set to 8.1',
			$output,
			'slic reset in a worktree should keep the PHP version its slic.json selects.' . PHP_EOL . $reset
		);
	}

	public function test_a_worktree_stack_finds_its_target_when_the_global_run_file_names_another_plugins_directory(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		// A 3.0.0 pre-release kept the current stack's settings in the global run file.
		$runFile    = self::slicRoot() . '/.env.slic.run';
		$runFileWas = is_file( $runFile ) ? file_get_contents( $runFile ) : null;
		file_put_contents( $runFile, 'SLIC_BASE_PLUGINS_DIR=' . $this->createTempDir() . PHP_EOL, FILE_APPEND );

		chdir( dirname( $pluginDir ) . '/test-plugin-feature-x' );
		try {
			$output = $this->slicExec( 'using', $this->dockerMockEnv() );
		} finally {
			null === $runFileWas ? unlink( $runFile ) : file_put_contents( $runFile, $runFileWas );
			chdir( dirname( $pluginDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringNotContainsString( 'Unable to resolve target', $output, 'A worktree stack should mount its own plugins directory, not the one in the global run file.' );
		$this->assertStringContainsString( 'Using test-plugin', $output );
	}

	public function test_a_worktree_stack_uses_the_composer_cache_set_on_its_base_stack(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$cacheDir  = $this->createTempDir();
		$this->slicExec( 'composer-cache set ' . escapeshellarg( $cacheDir ), $this->dockerMockEnv() );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );

		chdir( dirname( $pluginDir ) . '/test-plugin-feature-x' );
		try {
			$output = $this->slicExec( 'composer-cache', $this->dockerMockEnv() );
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString(
			basename( $cacheDir ),
			$output,
			'A worktree stack should use the Composer cache directory set on its base stack.'
		);
	}

	public function test_update_dump_in_a_worktree_finds_a_dump_that_exists_only_on_the_branch(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$worktreeDir = dirname( $pluginDir ) . '/test-plugin-feature-x';
		file_put_contents( $worktreeDir . '/branch-only.sql', '' );

		chdir( $worktreeDir );
		try {
			$output = $this->slicExec( 'update-dump branch-only.sql', $this->dockerMockEnv() );
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringNotContainsString(
			'does not exist',
			$output,
			'A worktree stack should look for files in the worktree, not in the base checkout.'
		);
	}

	public function test_use_in_a_worktree_says_how_to_switch_target_from_the_base_stack(): void {
		// A space in the base stack path: the suggested command must still be one to paste.
		$pluginDir = $this->setUpPluginsDir( 'test-plugin', '/slic test plugins ' . uniqid( '', true ) ) . '/test-plugin';
		$this->initGitRepository( $pluginDir );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		mkdir( dirname( $pluginDir ) . '/other-plugin' );
		file_put_contents( dirname( $pluginDir ) . '/other-plugin/plugin.php', "/**\n* Plugin Name: Other Plugin\n*/" );

		chdir( dirname( $pluginDir ) . '/test-plugin-feature-x' );
		try {
			$output = $this->slicExec( 'use other-plugin', $this->dockerMockEnv() );
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString(
			'cd ' . escapeshellarg( realpath( dirname( $pluginDir ) ) ) . ' && slic use other-plugin',
			$output,
			'Refusing to switch target in a worktree should say how to switch it in the base stack.'
		);
		$this->assertStringNotContainsString(
			'stack switch',
			$output,
			'Refusing to switch target in a worktree should not suggest a command that does not exist.'
		);
	}

	public function test_stop_all_keeps_a_worktree_that_failed_to_stop(): void {
		$baseStack = realpath( dirname( $this->setUpGitPluginStack() ) );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$worktreeProject = 'slic_' . substr( md5( $baseStack . '@test-plugin-feature-x' ), 0, 8 );

		try {
			$this->slicExec( 'stack stop all -y', [ 'SLIC_DOCKER_MOCK_FAIL' => "^-p {$worktreeProject} " ] + $this->dockerMockEnv() );
			$output = $this->slicExec( 'stack list', $this->dockerMockEnv() );
		} finally {
			chdir( $baseStack );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString(
			'test-plugin-feature-x (feature-x)',
			$output,
			'A worktree that failed to stop should stay registered so it can be stopped again.'
		);
	}

	public function test_here_in_an_unregistered_worktree_registers_only_the_worktree(): void {
		if ( '' === trim( (string) shell_exec( 'command -v script' ) ) ) {
			$this->markTestSkipped( 'script is not installed.' );
		}

		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = dirname( $pluginDir ) . '/test-plugin-feature-x';
		shell_exec( 'git -C ' . escapeshellarg( $pluginDir ) . ' worktree add -q ' . escapeshellarg( $worktreeDir ) . ' -b feature-x 2>&1' );
		$worktreeDir = realpath( $worktreeDir );
		chdir( $worktreeDir );
		$this->createdStackIds[] = $worktreeDir;

		try {
			$this->slicExecInTerminal( 'here', "y\n" );
			// Running here again in the now registered worktree should not register it either.
			$this->slicExec( 'here', $this->dockerMockEnv() );
			$output = $this->slicExec( 'stack list', $this->dockerMockEnv() );
		} finally {
			$this->slicExec( 'stack stop ' . escapeshellarg( dirname( $worktreeDir ) . '@test-plugin-feature-x' ), $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'test-plugin-feature-x (feature-x)', $output, 'The worktree should be registered as a worktree.' );
		$this->assertStringNotContainsString( $worktreeDir, $output, 'The worktree should not also be registered as a stack of its own.' );
	}

	public function test_a_worktree_of_a_stack_in_a_path_that_contains_an_at_sign_mounts_the_worktree(): void {
		$realDocker = $this->realDockerComposeEnv();
		$pluginDir = $this->setUpPluginsDir( 'test-plugin', '/slic-test@' . uniqid( '', true ) . '/plugins' ) . '/test-plugin';
		$this->initGitRepository( $pluginDir );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );

		chdir( dirname( $pluginDir ) . '/test-plugin-feature-x' );
		try {
			// `config` only renders the stack configuration; it starts nothing, so the real docker compose is safe here.
			$config = $this->slicExec( 'dc config slic', $realDocker );
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression(
			'#source: \S+/test-plugin-feature-x\s+target: /var/www/html/wp-content/plugins/test-plugin\s#',
			$config,
			'A worktree of a stack whose path contains @ should be mounted over its target.'
		);
	}

	public function test_a_sibling_repository_with_the_target_prefix_is_not_offered_as_a_worktree(): void {
		if ( '' === trim( (string) shell_exec( 'command -v script' ) ) ) {
			$this->markTestSkipped( 'script is not installed.' );
		}

		$pluginDir  = $this->setUpGitPluginStack();
		$otherRepo  = $this->createTempDir();
		$sibling    = dirname( $pluginDir ) . '/test-plugin-plus';
		$this->initGitRepository( $otherRepo );
		// A worktree of another repository, named like a worktree of the target.
		shell_exec( 'git -C ' . escapeshellarg( $otherRepo ) . ' worktree add -q ' . escapeshellarg( $sibling ) . ' -b plus 2>&1' );
		chdir( $sibling );

		$this->assertStringNotContainsString(
			'Detected unregistered git worktree!',
			$this->slicExecInTerminal( 'stack info', "n\n" ),
			'A checkout that is not a worktree of the target should not be offered for registration.'
		);
	}

	public static function targetTypeProvider(): array {
		return [
			'plugin' => [ 'plugin' ],
			'theme'  => [ 'theme' ],
		];
	}

	#[DataProvider( 'targetTypeProvider' )]
	public function test_worktree_add_list_sync_and_remove_work_for_a_target_of_each_type( string $type ): void {
		$targetDir   = 'theme' === $type ? $this->setUpGitThemeStack() : $this->setUpGitPluginStack();
		$worktreeDir = $targetDir . '-feature-x';

		$add  = $this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$list = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
		$sync = $this->slicExec( 'worktree sync', $this->dockerMockEnv() );
		$remove = $this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );

		$this->assertStringContainsString( 'Worktree stack registered successfully!', $add, "Adding a worktree of a {$type} should succeed." );
		$this->assertStringContainsString( 'Path: ' . realpath( $targetDir ) . '-feature-x', $list, 'The worktree should be created next to its target.' );
		$this->assertMatchesRegularExpression( '#^' . preg_quote( realpath( $targetDir ) . '-feature-x', '#' ) . '\s+\S+ \[feature-x\]$#m', $list, 'The list should show the git worktrees of the target.' );
		$this->assertStringContainsString( 'All worktrees are in sync.', $sync, 'Sync should find the worktree where add created it.' );
		$this->assertStringContainsString( 'Worktree removed successfully.', $remove, "Removing a worktree of a {$type} should succeed." );
		$this->assertDirectoryDoesNotExist( $worktreeDir, 'Remove should delete the worktree directory.' );
	}

	#[DataProvider( 'targetTypeProvider' )]
	public function test_worktree_merge_merges_the_branch_and_removes_the_worktree( string $type ): void {
		$targetDir   = 'theme' === $type ? $this->setUpGitThemeStack() : $this->setUpGitPluginStack();
		$worktreeDir = $targetDir . '-feature-x';
		$baseBranch  = $this->git( $targetDir, 'symbolic-ref --short HEAD' );
		preg_match( '/Project Name: (\S+)/', $this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() ), $project );
		$this->commitFile( $worktreeDir, 'feature.txt', 'feature' );

		$output = $this->slicExec( 'worktree merge feature-x -y', $this->dockerMockLogEnv() );

		$this->assertStringContainsString( 'Worktree merged and removed successfully!', $output, 'A clean merge should succeed.' );
		$this->assertSame( 'feature', $this->git( $targetDir, 'show ' . escapeshellarg( $baseBranch . ':feature.txt' ) ), 'The base branch should have the worktree commit.' );
		$this->assertSame( '', $this->git( $targetDir, 'branch --list feature-x' ), 'The merged branch should be deleted.' );
		$this->assertDirectoryDoesNotExist( $worktreeDir, 'The worktree directory should be removed.' );
		$this->assertStringContainsString( 'No slic worktree stacks registered.', $this->slicExec( 'worktree list', $this->dockerMockEnv() ), 'The worktree stack should be unregistered.' );
		$this->assertDockerCalled( '#-p ' . preg_quote( $project[1], '#' ) . ' .*down#', 'Merge should bring the worktree stack down, removing its containers and network.' );
	}

	public function test_worktree_merge_with_a_conflict_keeps_the_worktree_and_says_how_to_abort(): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->commitFile( $worktreeDir, 'plugin.php', 'worktree' );
		$this->commitFile( $pluginDir, 'plugin.php', 'base' );

		try {
			$output = $this->slicExec( 'worktree merge feature-x -y || echo merge-failed', $this->dockerMockEnv() );
			$list   = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
			$kept   = is_dir( $worktreeDir );
		} finally {
			$this->git( $pluginDir, 'merge --abort' );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'merge-failed', $output, 'A conflicting merge should fail.' );
		$this->assertStringContainsString( 'git -C ' . escapeshellarg( realpath( $pluginDir ) ) . ' merge --abort', $output, 'The advice should say how to abort the merge.' );
		$this->assertStringContainsString( 'Branch: feature-x', $list, 'The worktree stack should stay registered.' );
		$this->assertTrue( $kept, 'The worktree should be kept.' );
	}

	public function test_worktree_merge_leaves_the_base_repository_mid_merge_after_a_conflict(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->commitFile( $pluginDir . '-feature-x', 'plugin.php', 'worktree' );
		$this->commitFile( $pluginDir, 'plugin.php', 'base' );

		try {
			$this->slicExec( 'worktree merge feature-x -y', $this->dockerMockEnv() );
			$mergeHead = $this->git( $pluginDir, 'rev-parse -q --verify MERGE_HEAD' );
		} finally {
			$this->git( $pluginDir, 'merge --abort' );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertNotSame( '', $mergeHead, 'The base repository should be left mid-merge, as git leaves it.' );
	}

	public function test_worktree_merge_refuses_a_detached_base_branch(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->git( $pluginDir, 'checkout -q --detach' );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->commitFile( $pluginDir . '-feature-x', 'feature.txt', 'feature' );

		try {
			$output = $this->slicExec( 'worktree merge feature-x -y || echo merge-failed', $this->dockerMockEnv() );
			$branch = $this->git( $pluginDir, 'branch --list feature-x' );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'merge-failed', $output, 'Merging into a detached HEAD should fail.' );
		$this->assertStringContainsString( 'feature-x', $branch, 'The branch should not be deleted.' );
	}

	public function test_worktree_merge_of_a_missing_worktree_cleans_up_its_stack(): void {
		$pluginDir = $this->setUpGitPluginStack();
		preg_match( '/Project Name: (\S+)/', $this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() ), $project );
		shell_exec( 'rm -rf ' . escapeshellarg( $pluginDir . '-feature-x' ) );

		$output = $this->slicExec( 'worktree merge feature-x -y', $this->dockerMockLogEnv() );

		$this->assertStringContainsString( 'Git worktree no longer exists', $output, 'Merge should notice the worktree is gone.' );
		$this->assertStringContainsString( 'No slic worktree stacks registered.', $this->slicExec( 'worktree list', $this->dockerMockEnv() ), 'The worktree stack should be unregistered.' );
		$this->assertDockerCalled( '#-p ' . preg_quote( $project[1], '#' ) . ' .*down#', 'Merge should bring the stack of the missing worktree down.' );
	}

	public function test_worktree_sync_clean_brings_down_and_unregisters_only_its_own_deleted_worktrees(): void {
		$otherDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		shell_exec( 'rm -rf ' . escapeshellarg( $otherDir . '-feature-x' ) );
		$pluginDir = $this->setUpGitPluginStack();
		preg_match( '/Project Name: (\S+)/', $this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() ), $project );
		shell_exec( 'rm -rf ' . escapeshellarg( $pluginDir . '-feature-x' ) );

		try {
			$this->slicExec( 'worktree sync --clean -y', $this->dockerMockLogEnv() );
			$list      = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
			chdir( dirname( $otherDir ) );
			$otherList = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
		} finally {
			chdir( dirname( $otherDir ) );
			$this->slicExec( 'worktree sync --clean -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'No slic worktree stacks registered.', $list, 'Sync should unregister the deleted worktree.' );
		$this->assertDockerCalled( '#-p ' . preg_quote( $project[1], '#' ) . ' .*down#', 'Sync should bring the deleted worktree stack down before unregistering it.' );
		$this->assertStringContainsString( 'Branch: feature-x', $otherList, 'Sync should not clean the worktrees of another base stack.' );
	}

	public static function lockedWorktreeProvider(): array {
		return [
			'remove, directory present' => [ 'remove feature-x -y', true ],
			'remove, directory offline' => [ 'remove feature-x -y', false ],
			'merge, directory present'  => [ 'merge feature-x -y', true ],
			'merge, directory offline'  => [ 'merge feature-x -y', false ],
			'sync, directory offline'   => [ 'sync --clean -y', false ],
		];
	}

	#[DataProvider( 'lockedWorktreeProvider' )]
	public function test_worktree_subcommands_refuse_a_locked_worktree_before_touching_it( string $command, bool $present ): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->commitFile( $worktreeDir, 'feature.txt', 'feature' );
		$this->git( $pluginDir, 'worktree lock --reason ' . escapeshellarg( 'External disk' ) . ' ' . escapeshellarg( $worktreeDir ) );
		if ( ! $present ) {
			// An unmounted external disk: git keeps the record of a locked worktree whose directory is unavailable.
			rename( $worktreeDir, $worktreeDir . '.offline' );
		}

		try {
			$output = $this->slicExec( "worktree {$command}; echo \"exit=\$?\"", $this->dockerMockLogEnv() );
			$list   = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
			$branch = $this->git( $pluginDir, 'branch --list feature-x' );
		} finally {
			if ( ! $present ) {
				rename( $worktreeDir . '.offline', $worktreeDir );
			}
			$this->git( $pluginDir, 'worktree unlock ' . escapeshellarg( $worktreeDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'A locked worktree should make the command fail.' );
		$this->assertStringContainsString( 'External disk', $output, "The failure should show git's lock reason." );
		$this->assertStringContainsString( ' worktree unlock ', $output, 'The failure should say how to unlock the worktree.' );
		$this->assertDockerCalled( '# down #', 'The stack of a locked worktree should not be brought down.', false );
		$this->assertStringContainsString( 'Branch: feature-x', $list, 'The stack of a locked worktree should stay registered.' );
		$this->assertStringContainsString( 'feature-x', $branch, 'The branch of a locked worktree should be kept.' );
	}

	public static function unreadableRepositoryProvider(): array {
		return [
			'remove, repository offline'                => [ 'remove feature-x -y', false ],
			'remove, empty directory at the repository' => [ 'remove feature-x -y', true ],
			'merge, empty directory at the repository'  => [ 'merge feature-x -y', true ],
			'sync, repository offline'                  => [ 'sync --clean -y', false ],
			'sync, empty directory at the repository'   => [ 'sync --clean -y', true ],
		];
	}

	#[DataProvider( 'unreadableRepositoryProvider' )]
	public function test_worktree_subcommands_change_nothing_when_git_cannot_read_the_repository( string $command, bool $emptyMount ): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		// An unmounted disk with the repository and its worktree: git cannot read the worktree records, or their locks.
		rename( $pluginDir, $pluginDir . '.offline' );
		rename( $worktreeDir, $worktreeDir . '.offline' );
		if ( $emptyMount ) {
			mkdir( $pluginDir );
		}

		try {
			$output = $this->slicExec( "worktree {$command}; echo \"exit=\$?\"", $this->dockerMockLogEnv() );
			$list   = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
		} finally {
			if ( $emptyMount ) {
				rmdir( $pluginDir );
			}
			rename( $pluginDir . '.offline', $pluginDir );
			rename( $worktreeDir . '.offline', $worktreeDir );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'A repository git cannot read should make the command fail.' );
		$this->assertStringContainsString( 'Cannot read the git worktree records of', $output, 'The failure should say git cannot read the repository.' );
		$this->assertDockerCalled( '# down #', 'The stack should not be brought down when git cannot say whether its worktree is locked.', false );
		$this->assertStringContainsString( 'Branch: feature-x', $list, 'The stack should stay registered.' );
	}

	public static function nestedRepositoryProvider(): array {
		return [
			'remove' => [ 'remove feature-x -y' ],
			'merge'  => [ 'merge feature-x -y' ],
			'sync'   => [ 'sync --clean -y' ],
		];
	}

	#[DataProvider( 'nestedRepositoryProvider' )]
	public function test_worktree_subcommands_do_not_read_the_worktrees_of_an_enclosing_repository( string $command ): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		// A site under git, with the plugin repository inside it.
		$this->git( dirname( $pluginDir ), 'init -q' );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->git( $pluginDir, 'worktree lock --reason ' . escapeshellarg( 'External disk' ) . ' ' . escapeshellarg( $worktreeDir ) );
		// The plugin is off its mount: git, in the empty directory left, finds the site repository instead.
		rename( $pluginDir, $pluginDir . '.offline' );
		rename( $worktreeDir, $worktreeDir . '.offline' );
		mkdir( $pluginDir );

		try {
			$output = $this->slicExec( "worktree {$command}; echo \"exit=\$?\"", $this->dockerMockLogEnv() );
			$list   = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
		} finally {
			rmdir( $pluginDir );
			rename( $pluginDir . '.offline', $pluginDir );
			rename( $worktreeDir . '.offline', $worktreeDir );
			$this->git( $pluginDir, 'worktree unlock ' . escapeshellarg( $worktreeDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'The worktrees of an enclosing repository should not count as the target repository ones.' );
		$this->assertDockerCalled( '# down #', 'The stack should not be brought down when git cannot read the target repository.', false );
		$this->assertStringContainsString( 'Branch: feature-x', $list, 'The stack should stay registered.' );
	}

	public static function repointedTargetProvider(): array {
		$repointed = 'is no longer the repository';
		$unknown   = 'Cannot confirm which repository owns';

		return [
			'remove, directory present'                                   => [ 'remove feature-x -y', true, false, $repointed ],
			'merge, directory present'                                    => [ 'merge feature-x -y', true, false, $repointed ],
			'sync, directory offline'                                     => [ 'sync --clean -y', false, false, $repointed ],
			'remove, directory present, registered without its repository' => [ 'remove feature-x -y', true, true, $repointed ],
			'remove, directory offline, registered without its repository' => [ 'remove feature-x -y', false, true, $unknown ],
			'sync, directory offline, registered without its repository'   => [ 'sync --clean -y', false, true, $unknown ],
		];
	}

	#[DataProvider( 'repointedTargetProvider' )]
	public function test_worktree_subcommands_refuse_a_target_repointed_to_another_repository( string $command, bool $present, bool $legacy, string $expected ): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		// The plugin directory is a symlink to the repository the worktree is created from.
		$repoA = $this->createTempDir() . '/test-plugin';
		rename( $pluginDir, $repoA );
		symlink( $repoA, $pluginDir );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->git( $repoA, 'worktree lock --reason ' . escapeshellarg( 'External disk' ) . ' ' . escapeshellarg( $worktreeDir ) );
		if ( $legacy ) {
			// A registration made before slic recorded the repository that owns the worktree.
			$registryFile = self::slicRoot() . '/.env.slic.stacks';
			$registry     = json_decode( (string) file_get_contents( $registryFile ), true );
			foreach ( $registry as $id => $state ) {
				unset( $registry[ $id ]['worktree_git_dir'] );
			}
			file_put_contents( $registryFile, json_encode( $registry ) );
		}
		if ( ! $present ) {
			rename( $worktreeDir, $worktreeDir . '.offline' );
		}
		// The symlink now points to another repository, one without a record of the worktree or its lock.
		$repoB = $this->createTempDir() . '/test-plugin';
		mkdir( $repoB );
		file_put_contents( $repoB . '/plugin.php', '<?php' );
		$this->initGitRepository( $repoB );
		unlink( $pluginDir );
		symlink( $repoB, $pluginDir );

		try {
			$output = $this->slicExec( "worktree {$command}; echo \"exit=\$?\"", $this->dockerMockLogEnv() );
			$list   = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
			$locks  = $this->git( $repoA, 'worktree list --porcelain' );
		} finally {
			unlink( $pluginDir );
			symlink( $repoA, $pluginDir );
			if ( ! $present ) {
				rename( $worktreeDir . '.offline', $worktreeDir );
			}
			$this->git( $repoA, 'worktree unlock ' . escapeshellarg( $worktreeDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'A target repointed to another repository should make the command fail.' );
		$this->assertStringContainsString( $expected, $output, 'The failure should say why the worktree repository cannot be trusted.' );
		$this->assertDockerCalled( '# down #', 'The stack should not be brought down while its repository is elsewhere.', false );
		$this->assertStringContainsString( 'Branch: feature-x', $list, 'The stack should stay registered.' );
		$this->assertStringContainsString( 'locked External disk', $locks, 'The repository that owns the worktree should keep its lock.' );
	}

	public static function replacedRepositoryProvider(): array {
		return [
			'remove, directory present' => [ 'remove feature-x -y', true ],
			'merge, directory present'  => [ 'merge feature-x -y', true ],
			'sync, directory offline'   => [ 'sync --clean -y', false ],
		];
	}

	#[DataProvider( 'replacedRepositoryProvider' )]
	public function test_worktree_subcommands_refuse_a_target_replaced_by_a_clone_without_the_worktree_record( string $command, bool $present ): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$stackId     = realpath( dirname( $pluginDir ) ) . '@test-plugin-feature-x';
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->git( $pluginDir, 'worktree lock --reason ' . escapeshellarg( 'External disk' ) . ' ' . escapeshellarg( $worktreeDir ) );
		if ( ! $present ) {
			rename( $worktreeDir, $worktreeDir . '.offline' );
		}
		// A fresh clone at the original path: the same git common directory path, without the worktree record or its lock.
		rename( $pluginDir, $pluginDir . '.orig' );
		$this->git( dirname( $pluginDir ), 'clone -q ' . escapeshellarg( $pluginDir . '.orig' ) . ' ' . escapeshellarg( $pluginDir ) );

		try {
			$output = $this->slicExec( "worktree {$command}; echo \"exit=\$?\"", $this->dockerMockLogEnv() );
			$list   = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
			$locks  = $this->git( $pluginDir . '.orig', 'worktree list --porcelain' );
			$this->assertDockerCalled( '# down #', 'The stack should not be brought down while git has no record of its worktree.', false );
			// The advised command should work for a worktree whose directory is gone.
			$this->slicExec( 'stack stop ' . escapeshellarg( $stackId ), $this->dockerMockEnv() );
			$stopped = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
		} finally {
			shell_exec( 'rm -rf ' . escapeshellarg( $pluginDir ) );
			rename( $pluginDir . '.orig', $pluginDir );
			if ( ! $present ) {
				rename( $worktreeDir . '.offline', $worktreeDir );
			}
			$this->git( $pluginDir, 'worktree unlock ' . escapeshellarg( $worktreeDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'A target without a record of the worktree should make the command fail.' );
		$this->assertStringContainsString( 'git has no record of', $output, 'The failure should say git has no record of the worktree.' );
		$this->assertStringContainsString( 'slic stack stop ' . escapeshellarg( $stackId ), $output, 'The failure should say how to unregister a stack whose worktree is really gone.' );
		$this->assertStringContainsString( 'Branch: feature-x', $list, 'The stack should stay registered.' );
		$this->assertStringContainsString( 'locked External disk', $locks, 'The repository that owns the worktree should keep its lock.' );
		$this->assertStringContainsString( 'No slic worktree stacks registered.', $stopped, 'The advised command should unregister the stack.' );
	}

	public static function gitDirectoryPathProvider(): array {
		return [
			'relative'               => [ '.git', '/repo/plugin/.git' ],
			'absolute'               => [ '/repos/plugin/.git', '/repos/plugin/.git' ],
			'Windows, forward slash' => [ 'C:/Repos/plugin/.git', 'C:/Repos/plugin/.git' ],
			'Windows, backslash'     => [ 'C:\\Repos\\plugin\\.git', 'C:\\Repos\\plugin\\.git' ],
			'Windows, network share' => [ '\\\\server\\plugin\\.git', '\\\\server\\plugin\\.git' ],
		];
	}

	// Git prints Windows paths for the git directories there; a CLI test cannot produce them on Linux or macOS.
	#[DataProvider( 'gitDirectoryPathProvider' )]
	public function test_a_git_directory_path_is_resolved_against_the_repository_only_when_relative( string $gitDir, string $expected ): void {
		require_once self::slicRoot() . '/src/worktree-utils.php';

		$this->assertSame( $expected, \StellarWP\Slic\slic_worktree_resolve_path( '/repo/plugin', $gitDir ) );
	}

	public function test_worktree_add_refuses_a_target_without_its_own_repository(): void {
		$pluginDir = $this->setUpPluginsDir() . '/test-plugin';
		// A site under git that tracks the plugin, which has no repository of its own.
		$siteDir = dirname( $pluginDir );
		$this->initGitRepository( $siteDir );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		$output = $this->slicExec( 'worktree add feature -y; echo "exit=$?"', $this->dockerMockEnv() );

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'A target without its own repository should make add fail.' );
		$this->assertStringContainsString( 'is not the top of a git repository', $output, 'The failure should say the target is not a repository.' );
		$this->assertSame( '', $this->git( $siteDir, 'branch --list feature' ), 'Add should not create a branch in the enclosing repository.' );
		$this->assertDirectoryDoesNotExist( $pluginDir . '-feature', 'Add should not create a worktree of the enclosing repository.' );
		$this->assertStringContainsString( 'No slic worktree stacks registered.', $this->slicExec( 'worktree list', $this->dockerMockEnv() ), 'Add should not register a stack.' );
	}

	public function test_worktree_merge_keeps_a_worktree_a_post_merge_hook_locks(): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->commitFile( $worktreeDir, 'feature.txt', 'feature' );
		$hook = $pluginDir . '/.git/hooks/post-merge';
		file_put_contents( $hook, "#!/bin/sh\ngit worktree lock --reason 'Hook lock' " . escapeshellarg( $worktreeDir ) . "\n" );
		chmod( $hook, 0755 );

		try {
			$output = $this->slicExec( 'worktree merge feature-x -y; echo "exit=$?"', $this->dockerMockLogEnv() );
			$list   = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
			$locked = $this->git( $pluginDir, 'worktree list --porcelain' );
			$kept   = is_dir( $worktreeDir );
		} finally {
			unlink( $hook );
			$this->git( $pluginDir, 'worktree unlock ' . escapeshellarg( $worktreeDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'locked Hook lock', $locked, 'The post-merge hook should have locked the worktree.' );
		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'A worktree locked by the merge should make the command fail.' );
		$this->assertStringContainsString( 'Hook lock', $output, "The failure should show git's lock reason." );
		$this->assertStringContainsString( 'was merged', $output, 'The failure should say the branch was merged.' );
		$this->assertStringNotContainsString( 'Nothing was changed', $output, 'The merge changed the base branch.' );
		$this->assertDockerCalled( '# down #', 'The stack of a worktree locked by the merge should not be brought down.', false );
		$this->assertTrue( $kept, 'The worktree locked by the merge should be kept.' );
		$this->assertStringContainsString( 'Branch: feature-x', $list, 'The stack of a worktree locked by the merge should stay registered.' );
	}

	public static function lockedAtThePromptProvider(): array {
		return [
			'remove, directory present' => [ 'worktree remove feature-x', true ],
			'merge, directory present'  => [ 'worktree merge feature-x', true ],
			'merge, directory offline'  => [ 'worktree merge feature-x', false ],
			'sync, directory offline'   => [ 'worktree sync --clean', false ],
		];
	}

	#[DataProvider( 'lockedAtThePromptProvider' )]
	public function test_worktree_subcommands_refuse_a_worktree_locked_while_waiting_for_confirmation( string $command, bool $present ): void {
		if ( '' === trim( (string) shell_exec( 'command -v script' ) ) ) {
			$this->markTestSkipped( 'script is not installed.' );
		}

		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->commitFile( $worktreeDir, 'feature.txt', 'feature' );
		if ( ! $present ) {
			rename( $worktreeDir, $worktreeDir . '.offline' );
		}
		$lock = 'git -C ' . escapeshellarg( $pluginDir ) . ' worktree lock --reason ' . escapeshellarg( 'External disk' ) . ' ' . escapeshellarg( $worktreeDir ) . ' >/dev/null 2>&1';

		try {
			$output = $this->slicExecInTerminal( $command, "y\n", $this->dockerMockLogEnv(), $lock );
			$list   = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
			$locked = $this->git( $pluginDir, 'worktree list --porcelain' );
		} finally {
			if ( ! $present ) {
				rename( $worktreeDir . '.offline', $worktreeDir );
			}
			$this->git( $pluginDir, 'worktree unlock ' . escapeshellarg( $worktreeDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'locked External disk', $locked, 'The worktree should have been locked at the prompt.' );
		$this->assertStringContainsString( 'External disk', $output, "The failure should show git's lock reason." );
		$this->assertDockerCalled( '# down #', 'A worktree locked at the prompt should not be brought down.', false );
		$this->assertStringContainsString( 'Branch: feature-x', $list, 'A worktree locked at the prompt should stay registered.' );
	}

	public function test_worktree_merge_that_fails_before_merging_does_not_say_how_to_abort(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->commitFile( $pluginDir . '-feature-x', 'feature.txt', 'feature' );
		$this->commitFile( $pluginDir, 'base.txt', 'base' );
		// No git identity: the merge commit cannot be made, so git refuses the merge before it starts.
		$gitConfig = $this->createTempDir() . '/gitconfig';
		file_put_contents( $gitConfig, "[user]\n\tuseConfigOnly = true\n" );
		$noIdentity = [
			'GIT_CONFIG_GLOBAL'   => $gitConfig,
			'GIT_CONFIG_NOSYSTEM' => '1',
			'GIT_AUTHOR_NAME'     => '',
			'GIT_AUTHOR_EMAIL'    => '',
			'GIT_COMMITTER_NAME'  => '',
			'GIT_COMMITTER_EMAIL' => '',
			'EMAIL'               => '',
		];

		try {
			$output    = $this->slicExec( 'worktree merge feature-x -y; echo "exit=$?"', $noIdentity + $this->dockerMockEnv() );
			$mergeHead = $this->git( $pluginDir, 'rev-parse -q --verify MERGE_HEAD' );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'A merge git refuses should fail.' );
		$this->assertSame( '', $mergeHead, 'The fixture merge should fail before it starts.' );
		$this->assertStringNotContainsString( 'merge --abort', $output, 'There is no merge to abort.' );
	}

	public function test_worktree_add_fails_when_the_registered_worktree_directory_is_not_a_worktree(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		shell_exec( 'rm -rf ' . escapeshellarg( $pluginDir . '-feature-x' ) );
		mkdir( $pluginDir . '-feature-x' );

		try {
			$output = $this->slicExec( 'worktree add feature-x -y; echo "exit=$?"', $this->dockerMockEnv() );
		} finally {
			$this->slicExec( 'worktree sync --clean -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'Adding a registered worktree whose directory is not a worktree should fail.' );
		$this->assertStringContainsString( 'slic worktree sync --clean', $output, 'The failure should say how to clean up the stale stack.' );
	}

	public function test_worktree_sync_clean_fails_when_a_stack_fails_to_stop(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		shell_exec( 'rm -rf ' . escapeshellarg( $pluginDir . '-feature-x' ) );

		try {
			$output = $this->slicExec( 'worktree sync --clean -y; echo "exit=$?"', [ 'SLIC_DOCKER_MOCK_FAIL' => ' down ' ] + $this->dockerMockEnv() );
		} finally {
			$this->slicExec( 'worktree sync --clean -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( '1 failed', $output, 'Sync should report the stack it could not clean.' );
		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'Sync should fail when it could not clean a stack.' );
	}

	public static function sameDirectorySubcommandProvider(): array {
		return [
			'add'    => [ 'add' ],
			'remove' => [ 'remove' ],
			'merge'  => [ 'merge' ],
		];
	}

	#[DataProvider( 'sameDirectorySubcommandProvider' )]
	public function test_worktree_subcommands_refuse_a_branch_whose_directory_belongs_to_another_branch( string $subcommand ): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feat/c -y', $this->dockerMockEnv() );
		$this->commitFile( $pluginDir . '-feat-c', 'feature.txt', 'feature' );

		try {
			$output = $this->slicExec( "worktree {$subcommand} feat-c -y || echo {$subcommand}-failed", $this->dockerMockEnv() );
			$branch = $this->git( $pluginDir, 'branch --list feat/c' );
			$kept   = is_dir( $pluginDir . '-feat-c' );
		} finally {
			$this->slicExec( 'worktree remove feat/c -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( "{$subcommand}-failed", $output, "{$subcommand} should refuse a branch whose directory is another branch's worktree." );
		$this->assertTrue( $kept, "{$subcommand} should not touch the other branch's worktree." );
		$this->assertStringContainsString( 'feat/c', $branch, "{$subcommand} should not delete the other branch." );
	}

	public function test_worktree_add_fails_when_the_registered_worktree_directory_is_gone(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		shell_exec( 'rm -rf ' . escapeshellarg( $pluginDir . '-feature-x' ) );

		try {
			$output = $this->slicExec( 'worktree add feature-x -y || echo add-failed', $this->dockerMockEnv() );
		} finally {
			$this->slicExec( 'worktree sync --clean -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'add-failed', $output, 'Adding a registered worktree whose directory is gone should fail.' );
		$this->assertStringContainsString( 'slic worktree sync --clean', $output, 'The failure should say how to clean up the stale stack.' );
	}

	public function test_worktree_remove_of_an_unknown_branch_fails_when_another_worktree_directory_is_gone(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		shell_exec( 'rm -rf ' . escapeshellarg( $pluginDir . '-feature-x' ) );

		try {
			$output = $this->slicExec( 'worktree remove no-such-branch -y || echo remove-failed', $this->dockerMockEnv() );
		} finally {
			$this->slicExec( 'worktree sync --clean -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'Error: Worktree not found.', $output, 'A branch with no worktree should not be found.' );
		$this->assertStringContainsString( 'remove-failed', $output, 'Removing a branch with no worktree should fail.' );
	}

	public function test_an_auto_registered_worktree_merges_into_the_branch_it_was_registered_from(): void {
		if ( '' === trim( (string) shell_exec( 'command -v script' ) ) ) {
			$this->markTestSkipped( 'script is not installed.' );
		}

		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$baseBranch  = $this->git( $pluginDir, 'symbolic-ref --short HEAD' );
		$this->git( $pluginDir, 'worktree add -q ' . escapeshellarg( $worktreeDir ) . ' -b feature-x' );
		chdir( $worktreeDir );
		$registered = $this->slicExecInTerminal( 'stack info', "y\n" );
		chdir( $pluginDir );
		$this->commitFile( $worktreeDir, 'feature.txt', 'feature' );
		$this->git( $pluginDir, 'checkout -q -b other' );

		chdir( dirname( $pluginDir ) );
		$output = $this->slicExec( 'worktree merge feature-x -y', $this->dockerMockEnv() );

		$this->assertStringContainsString( 'Registered successfully!', $registered, 'The worktree should be auto-registered.' );
		$this->assertStringContainsString( "into '{$baseBranch}'", $output, 'Merge should target the branch the worktree was registered from.' );
		$this->assertSame( 'feature', $this->git( $pluginDir, 'show ' . escapeshellarg( $baseBranch . ':feature.txt' ) ), 'The registered base branch should get the worktree commit.' );
	}

	public function test_a_worktree_of_a_target_subdirectory_uses_that_subdirectory(): void {
		$pluginDir = $this->setUpPluginsDir() . '/test-plugin';
		mkdir( $pluginDir . '/common' );
		file_put_contents( $pluginDir . '/common/README.md', 'common' );
		$this->initGitRepository( $pluginDir );
		$this->slicExec( 'use test-plugin/common', $this->dockerMockEnv() );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$worktreeDir = $pluginDir . '-feature-x';
		file_put_contents( $worktreeDir . '/common/codeception.slic.yml', '' );

		chdir( $worktreeDir );
		try {
			$using = $this->slicExec( 'using', $this->dockerMockEnv() );
			$run   = $this->slicExec( 'run wpunit', $this->dockerMockEnv() );
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'Using test-plugin/common', $using, 'A worktree stack should use the subdirectory its base stack uses.' );
		$this->assertStringNotContainsString( 'No Codeception configuration file found', $run, 'A worktree stack should run the configuration in the subdirectory of the worktree.' );
	}

	public function test_here_in_an_unregistered_worktree_without_a_terminal_does_not_create_a_stack(): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->git( $pluginDir, 'worktree add -q ' . escapeshellarg( $worktreeDir ) . ' -b feature-x' );
		$worktreeDir = realpath( $worktreeDir );
		chdir( $worktreeDir );
		$this->createdStackIds[] = $worktreeDir;

		$output = $this->slicExec( 'here; echo "exit=$?"', $this->dockerMockEnv() );
		$list   = $this->slicExec( 'stack list', $this->dockerMockEnv() );

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'Here in an unregistered worktree should fail without a terminal to ask in.' );
		$this->assertStringContainsString( 'slic worktree add', $output, 'The failure should say how to register the worktree.' );
		$this->assertStringNotContainsString( $worktreeDir, $list, 'The worktree should not be registered as a stack of its own.' );
	}

	public function test_here_in_a_detached_worktree_says_to_check_out_a_branch_first(): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->git( $pluginDir, 'worktree add -q --detach ' . escapeshellarg( $worktreeDir ) );
		$worktreeDir = realpath( $worktreeDir );
		chdir( $worktreeDir );
		$this->createdStackIds[] = $worktreeDir;

		try {
			$output = $this->slicExec( 'here; echo "exit=$?"', $this->dockerMockEnv() );
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->git( $pluginDir, 'worktree remove --force ' . escapeshellarg( $worktreeDir ) );
		}

		$this->assertStringContainsString( 'check out a named branch', $output, 'A detached worktree needs a branch before it can be registered.' );
		$this->assertStringNotContainsString( 'worktree add HEAD', $output, 'HEAD is not a branch slic can register a worktree with.' );
	}

	public function test_here_in_an_unregistered_worktree_does_not_create_a_stack_when_registration_is_declined(): void {
		if ( '' === trim( (string) shell_exec( 'command -v script' ) ) ) {
			$this->markTestSkipped( 'script is not installed.' );
		}

		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->git( $pluginDir, 'worktree add -q ' . escapeshellarg( $worktreeDir ) . ' -b feature-x' );
		$worktreeDir = realpath( $worktreeDir );
		chdir( $worktreeDir );
		$this->createdStackIds[] = $worktreeDir;

		$output = $this->slicExecInTerminal( 'here', "n\n" );
		$list   = $this->slicExec( 'stack list', $this->dockerMockEnv() );

		$this->assertStringContainsString( 'slic worktree add', $output, 'Declining should say how to register the worktree.' );
		$this->assertStringNotContainsString( $worktreeDir, $list, 'The worktree should not be registered as a stack of its own.' );
	}

	public function test_stopping_a_worktree_stack_from_its_base_stack_loads_the_worktree_settings(): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$worktreeDir = $pluginDir . '-feature-x';
		file_put_contents( $pluginDir . '/.env.slic.local', "SLIC_PHP_VERSION=8.1\n" );
		file_put_contents( $worktreeDir . '/.env.slic.local', "SLIC_PHP_VERSION=8.3\n" );
		$pluginsDir = realpath( dirname( $pluginDir ) );

		try {
			$this->slicExec(
				'stack stop ' . escapeshellarg( $pluginsDir . '@test-plugin-feature-x' ) . ' -y',
				$this->dockerMockLogEnv( [ 'SLIC_PHP_VERSION' ] )
			);
		} finally {
			unlink( $worktreeDir . '/.env.slic.local' );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertDockerCalled( '# down .*\[SLIC_PHP_VERSION=8\.3\]$#', 'Stopping a worktree stack should use the PHP version set in the worktree.' );
	}

	public function test_init_in_a_worktree_writes_the_test_configuration_into_the_worktree(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$worktreeDir = dirname( $pluginDir ) . '/test-plugin-feature-x';

		chdir( $worktreeDir );
		try {
			$output  = $this->slicExec( 'init', $this->dockerMockEnv() );
			$written = [ is_file( $worktreeDir . '/codeception.slic.yml' ), is_file( $worktreeDir . '/.env.testing.slic' ) ];
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'Finished initializing test-plugin', $output, 'Initializing a worktree target should finish.' );
		$this->assertSame( [ true, true ], $written, 'Initializing a worktree target should write the slic test configuration where `slic run` reads it.' );
		$this->assertFileDoesNotExist( $pluginDir . '/codeception.slic.yml', 'Initializing a worktree target should not write into the base checkout.' );
	}

	public function test_init_in_a_worktree_refuses_a_branch_other_than_the_worktree_branch(): void {
		$pluginDir = $this->setUpGitPluginStack();
		$baseBranch = $this->git( $pluginDir, 'branch --show-current' );
		$this->git( $pluginDir, 'branch other-branch' );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$worktreeDir = dirname( $pluginDir ) . '/test-plugin-feature-x';

		chdir( $worktreeDir );
		try {
			$output   = $this->slicExec( 'init test-plugin other-branch', $this->dockerMockEnv() );
			$branches = [ $this->git( $pluginDir, 'branch --show-current' ), $this->git( $worktreeDir, 'branch --show-current' ) ];
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'feature-x', $output, 'Refusing the branch should name the worktree branch.' );
		$this->assertStringNotContainsString( 'Finished initializing', $output, 'Initializing a worktree with another branch should stop.' );
		$this->assertSame( [ $baseBranch, 'feature-x' ], $branches, 'Initializing a worktree with another branch should switch no checkout.' );
		$this->assertFileDoesNotExist( $worktreeDir . '/codeception.slic.yml', 'Initializing a worktree with another branch should write nothing.' );
	}

	public function test_worktree_merge_refuses_a_worktree_with_uncommitted_changes(): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->commitFile( $worktreeDir, 'feature.txt', 'feature' );
		file_put_contents( $worktreeDir . '/wip.txt', 'unsaved work' );

		try {
			$output = $this->slicExec( 'worktree merge feature-x -y; echo "exit=$?"', $this->dockerMockEnv() );
			$wip    = @file_get_contents( $worktreeDir . '/wip.txt' );
			$branch = $this->git( $pluginDir, 'branch --list feature-x' );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'Merging a worktree with uncommitted changes should fail.' );
		$this->assertStringContainsString( 'Worktree has uncommitted changes', $output, 'The failure should say why.' );
		$this->assertSame( 'unsaved work', $wip, 'The uncommitted file should be kept.' );
		$this->assertStringContainsString( 'feature-x', $branch, 'The branch should not be deleted.' );
	}

	public function test_worktree_remove_keeps_a_worktree_with_uncommitted_changes_when_discarding_is_declined(): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		file_put_contents( $worktreeDir . '/wip.txt', 'unsaved work' );

		try {
			$output = $this->slicExec( 'worktree remove feature-x', $this->dockerMockLogEnv(), "n\n" );
			$wip    = @file_get_contents( $worktreeDir . '/wip.txt' );
			$list   = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'These changes will be LOST', $output, 'Remove should warn before discarding uncommitted changes.' );
		$this->assertSame( 'unsaved work', $wip, 'Declining should keep the uncommitted file.' );
		$this->assertStringContainsString( 'Branch: feature-x', $list, 'Declining should keep the worktree stack registered.' );
		$this->assertDockerCalled( '# down #', 'Declining should not bring the stack down.', false );
	}

	public function test_worktree_merge_keeps_a_worktree_changed_after_it_was_checked(): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->commitFile( $worktreeDir, 'feature.txt', 'feature' );
		// A change saved in the worktree after merge checked it was clean, while it merges and stops the stack.
		$hook = $pluginDir . '/.git/hooks/post-merge';
		file_put_contents( $hook, "#!/bin/sh\necho 'unsaved work' > " . escapeshellarg( $worktreeDir . '/wip.txt' ) . "\n" );
		chmod( $hook, 0755 );

		try {
			$output = $this->slicExec( 'worktree merge feature-x -y; echo "exit=$?"', $this->dockerMockEnv() );
			$wip    = @file_get_contents( $worktreeDir . '/wip.txt' );
		} finally {
			unlink( $hook );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'Merge should fail when it cannot remove the worktree.' );
		$this->assertStringContainsString( 'wip.txt', $output, 'The failure should name the uncommitted change.' );
		$this->assertSame( "unsaved work\n", $wip, 'A change saved after the check should be kept.' );
	}

	public function test_worktree_merge_removes_a_clean_worktree_with_a_submodule(): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->addSubmodule( $pluginDir );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->git( $worktreeDir, '-c protocol.file.allow=always submodule update -q --init' );
		$this->commitFile( $worktreeDir, 'feature.txt', 'feature' );
		$this->assertFileExists( $worktreeDir . '/common/README.md', 'The fixture submodule should be initialized.' );

		$output = $this->slicExec( 'worktree merge feature-x -y; echo "exit=$?"', $this->dockerMockEnv() );

		$this->assertStringContainsString( 'Worktree merged and removed successfully!', $output, 'A clean worktree with a submodule should be merged and removed.' );
		$this->assertDirectoryDoesNotExist( $worktreeDir, 'The worktree directory should be removed.' );
	}

	public function test_worktree_merge_keeps_a_change_in_a_submodule_git_status_is_set_to_ignore(): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->addSubmodule( $pluginDir );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->git( $worktreeDir, '-c protocol.file.allow=always submodule update -q --init' );
		$this->commitFile( $worktreeDir, 'feature.txt', 'feature' );
		// A common setup: plain `git status` then reports no changes inside the submodule.
		$this->git( $pluginDir, 'config submodule.common.ignore dirty' );
		file_put_contents( $worktreeDir . '/common/README.md', 'unsaved work' );

		try {
			$output = $this->slicExec( 'worktree merge feature-x -y; echo "exit=$?"', $this->dockerMockEnv() );
			$wip    = @file_get_contents( $worktreeDir . '/common/README.md' );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'Merging a worktree with a change in a submodule should fail.' );
		$this->assertStringContainsString( 'Worktree has uncommitted changes', $output, 'The failure should say why.' );
		$this->assertSame( 'unsaved work', $wip, 'The change in the submodule should be kept.' );
	}

	public function test_worktree_remove_warns_about_a_change_in_a_submodule_git_status_is_set_to_ignore(): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->addSubmodule( $pluginDir );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->git( $worktreeDir, '-c protocol.file.allow=always submodule update -q --init' );
		$this->git( $pluginDir, 'config submodule.common.ignore dirty' );
		file_put_contents( $worktreeDir . '/common/README.md', 'unsaved work' );

		try {
			$output = $this->slicExec( 'worktree remove feature-x', $this->dockerMockLogEnv(), "n\n" );
			$wip    = @file_get_contents( $worktreeDir . '/common/README.md' );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'These changes will be LOST', $output, 'Remove should warn before discarding a change in a submodule.' );
		$this->assertSame( 'unsaved work', $wip, 'Declining should keep the change in the submodule.' );
		$this->assertDockerCalled( '# down #', 'Declining should not bring the stack down.', false );
	}

	public function test_worktree_remove_keeps_a_worktree_whose_changes_git_cannot_check(): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		file_put_contents( $worktreeDir . '/wip.txt', 'unsaved work' );
		// A corrupt index: `git status` fails, while git still lists the worktree.
		$index = $pluginDir . '/.git/worktrees/test-plugin-feature-x/index';
		rename( $index, $index . '.bak' );
		file_put_contents( $index, 'corrupt' );

		try {
			$output = $this->slicExec( 'worktree remove feature-x -y; echo "exit=$?"', $this->dockerMockLogEnv() );
			$wip    = @file_get_contents( $worktreeDir . '/wip.txt' );
		} finally {
			if ( is_file( $index . '.bak' ) ) {
				rename( $index . '.bak', $index );
			}
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'Remove should fail when git cannot check the worktree for changes.' );
		$this->assertSame( 'unsaved work', $wip, 'The worktree should be kept.' );
		$this->assertDockerCalled( '# down #', 'The stack should not be brought down.', false );
	}

	public function test_worktree_remove_keeps_a_worktree_changed_after_it_was_checked(): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		// A Docker mock that saves a change in the worktree while remove brings its stack down, after the check.
		$docker = $this->createTempDir() . '/docker';
		file_put_contents( $docker, "#!/bin/sh\ncase \" \$* \" in *' down '*) echo 'unsaved work' > " . escapeshellarg( $worktreeDir . '/wip.txt' ) . ";; esac\nexit 0\n" );
		chmod( $docker, 0755 );

		try {
			$output = $this->slicExec(
				'worktree remove feature-x; echo "exit=$?"',
				[ 'SLIC_DOCKER_BIN' => $docker, 'SLIC_DOCKER_COMPOSE_BIN' => $docker ] + $this->dockerMockEnv(),
				"y\n"
			);
			$wip = @file_get_contents( $worktreeDir . '/wip.txt' );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'Remove should fail when the worktree changed after it was checked.' );
		$this->assertStringContainsString( 'wip.txt', $output, 'The failure should name the uncommitted change.' );
		$this->assertSame( "unsaved work\n", $wip, 'A change saved after the check should be kept.' );
	}

	public static function submoduleAnswerProvider(): array {
		return [
			'declined' => [ "y\nn\n", true ],
			'approved' => [ "y\ny\n", false ],
		];
	}

	#[DataProvider( 'submoduleAnswerProvider' )]
	public function test_worktree_remove_asks_before_forcing_a_clean_worktree_with_a_submodule( string $answers, bool $kept ): void {
		if ( '' === trim( (string) shell_exec( 'command -v script' ) ) ) {
			$this->markTestSkipped( 'script is not installed.' );
		}

		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->addSubmodule( $pluginDir );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->git( $worktreeDir, '-c protocol.file.allow=always submodule update -q --init' );

		try {
			$output = $this->slicExecInTerminal( 'worktree remove feature-x', $answers );
			$exists = is_dir( $worktreeDir );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'submodules', $output, 'Remove should ask before forcing the removal of a worktree with submodules.' );
		$this->assertSame( $kept, $exists, 'The answer should decide whether the worktree is removed.' );
	}

	public static function gitDirLayoutProvider(): array {
		return [
			'.git directory' => [ false ],
			'.git file'      => [ true ],
		];
	}

	#[DataProvider( 'gitDirLayoutProvider' )]
	public function test_worktree_sync_reports_an_unregistered_worktree_with_its_branch_and_lock( bool $gitFile ): void {
		$pluginDir = $this->setUpPluginsDir() . '/test-plugin';
		if ( $gitFile ) {
			// The repository keeps its git directory elsewhere, as a submodule does: `.git` is a file.
			$this->git( $pluginDir, 'init -q --separate-git-dir ' . escapeshellarg( $this->createTempDir() . '/plugin.git' ) );
		}
		$this->initGitRepository( $pluginDir );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		$worktreeDir = $pluginDir . '-wip';
		$this->git( $pluginDir, 'worktree add -q ' . escapeshellarg( $worktreeDir ) . ' -b feat' );
		$this->git( $pluginDir, 'worktree lock ' . escapeshellarg( $worktreeDir ) );

		$output = $this->slicExec( 'worktree sync', $this->dockerMockEnv() );

		$this->assertSame( $gitFile, is_file( $pluginDir . '/.git' ), 'The fixture should have the intended .git layout.' );
		$this->assertStringContainsString( 'Unregistered git worktrees: 1', $output, 'Sync should find the unregistered worktree.' );
		$this->assertMatchesRegularExpression( '/^\s+Branch: feat$/m', $output, 'Sync should show the branch name.' );
		$this->assertStringContainsString( 'Locked: (no reason given)', $output, 'Sync should show a lock without a reason.' );
	}

	public static function autoRegisteredSubcommandProvider(): array {
		return [
			'remove' => [ 'remove', 'Worktree removed successfully.' ],
			'merge'  => [ 'merge', 'Worktree merged and removed successfully!' ],
		];
	}

	#[DataProvider( 'autoRegisteredSubcommandProvider' )]
	public function test_worktree_subcommands_find_an_auto_registered_worktree_whose_directory_is_not_named_after_its_branch( string $subcommand, string $expected ): void {
		if ( '' === trim( (string) shell_exec( 'command -v script' ) ) ) {
			$this->markTestSkipped( 'script is not installed.' );
		}

		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-wip';
		$this->git( $pluginDir, 'worktree add -q ' . escapeshellarg( $worktreeDir ) . ' -b fix/x' );
		chdir( $worktreeDir );
		$registered = $this->slicExecInTerminal( 'stack info', "y\n" );
		chdir( dirname( $pluginDir ) );
		$this->commitFile( $worktreeDir, 'feature.txt', 'feature' );

		$output = $this->slicExec( "worktree {$subcommand} fix/x -y", $this->dockerMockEnv() );
		$list   = $this->slicExec( 'worktree list', $this->dockerMockEnv() );

		$this->assertStringContainsString( 'Registered successfully!', $registered, 'The worktree should be auto-registered.' );
		$this->assertStringContainsString( $expected, $output, "{$subcommand} should find the worktree by its registered branch." );
		$this->assertDirectoryDoesNotExist( $worktreeDir, "{$subcommand} should remove the worktree directory." );
		$this->assertStringContainsString( 'No slic worktree stacks registered.', $list, "{$subcommand} should unregister the worktree stack." );
	}

	private function setUpGitPluginStack(): string {
		$pluginDir = $this->setUpPluginsDir() . '/test-plugin';
		$this->initGitRepository( $pluginDir );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		return $pluginDir;
	}

	/**
	 * Sets up a site stack whose `test-theme` target is a git repository, selects it, and changes to its plugins directory.
	 *
	 * @return string The absolute path to the theme repository.
	 */
	private function setUpGitThemeStack(): string {
		$site = $this->createTempDir();
		mkdir( $site . '/wp-content/plugins', 0777, true );
		mkdir( $site . '/wp-content/themes/test-theme', 0777, true );
		touch( $site . '/wp-config.php' );
		file_put_contents( $site . '/wp-content/themes/test-theme/style.css', "/*\nTheme Name: Test Theme\n*/" );
		$this->initGitRepository( $site . '/wp-content/themes/test-theme' );

		chdir( $site );
		$this->slicExec( 'here' );
		// The stack id is the site, or its plugins directory before slic 3.0; the plugins directory resolves to either.
		$this->createdStackIds[] = realpath( $site );
		$this->createdStackIds[] = realpath( $site . '/wp-content/plugins' );
		chdir( $site . '/wp-content/plugins' );
		$this->slicExec( 'use test-theme', $this->dockerMockEnv() );

		return $site . '/wp-content/themes/test-theme';
	}

	/**
	 * Runs a git command in a repository, with the fixture identity, and returns its trimmed output.
	 *
	 * @param string $dir  The absolute path to the repository.
	 * @param string $args The git arguments, escaped if required.
	 *
	 * @return string The trimmed output.
	 */
	private function git( string $dir, string $args ): string {
		return trim( (string) shell_exec( 'git -C ' . escapeshellarg( $dir ) . ' -c user.name=slic -c user.email=slic@example.com -c commit.gpgsign=false ' . $args . ' 2>/dev/null' ) );
	}

	/**
	 * Writes a file in a repository and commits it.
	 *
	 * @param string $dir     The absolute path to the repository or worktree.
	 * @param string $file    The file path relative to the repository.
	 * @param string $content The file content.
	 */
	private function commitFile( string $dir, string $file, string $content ): void {
		file_put_contents( $dir . '/' . $file, $content );
		$this->git( $dir, 'add ' . escapeshellarg( $file ) );
		$this->git( $dir, 'commit -q -m ' . escapeshellarg( $file ) );
	}

	/**
	 * Runs a slic command in a pseudo-terminal, where slic asks its interactive questions, and returns the output.
	 *
	 * @param string $command      The command to execute, escaped if required.
	 * @param string $input        The answers to type at the prompts.
	 * @param array  $env          Environment variables to set, on top of the Docker mock ones.
	 * @param string $beforeAnswer A shell command to run once slic asks, before the answers are typed.
	 *
	 * @return string The command output.
	 */
	private function slicExecInTerminal( string $command, string $input, array $env = [], string $beforeAnswer = ':' ): string {
		$slic = 'php ' . escapeshellarg( self::slicRoot() . '/slic.php' ) . ' ' . $command;
		// util-linux script (Linux) takes the command with -c; BSD script (macOS) takes it as trailing arguments.
		$inTerminal = str_contains( (string) shell_exec( 'script --version 2>&1' ), 'util-linux' )
			? 'script -qec ' . escapeshellarg( $slic ) . ' /dev/null'
			: 'script -q /dev/null ' . $slic;

		$envString = '';
		foreach ( [ 'NO_COLOR' => '1' ] + $env + $this->dockerMockEnv() as $key => $value ) {
			$envString .= $key . '=' . escapeshellarg( $value ) . ' ';
		}

		$outputFile = $this->createTempDir() . '/terminal-output';
		$process    = proc_open( $envString . $inTerminal . ' > ' . escapeshellarg( $outputFile ) . ' 2>&1', [ 0 => [ 'pipe', 'r' ] ], $pipes );
		$output     = static fn(): string => (string) @file_get_contents( $outputFile );
		// Polls for at most 10 seconds, and stops as soon as slic exits.
		$waitUntil = static function ( callable $done ) use ( $process ): void {
			for ( $i = 0; $i < 100 && proc_get_status( $process )['running'] && ! $done(); $i++ ) {
				usleep( 100000 );
			}
		};

		// Type the answers once slic asks: script drops what arrives before the terminal is set up.
		$waitUntil( static fn(): bool => str_contains( $output(), '[y/N]' ) );
		if ( proc_get_status( $process )['running'] ) {
			shell_exec( $beforeAnswer );
			fwrite( $pipes[0], $input );
			// Closing the input makes script send end-of-input, which can reach slic before the answer: wait for the answer to be echoed after the last prompt.
			$waitUntil( static function () use ( $output ): bool {
				$text = $output();

				return str_contains( substr( $text, (int) strrpos( $text, '[y/N]' ) ), "\n" );
			} );
		}
		fclose( $pipes[0] );
		proc_close( $process );

		return $output();
	}

	/**
	 * Adds a submodule, a new repository with one commit, to a repository at `common` and commits it.
	 *
	 * @param string $dir The absolute path to the repository.
	 */
	private function addSubmodule( string $dir ): void {
		$library = $this->createTempDir();
		file_put_contents( $library . '/README.md', 'common' );
		$this->initGitRepository( $library );
		// Git refuses local-path submodules unless the file protocol is allowed.
		$this->git( $dir, '-c protocol.file.allow=always submodule add -q ' . escapeshellarg( $library ) . ' common' );
		$this->git( $dir, 'commit -q -m common' );
	}

	/**
	 * Makes a directory a git repository with one commit of its contents.
	 *
	 * @param string $dir The absolute path to the directory.
	 */
	private function initGitRepository( string $dir ): void {
		// Fixture commits must not depend on the host git identity or commit signing settings.
		$git = 'git -C ' . escapeshellarg( $dir ) . ' -c user.name=slic -c user.email=slic@example.com -c commit.gpgsign=false';
		shell_exec( "{$git} init -q && {$git} add -A && {$git} commit -q -m init" );
	}
}

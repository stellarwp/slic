<?php

namespace StellarWP\Slic\Test\Cli;

class WorktreeLifecycleTest extends BaseTestCase {

	public function test_here_fails_when_it_cannot_clear_the_target_in_the_registry(): void {
		$this->setUpGitPluginStack();
		$root = self::slicRoot();
		// A read-only slic directory keeps the registry from being rewritten; the stack's settings file can still be.
		chmod( $root, 0555 );

		try {
			$output = $this->slicExec( 'here; echo "exit=$?"', $this->dockerMockEnv() );
		} finally {
			chmod( $root, 0755 );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'here should fail when the registry keeps the old target.' );
		$this->assertStringNotContainsString( 'Stack configuration updated', $output, 'here should not report an update it did not make.' );
	}

	public function test_here_reset_stops_the_stack_it_runs_in_not_the_one_its_target_names(): void {
		$otherDir = $this->setUpPluginsDir( 'other-plugin' );
		$this->slicExec( 'use other-plugin', $this->dockerMockEnv() );
		$otherStack = realpath( $otherDir );
		$stackDir   = $this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );
		file_put_contents( $stackDir . '/test-plugin/.env.slic.local', "SLIC_STACK={$otherStack}\n" );

		$output = $this->slicExec( 'here reset', $this->dockerMockEnv() );
		// `stack list` would name a stack the target selects even once it is gone: read the registry.
		$stacks = array_keys( (array) json_decode( (string) file_get_contents( self::slicRoot() . '/.env.slic.stacks' ), true ) );

		$this->assertContains( $otherStack, $stacks, 'here reset should not stop the stack the target names.' . PHP_EOL . $output );
		$this->assertNotContains( realpath( $stackDir ), $stacks, 'here reset should stop the stack it runs in.' . PHP_EOL . $output );
	}

	public function test_here_quotes_the_branch_in_the_worktree_add_it_suggests(): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$branch      = 'a;b$c';
		$this->git( $pluginDir, 'worktree add -q ' . escapeshellarg( $worktreeDir ) . ' -b ' . escapeshellarg( $branch ) );
		chdir( $worktreeDir );

		try {
			$output = $this->slicExec( 'here', $this->dockerMockEnv() );
		} finally {
			chdir( dirname( $pluginDir ) );
			$this->git( $pluginDir, 'worktree remove --force ' . escapeshellarg( $worktreeDir ) );
		}

		$this->assertStringContainsString( 'slic worktree add ' . escapeshellarg( $branch ) . "\n", $output, 'here should quote the branch in the command it suggests.' );
	}

	public function test_worktree_merge_refuses_a_worktree_whose_status_git_cannot_read(): void {
		$pluginDir   = $this->setUpGitPluginStack();
		$baseBranch  = $this->git( $pluginDir, 'symbolic-ref --short HEAD' );
		$worktreeDir = $pluginDir . '-feature-x';
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->commitFile( $worktreeDir, 'feature.txt', 'feature' );
		$index = $pluginDir . '/.git/worktrees/test-plugin-feature-x/index';
		// A corrupt index makes `git status` fail.
		file_put_contents( $index, 'corrupt' );

		try {
			$output = $this->slicExec( 'worktree merge feature-x -y; echo "exit=$?"', $this->dockerMockLogEnv() );
			$merged = $this->git( $pluginDir, 'show ' . escapeshellarg( $baseBranch . ':feature.txt' ) );
			$list   = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
		} finally {
			unlink( $index );
			$this->git( $worktreeDir, 'reset -q' );
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'Merging a worktree git cannot check should fail.' );
		$this->assertSame( '', $merged, 'The branch should not be merged.' );
		$this->assertDockerCalled( '# down #', 'The worktree stack should not be brought down.', false );
		$this->assertStringContainsString( 'Branch: feature-x', $list, 'The worktree stack should stay registered.' );
	}

	public function test_worktree_merge_refuses_a_deleted_base_branch_a_tag_now_names(): void {
		$pluginDir  = $this->setUpGitPluginStack();
		$baseBranch = $this->git( $pluginDir, 'symbolic-ref --short HEAD' );
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		$this->commitFile( $pluginDir . '-feature-x', 'feature.txt', 'feature' );
		$this->git( $pluginDir, 'checkout -q -b other' );
		$this->git( $pluginDir, 'branch -D ' . escapeshellarg( $baseBranch ) );
		$this->git( $pluginDir, 'tag ' . escapeshellarg( $baseBranch ) );

		try {
			$output  = $this->slicExec( 'worktree merge feature-x -y; echo "exit=$?"', $this->dockerMockLogEnv() );
			$head    = $this->git( $pluginDir, 'symbolic-ref HEAD' );
			$feature = $this->git( $pluginDir, 'rev-parse --verify -q refs/heads/feature-x' );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertMatchesRegularExpression( '/exit=[1-9]/', $output, 'Merging into a base branch that no longer exists should fail.' );
		$this->assertSame( 'refs/heads/other', $head, 'The repository should stay on its branch.' );
		$this->assertNotSame( '', $feature, 'The worktree branch should be kept.' );
		$this->assertDockerCalled( '# down #', 'The worktree stack should not be brought down.', false );
	}

	public function test_worktree_sync_keeps_a_worktree_restored_while_waiting_for_confirmation(): void {
		$this->requireScript();
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->slicExec( 'worktree add feature-x -y', $this->dockerMockEnv() );
		rename( $worktreeDir, $worktreeDir . '.offline' );
		$restore = 'mv ' . escapeshellarg( $worktreeDir . '.offline' ) . ' ' . escapeshellarg( $worktreeDir );

		try {
			$output = $this->slicExecInTerminal( 'worktree sync --clean', "y\n", $this->dockerMockLogEnv(), $restore );
			$list   = $this->slicExec( 'worktree list', $this->dockerMockEnv() );
		} finally {
			if ( is_dir( $worktreeDir . '.offline' ) ) {
				rename( $worktreeDir . '.offline', $worktreeDir );
			}
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'Proceed with cleaning up 1 orphaned stack(s)?', $output, 'The worktree should have been missing when sync asked.' );
		$this->assertDockerCalled( '# down #', 'A worktree restored at the prompt should not be brought down.', false );
		$this->assertStringContainsString( 'Branch: feature-x', $list, 'A worktree restored at the prompt should stay registered.' );
	}

	public function test_worktree_add_keeps_a_worktree_registered_while_waiting_for_confirmation(): void {
		$this->requireScript();
		$pluginDir   = $this->setUpGitPluginStack();
		$worktreeDir = $pluginDir . '-feature-x';
		$this->git( $pluginDir, 'worktree add -q ' . escapeshellarg( $worktreeDir ) . ' -b feature-x' );
		$stateFile = self::slicRoot() . '/.env.slic.run.' . substr( md5( realpath( dirname( $pluginDir ) ) . '@test-plugin-feature-x' ), 0, 8 );
		// Another slic registers the worktree and starts its stack, which records its Docker endpoint, while this one asks.
		$env = '';
		foreach ( [ 'NO_COLOR' => '1', 'SLIC_INTERACTIVE' => '0' ] + $this->dockerMockEnv() as $key => $value ) {
			$env .= $key . '=' . escapeshellarg( $value ) . ' ';
		}
		$registerElsewhere = $env . 'php ' . escapeshellarg( self::slicRoot() . '/slic.php' ) . ' worktree add feature-x -y >/dev/null 2>&1 </dev/null'
			. ' && printf "\nSLIC_STARTED_MARKER=1" >> ' . escapeshellarg( $stateFile );

		try {
			$output = $this->slicExecInTerminal( 'worktree add feature-x', "y\n", [], $registerElsewhere );
			$state  = (string) @file_get_contents( $stateFile );
		} finally {
			$this->slicExec( 'worktree remove feature-x -y', $this->dockerMockEnv() );
		}

		$this->assertStringContainsString( 'SLIC_STARTED_MARKER=1', $state, 'The settings of the stack registered at the prompt should be kept.' );
		$this->assertStringContainsString( 'already', $output, 'The worktree should be reported as already registered.' );
		$this->assertStringNotContainsString( 'registered successfully', $output, 'The worktree should not be reported as registered by this command.' );
	}

	private function requireScript(): void {
		if ( '' === trim( (string) shell_exec( 'command -v script' ) ) ) {
			$this->markTestSkipped( 'script is not installed.' );
		}
	}

	// The helpers below are copied from WorktreeTest, where they are private.

	private function setUpGitPluginStack(): string {
		$pluginDir = $this->setUpPluginsDir() . '/test-plugin';
		$this->initGitRepository( $pluginDir );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		return $pluginDir;
	}

	private function git( string $dir, string $args ): string {
		return trim( (string) shell_exec( 'git -C ' . escapeshellarg( $dir ) . ' -c user.name=slic -c user.email=slic@example.com -c commit.gpgsign=false ' . $args . ' 2>/dev/null' ) );
	}

	private function commitFile( string $dir, string $file, string $content ): void {
		file_put_contents( $dir . '/' . $file, $content );
		$this->git( $dir, 'add ' . escapeshellarg( $file ) );
		$this->git( $dir, 'commit -q -m ' . escapeshellarg( $file ) );
	}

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
		$waitUntil  = static function ( callable $done ) use ( $process ): void {
			for ( $i = 0; $i < 100 && proc_get_status( $process )['running'] && ! $done(); $i++ ) {
				usleep( 100000 );
			}
		};

		$waitUntil( static fn(): bool => str_contains( $output(), '[y/N]' ) );
		// Changing the state before slic asks would not test what changes while it waits for the answer.
		if ( proc_get_status( $process )['running'] && ! str_contains( $output(), '[y/N]' ) ) {
			proc_terminate( $process );
			proc_close( $process );
			$this->fail( "slic did not ask for confirmation within 10 seconds:\n" . $output() );
		}
		if ( proc_get_status( $process )['running'] ) {
			shell_exec( $beforeAnswer );
			fwrite( $pipes[0], $input );
			$waitUntil( static function () use ( $output ): bool {
				$text = $output();

				return str_contains( substr( $text, (int) strrpos( $text, '[y/N]' ) ), "\n" );
			} );
		}
		fclose( $pipes[0] );
		proc_close( $process );

		return $output();
	}

	private function initGitRepository( string $dir ): void {
		$git = 'git -C ' . escapeshellarg( $dir ) . ' -c user.name=slic -c user.email=slic@example.com -c commit.gpgsign=false';
		shell_exec( "{$git} init -q && {$git} add -A && {$git} commit -q -m init" );
	}
}

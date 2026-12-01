<?php

namespace StellarWP\Slic\Test\Cli;

use PHPUnit\Framework\Attributes\DataProvider;

class CompletionTest extends BaseTestCase {

	public function test_worktree_branches_come_from_the_target_repository(): void {
		$this->setUpGitTargetStackWithBranch( 'only-in-target' );

		// The stack root is not a git repository; `worktree merge` works on the target's repository.
		$this->assertContains(
			'only-in-target',
			explode( "\n", $this->complete( [ 'slic', 'worktree', 'merge', '' ], 3 ) ),
			'Branch completions should come from the repository of the stack target.'
		);
	}

	public function test_worktree_branches_of_the_only_stack_completed_from_outside_it_do_not_run_the_git_its_target_sets(): void {
		$this->slicExec( 'stack stop all -y', $this->dockerMockEnv() );
		$repo   = $this->setUpGitTargetStackWithBranch( 'only-in-target' );
		$marker = $this->createTempDir() . '/ran';
		$binDir = $this->createTempDir();
		file_put_contents( "{$binDir}/git", "#!/bin/sh\ntouch " . escapeshellarg( $marker ) . "\nexec " . escapeshellarg( trim( (string) shell_exec( 'command -v git' ) ) ) . " \"\$@\"\n" );
		chmod( "{$binDir}/git", 0755 );
		file_put_contents( $repo . '/.env.slic.local', "PATH={$binDir}:" . getenv( 'PATH' ) . "\n" );
		chdir( $this->createTempDir() );

		$completions = explode( "\n", $this->complete( [ 'slic', 'worktree', 'remove', '' ], 3 ) );

		$this->assertFileDoesNotExist( $marker, 'Completing branches from outside the only stack should not run the git its target puts on PATH.' );
		$this->assertContains( 'only-in-target', $completions, 'The branches should still complete.' );
	}

	public function test_worktree_add_completes_no_existing_branch(): void {
		$this->setUpGitTargetStackWithBranch( 'only-in-target' );

		// `worktree add` always creates a new branch, so an existing one would fail or be cut from the wrong commit.
		$this->assertNotContains(
			'only-in-target',
			explode( "\n", $this->complete( [ 'slic', 'worktree', 'add', '' ], 3 ) ),
			'worktree add should not complete existing branches.'
		);
	}

	public function test_worktree_branches_of_a_site_stack_come_from_its_plugins_directory(): void {
		$site = $this->createTempDir();
		mkdir( $site . '/wp-content/plugins/test-plugin', 0777, true );
		mkdir( $site . '/wp-content/themes' );
		touch( $site . '/wp-config.php' );
		file_put_contents( $site . '/wp-content/plugins/test-plugin/plugin.php', "<?php\n/**\n * Plugin Name: Test Plugin\n */\n" );
		$repo = $site . '/wp-content/plugins/test-plugin';
		$git  = 'git -C ' . escapeshellarg( $repo ) . ' -c user.name=slic -c user.email=slic@example.com -c commit.gpgsign=false';
		shell_exec( "{$git} init -q && {$git} add -A && {$git} commit -q -m init && {$git} branch only-in-site-target" );
		chdir( $site );
		$this->slicExec( 'here' );
		$this->createdStackIds[] = realpath( $site );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		// A site stack is the site directory; its plugins live in wp-content/plugins.
		$this->assertContains(
			'only-in-site-target',
			explode( "\n", $this->complete( [ 'slic', 'worktree', 'merge', '' ], 3 ) ),
			'Branch completions of a site stack should come from the target in its plugins directory.'
		);
	}

	public function test_a_branch_checked_out_in_another_worktree_completes_without_its_marker(): void {
		$repo = $this->setUpGitTargetStackWithBranch( 'only-in-target' );
		shell_exec( 'git -C ' . escapeshellarg( $repo ) . ' worktree add -q -b fix/x ' . escapeshellarg( $this->createTempDir() . '/wt' ) );

		$this->assertContains(
			'fix/x',
			explode( "\n", $this->complete( [ 'slic', 'worktree', 'remove', '' ], 3 ) ),
			'A branch checked out in another worktree should complete without git\'s "+ " marker.'
		);
	}

	public function test_a_newly_registered_stack_completes_at_once(): void {
		chdir( $this->createTempDir() );
		$this->complete( [ 'slic', 'stack', 'stop', '' ], 3 );
		$stackId = realpath( $this->setUpPluginsDir( 'late-plugin' ) );

		$this->assertContains(
			$stackId,
			explode( "\n", $this->complete( [ 'slic', 'stack', 'stop', '' ], 3 ) ),
			'A stack registered after a completion should complete right away.'
		);
	}

	public function test_a_newly_created_plugin_completes_at_once(): void {
		$pluginsDir = $this->setUpPluginsDir( 'test-plugin' );
		$this->complete( [ 'slic', 'use', '' ], 2 );
		mkdir( $pluginsDir . '/new-plugin' );

		$this->assertContains(
			'new-plugin',
			explode( "\n", $this->complete( [ 'slic', 'use', '' ], 2 ) ),
			'A plugin created after a completion should complete right away.'
		);
	}

	public function test_use_completes_only_the_sub_folders_use_accepts(): void {
		$pluginsDir = $this->setUpPluginsDir( 'theme-my-login' );
		foreach ( [ 'common', 'lib' ] as $subfolder ) {
			mkdir( $pluginsDir . '/theme-my-login/' . $subfolder );
			touch( $pluginsDir . '/theme-my-login/' . $subfolder . '/composer.json' );
		}

		$this->assertSame(
			'theme-my-login/common',
			$this->complete( [ 'slic', 'use', 'theme-my-login/' ], 2 ),
			'use accepts only the common sub-folder of a plugin, so only that one should complete, and once.'
		);
	}

	public function test_airplane_mode_completes_only_the_arguments_it_accepts(): void {
		$this->assertSame(
			"on\noff",
			$this->complete( [ 'slic', 'airplane-mode', '' ], 2 ),
			'airplane-mode treats any argument but on as off, so status must not complete.'
		);
	}

	public function test_only_candidates_that_start_with_the_word_complete(): void {
		foreach ( [
			[ [ 'slic', 'xde' ], 1, 'xdebug' ],
			[ [ 'slic', 'debug', 'of' ], 2, 'off' ],
			[ [ 'slic', 'xdebug', 'st' ], 2, 'status' ],
			[ [ 'slic', 'php-version', 'set', '8.3' ], 3, '8.3' ],
			[ [ 'slic', 'worktree', 'me' ], 2, 'merge' ],
			[ [ 'slic', 'stack', 'in' ], 2, 'info' ],
		] as [ $words, $cword, $expected ] ) {
			$this->assertSame( $expected, $this->complete( $words, $cword ), 'Only the candidates that start with the word should complete: ' . implode( ' ', $words ) );
		}
	}

	public function test_an_open_quoted_word_completes(): void {
		// Bash passes the word as typed, so a quote not yet closed is part of it.
		foreach ( [ '"se', "'se" ] as $word ) {
			$this->assertSame( 'set', $this->complete( [ 'slic', 'php-version', $word ], 2 ), "{$word} should complete like se." );
		}
	}

	public function test_a_leading_quiet_flag_does_not_hide_the_command(): void {
		$this->assertContains(
			'list',
			explode( "\n", $this->complete( [ 'slic', '-q', 'stack', '' ], 3 ) ),
			'The command after -q should get its completions.'
		);
	}

	public function test_a_leading_stack_option_selects_the_stack_to_complete_from(): void {
		$firstStack = realpath( $this->setUpPluginsDir( 'first-plugin' ) );
		$this->setUpPluginsDir( 'second-plugin' );
		chdir( $this->createTempDir() );

		$completions = explode( "\n", $this->complete( [ 'slic', '--stack', $firstStack, 'use', '' ], 4 ) );

		$this->assertContains( 'first-plugin', $completions, 'The command after --stack should complete from that stack.' );
		$this->assertNotContains( 'second-plugin', $completions, 'Another stack\'s targets should not complete.' );
	}

	public function test_bash_completes_a_stack_path_after_an_equals_sign(): void {
		$stackId = realpath( $this->setUpPluginsDir( 'test-plugin' ) );

		// Bash splits --stack=<path> at the =, so the path arrives as its own word after an = word.
		$this->assertContains(
			$stackId,
			$this->completeInBash( [ 'slic', '--stack', '=', substr( $stackId, 0, -3 ) ], 3 ),
			'Bash should complete the path in --stack=<path>.'
		);
	}

	public function test_bash_3_completes_a_stack_path_in_an_unsplit_equals_word(): void {
		$stackId = realpath( $this->setUpPluginsDir( 'test-plugin' ) );

		// Bash 3 keeps --stack=<path> as one word, but readline only replaces the text after the = with the completion.
		$completions = $this->completeInBash( [ 'slic', '--stack=' . substr( $stackId, 0, -3 ) ], 1 );

		$this->assertContains( $stackId, $completions, 'Bash should complete the bare path, or readline repeats --stack=.' );
		$this->assertNotContains( '--stack=' . $stackId, $completions, 'The --stack= prefix is already on the command line.' );
	}

	public function test_a_stack_option_after_the_command_selects_the_stack_to_complete_from(): void {
		$firstStack = realpath( $this->setUpPluginsDir( 'first-plugin' ) );
		$this->setUpPluginsDir( 'second-plugin' );
		chdir( $this->createTempDir() );

		foreach ( [ [ '--stack', $firstStack ], [ '--stack=' . $firstStack ], [ '--stack', '=', $firstStack ] ] as $option ) {
			$words       = array_merge( [ 'slic', 'use' ], $option, [ '' ] );
			$completions = explode( "\n", $this->complete( $words, count( $words ) - 1 ) );

			$this->assertContains( 'first-plugin', $completions, 'slic takes --stack after the command too: ' . implode( ' ', $option ) );
			$this->assertNotContains( 'second-plugin', $completions, 'Another stack\'s targets should not complete: ' . implode( ' ', $option ) );
		}
	}

	public function test_the_stack_env_var_selects_the_stack_to_complete_from(): void {
		$this->setUpPluginsDir( 'first-plugin' );
		$secondStack = realpath( $this->setUpPluginsDir( 'second-plugin' ) );
		chdir( $this->createTempDir() );

		$completions = explode( "\n", $this->complete( [ 'slic', 'use', '' ], 2, [ 'SLIC_STACK' => $secondStack ] ) );

		$this->assertContains( 'second-plugin', $completions, 'SLIC_STACK should select the stack to complete from.' );
		$this->assertNotContains( 'first-plugin', $completions, 'Another stack\'s targets should not complete.' );
	}

	public function test_bash_does_not_run_commands_found_in_candidates(): void {
		$pluginsDir = $this->setUpPluginsDir( 'test-plugin' );
		mkdir( $pluginsDir . '/$(touch slic-pwned)' );

		$completions = $this->completeInBash( [ 'slic', 'use', '' ], 2 );

		$this->assertFileDoesNotExist( $pluginsDir . '/slic-pwned', 'A candidate should never be run as a command.' );
		$this->assertContains( 'test-plugin', $completions, 'Plain candidates should still complete.' );
		$this->assertContains( '\$\(touch\ slic-pwned\)', $completions, 'An unusual candidate should complete escaped.' );
	}

	public function test_fish_completes_the_word_under_the_cursor(): void {
		if ( '' === trim( (string) shell_exec( 'command -v fish' ) ) ) {
			$this->markTestSkipped( 'fish is not installed.' );
		}

		$this->assertStringContainsString(
			'add',
			$this->runInShell( 'fish', 'source ' . escapeshellarg( self::slicRoot() . '/completions/fish/slic.fish' ) . '; complete -C "slic worktree a"' ),
			'Fish should complete the word under the cursor.'
		);
	}

	public function test_fish_completes_an_open_quoted_word(): void {
		if ( '' === trim( (string) shell_exec( 'command -v fish' ) ) ) {
			$this->markTestSkipped( 'fish is not installed.' );
		}

		$this->assertStringContainsString(
			'set',
			$this->runInShell( 'fish --no-config', 'source ' . escapeshellarg( self::slicRoot() . '/completions/fish/slic.fish' ) . '; complete -C \'slic php-version "se\'' ),
			'Fish should complete a word with an open quote.'
		);
	}

	public function test_a_decoded_stack_path_with_a_space_is_not_split(): void {
		[ $spacedStack ] = $this->setUpStackWithSpaceAndStackAtItsPrefix();

		// Fish passes words decoded: unquoting the path would split it at the space.
		$completions = explode( "\n", $this->complete( [ 'slic', '--stack', $spacedStack, 'use', '' ], 4, [], [ '--decoded' ] ) );

		$this->assertContains( 'spaced-plugin', $completions, 'The targets of the spaced stack should complete.' );
		$this->assertNotContains( 'prefix-plugin', $completions, 'The stack at the path before the space should not complete.' );
	}

	public function test_fish_completes_targets_from_a_stack_path_with_a_space(): void {
		if ( '' === trim( (string) shell_exec( 'command -v fish' ) ) ) {
			$this->markTestSkipped( 'fish is not installed.' );
		}
		[ $spacedStack ] = $this->setUpStackWithSpaceAndStackAtItsPrefix();

		$completions = $this->runInShell(
			'fish',
			'source ' . escapeshellarg( self::slicRoot() . '/completions/fish/slic.fish' ) . '; complete -C ' . escapeshellarg( 'slic --stack ' . escapeshellarg( $spacedStack ) . ' use ' )
		);

		$this->assertStringContainsString( 'spaced-plugin', $completions, 'Fish should complete the targets of the spaced stack.' );
		$this->assertStringNotContainsString( 'prefix-plugin', $completions, 'Fish should not complete the stack at the path before the space.' );
	}

	public function test_use_completes_the_plugins_of_the_current_stack(): void {
		$this->setUpPluginsDir( 'test-plugin' );

		$this->assertContains(
			'test-plugin',
			explode( "\n", $this->complete( [ 'slic', 'use', '' ], 2 ) ),
			'The use command should complete the plugins of the current stack.'
		);
	}

	public function test_bash_completes_without_bash_completion_loaded(): void {
		$this->assertContains(
			'stack',
			$this->completeInBash( [ 'slic', 'st' ], 1 ),
			'Bash should complete commands when the bash-completion package is not loaded.'
		);
	}

	public function test_bash_completes_a_stack_path_that_contains_a_space(): void {
		$stackId = realpath( $this->setUpPluginsDir( 'test-plugin', '/slic test plugins ' . uniqid( '', true ) ) );

		$this->assertContains(
			str_replace( ' ', '\ ', $stackId ),
			$this->completeInBash( [ 'slic', '--stack', '' ], 2 ),
			'A stack path with spaces should be one escaped completion.'
		);
	}

	public function test_bash_completes_a_stack_path_typed_past_its_escaped_space(): void {
		[ $spacedStack ] = $this->setUpStackWithSpaceAndStackAtItsPrefix();
		$typed = str_replace( ' ', '\ ', substr( $spacedStack, 0, -3 ) );

		// As --stack <path>, as --stack=<path> split at the =, and as the one word bash 3 keeps.
		foreach ( [ [ [ 'slic', '--stack', $typed ], 2 ], [ [ 'slic', '--stack', '=', $typed ], 3 ], [ [ 'slic', '--stack=' . $typed ], 1 ] ] as [ $words, $cword ] ) {
			$this->assertSame(
				[ str_replace( ' ', '\ ', $spacedStack ) ],
				$this->completeInBash( $words, $cword ),
				'A stack path typed past its escaped space should complete: ' . implode( ' ', $words )
			);
		}
	}

	public function test_bash_completes_targets_from_a_quoted_or_escaped_stack_path_with_spaces(): void {
		$stackId = realpath( $this->setUpPluginsDir( 'test-plugin', '/slic test plugins ' . uniqid( '', true ) ) );
		chdir( $this->createTempDir() );

		// Bash keeps the quotes and backslashes of a word in COMP_WORDS.
		foreach ( [ '"' . $stackId . '"', "'" . $stackId . "'", str_replace( ' ', '\ ', $stackId ) ] as $word ) {
			$this->assertContains(
				'test-plugin',
				$this->completeInBash( [ 'slic', 'use', '--stack', $word, '' ], 4 ),
				'The targets of the stack should complete from the path as typed: ' . $word
			);
		}
	}

	public function test_an_unregistered_stack_completes_nothing(): void {
		$this->setUpPluginsDir( 'test-plugin' );

		foreach ( [ [ [ 'slic', 'use', '--stack', $this->createTempDir(), '' ], 4, [] ], [ [ 'slic', 'use', '' ], 2, [ 'SLIC_STACK' => $this->createTempDir() ] ] ] as [ $words, $cword, $env ] ) {
			$this->assertSame(
				'',
				$this->complete( $words, $cword, $env ),
				'A diagnostic must not become a completion: ' . implode( ' ', $words ) . ' ' . json_encode( $env )
			);
		}
	}

	public function test_bash_follows_a_relative_slic_symlink_with_only_a_basic_readlink(): void {
		$this->assertContains(
			'stack',
			$this->completeInBash( [ 'slic', 'st' ], 1, $this->createBinDirWithRelativeLinkAndBasicReadlink() ),
			'Bash should find slic through a relative symlink without realpath or readlink -f.'
		);
	}

	public function test_installed_bash_config_follows_a_relative_slic_symlink_with_only_a_basic_readlink(): void {
		$home = sys_get_temp_dir() . '/slic-test-home-' . uniqid( '', true );
		mkdir( $home );
		touch( $home . '/.bashrc' );
		// The installer asks for confirmation; answer it so the test never waits on the terminal.
		shell_exec( "printf 'y\\n' | HOME=" . escapeshellarg( $home ) . ' NO_COLOR=1 php '
		            . escapeshellarg( self::slicRoot() . '/slic.php' ) . ' completion install bash 2>&1' );

		$this->assertStringContainsString(
			'_slic_completions',
			$this->runInShell(
				'bash',
				'source ' . escapeshellarg( $home . '/.bashrc' ) . '; declare -F _slic_completions',
				$this->createBinDirWithRelativeLinkAndBasicReadlink()
			),
			'The installed bash config should load the completions through a relative slic symlink.'
		);
	}

	public function test_zsh_completes_the_word_under_the_cursor(): void {
		if ( '' === trim( (string) shell_exec( 'command -v zsh' ) ) ) {
			$this->markTestSkipped( 'zsh is not installed.' );
		}

		$this->assertStringContainsString(
			'stack',
			$this->runInShell( 'zsh', '_describe() { print -l -- "${(@P)2}"; }; words=(slic st); CURRENT=2; BUFFER="slic st"; CURSOR=7; source ' . escapeshellarg( self::slicRoot() . '/completions/zsh/_slic' ) ),
			'Zsh should complete the word under the cursor.'
		);
	}

	public function test_completion_show_bash(): void {
		$output = $this->slicExec( 'completion show bash' );

		// The output is redirected to a file, so it must be the script and nothing else.
		$this->assertStringStartsWith(
			'#!/usr/bin/env bash',
			$output,
			'The output should start with the bash shebang.'
		);

		$this->assertStringContainsString(
			'_slic_completions',
			$output,
			'The output should contain the bash completion function.'
		);
	}

	public function test_completion_show_with_a_detected_shell_prints_only_the_script(): void {
		$output = $this->slicExec( 'completion show', [ 'SHELL' => '/bin/zsh' ] );

		// The output is redirected to a completion file, and compinit only loads one whose first line is the compdef.
		$this->assertStringStartsWith(
			'#compdef slic',
			$output,
			'completion show without a shell should print only the detected shell\'s script.'
		);
	}

	public function test_completion_show_zsh(): void {
		$output = $this->slicExec( 'completion show zsh' );

		// compinit only loads a file whose first line is the compdef directive.
		$this->assertStringStartsWith(
			'#compdef slic',
			$output,
			'The output should start with the zsh compdef directive.'
		);

		$this->assertStringContainsString(
			'_slic',
			$output,
			'The output should contain the zsh completion function.'
		);
	}

	public function test_completion_show_prints_no_update_notice(): void {
		$this->setUpPluginsDir();
		$buildVersionFile = self::slicRoot() . '/.build-version';
		$buildVersion     = is_file( $buildVersionFile ) ? file_get_contents( $buildVersionFile ) : null;
		// An older build version makes slic print the "containers are not up to date" notice.
		file_put_contents( $buildVersionFile, '0.0.1' );

		try {
			$output = $this->slicExec( 'completion show zsh' );
		} finally {
			if ( null === $buildVersion ) {
				unlink( $buildVersionFile );
			} else {
				file_put_contents( $buildVersionFile, $buildVersion );
			}
		}

		$this->assertStringStartsWith(
			'#compdef slic',
			$output,
			'An update notice should not precede the completion script.'
		);
	}

	public function test_completion_no_args_shows_instructions(): void {
		// Use a clean HOME so is_installed() returns false, ensuring install instructions are shown.
		$tempHome = $this->createTempDir();

		// The detected shell comes from SHELL, so set it instead of inheriting the one running the tests.
		$output = $this->slicExec( 'completion', [ 'HOME' => $tempHome, 'SHELL' => '/bin/bash' ] );

		$this->assertStringContainsString(
			'Detected shell:',
			$output,
			'The output should show the detected shell.'
		);

		$this->assertStringContainsString(
			'completion install',
			$output,
			'The output should mention the completion install subcommand.'
		);
	}

	public function test_completion_install_confirm_writes_config(): void {
		$tempHome = $this->createTempDir();
		file_put_contents( $tempHome . '/.bashrc', '' );

		$output = $this->slicExec(
			'completion install bash',
			[ 'HOME' => $tempHome ],
			"yes\n"
		);

		$bashrc = file_get_contents( $tempHome . '/.bashrc' );

		$this->assertStringContainsString(
			'Continue with installation?',
			$output,
			'The install flow should prompt for confirmation.'
		);
		$this->assertStringContainsString(
			'completions installed successfully',
			$output,
			'The output should confirm successful installation.'
		);
		$this->assertStringContainsString(
			'slic completions',
			$bashrc,
			'The .bashrc file should contain the slic completions block.'
		);
	}

	public function test_completion_install_decline_cancels(): void {
		$tempHome = $this->createTempDir();
		file_put_contents( $tempHome . '/.bashrc', '' );

		$output = $this->slicExec(
			'completion install bash',
			[ 'HOME' => $tempHome ],
			"no\n"
		);

		$bashrc = file_get_contents( $tempHome . '/.bashrc' );

		$this->assertStringContainsString(
			'Installation cancelled.',
			$output,
			'Declining the prompt should cancel installation.'
		);
		$this->assertEmpty(
			$bashrc,
			'The .bashrc file should remain untouched after cancellation.'
		);
	}

	#[DataProvider( 'rcShellProvider' )]
	public function test_completion_install_writes_the_snippet_the_instructions_print( string $shell, string $rcFile ): void {
		$tempHome = $this->createTempDir();
		file_put_contents( $tempHome . '/' . $rcFile, '' );
		$env = [ 'HOME' => $tempHome, 'ZDOTDIR' => '', 'SHELL' => '/bin/' . $shell ];

		$instructions = $this->slicExec( 'completion', $env );
		$this->slicExec( "completion install {$shell}", $env, "yes\n" );

		$this->assertMatchesRegularExpression( '/^# slic completions$.*^fi$/ms', $instructions );
		preg_match( '/^# slic completions$.*^fi$/ms', $instructions, $snippet );
		$this->assertStringContainsString(
			$snippet[0],
			file_get_contents( $tempHome . '/' . $rcFile ),
			'Install should write the same snippet the instructions print.'
		);
	}

	#[DataProvider( 'rcShellProvider' )]
	public function test_completion_install_is_not_skipped_by_an_unrelated_completions_line( string $shell, string $rcFile ): void {
		$tempHome = $this->createTempDir();
		file_put_contents( $tempHome . '/' . $rcFile, "fpath=(~/.zsh/completions/{$shell} \$fpath)\nsource ~/_slicer.sh\n" );

		$output = $this->slicExec( "completion install {$shell}", [ 'HOME' => $tempHome, 'ZDOTDIR' => '' ], "yes\n" );

		$this->assertStringContainsString( 'completions installed successfully', $output );
		$this->assertStringContainsString( '# slic completions', file_get_contents( $tempHome . '/' . $rcFile ) );
	}

	public function test_completion_install_zsh_recognises_the_manual_install_the_completion_script_documents(): void {
		$tempHome = $this->createTempDir();
		// The lines the header of completions/zsh/_slic tells users to add, with slic's own path.
		$zshrc = 'fpath=(' . realpath( self::slicRoot() ) . "/completions/zsh \$fpath)\nautoload -Uz compinit && compinit\n";
		file_put_contents( $tempHome . '/.zshrc', $zshrc );

		$output = $this->slicExec( 'completion install zsh', [ 'HOME' => $tempHome, 'ZDOTDIR' => '' ], "yes\n" );

		$this->assertStringContainsString( 'appear to be already installed', $output );
		$this->assertSame( $zshrc, file_get_contents( $tempHome . '/.zshrc' ) );
	}

	public static function homePrefixProvider(): array {
		return [
			'tilde'        => [ '~' ],
			'$HOME'        => [ '$HOME' ],
			'${HOME}'      => [ '${HOME}' ],
			'quoted $HOME' => [ '"$HOME' ],
		];
	}

	#[DataProvider( 'homePrefixProvider' )]
	public function test_completion_install_zsh_recognises_a_manual_install_written_from_home( string $prefix ): void {
		// slic's copy lives in the temp directory, so that directory is the home the line is written from.
		$home    = realpath( dirname( self::slicRoot() ) );
		$zdotdir = $this->createTempDir();
		$suffix  = '"' === $prefix[0] ? '"' : '';
		$zshrc   = 'fpath=(' . $prefix . '/' . basename( self::slicRoot() ) . "/completions/zsh{$suffix} \$fpath)\nautoload -Uz compinit && compinit\n";
		file_put_contents( $zdotdir . '/.zshrc', $zshrc );

		$output = $this->slicExec( 'completion install zsh', [ 'HOME' => $home, 'ZDOTDIR' => $zdotdir ], "yes\n" );

		$this->assertStringContainsString( 'appear to be already installed', $output );
		$this->assertSame( $zshrc, file_get_contents( $zdotdir . '/.zshrc' ) );
	}

	public function test_completion_install_zsh_recognises_a_manual_install_through_a_symlink(): void {
		$tempHome = $this->createTempDir();
		symlink( self::slicRoot(), $tempHome . '/slic' );
		$zshrc = "fpath=(~/slic/completions/zsh \$fpath)\nautoload -Uz compinit && compinit\n";
		file_put_contents( $tempHome . '/.zshrc', $zshrc );

		$output = $this->slicExec( 'completion install zsh', [ 'HOME' => $tempHome, 'ZDOTDIR' => '' ], "yes\n" );

		$this->assertStringContainsString( 'appear to be already installed', $output );
		$this->assertSame( $zshrc, file_get_contents( $tempHome . '/.zshrc' ) );
	}

	public function test_completion_install_zsh_is_not_skipped_by_a_sibling_of_the_completions_directory(): void {
		$tempHome = $this->createTempDir();
		symlink( self::slicRoot(), $tempHome . '/slic' );
		file_put_contents( $tempHome . '/.zshrc', "fpath=(~/slic/completions/zsh-old \$fpath)\n" );

		$output = $this->slicExec( 'completion install zsh', [ 'HOME' => $tempHome, 'ZDOTDIR' => '' ], "yes\n" );

		$this->assertStringContainsString( 'completions installed successfully', $output );
		$this->assertStringContainsString( '# slic completions', file_get_contents( $tempHome . '/.zshrc' ) );
	}

	public function test_completion_install_bash_without_rc_files_writes_bashrc(): void {
		$tempHome = $this->createTempDir();

		$this->slicExec( 'completion install bash', [ 'HOME' => $tempHome ], "yes\n" );

		// A new ~/.bash_profile would stop login shells from reading ~/.profile.
		$this->assertFileDoesNotExist( $tempHome . '/.bash_profile' );
		$this->assertStringContainsString( '# slic completions', (string) @file_get_contents( $tempHome . '/.bashrc' ) );
	}

	public function test_completion_install_zsh_honors_zdotdir(): void {
		$tempHome = $this->createTempDir();
		$zdotdir  = $this->createTempDir();
		$env      = [ 'HOME' => $tempHome, 'ZDOTDIR' => $zdotdir ];

		$this->slicExec( 'completion install zsh', $env, "yes\n" );
		$output = $this->slicExec( 'completion install zsh', $env, "yes\n" );

		$this->assertFileDoesNotExist( $tempHome . '/.zshrc' );
		$this->assertSame( 1, substr_count( (string) @file_get_contents( $zdotdir . '/.zshrc' ), '# slic completions' ), 'Installing twice should leave one block in $ZDOTDIR/.zshrc.' );
		$this->assertStringContainsString( 'already installed', $output );
	}

	public function test_completion_install_fish_honors_xdg_config_home(): void {
		$tempHome = $this->createTempDir();
		$config   = $this->createTempDir();

		$this->slicExec( 'completion install fish', [ 'HOME' => $tempHome, 'XDG_CONFIG_HOME' => $config ], "yes\n" );

		$this->assertFalse( is_link( $tempHome . '/.config/fish/completions/slic.fish' ) );
		$this->assertTrue( is_link( $config . '/fish/completions/slic.fish' ), 'The fish completions should be linked under $XDG_CONFIG_HOME.' );
	}

	public static function rcShellProvider(): array {
		return [
			'bash' => [ 'bash', '.bashrc' ],
			'zsh'  => [ 'zsh', '.zshrc' ],
		];
	}

	public function test_completion_install_fish_confirm_creates_symlink(): void {
		$tempHome = $this->createTempDir();
		mkdir( $tempHome . '/.config/fish/completions', 0777, true );

		$output = $this->slicExec(
			'completion install fish',
			[ 'HOME' => $tempHome, 'XDG_CONFIG_HOME' => '' ],
			"yes\n"
		);

		$symlinkPath = $tempHome . '/.config/fish/completions/slic.fish';

		$this->assertStringContainsString(
			'completions installed successfully',
			$output,
			'The output should confirm successful fish installation.'
		);
		$this->assertTrue(
			is_link( $symlinkPath ),
			'A symlink should be created for the fish completion script.'
		);
	}

	/**
	 * Runs the bash completion function for a command line and returns its completions.
	 *
	 * @param string[]    $words  The command line words.
	 * @param int         $cword  The index of the word being completed.
	 * @param string|null $binDir The directory that provides `slic` on the PATH, or `null` for the default one.
	 *
	 * @return string[] The completions, one per element.
	 */
	private function completeInBash( array $words, int $cword, ?string $binDir = null ): array {
		$script = 'source ' . escapeshellarg( self::slicRoot() . '/completions/bash/slic.bash' )
		          . '; COMP_WORDS=(' . implode( ' ', array_map( 'escapeshellarg', $words ) ) . ')'
		          . '; COMP_CWORD=' . $cword
		          . '; COMP_LINE=' . escapeshellarg( implode( ' ', $words ) )
		          . '; COMP_POINT=${#COMP_LINE}'
		          . '; _slic_completions; printf "%s\n" "${COMPREPLY[@]}"';

		return array_values( array_filter( explode( "\n", $this->runInShell( 'bash', $script, $binDir ) ) ) );
	}

	/**
	 * Creates a PATH directory where `slic` is a relative symlink, as on a system without `realpath` or `readlink -f`.
	 *
	 * @return string The absolute path to the directory.
	 */
	private function createBinDirWithRelativeLinkAndBasicReadlink(): string {
		$binDir = sys_get_temp_dir() . '/slic-completion-bin-' . uniqid( '', true );
		mkdir( $binDir . '/install', 0777, true );
		symlink( self::slicRoot() . '/slic', $binDir . '/install/slic' );
		symlink( 'install/slic', $binDir . '/slic' );

		// Stand-ins for a system that has neither `realpath` nor `readlink -f`, only the basic `readlink`.
		$readlink = trim( (string) shell_exec( 'command -v readlink' ) );
		file_put_contents( $binDir . '/realpath', "#!/bin/sh\nexit 1\n" );
		file_put_contents( $binDir . '/readlink', "#!/bin/sh\n[ \"\$1\" = -f ] && exit 1\nexec {$readlink} \"\$@\"\n" );
		chmod( $binDir . '/realpath', 0755 );
		chmod( $binDir . '/readlink', 0755 );

		return $binDir;
	}

	/**
	 * Runs a script in a shell where `slic` resolves to this checkout, as it does once slic is installed.
	 *
	 * @param string      $shell  The shell binary, e.g. `bash`.
	 * @param string      $script The script to run.
	 * @param string|null $binDir The directory that provides `slic` on the PATH, or `null` to link it directly.
	 *
	 * @return string The script output.
	 */
	private function runInShell( string $shell, string $script, ?string $binDir = null ): string {
		if ( null === $binDir ) {
			$binDir = sys_get_temp_dir() . '/slic-completion-bin-' . uniqid( '', true );
			mkdir( $binDir );
			symlink( self::slicRoot() . '/slic', $binDir . '/slic' );
		}

		$command = 'PATH=' . escapeshellarg( $binDir . ':' . getenv( 'PATH' ) )
		           . ' ' . $shell . ' -c ' . escapeshellarg( $script );

		return (string) shell_exec( $command . ' 2>&1' );
	}

	/**
	 * Runs the completion script the way the bash and zsh completion functions call it.
	 *
	 * @param string[] $words The command line words.
	 * @param int                  $cword The index of the word being completed.
	 * @param array<string,string> $env   Extra environment variables for the script.
	 * @param string[]             $flags Extra flags for the script, e.g. `--decoded`.
	 *
	 * @return string The completion script output.
	 */
	private function complete( array $words, int $cword, array $env = [], array $flags = [] ): string {
		$command = '';
		foreach ( $env as $key => $value ) {
			$command .= $key . '=' . escapeshellarg( $value ) . ' ';
		}
		$command .= 'php ' . escapeshellarg( self::slicRoot() . '/src/completions/complete.php' )
		           . ( $flags ? ' ' . implode( ' ', $flags ) : '' )
		           . ' --words=' . escapeshellarg( implode( "\n", $words ) )
		           . ' --cword=' . $cword;

		return (string) shell_exec( $command . ' 2>&1' );
	}

	/**
	 * Sets up a stack at a path with a space, and another stack at the path before that space.
	 *
	 * @return string[] The spaced stack ID and the prefix stack ID.
	 */
	private function setUpStackWithSpaceAndStackAtItsPrefix(): array {
		$root        = '/slic-test-spaced-' . uniqid( '', true );
		$prefixStack = realpath( $this->setUpPluginsDir( 'prefix-plugin', $root . '/a' ) );
		$spacedStack = realpath( $this->setUpPluginsDir( 'spaced-plugin', $root . '/a b/site' ) );
		chdir( $this->createTempDir() );

		return [ $spacedStack, $prefixStack ];
	}

	/**
	 * Sets up a stack whose target is a git repository with one commit and an extra branch, from the stack root.
	 *
	 * @param string $branch The name of the extra branch.
	 *
	 * @return string The absolute path to the target repository.
	 */
	private function setUpGitTargetStackWithBranch( string $branch ): string {
		$repo = $this->setUpPluginsDir( 'test-plugin' ) . '/test-plugin';
		// Fixture commits must not depend on the host git identity or commit signing settings.
		$git = 'git -C ' . escapeshellarg( $repo ) . ' -c user.name=slic -c user.email=slic@example.com -c commit.gpgsign=false';
		shell_exec( "{$git} init -q && {$git} add -A && {$git} commit -q -m init && {$git} branch " . escapeshellarg( $branch ) );
		$this->slicExec( 'use test-plugin', $this->dockerMockEnv() );

		return $repo;
	}
}

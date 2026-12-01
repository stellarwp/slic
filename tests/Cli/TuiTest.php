<?php

namespace StellarWP\Slic\Test\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use function StellarWP\Slic\tui_filter_items;

require_once dirname( __DIR__, 2 ) . '/src/tui.php';

// The menu `slic use` shows in a terminal: its filter and key reader on their own, then the menu in a pseudo-terminal.
class TuiTest extends BaseTestCase {

	public function test_filter_keeps_the_items_that_contain_the_search_in_any_case(): void {
		$this->assertSame(
			[ 'Event-Tickets', 'event-tickets/common' ],
			tui_filter_items( [ 'the-events-calendar', 'Event-Tickets', 'event-tickets/common' ], 'TiCk' ),
			'The filter should keep the items that contain the search, in any case, indexed from 0.'
		);
	}

	public function test_filter_without_a_search_keeps_every_item(): void {
		$this->assertSame( [ 'a', 'b' ], tui_filter_items( [ 'a', 'b' ], '' ) );
	}

	public static function keyProvider(): array {
		return [
			'up arrow'          => [ "\033[A", [ 'type' => 'arrow', 'value' => 'up' ] ],
			'down arrow'        => [ "\033[B", [ 'type' => 'arrow', 'value' => 'down' ] ],
			'application right' => [ "\033OC", [ 'type' => 'arrow', 'value' => 'right' ] ],
			'left arrow'        => [ "\033[D", [ 'type' => 'arrow', 'value' => 'left' ] ],
			'lone escape'       => [ "\033", [ 'type' => 'escape', 'value' => null ] ],
			'unknown sequence'  => [ "\033[Z", [ 'type' => 'none', 'value' => null ] ],
			'delete key'        => [ "\033[3~", [ 'type' => 'none', 'value' => null ] ],
			'home'              => [ "\033[H", [ 'type' => 'none', 'value' => null ] ],
			'page down'         => [ "\033[6~", [ 'type' => 'none', 'value' => null ] ],
			'ctrl-up'           => [ "\033[1;5A", [ 'type' => 'arrow', 'value' => 'up' ] ],
			'ctrl-c'            => [ "\003", [ 'type' => 'ctrl_c', 'value' => null ] ],
			'line feed'         => [ "\n", [ 'type' => 'enter', 'value' => null ] ],
			'carriage return'   => [ "\r", [ 'type' => 'enter', 'value' => null ] ],
			'delete'            => [ "\177", [ 'type' => 'backspace', 'value' => null ] ],
			'backspace'         => [ "\010", [ 'type' => 'backspace', 'value' => null ] ],
			'a letter'          => [ 'x', [ 'type' => 'char', 'value' => 'x' ] ],
		];
	}

	#[DataProvider( 'keyProvider' )]
	public function test_read_key_reads_the_key_its_bytes_send( string $bytes, array $expected ): void {
		// tui_read_key() reads STDIN, so it runs in a process of its own with the key's bytes as its input.
		$process = proc_open(
			[ PHP_BINARY, '-r', 'require $argv[1]; echo json_encode( \StellarWP\Slic\tui_read_key() );', dirname( __DIR__, 2 ) . '/src/tui.php' ],
			[ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ] ],
			$pipes
		);
		fwrite( $pipes[0], $bytes );
		fclose( $pipes[0] );
		$output = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		proc_close( $process );

		$this->assertSame( $expected, json_decode( $output, true ), 'Bytes: ' . bin2hex( $bytes ) );
	}

	public static function menuProvider(): array {
		return [
			'type to filter, then Enter' => [ "sec\r", 'first-plugin', 'Using second-plugin' ],
			'down arrow, then Enter'     => [ "-plugin\033[B\r", 'first-plugin', 'Using second-plugin' ],
			'Delete key is ignored'      => [ "sec\033[3~\r", 'first-plugin', 'Using second-plugin' ],
			'Escape cancels'             => [ "\033", 'second-plugin', 'Using second-plugin' ],
			'Ctrl-C cancels'             => [ "\003", 'second-plugin', 'Using second-plugin' ],
		];
	}

	#[DataProvider( 'menuProvider' )]
	public function test_use_menu_switches_to_the_chosen_target_or_none_when_cancelled( string $keys, string $start, string $expected ): void {
		if ( '' === trim( (string) shell_exec( 'command -v script' ) ) ) {
			$this->markTestSkipped( 'script is not installed.' );
		}
		$pluginsDir = $this->setUpPluginsDir( 'first-plugin' );
		mkdir( $pluginsDir . '/second-plugin' );
		file_put_contents( $pluginsDir . '/second-plugin/plugin.php', "<?php\n/**\n * Plugin Name: Second Plugin\n */" );
		$this->slicExec( "use {$start}" );

		$this->slicUseInTerminal( $keys );

		$this->assertStringContainsString( $expected, $this->slicExec( 'using' ) );
	}

	public function test_use_menu_does_not_recreate_its_stack_stopped_while_the_menu_is_open(): void {
		if ( '' === trim( (string) shell_exec( 'command -v script' ) ) ) {
			$this->markTestSkipped( 'script is not installed.' );
		}
		$this->slicExec( 'stack stop all -y' );
		$this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin' );
		$env = '';
		foreach ( [ 'NO_COLOR' => '1', 'SLIC_INTERACTIVE' => '0' ] + $this->dockerMockEnv() as $key => $value ) {
			$env .= $key . '=' . escapeshellarg( $value ) . ' ';
		}
		$stopElsewhere = $env . 'php ' . escapeshellarg( self::slicRoot() . '/slic.php' ) . ' stack stop all -y >/dev/null 2>&1 </dev/null';

		$output = $this->slicUseInTerminal( "\r", $stopElsewhere );

		$this->assertStringContainsString( 'stopped while this command ran', $output );
		$this->assertStringNotContainsString( 'Created the stack', $output );
		$this->assertStringContainsString( 'No stacks registered', $this->slicExec( 'stack list' ), 'The stopped stack should not be registered again.' );
	}

	/**
	 * Runs `slic use` without a target in a pseudo-terminal, where it shows its menu, and types keys once the menu is up.
	 *
	 * @param string $keys         The bytes to type.
	 * @param string $beforeTyping A shell command to run once the menu is up, before typing.
	 *
	 * @return string What the terminal showed.
	 */
	private function slicUseInTerminal( string $keys, string $beforeTyping = ':' ): string {
		$slic = 'php ' . escapeshellarg( self::slicRoot() . '/slic.php' ) . ' use';
		// util-linux script (Linux) takes the command with -c; BSD script (macOS) takes it as trailing arguments.
		$inTerminal = str_contains( (string) shell_exec( 'script --version 2>&1' ), 'util-linux' )
			? 'script -qec ' . escapeshellarg( $slic ) . ' /dev/null'
			: 'script -q /dev/null ' . $slic;

		$envString = '';
		foreach ( [ 'NO_COLOR' => '1', 'SLIC_INTERACTIVE' => '1' ] + $this->dockerMockEnv() as $key => $value ) {
			$envString .= $key . '=' . escapeshellarg( $value ) . ' ';
		}

		// Type once the menu shows its search line, for at most 10 seconds: script drops what arrives before the terminal is set up.
		$outputFile    = $this->createTempDir() . '/terminal-output';
		$waitForPrompt = 'i=0; while ! grep -q "Search:" ' . escapeshellarg( $outputFile ) . ' 2>/dev/null && [ $i -lt 100 ]; do sleep 0.1; i=$((i+1)); done';
		shell_exec( '{ ' . $waitForPrompt . '; ' . $beforeTyping . '; printf %s ' . escapeshellarg( $keys ) . '; } | ' . $envString . $inTerminal . ' > ' . escapeshellarg( $outputFile ) . ' 2>&1' );

		return (string) file_get_contents( $outputFile );
	}
}

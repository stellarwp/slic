<?php

namespace StellarWP\Slic\Test\Cli;

class HostIpTest extends BaseTestCase {

	/**
	 * Returns env vars that mock docker to return a fake IP for host-ip commands.
	 *
	 * @return array<string,string>
	 */
	private function hostIpMockEnv(): array {
		return [
			'SLIC_DOCKER_BIN'         => dirname( __DIR__ ) . '/_support/bin/docker-mock-host-ip',
			'SLIC_DOCKER_COMPOSE_BIN' => dirname( __DIR__ ) . '/_support/bin/docker-mock',
		];
	}

	public function test_host_ip_returns_ip_address(): void {
		$output = $this->slicExec( 'host-ip', $this->hostIpMockEnv() );

		$this->assertMatchesRegularExpression(
			'/\d+\.\d+\.\d+\.\d+/',
			$output,
			'The host-ip command should return an IP address.'
		);
	}

	public function test_from_outside_the_stack_quiet_host_ip_prints_only_the_ip_and_stop_no_notice(): void {
		$this->slicExec( 'stack stop all -y' );
		$pluginsDir = $this->setUpPluginsDir();
		$this->slicExec( 'use test-plugin' );
		file_put_contents( $pluginsDir . '/test-plugin/.env.slic.local', 'SLIC_SCRIPTS=' . $this->createTempDir() . "\n" );
		chdir( $this->createTempDir() );

		// Standard output alone: the notice of ignored settings belongs on standard error.
		$output = $this->slicExec( '-q host-ip 2>/dev/null </dev/null; true', $this->hostIpMockEnv() );

		$this->assertSame( "172.17.0.1\n", $output );
		$this->assertStringNotContainsString( 'Ignored', $this->slicExec( 'stop' ), 'Teardown uses none of the ignored settings.' );
	}
}

<?php

use PHPUnit\Framework\TestCase;

class ReadinessTest extends TestCase {

	protected function setUp(): void {
		PayAgents_Test_State::reset();
		PayAgents_Test_State::$remote_post_handler = function () {
			return array(
				'response' => array( 'code' => 400 ),
				'headers'  => array( 'cache-control' => 'no-store' ),
				'body'     => '{}',
			);
		};
	}

	public function test_authorization_header_readiness_check_passes_when_header_arrives() {
		$seen_auth = '';
		PayAgents_Test_State::$remote_get_handler = function ( $url, $args ) use ( &$seen_auth ) {
			if ( false !== strpos( $url, 'payagents/v1/auth-check' ) ) {
				$seen_auth = isset( $args['headers']['Authorization'] ) ? $args['headers']['Authorization'] : '';
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode( array( 'authorization_received' => true ) ),
				);
			}
			return array(
				'response' => array( 'code' => 200 ),
				'headers'  => array( 'content-type' => 'application/json' ),
				'body'     => 'PayAgents Agent Commerce',
			);
		};

		$results = ( new PayAgents_Readiness() )->run_checks();
		$auth_check = $this->find_check( $results, 'L402 Authorization Header Passthrough' );

		$this->assertNotNull( $auth_check );
		$this->assertSame( 'L402 payagents-readiness-check', $seen_auth );
		$this->assertTrue( $auth_check['ok'] );
	}

	public function test_authorization_header_readiness_check_fails_with_htaccess_fix_when_stripped() {
		PayAgents_Test_State::$remote_get_handler = function ( $url ) {
			if ( false !== strpos( $url, 'payagents/v1/auth-check' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode( array( 'authorization_received' => false ) ),
				);
			}
			return array(
				'response' => array( 'code' => 200 ),
				'headers'  => array( 'content-type' => 'application/json' ),
				'body'     => 'PayAgents Agent Commerce',
			);
		};

		$results    = ( new PayAgents_Readiness() )->run_checks();
		$auth_check = $this->find_check( $results, 'L402 Authorization Header Passthrough' );

		$this->assertNotNull( $auth_check );
		$this->assertFalse( $auth_check['ok'] );
		$this->assertStringContainsString( 'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]', $auth_check['fix_snippet'] );
	}

	private function find_check( $results, $label ) {
		foreach ( $results as $row ) {
			if ( isset( $row['label'] ) && $row['label'] === $label ) {
				return $row;
			}
		}
		return null;
	}
}

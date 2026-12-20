<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\Tests\Integration\Services;

use MediaWiki\Extension\CheckUser\Services\TokenManager;
use MediaWiki\Extension\CheckUser\Services\TokenQueryManager;
use MediaWiki\Request\FauxRequest;
use MediaWikiIntegrationTestCase;

/**
 * Test class for TokenQueryManager class
 *
 * @group CheckUser
 *
 * @covers \MediaWiki\Extension\CheckUser\Services\TokenQueryManager
 */
class TokenQueryManagerTest extends MediaWikiIntegrationTestCase {

	public function testUpdateToken() {
		$tokenManager = $this->createMock( TokenManager::class );
		$tokenQueryManager = $this->getMockBuilder( TokenQueryManager::class )
			->setConstructorArgs( [ $tokenManager ] )
			->onlyMethods( [ 'getDataFromRequest' ] )
			->getMock();

		$tokenData = [ 'foo' => true, 'bar' => false, 'baz' => 'test' ];

		$tokenQueryManager->method( 'getDataFromRequest' )
			->with( $this->anything(), TokenManager::AUDIENCE_INVESTIGATE )
			->willReturn( $tokenData );
		$tokenManager->expects( $this->once() )
			->method( 'encode' )
			->with( $this->anything(), [ 'bar' => true, 'baz' => 'test' ], TokenManager::AUDIENCE_INVESTIGATE );

		$tokenQueryManager->updateToken(
			new FauxRequest(),
			[ 'foo' => null, 'bar' => true ],
			TokenManager::AUDIENCE_INVESTIGATE
		);
	}

	public function testGetDataFromRequest() {
		$request = new FauxRequest( [ 'token' => 'token' ] );

		$tokenManager = $this->createMock( TokenManager::class );
		$tokenManager->expects( $this->once() )
			->method( 'decode' )
			->with( $this->anything(), 'token', TokenManager::AUDIENCE_INVESTIGATE );

		$tokenQueryManager = new TokenQueryManager( $tokenManager );
		$tokenQueryManager->getDataFromRequest( $request, TokenManager::AUDIENCE_INVESTIGATE );
	}

	public function testGetDataFromRequestWithNoToken() {
		$request = new FauxRequest();

		$tokenManager = $this->createMock( TokenManager::class );
		$tokenQueryManager = new TokenQueryManager( $tokenManager );
		$data = $tokenQueryManager->getDataFromRequest( $request, TokenManager::AUDIENCE_CHECKUSER );

		$this->assertSame( [], $data );
	}

	public function testGetDataFromRequestHandlesDecodeException() {
		$tokenManager = $this->createMock( TokenManager::class );
		$tokenManager->method( 'decode' )->willThrowException( new \Exception() );

		$tokenQueryManager = new TokenQueryManager( $tokenManager );
		$request = new FauxRequest( [ 'token' => 'token' ] );
		$data = $tokenQueryManager->getDataFromRequest( $request, TokenManager::AUDIENCE_CHECKUSER );

		$this->assertSame( [], $data );
	}
}

<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\Tests\Integration\HookHandler;

use MediaWiki\Extension\CheckUser\HookHandler\GlobalContributionsGlobalBlockHandler;
use MediaWiki\Extension\GlobalBlocking\GlobalBlock;
use MediaWiki\SpecialPage\SpecialPageFactory;
use MediaWiki\User\CentralId\CentralIdLookup;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * @group CheckUser
 * @covers \MediaWiki\Extension\CheckUser\HookHandler\GlobalContributionsGlobalBlockHandler
 */
class GlobalContributionsGlobalBlockHandlerTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->markTestSkippedIfExtensionNotLoaded( 'GlobalBlocking' );
	}

	private function getHandler(
		bool $globalContributionsExists,
		int $centralUserId,
		int $expectedTouches
	): GlobalContributionsGlobalBlockHandler {
		$centralIdLookup = $this->createMock( CentralIdLookup::class );
		$centralIdLookup->method( 'centralIdFromName' )
			->with( 'TestUser', CentralIdLookup::AUDIENCE_RAW )
			->willReturn( $centralUserId );

		$wanCache = $this->createMock( WANObjectCache::class );
		$wanCache->method( 'makeGlobalKey' )
			->with( 'globalcontributions-ext-permissions', $centralUserId )
			->willReturn( 'checkKey' );
		$wanCache->expects( $this->exactly( $expectedTouches ) )
			->method( 'touchCheckKey' )
			->with( 'checkKey' );

		$specialPageFactory = $this->createMock( SpecialPageFactory::class );
		$specialPageFactory->method( 'exists' )
			->with( 'GlobalContributions' )
			->willReturn( $globalContributionsExists );

		return new GlobalContributionsGlobalBlockHandler( $centralIdLookup, $wanCache, $specialPageFactory );
	}

	private function getGlobalBlock( UserIdentityValue $target ): GlobalBlock {
		$globalBlock = $this->createMock( GlobalBlock::class );
		$globalBlock->method( 'getTargetUserIdentity' )
			->willReturn( $target );
		return $globalBlock;
	}

	/** @dataProvider provideInvalidation */
	public function testOnGlobalBlockingGlobalBlockAudit(
		bool $globalContributionsExists,
		UserIdentityValue $target,
		int $centralUserId,
		int $expectedTouches
	): void {
		$this->getHandler( $globalContributionsExists, $centralUserId, $expectedTouches )
			->onGlobalBlockingGlobalBlockAudit( $this->getGlobalBlock( $target ) );
	}

	/** @dataProvider provideInvalidation */
	public function testOnGlobalBlockingGlobalUnblockAudit(
		bool $globalContributionsExists,
		UserIdentityValue $target,
		int $centralUserId,
		int $expectedTouches
	): void {
		$this->getHandler( $globalContributionsExists, $centralUserId, $expectedTouches )
			->onGlobalBlockingGlobalUnblockAudit( $this->getGlobalBlock( $target ) );
	}

	/** @dataProvider provideInvalidation */
	public function testOnGlobalBlockingGlobalBlockLocalStatusChangeAudit(
		bool $globalContributionsExists,
		UserIdentityValue $target,
		int $centralUserId,
		int $expectedTouches
	): void {
		$this->getHandler( $globalContributionsExists, $centralUserId, $expectedTouches )
			->onGlobalBlockingGlobalBlockLocalStatusChangeAudit( $this->getGlobalBlock( $target ), true, 'otherwiki' );
	}

	public static function provideInvalidation(): array {
		return [
			'Early return when GlobalContributions does not exist' => [
				'globalContributionsExists' => false,
				'target' => new UserIdentityValue( 42, 'TestUser' ),
				'centralUserId' => 1,
				'expectedTouches' => 0,
			],
			'Early return when central user does not exist' => [
				'globalContributionsExists' => true,
				'target' => new UserIdentityValue( 42, 'TestUser' ),
				'centralUserId' => 0,
				'expectedTouches' => 0,
			],
			'Cache invalidated for target without local account' => [
				'globalContributionsExists' => true,
				'target' => new UserIdentityValue( 0, 'TestUser' ),
				'centralUserId' => 1,
				'expectedTouches' => 1,
			],
			'Cache invalidated for registered target' => [
				'globalContributionsExists' => true,
				'target' => new UserIdentityValue( 42, 'TestUser' ),
				'centralUserId' => 1,
				'expectedTouches' => 1,
			],
		];
	}
}

<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\Tests\Integration\HookHandler;

use MediaWiki\Block\DatabaseBlock;
use MediaWiki\Extension\CheckUser\HookHandler\GlobalContributionsBlockHandler;
use MediaWiki\SpecialPage\SpecialPageFactory;
use MediaWiki\User\CentralId\CentralIdLookup;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * @group CheckUser
 * @covers \MediaWiki\Extension\CheckUser\HookHandler\GlobalContributionsBlockHandler
 */
class GlobalContributionsBlockHandlerTest extends MediaWikiIntegrationTestCase {

	private function getHandler(
		bool $globalContributionsExists,
		int $centralUserId,
		int $expectedTouches
	): GlobalContributionsBlockHandler {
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

		return new GlobalContributionsBlockHandler( $centralIdLookup, $wanCache, $specialPageFactory );
	}

	private function getBlock( UserIdentityValue $target ): DatabaseBlock {
		$block = $this->createMock( DatabaseBlock::class );
		$block->method( 'getTargetUserIdentity' )
			->willReturn( $target );
		return $block;
	}

	/** @dataProvider provideInvalidation */
	public function testOnBlockIpComplete(
		bool $globalContributionsExists,
		UserIdentityValue $target,
		int $centralUserId,
		int $expectedTouches
	): void {
		$this->getHandler( $globalContributionsExists, $centralUserId, $expectedTouches )
			->onBlockIpComplete( $this->getBlock( $target ), $this->createMock( User::class ), null );
	}

	/** @dataProvider provideInvalidation */
	public function testOnUnblockUserComplete(
		bool $globalContributionsExists,
		UserIdentityValue $target,
		int $centralUserId,
		int $expectedTouches
	): void {
		$this->getHandler( $globalContributionsExists, $centralUserId, $expectedTouches )
			->onUnblockUserComplete( $this->getBlock( $target ), $this->createMock( User::class ) );
	}

	public static function provideInvalidation(): array {
		return [
			'Early return when GlobalContributions does not exist' => [
				'globalContributionsExists' => false,
				'target' => new UserIdentityValue( 42, 'TestUser' ),
				'centralUserId' => 1,
				'expectedTouches' => 0,
			],
			'Early return when target is not registered' => [
				'globalContributionsExists' => true,
				'target' => new UserIdentityValue( 0, '127.0.0.1' ),
				'centralUserId' => 1,
				'expectedTouches' => 0,
			],
			'Early return when central user does not exist' => [
				'globalContributionsExists' => true,
				'target' => new UserIdentityValue( 42, 'TestUser' ),
				'centralUserId' => 0,
				'expectedTouches' => 0,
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

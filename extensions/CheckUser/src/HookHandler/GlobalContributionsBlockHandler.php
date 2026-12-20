<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\HookHandler;

use MediaWiki\Block\Block;
use MediaWiki\SpecialPage\SpecialPageFactory;
use MediaWiki\Specials\Hook\BlockIpCompleteHook;
use MediaWiki\Specials\Hook\UnblockUserCompleteHook;
use MediaWiki\User\CentralId\CentralIdLookup;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * Clear the cached external wiki permissions of a user when the user is blocked or unblocked
 */
readonly class GlobalContributionsBlockHandler implements
	BlockIpCompleteHook,
	UnblockUserCompleteHook
{

	public function __construct(
		private CentralIdLookup $centralIdLookup,
		private WANObjectCache $wanCache,
		private SpecialPageFactory $specialPageFactory,
	) {
	}

	/** @inheritDoc */
	public function onBlockIpComplete( $block, $user, $priorBlock ): void {
		$this->invalidate( $block );
	}

	/** @inheritDoc */
	public function onUnblockUserComplete( $block, $user ): void {
		$this->invalidate( $block );
	}

	private function invalidate( Block $block ): void {
		// Do nothing if Special:GlobalContributions doesn't exist, as it's the sole generator of this data
		if ( !$this->specialPageFactory->exists( 'GlobalContributions' ) ) {
			return;
		}

		$targetUser = $block->getTargetUserIdentity();
		if ( $targetUser === null || !$targetUser->isRegistered() ) {
			return;
		}

		$centralUserId = $this->centralIdLookup->centralIdFromName(
			$targetUser->getName(),
			CentralIdLookup::AUDIENCE_RAW
		);
		if ( !$centralUserId ) {
			return;
		}

		$this->wanCache->touchCheckKey( $this->wanCache->makeGlobalKey(
			'globalcontributions-ext-permissions',
			$centralUserId
		) );
	}
}

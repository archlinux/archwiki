<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\HookHandler;

use MediaWiki\Extension\GlobalBlocking\GlobalBlock;
use MediaWiki\Extension\GlobalBlocking\Hooks\GlobalBlockingGlobalBlockAuditHook;
use MediaWiki\Extension\GlobalBlocking\Hooks\GlobalBlockingGlobalBlockLocalStatusChangeAuditHook;
use MediaWiki\Extension\GlobalBlocking\Hooks\GlobalBlockingGlobalUnblockAuditHook;
use MediaWiki\SpecialPage\SpecialPageFactory;
use MediaWiki\User\CentralId\CentralIdLookup;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * Clear the cached external wiki permissions of a user when a global block on the user changes
 */
readonly class GlobalContributionsGlobalBlockHandler implements
	GlobalBlockingGlobalBlockAuditHook,
	GlobalBlockingGlobalBlockLocalStatusChangeAuditHook,
	GlobalBlockingGlobalUnblockAuditHook
{

	public function __construct(
		private CentralIdLookup $centralIdLookup,
		private WANObjectCache $wanCache,
		private SpecialPageFactory $specialPageFactory,
	) {
	}

	/** @inheritDoc */
	public function onGlobalBlockingGlobalBlockAudit( GlobalBlock $globalBlock ): void {
		$this->invalidate( $globalBlock );
	}

	/** @inheritDoc */
	public function onGlobalBlockingGlobalUnblockAudit( GlobalBlock $globalBlock ): void {
		$this->invalidate( $globalBlock );
	}

	/** @inheritDoc */
	public function onGlobalBlockingGlobalBlockLocalStatusChangeAudit(
		GlobalBlock $globalBlock,
		bool $isLocallyDisabled,
		string|false $wikiId
	): void {
		$this->invalidate( $globalBlock );
	}

	private function invalidate( GlobalBlock $globalBlock ): void {
		// Do nothing if Special:GlobalContributions doesn't exist, as it's the sole generator of this data
		if ( !$this->specialPageFactory->exists( 'GlobalContributions' ) ) {
			return;
		}

		$targetUser = $globalBlock->getTargetUserIdentity();
		if ( $targetUser === null ) {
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

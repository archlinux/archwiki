<?php
declare( strict_types=1 );
/**
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\OATHAuth;

use InvalidArgumentException;
use MediaWiki\Extension\CheckUser\Services\CheckUserInsert;
use MediaWiki\Extension\OATHAuth\Enforce2FA\Mandatory2FAChecker;
use MediaWiki\Extension\OATHAuth\Key\AuthKey;
use MediaWiki\Extension\OATHAuth\Key\RecoveryCodeKeys;
use MediaWiki\Extension\OATHAuth\Key\WebAuthnKey;
use MediaWiki\Extension\OATHAuth\Module\IModule;
use MediaWiki\Extension\OATHAuth\Module\RecoveryCodes;
use MediaWiki\Extension\OATHAuth\Module\WebAuthn;
use MediaWiki\Extension\OATHAuth\Notifications\Manager;
use MediaWiki\Json\FormatJson;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\PageReferenceValue;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\User\CentralId\CentralIdLookup;
use MediaWiki\User\CentralId\CentralIdLookupFactory;
use MediaWiki\User\UserIdentity;
use Psr\Log\LoggerInterface;
use Wikimedia\ObjectCache\BagOStuff;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDBAccessObject;

class OATHUserRepository {

	private const int JSON_LENGTH = 65530;

	public function __construct(
		private readonly IConnectionProvider $dbProvider,
		private readonly BagOStuff $cache,
		private readonly OATHAuthModuleRegistry $moduleRegistry,
		private readonly CentralIdLookupFactory $centralIdLookupFactory,
		private readonly LoggerInterface $logger,
		private readonly Mandatory2FAChecker $mandatory2FAChecker,
	) {
	}

	public function findByUser( UserIdentity $user, int $flags = IDBAccessObject::READ_NORMAL ): OATHUser {
		$oathUser = $this->cache->get( $user->getName() );
		if ( !$oathUser ) {
			$uid = $this->centralIdLookupFactory->getLookup()
				->centralIdFromLocalUser( $user, CentralIdLookup::AUDIENCE_RAW, $flags );
			$oathUser = new OATHUser( $user, $uid );
			$this->loadKeysFromDatabase( $oathUser );

			$this->cache->set( $user->getName(), $oathUser );
		}
		return $oathUser;
	}

	/**
	 * Used for a "cheap" lookup whether a user has 2FA enabled.
	 *
	 * If you have no subsequent need for access to the full OATHUser object,
	 * or their 2FA keys, use this function, rather than findByUser or similar.
	 *
	 * This function will check the cache first. If the OATHUser object is in
	 * the cache, we can use OATHUser::isTwoFactorAuthEnabled(). If it is not, it
	 * will query the database to check for oathauth_devices rows for this user.
	 *
	 * This can be more performant than loading all the oathauth_devices rows,
	 * de-serializing them, and potentially decrypting values that would never be
	 * used.
	 */
	public function userHas2FAEnabled( UserIdentity $user ): bool {
		/** @var OATHUser $oathUser */
		$oathUser = $this->cache->get( $user->getName() );
		// Use the OATHUser from cache if it exists (though this is HashBagOfStuff, so limited in-process use only)
		if ( $oathUser ) {
			return $oathUser->isTwoFactorAuthEnabled();
		}

		// Else look it up from the database.
		// Use the owned lookup, because the local account may not exist yet (for example, during
		// account autocreation). The central user owns the name, thus their 2FA status applies (T445326).
		$name = $user->getName();
		$centralId = $this->centralIdLookupFactory->getLookup()
			->lookupOwnedUserNames( [ $name => 0 ], CentralIdLookup::AUDIENCE_RAW )[$name];
		return $this->dbProvider
			->getReplicaDatabase( 'virtual-oathauth' )
			->newSelectQueryBuilder()
			->from( 'oathauth_devices' )
			->where( [ 'oad_user' => $centralId ] )
			->caller( __METHOD__ )
			->fetchRowCount() > 0;
	}

	public function userIsRequiredToHave2FAEnabled( UserIdentity $user ): bool {
		// If no groups are returned, they aren't required to have 2FA
		return $this->mandatory2FAChecker->getGroupsRequiring2FA( $user ) !== [];
	}

	/**
	 * Find the user who owns a given User Handle, and load an OATHUser object for them.
	 * Use this to identify a user when you only have their WebAuthn authentication result.
	 * @param string $userHandle User Handle value from the user's WebAuthn key
	 * @return OATHUser|null OATHUser object for the user, or null if no user was found for the
	 *   given User Handle
	 */
	public function findByUserHandle( string $userHandle ): ?OATHUser {
		$userIdRaw = $this->dbProvider
			->getReplicaDatabase( 'virtual-oathauth' )
			->newSelectQueryBuilder()
			->select( 'oah_user' )
			->from( 'oathauth_user_handles' )
			->where( [ 'oah_handle' => base64_encode( $userHandle ) ] )
			->caller( __METHOD__ )
			->fetchField();
		if ( $userIdRaw === false ) {
			return null;
		}
		$userId = (int)$userIdRaw;

		$user = $this->centralIdLookupFactory->getLookup()->localUserFromCentralId(
			$userId, CentralIdLookup::AUDIENCE_RAW
		);
		if ( $user === null ) {
			// @codeCoverageIgnoreStart
			return null;
			// @codeCoverageIgnoreEnd
		}

		$oathUser = new OATHUser( $user, $userId );
		$oathUser->setUserHandle( $userHandle );
		$this->loadKeysFromDatabase( $oathUser );
		$this->cache->set( $user->getName(), $oathUser );
		return $oathUser;
	}

	private function checkJSONLength( string $json ) {
		if ( strlen( $json ) >= self::JSON_LENGTH ) {
			// @codeCoverageIgnoreStart
			throw new InvalidArgumentException(
				"oad_data is too long to be saved in the database"
			);
			// @codeCoverageIgnoreEnd
		}
	}

	/**
	 * Persists the given key in the database.
	 */
	public function createKey( OATHUser $user, IModule $module, array $keyData, string $clientInfo ): AuthKey {
		$uid = $user->getCentralId();
		if ( !$uid ) {
			// @codeCoverageIgnoreStart
			throw new InvalidArgumentException( "Can't persist a key for user with no central ID available" );
			// @codeCoverageIgnoreEnd
		}

		$moduleId = $this->moduleRegistry->getModuleId( $module->getName() );
		$dbw = $this->dbProvider->getPrimaryDatabase( 'virtual-oathauth' );
		$createdTimestamp = $dbw->timestamp();

		$json = FormatJson::encode( $keyData );
		$this->checkJSONLength( $json );

		$dbw->newInsertQueryBuilder()
			->insertInto( 'oathauth_devices' )
			->row( [
				'oad_user' => $uid,
				'oad_type' => $moduleId,
				'oad_data' => $json,
				'oad_created' => $createdTimestamp,
			] )
			->caller( __METHOD__ )
			->execute();
		$id = $dbw->insertId();

		$hasExistingKey = $user->userHasNonSpecialEnabledKeys();

		$key = $module->newKey( $keyData + [ 'id' => $id, 'created_timestamp' => $createdTimestamp ] );
		$user->addKey( $key );

		$this->logger->info( 'OATHAuth added {oathtype} key {key} for {user} from {clientip}', [
			'key' => $id,
			'user' => $user->getUser()->getName(),
			'clientip' => $clientInfo,
			'oathtype' => $module->getName(),
		] );

		// If the user added a WebAuthn key, but doesn't have a User Handle yet, add this key's
		// User Handle to the oathauth_user_handles table
		if ( $key instanceof WebAuthnKey && $user->getUserHandle() === null ) {
			$user->setUserHandle( $key->getUserHandle() );
			$this->insertUserHandle( $user );
		}

		// Don't notify when a special key is added.
		if ( !$module->isSpecial() ) {
			Manager::notifyEnabled( $user );

			// The rest of this only applies the first time a non-special key is added.
			if ( !$hasExistingKey ) {
				if ( ExtensionRegistry::getInstance()->isLoaded( 'CheckUser' ) ) {
					$logEntry = new ManualLogEntry( 'oath', 'enable-self' );
					$logEntry->setPerformer( $user->getUser() );
					$logEntry->setTarget(
						PageReferenceValue::localReference( NS_USER, $user->getUser()->getName() )
					);
					/** @var CheckUserInsert $checkUserInsert */
					$checkUserInsert = MediaWikiServices::getInstance()->get( 'CheckUserInsert' );
					$checkUserInsert->updateCheckUserData( $logEntry->getRecentChange() );
				}

				// If the user still has initial recovery codes, remove them
				$recoveryCodes = $user->getKeysForModule( RecoveryCodes::MODULE_NAME );
				$recoveryCodeKeys = $recoveryCodes[ 0 ] ?? null;
				if ( $recoveryCodeKeys instanceof RecoveryCodeKeys ) {
					$recoveryCodeKeys->removeInitialCodes();
					$this->updateKey( $user, $recoveryCodeKeys );
				}
			}
		}

		return $key;
	}

	/**
	 * Saves an existing key in the database.
	 */
	public function updateKey( OATHUser $user, AuthKey $key ): void {
		$keyId = $key->getId();
		if ( !$keyId ) {
			// @codeCoverageIgnoreStart
			throw new InvalidArgumentException( 'updateKey() can only be used with already existing keys' );
			// @codeCoverageIgnoreEnd
		}

		$json = FormatJson::encode( $key->jsonSerialize() );
		$this->checkJSONLength( $json );

		$dbw = $this->dbProvider->getPrimaryDatabase( 'virtual-oathauth' );
		$dbw->newUpdateQueryBuilder()
			->table( 'oathauth_devices' )
			->set( [ 'oad_data' => $json ] )
			->where( [ 'oad_user' => $user->getCentralId(), 'oad_id' => $keyId ] )
			->caller( __METHOD__ )
			->execute();

		$this->logger->info( 'OATHAuth key {keyId} updated for {user}', [
			'keyId' => $keyId,
			'user' => $user->getUser()->getName(),
		] );
	}

	private function removeSomeKeys( OATHUser $user, array $where ): void {
		$this->dbProvider->getPrimaryDatabase( 'virtual-oathauth' )
			->newDeleteQueryBuilder()
			->deleteFrom( 'oathauth_devices' )
			->where( [ 'oad_user' => $user->getCentralId() ] )
			->where( $where )
			->caller( __METHOD__ )
			->execute();

		$this->cache->delete( $user->getUser()->getName() );
	}

	public function removeKey( OATHUser $user, AuthKey $key, string $clientInfo, bool $self ) {
		$keyId = $key->getId();
		if ( !$keyId ) {
			// @codeCoverageIgnoreStart
			throw new InvalidArgumentException( 'A non-persisted key cannot be removed' );
			// @codeCoverageIgnoreEnd
		}

		$this->removeSomeKeys( $user, [ 'oad_id' => $keyId ] );
		$user->removeKey( $key );

		$moduleName = $key->getModule();
		// If the user just deleted their last WebAuthn key, delete their User Handle
		if ( $moduleName === WebAuthn::MODULE_NAME && $user->getKeysForModule( $moduleName ) === [] ) {
			$this->deleteUserHandle( $user );
		}

		$this->logger->info( 'OATHAuth removed {oathtype} key {key} for {user} from {clientip}', [
			'key' => $keyId,
			'user' => $user->getUser()->getName(),
			'clientip' => $clientInfo,
			'oathtype' => $key->getModule(),
		] );

		if ( !$this->moduleRegistry->getModuleByKey( $key->getModule() )->isSpecial() ) {
			Manager::notifyDisabled( $user, $self );
		}
	}

	/**
	 * @param OATHUser $user
	 * @param string $clientInfo
	 * @param bool $self Whether they disabled it themselves
	 */
	public function removeAll( OATHUser $user, $clientInfo, bool $self ) {
		$this->removeSomeKeys( $user, [] );

		$keyTypes = array_unique( array_map(
			static fn ( AuthKey $key ) => $key->getModule(),
			$user->getKeys()
		) );
		$user->disable();

		$this->deleteUserHandle( $user );

		$this->logger->info( 'OATHAuth disabled for {user} from {clientip}', [
			'user' => $user->getUser()->getName(),
			'clientip' => $clientInfo,
			'oathtype' => implode( ',', $keyTypes ),
		] );

		Manager::notifyDisabled( $user, $self );
	}

	private function loadKeysFromDatabase( OATHUser $user ): void {
		$uid = $user->getCentralId();
		if ( !$uid ) {
			// T379442
			return;
		}

		$res = $this->dbProvider
			->getReplicaDatabase( 'virtual-oathauth' )
			->newSelectQueryBuilder()
			->select( [
				'oad_id',
				'oad_data',
				'oat_name',
				'oad_created',
			] )
			->from( 'oathauth_devices' )
			->join( 'oathauth_types', null, [ 'oat_id = oad_type' ] )
			->where( [ 'oad_user' => $uid ] )
			->caller( __METHOD__ )
			->fetchResultSet();

		// Clear the stored key list before loading keys
		$user->disable();

		foreach ( $res as $row ) {
			$module = $this->moduleRegistry->getModuleByKey( $row->oat_name );
			$keyData = FormatJson::decode( $row->oad_data, true );

			$user->addKey(
				$module->newKey( $keyData + [
					'id' => (int)$row->oad_id,
					'created_timestamp' => $row->oad_created
				] )
			);
		}

		if ( $user->getUserHandle() === null ) {
			$userHandle = $this->dbProvider
				->getReplicaDatabase( 'virtual-oathauth' )
				->newSelectQueryBuilder()
				->select( 'oah_handle' )
				->from( 'oathauth_user_handles' )
				->where( [ 'oah_user' => $uid ] )
				->caller( __METHOD__ )
				->fetchField();
			if ( $userHandle !== false ) {
				$user->setUserHandle( base64_decode( $userHandle ) );
			} else {
				// If the user has any WebAuthn keys, derive their userHandle from that
				/** @var WebAuthnKey[] $webauthnKeys */
				$webauthnKeys = $user->getKeysForModule( WebAuthn::MODULE_NAME );
				'@phan-var WebAuthnKey[] $webauthnKeys';
				if ( $webauthnKeys ) {
					$user->setUserHandle( $webauthnKeys[0]->getUserHandle() );
				}
			}
		}
	}

	private function insertUserHandle( OATHUser $user ): void {
		$userHandle = $user->getUserHandle();
		if ( $userHandle === null ) {
			return;
		}
		$this->dbProvider
			->getPrimaryDatabase( 'virtual-oathauth' )
			->newInsertQueryBuilder()
			->insertInto( 'oathauth_user_handles' )
			->ignore()
			->row( [
				'oah_user' => $user->getCentralId(),
				'oah_handle' => base64_encode( $userHandle )
			] )
			->caller( __METHOD__ )
			->execute();
	}

	private function deleteUserHandle( OATHUser $user ): void {
		$user->setUserHandle( null );
		$this->dbProvider
			->getPrimaryDatabase( 'virtual-oathauth' )
			->newDeleteQueryBuilder()
			->deleteFrom( 'oathauth_user_handles' )
			->where( [ 'oah_user' => $user->getCentralId() ] )
			->caller( __METHOD__ )
			->execute();
	}
}

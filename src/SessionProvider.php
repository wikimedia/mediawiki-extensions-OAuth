<?php

namespace MediaWiki\Extension\OAuth;

use Exception;
use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiMessage;
use MediaWiki\Api\Hook\ApiCheckCanExecuteHook;
use MediaWiki\Block\BlockManager;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\OAuth\Backend\Consumer;
use MediaWiki\Extension\OAuth\Backend\ConsumerAcceptance;
use MediaWiki\Extension\OAuth\Backend\MWOAuthException;
use MediaWiki\Extension\OAuth\Backend\MWOAuthRequest;
use MediaWiki\Extension\OAuth\Backend\Utils;
use MediaWiki\Extension\OAuth\Entity\ClientEntity;
use MediaWiki\Extension\OAuth\Entity\UserEntity;
use MediaWiki\Json\JwtException;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\MediaWikiServices;
use MediaWiki\Message\Message;
use MediaWiki\Permissions\GrantsInfo;
use MediaWiki\RecentChanges\Hook\MarkPatrolledHook;
use MediaWiki\RecentChanges\Hook\RecentChange_saveHook;
use MediaWiki\RecentChanges\RecentChange;
use MediaWiki\Request\WebRequest;
use MediaWiki\Session\ImmutableSessionProviderWithCookie;
use MediaWiki\Session\SessionBackend;
use MediaWiki\Session\SessionInfo;
use MediaWiki\Session\SessionManager;
use MediaWiki\Session\UserInfo;
use MediaWiki\Title\Title;
use MediaWiki\User\CentralId\CentralIdLookup;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentity;
use MediaWiki\Utils\MWRestrictions;
use MediaWiki\WikiMap\WikiMap;
use Psr\Http\Message\ResponseInterface;
use Wikimedia\Message\MessageValue;
use Wikimedia\Rdbms\DBError;

/**
 * Session provider for OAuth
 *
 * This is a fairly standard ImmutableSessionProviderWithCookie implementation:
 * the user identity is determined by the OAuth headers included in the
 * request. But since we want to make sure to fail the request when OAuth
 * headers are present but invalid, this takes the somewhat unusual step of
 * returning a bogus SessionInfo and then hooking ApiBeforeMain to throw a
 * fatal exception after MediaWiki is ready to handle it.
 *
 * It also takes advantage of the getAllowedUserRights() method for authz
 * purposes (limiting the rights to those included in the grant), and
 * registers some hooks to tag actions made via the provider.
 */
class SessionProvider
	extends ImmutableSessionProviderWithCookie
	implements ApiCheckCanExecuteHook, RecentChange_saveHook, MarkPatrolledHook
{

	public function __construct(
		private readonly BlockManager $blockManager,
		private readonly GrantsInfo $grantsInfo,
		array $params = []
	) {
		parent::__construct( $params );
	}

	protected function postInitSetup() {
		parent::postInitSetup();

		$hookContainer = MediaWikiServices::getInstance()->getHookContainer();
		// @phan-suppress-next-line PhanTypeMismatchArgument
		$hookContainer->register( 'ApiCheckCanExecute', $this );
		// @phan-suppress-next-line PhanTypeMismatchArgument
		$hookContainer->register( 'RecentChange_save', $this );
		// @phan-suppress-next-line PhanTypeMismatchArgument
		$hookContainer->register( 'MarkPatrolled', $this );
	}

	/** @inheritDoc */
	public function provideSessionInfo( WebRequest $request ) {
		$oauthVersion = $this->getOAuthVersionFromRequest( $request );
		if ( $oauthVersion === null ) {
			// Not an OAuth request
			return null;
		}

		// OAuth is restricted to be API-only or test environments.
		if ( !defined( 'MW_API' ) && !defined( 'MW_REST_API' ) &&
			!defined( 'MW_PHPUNIT_TEST' )
		) {
			$globalRequest = RequestContext::getMain()->getRequest();
			if ( $request !== $globalRequest ) {
				// We are looking at something other than the global request. No easy way to
				// find out the title, and showing an error should be handled in the global
				// request anyway. Bail out.
				return null;
			}
			// The global Title object is not set up yet.
			$title = Title::newFromText( $request->getText( 'title' ) );
			if ( $title && $title->isSpecial( 'OAuth' ) ) {
				// Some Special:OAuth subpages expect an OAuth request header, but process it
				// manually, not via SessionManager. We mustn't break those.
				// TODO: this can probably be limited to /token and /identify
				return null;
			}

			return $this->makeException( 'mwoauth-not-api' );
		}

		$logData = [
			'clientip' => $request->getIP(),
			'user' => false,
			'result' => 'fail',
		];

		$services = OAuthServices::wrap( MediaWikiServices::getInstance() );
		$consumerRepository = $services->getConsumerRepository();
		$consumerAcceptanceRepository = $services->getConsumerAcceptanceRepository();
		$access = null;
		try {
			if ( $oauthVersion === Consumer::OAUTH_VERSION_2 ) {
				$resourceServer = ResourceServer::factory();
				$accessTokenKey = $this->verifyOAuth2Request( $resourceServer, $request );
				$accessTokenRepo = $services->getAccessTokenRepository();
				$accessId = $accessTokenRepo->getApprovalId( $accessTokenKey );
				if ( $accessId === 0 ) {
					if ( $resourceServer->getClient()->getOwnerOnly() === false ) {
						if ( !$resourceServer->getClient()->clientCredentialsAuthenticateAsOwner() ) {
							// Access token created via the legacy client credentials flow.
							// Requests signed by such tokens are intentionally anonymous.
							$access = ConsumerAcceptance::newFromArray( [
								'id'           => null,
								'wiki'         => $resourceServer->getClient()->getWiki(),
								'userId'       => 0,
								'consumerId'   => $resourceServer->getClient()->getId(),
								'accessToken'  => '',
								'accessSecret' => '',
								'grants'       => $resourceServer->getClient()->getGrants(),
								'accepted'     => wfTimestampNow(),
								'oauth_version' => Consumer::OAUTH_VERSION_2
							] );
						}
					}
				} else {
					$access = $consumerAcceptanceRepository->getById( $accessId );
				}
				$grantType = $resourceServer->getClient()->getOwnerOnly()
					? 'owner_only'
					: $resourceServer->getGrantType();
				$tmpConsumer = $consumerRepository->getByKey( $resourceServer->getClient()->getConsumerKey() );
				$logData += $tmpConsumer ? $tmpConsumer->getLogContext() : [];
				if ( !$access ) {
					throw new MWOAuthException(
						MessageValue::new( 'mwoauth-oauth2-error-create-at-no-user-approval' ),
						$logData
					);
				}

				// Set the scopes that are verified for this request
				$access->setField( 'grants', array_keys( $resourceServer->getScopes() ) );
			} else {
				$server = Utils::newMWOAuthServer();
				$oauthRequest = MWOAuthRequest::fromRequest( $request );
				$tmpConsumer = $consumerRepository->getByKey( $oauthRequest->getConsumerKey() );
				$logData += $tmpConsumer ? $tmpConsumer->getLogContext() : [];
				[ $consumer, $accessToken ] = $server->verify_request( $oauthRequest );
				$accessTokenKey = $accessToken->key;
				$access = $consumerAcceptanceRepository->getByToken( $accessTokenKey );
				$grantType = $consumer->getOwnerOnly()
					? 'owner_only'
					// OAuth 1 has no concept of grant type but its only flow is basically same as auth code
					: ClientEntity::GRANT_TYPE_AUTHORIZATION_CODE;
			}
		} catch ( Exception $ex ) {
			$this->logger->info( 'Bad OAuth request from {ip}', $logData + [ 'exception' => $ex ] );
			// The exception text can contain values from the request. Do not parse it as wikitext.
			return $this->makeException( 'mwoauth-invalid-authorization',
				Message::plaintextParam( $ex->getMessage() ) );
		}

		$lookup = Utils::getCentralIdLookup();
		$username = $lookup->nameFromCentralId(
			$access->getUserId(),
			CentralIdLookup::AUDIENCE_RAW
		);
		$logData['user'] = $username;

		$wiki = WikiMap::getCurrentWikiId();
		// Access token is for this wiki
		if ( $access->getWiki() !== '*' && $access->getWiki() !== $wiki ) {
			$this->logger->debug( 'OAuth request for wrong wiki from user {user}', $logData );
			return $this->makeException( 'mwoauth-invalid-authorization-wrong-wiki', $wiki );
		}

		if ( $access->getId() > 0 ) {
			// If there is an actual approval (not client creds), but user bound to it does not exist
			if ( $username === null || $username === '' ) {
				return $this->makeException( 'mwoauth-invalid-authorization-invalid-user' );
			}

			// It's okay if the user is not yet registered locally, as long as the username
			// is owned by the central user, so don't use UserEntity::newFromCentralId() here.
			// MediaWiki will autocreate the local user in Setup.php.
			$localUser = User::newFromName( $username );
			$userEntity = UserEntity::newFromMWUser( $localUser );

			if ( !$lookup->isOwned( $localUser ) ) {
				return $this->makeException( 'mwoauth-invalid-authorization-invalid-user' );
			}

			if ( !$localUser->isRegistered() ) {
				$this->logger->debug( 'OAuth request for missing local user {user}, will be autocreated later',
					$logData );
			}
		} else {
			$localUser = User::newFromId( 0 );
			$userEntity = null;
		}

		if ( $localUser->isLocked() ) {
			$this->logger->debug( 'OAuth request for locked user {user}', $logData );
			return $this->makeException( 'mwoauth-invalid-authorization-blocked-user' );
		}
		if ( $this->config->get( MainConfigNames::BlockDisablesLogin ) ) {
			$block = $this->blockManager->getBlock( $localUser, null );
			if ( $block && $block->isSitewide() ) {
				$this->logger->debug( 'OAuth request for blocked user {user}', $logData );
				return $this->makeException( 'mwoauth-invalid-authorization-blocked-user' );
			}
		}

		// The consumer is approved or owned by $localUser, and is for this wiki.
		$consumer = $consumerRepository->getById( $access->getConsumerId() );
		if ( !$consumer->isUsableBy( $userEntity ) ) {
			$this->logger->debug(
				'OAuth request for consumer {consumer_key} not approved by user {user}', $logData
			);
			return $this->makeException( 'mwoauth-invalid-authorization-not-approved',
				Message::plaintextParam( $consumer->getName() ) );
		} elseif ( $consumer->getWiki() !== '*' && $consumer->getWiki() !== $wiki ) {
			$this->logger->debug( 'OAuth request for consumer {consumer_key} to incorrect wiki', $logData );
			return $this->makeException( 'mwoauth-invalid-authorization-wrong-wiki', $wiki );
		}

		// Ok, use this user!
		if ( $this->sessionCookieName === null ) {
			// We're not configured to use cookies, so concatenate some of the
			// internal consumer-acceptance state to generate an ID.
			$id = $this->hashToSessionId( implode( "\n", [
				$access->getId(),
				$access->getWiki(),
				$access->getUserId(),
				$access->getConsumerId(),
				$access->getAccepted(),
				$wiki,
			] ) );
			$persisted = false;
			$forceUse = true;
		} else {
			$id = $this->getSessionIdFromCookie( $request );
			$persisted = ( $id !== null );
			$forceUse = false;
		}

		$logData['result'] = 'success';
		$this->logger->debug( 'OAuth request for consumer {consumer_key} by user {user}', $logData );

		$sessionInfo = new SessionInfo( SessionInfo::MAX_PRIORITY, [
			'provider' => $this,
			'id' => $id,
			'userInfo' => UserInfo::newFromUser( $localUser, true ),
			'persisted' => $persisted,
			'forceUse' => $forceUse,
			'metadata' => [
				'oauthVersion' => $oauthVersion,
				'grantType' => $grantType,
				'consumerId' => $consumer->getOwnerOnly() ? null : $consumer->getId(),
				'consumerKey' => $consumer->getConsumerKey(),
				'key' => $accessTokenKey,
				'grants' => $access->getGrants(),
				'restrictions' => $consumer->getRestrictions()->toJson(),
			],
		] );

		if ( $this->shouldUseJwtCookie( $sessionInfo ) ) {
			$sessionInfo = $this->provideSessionInfoWithJwtCookie( $sessionInfo, $request );
		}

		return $sessionInfo;
	}

	/**
	 * Provide SessionInfo with a JWT session cookie available so
	 * that the server can use it for request validation. This is called
	 * only when the use of JWT cookie is enabled.
	 *
	 * @param SessionInfo $sessionInfo
	 * @param WebRequest $request
	 *
	 * @return SessionInfo
	 */
	private function provideSessionInfoWithJwtCookie( SessionInfo $sessionInfo, WebRequest $request ) {
		$consumerRepository = OAuthServices::wrap( MediaWikiServices::getInstance() )->getConsumerRepository();
		$consumerKey = $sessionInfo->getProviderMetadata()['consumerKey'] ?? null;
		$consumer = $consumerKey ? $consumerRepository->getByKey( $consumerKey ) : null;

		try {
			// OAuth cannot use the 'refresh' flag, so set it in the metadata instead.
			// Use a fake sessioninfo because only persisted sessions can be refreshed
			// (and to avoid actually setting the refresh flag).
			$sessionInfoCopy = new SessionInfo( $sessionInfo->getPriority(), [
				'persisted' => true,
				'copyFrom' => $sessionInfo,
			] );
			$this->jwtSessionCookieHelper->verifyJwtCookie(
				$request,
				$sessionInfoCopy,
				$this->getJwtCookieOptions(),
				$this->getJwtClaimOverrides( $this->jwtSessionCookieHelper->getJwtCookieSessionExpiration() )
			);
		} catch ( JwtException $e ) {
			$this->logger->info( 'JWT validation failed: ' . $e->getNormalizedMessage(),
				$e->getMessageContext() + [ 'exception' => $e ] + ( $consumer ? $consumer->getLogContext() : [] ) );
			return $this->makeException( 'mwoauth-invalid-authorization-jwt',
				Message::plaintextParam( $e->getMessage() ) );
		}
		if ( $sessionInfoCopy->needsRefresh() ) {
			// Indicate to the request using sessionWasAttachedToRequest() that the JWT would
			// need to be refreshed after verifying the JWT session. A refresh can be triggered
			// when the JWT session cookie is near expiry.
			$sessionInfo = new SessionInfo( $sessionInfo->getPriority(), [
				'metadata' => [ 'refreshJwtCookie' => true ] + $sessionInfo->getProviderMetadata(),
				'copyFrom' => $sessionInfo,
			] );
		}

		return $sessionInfo;
	}

	/**
	 * Determine OAuth version of the request
	 *
	 * @param WebRequest $request
	 * @return int|null if request is not using OAuth header
	 */
	private function getOAuthVersionFromRequest( WebRequest $request ) {
		if ( Utils::hasOAuthHeaders( $request ) ) {
			return Consumer::OAUTH_VERSION_1;
		}
		if ( ResourceServer::isOAuth2Request( $request ) ) {
			return Consumer::OAUTH_VERSION_2;
		}

		return null;
	}

	/**
	 * @param ResourceServer $resourceServer
	 * @param WebRequest $request
	 * @return string
	 * @throws MWOAuthException
	 */
	private function verifyOAuth2Request( ResourceServer $resourceServer, WebRequest $request ) {
		$request = ServerRequest::fromGlobals()->withHeader(
			'authorization',
			$request->getHeader( 'authorization' )
		);

		$response = new Response();
		$valid = false;
		$resourceServer->verify(
			$request,
			$response,
			static function ( ResponseInterface $response ) use ( &$valid ) {
				$valid = true;
				return $response;
			}
		);

		if ( $valid ) {
			return $resourceServer->getAccessTokenId();
		}

		throw new MWOAuthException( MessageValue::new( 'mwoauth-oauth2-invalid-access-token' ) );
	}

	/** @inheritDoc */
	public function mergeMetadata( array $savedMetadata, array $providedMetadata ) {
		// In the unlikely case that we have saved metadata (because someone used OAuth to access
		// some API endpoint that explicitly requested a session save), make sure the 'refreshJwtCookie'
		// flag, which is only meant to be used within the current request, is ignored.
		unset( $savedMetadata['refreshJwtCookie'] );
		return parent::mergeMetadata( $savedMetadata, $providedMetadata );
	}

	/** @inheritDoc */
	public function sessionWasAttachedToRequest( SessionInfo $sessionInfo, WebRequest $request ): void {
		// For the rest of the request lifetime, include the consumer identifiers with all logging
		$consumerKey = $sessionInfo->getProviderMetadata()['consumerKey'] ?? null;
		if ( $consumerKey ) {
			$consumerRepository = OAuthServices::wrap( MediaWikiServices::getInstance() )->getConsumerRepository();
			$consumer = $consumerRepository->getByKey( $consumerKey );
			LoggerFactory::getContext()->add( [
				'context.oauth_consumer_id' => (string)$consumer->getId(),
				'context.oauth_consumer_key' => $consumer->getConsumerKey(),
				'context.oauth_consumer_name' => $consumer->getName(),
				'context.oauth_consumer_version' => $consumer->getVersion(),
			] );
		}

		if ( $this->shouldUseJwtCookie( $sessionInfo )
			&& ( $sessionInfo->getProviderMetadata()['refreshJwtCookie'] ?? false )
		) {
			$this->jwtSessionCookieHelper->setJwtCookie(
				$sessionInfo->getUserInfo()->getUser(),
				$request,
				$this->getJwtCookieOptions(),
				$this->getJwtClaimOverrides( $this->jwtSessionCookieHelper->getJwtCookieSessionExpiration() )
			);
		}
	}

	/** @inheritDoc */
	public function preventSessionsForUser( $username ) {
		$id = Utils::getCentralIdLookup()->centralIdFromName( $username, CentralIdLookup::AUDIENCE_RAW );
		$dbw = Utils::getOAuthDB( DB_PRIMARY );

		$dbw->startAtomic( __METHOD__ );
		try {
			// Remove any approvals for the user's consumers before deleting them
			$dbw->deleteJoin(
				'oauth_accepted_consumer',
				'oauth_registered_consumer',
				'oaac_consumer_id',
				'oarc_id',
				[ 'oarc_user_id' => $id ],
				__METHOD__
			);
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'oauth_registered_consumer' )
				->where( [ 'oarc_user_id' => $id ] )
				->caller( __METHOD__ )
				->execute();

			// Remove any approvals by this user, too
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'oauth_accepted_consumer' )
				->where( [ 'oaac_user_id' => $id ] )
				->caller( __METHOD__ )
				->execute();
		} catch ( DBError $e ) {
			$dbw->rollback( __METHOD__ );
			throw $e;
		}
		$dbw->endAtomic( __METHOD__ );
	}

	/** @inheritDoc */
	public function getVaryHeaders() {
		return [
			'Authorization' => null,
		];
	}

	/**
	 * Fetch the access data, if any, for this user-session
	 * @param UserIdentity|null $userIdentity
	 * @return array|null
	 */
	private function getSessionData( ?UserIdentity $userIdentity = null ) {
		if ( $userIdentity ) {
			$user = User::newFromIdentity( $userIdentity );
			$session = $user->getRequest()->getSession();
			if ( $session->getProvider() === $this &&
				$user->equals( $session->getUser() )
			) {
				return $session->getProviderMetadata();
			}
		} else {
			$session = SessionManager::getGlobalSession();
			if ( $session->getProvider() === $this ) {
				return $session->getProviderMetadata();
			}
		}

		return null;
	}

	/** @inheritDoc */
	public function getAllowedUserRights( SessionBackend $backend ) {
		if ( $backend->getProvider() !== $this ) {
			throw new InvalidArgumentException( 'Backend\'s provider isn\'t $this' );
		}
		$data = $backend->getProviderMetadata();
		if ( $data ) {
			return $this->grantsInfo->getGrantRights( $data['grants'] );
		}

		// Should never happen
		$this->logger->debug( __METHOD__ . ': No provider metadata, returning no rights allowed' );
		return [];
	}

	public function getRestrictions( ?array $data ): ?MWRestrictions {
		if ( $data && isset( $data['restrictions'] ) && is_string( $data['restrictions'] ) ) {
			try {
				return MWRestrictions::newFromJson( $data['restrictions'] );
			} catch ( \InvalidArgumentException ) {
				$this->logger->warning( __METHOD__ . ': Failed to parse restrictions: {restrictions}', [
					'restrictions' => $data['restrictions']
				] );
				return null;
			}
		}
		return null;
	}

	/**
	 * Disable certain API modules when used with OAuth
	 *
	 * @param ApiBase $module
	 * @param UserIdentity $userIdentity
	 * @param string|array &$message
	 * @return bool
	 */
	public function onApiCheckCanExecute( $module, $userIdentity, &$message ) {
		global $wgMWOauthDisabledApiModules;
		if ( !$this->getSessionData( $userIdentity ) ) {
			return true;
		}

		foreach ( $wgMWOauthDisabledApiModules as $badModule ) {
			if ( $module instanceof $badModule ) {
				$message = ApiMessage::create(
					[ 'mwoauth-api-module-disabled', $module->getModuleName() ],
					'mwoauth-api-module-disabled'
				);
				return false;
			}
		}

		return true;
	}

	/**
	 * Record the fact that OAuth was used for anything added to RecentChanges.
	 *
	 * @param RecentChange $rc
	 * @return bool true
	 */
	public function onRecentChange_save( $rc ) {
		$consumerId = $this->getPublicConsumerId( $rc->getPerformerIdentity() );
		if ( $consumerId !== null ) {
			$rc->addTags( Utils::getTagName( $consumerId ) );
		}
		return true;
	}

	/**
	 * Get the consumer ID for change tagging, excluding owner-only and client-credentials consumers.
	 * @param UserIdentity|null $userIdentity
	 * @return int|null
	 */
	protected function getPublicConsumerId( ?UserIdentity $userIdentity = null ) {
		$data = $this->getSessionData( $userIdentity );
		if ( $data && isset( $data['consumerId'] ) &&
			( $data['grantType'] ?? '' ) !== ClientEntity::GRANT_TYPE_CLIENT_CREDENTIALS ) {
			return $data['consumerId'];
		}
		return null;
	}

	/**
	 * Record the fact that OAuth was used for marking an existing RecentChange as patrolled.
	 * (RecentChange::markPatrolled does not use RecentChange::save,
	 * and therefore bypasses our onRecentChange_save hook handler.)
	 *
	 * @param int $rcid
	 * @param User $user
	 * @param bool $wcOnlySysopsCanPatrol
	 * @param bool $auto
	 * @param string[] &$tags
	 *
	 * @return bool true
	 */
	public function onMarkPatrolled(
		$rcid,
		$user,
		$wcOnlySysopsCanPatrol,
		$auto,
		&$tags
	) {
		$consumerId = $this->getPublicConsumerId( $user );
		if ( $consumerId !== null ) {
			$tags[] = Utils::getTagName( $consumerId );
		}
		return true;
	}

	/**
	 * OAuth tokens already protect against CSRF. CSRF tokens are not required.
	 *
	 * @return bool true
	 */
	public function safeAgainstCsrf() {
		return true;
	}

	/**
	 * Should we output a JWT cookie to supplement the information in the access token?
	 */
	private function shouldUseJwtCookie( SessionInfo $sessionInfo ): bool {
		// Use a cookie when JWT cookies are enabled generally, and
		// the consumer uses OAuth 1 (the access token is not readable
		// outside MediaWiki) or is an owner-only consumer (the access
		// token is valid forever so its contents are outdated).
		//
		// Note that we intentionally avoid using parent's useJwtCookie() mechanism.
		// In part because that can't depend on the consumer, in part because it
		// assumes sessions get persisted, but we don't want to persist OAuth
		// sessions (which would lead to unnecessary session writes).
		$providerMetadata = $sessionInfo->getProviderMetadata() ?? [];
		return $this->jwtSessionCookieHelper->useJwtCookie()
			&& $this->config->get( OAuthConfigNames::OAuthUseJwtCookie )
			// Ignore empty session info returned by makeException()
			&& $providerMetadata
			&& ( $providerMetadata['oauthVersion'] === Consumer::OAUTH_VERSION_1
				// owner-only
				|| $providerMetadata['consumerId'] === null );
	}

	protected function getJwtClaimOverrides( int $expirationDuration ): array {
		return [
			'iss' => Utils::getJwtIssuer(),
		] + parent::getJwtClaimOverrides( $expirationDuration );
	}

}

<?php
/**
 * @section LICENSE
 * © 2017 Wikimedia Foundation and contributors
 *
 * @license GPL-2.0-or-later
 *
 * @file
 */

namespace MediaWiki\Extension\OAuth\Tests;

use DateInterval;
use DateTimeImmutable;
use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Config\HashConfig;
use MediaWiki\Config\MultiConfig;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\OAuth\Backend\Consumer;
use MediaWiki\Extension\OAuth\Backend\ConsumerAcceptance;
use MediaWiki\Extension\OAuth\Backend\MWOAuthRequest;
use MediaWiki\Extension\OAuth\Backend\MWOAuthToken;
use MediaWiki\Extension\OAuth\Backend\OAuth1Consumer;
use MediaWiki\Extension\OAuth\Backend\Utils;
use MediaWiki\Extension\OAuth\Control\ConsumerAcceptanceSubmitControl;
use MediaWiki\Extension\OAuth\Control\ConsumerSubmitControl;
use MediaWiki\Extension\OAuth\Entity\AccessTokenEntity;
use MediaWiki\Extension\OAuth\Entity\ClaimEntity;
use MediaWiki\Extension\OAuth\Entity\ClientEntity;
use MediaWiki\Extension\OAuth\Entity\UserEntity;
use MediaWiki\Extension\OAuth\Lib\OAuthSignatureMethodHmacSha1;
use MediaWiki\Extension\OAuth\Lib\OAuthUtil;
use MediaWiki\Extension\OAuth\OAuthConfigNames;
use MediaWiki\Extension\OAuth\OAuthServices;
use MediaWiki\Extension\OAuth\SessionProvider;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\HookContainer\HookRunner;
use MediaWiki\MainConfigNames;
use MediaWiki\MediaWikiServices;
use MediaWiki\Message\Message;
use MediaWiki\RecentChanges\RecentChange;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Request\WebRequest;
use MediaWiki\Rest\Handler;
use MediaWiki\Rest\Hook\HookRunner as RestHookRunner;
use MediaWiki\Rest\LocalizedHttpException;
use MediaWiki\Rest\Module\Module;
use MediaWiki\Rest\RequestData;
use MediaWiki\Session\CookieSessionProvider;
use MediaWiki\Session\Session;
use MediaWiki\Session\SessionInfo;
use MediaWiki\Session\SessionManager;
use MediaWiki\Status\Status;
use MediaWiki\Tests\Mocks\Json\PlainJsonJwtCodec;
use MediaWiki\Tests\Session\SessionProviderTestTrait;
use MediaWiki\User\ActorStore;
use MediaWiki\User\ActorStoreFactory;
use MediaWiki\User\CentralId\CentralIdLookup;
use MediaWiki\User\CentralId\CentralIdLookupFactory;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentityValue;
use MediaWiki\Utils\MWRestrictions;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use TestLogger;
use Wikimedia\LightweightObjectStore\ExpirationAwareness;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\ScopedCallback;
use Wikimedia\TestingAccessWrapper;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\OAuth\SessionProvider
 * @group OAuth
 * @group Database
 * @license GPL-2.0-or-later
 */
class SessionProviderTest extends MediaWikiIntegrationTestCase {
	use SessionProviderTestTrait;

	private LoggerInterface $logger;

	public function setUp(): void {
		$this->overrideConfigValues( [
			'MWOAuthCentralWiki' => WikiMap::getCurrentWikiId(),
			'OAuth2ClientCredentialsOwnerAuthCutover' => '20000101000000',
			'OAuthAutoApprove' => [ [
				'grants' => [ 'mwoauth-authonly', 'mwoauth-authonlyprivate', 'basic' ],
			] ],
		] );
		$this->setGroupPermissions( [
			'user' => [
				'mwoauthproposeconsumer' => true,
				'mwoauthupdateownconsumer' => true,
				'mwoauthmanageconsumer' => true,
			],
		] );

		$this->logger = new TestLogger( true );
	}

	public function testSafeAgainstCsrf() {
		$provider = $this->getMockBuilder( SessionProvider::class )
			->onlyMethods( [] )
			->disableOriginalConstructor()
			->getMock();
		$this->assertTrue( $provider->safeAgainstCsrf() );
	}

	/**
	 * @dataProvider provideOnMarkPatrolledArguments
	 */
	public function testOnMarkPatrolled( $consumerId, $auto, $expectedExtraTag ) {
		$provider = $this->getMockBuilder( SessionProvider::class )
			->onlyMethods( [ 'getPublicConsumerId' ] )
			->disableOriginalConstructor()
			->getMock();
		$provider->expects( $this->once() )
			->method( 'getPublicConsumerId' )
			->willReturn( $consumerId );

		$originalTags = [ 'Unrelated tag' ];
		$tags = $originalTags;

		$provider->onMarkPatrolled( 1, $this->getTestUser()->getUser(), false, $auto, $tags );

		if ( $expectedExtraTag === null ) {
			$this->assertSame( $originalTags, $tags );
		} else {
			$expectedTags = $originalTags;
			$expectedTags[] = $expectedExtraTag;
			$this->assertSame( $expectedTags, $tags );
		}
	}

	public static function provideOnMarkPatrolledArguments() {
		yield 'no consumer, manually patrolled' => [
			null,
			false,
			null,
		];

		yield 'no consumer, automatically patrolled' => [
			null,
			true,
			null,
		];

		yield 'consumer 123, manually patrolled' => [
			123,
			false,
			'OAuth CID: 123',
		];

		yield 'consumer 1234, automatically patrolled' => [
			1234,
			true,
			'OAuth CID: 1234',
		];
	}

	/**
	 * @dataProvider provideOnRecentChangeSave
	 */
	public function testOnRecentChangeSave( $expectedConsumerId ) {
		$provider = $this->getMockBuilder( SessionProvider::class )
			->onlyMethods( [ 'getPublicConsumerId' ] )
			->disableOriginalConstructor()
			->getMock();
		$provider->expects( $this->once() )
			->method( 'getPublicConsumerId' )
			->willReturn( $expectedConsumerId );
		$rc = $this->getMockBuilder( RecentChange::class )
			->onlyMethods( [ 'addTags', 'getPerformerIdentity' ] )
			->getMock();
		$rc->expects( $this->once() )
			->method( 'getPerformerIdentity' )
			->willReturn( $this->getTestUser()->getUser() );

		if ( $expectedConsumerId !== null ) {
			$rc->expects( $this->once() )
				->method( 'addTags' );
		}
		$this->assertTrue( $provider->onRecentChange_save( $rc ) );
	}

	public static function provideOnRecentChangeSave() {
		yield 'no consumer' => [
			null,
		];

		yield 'consumer 123' => [
			123,
		];
	}

	/** @dataProvider provideChangeTagMetadata */
	public function testChangeTags( array $metadata, ?string $expectedTag ) {
		$this->assertChangeTags( $metadata, $expectedTag );
	}

	private function assertChangeTags( array $metadata, ?string $expectedTag ): void {
		$provider = $this->getProvider();
		$user = $this->createMock( User::class );
		$user->method( 'equals' )->with( $user )->willReturn( true );
		$session = $this->createMock( Session::class );
		$session->method( 'getProvider' )->willReturn( $provider );
		$session->method( 'getUser' )->willReturn( $user );
		$session->method( 'getProviderMetadata' )->willReturn( $metadata );
		$request = $this->createMock( WebRequest::class );
		$request->method( 'getSession' )->willReturn( $session );
		$user->method( 'getRequest' )->willReturn( $request );

		$rc = $this->createMock( RecentChange::class );
		$rc->method( 'getPerformerIdentity' )->willReturn( $user );
		if ( $expectedTag === null ) {
			$rc->expects( $this->never() )->method( 'addTags' );
		} else {
			$rc->expects( $this->once() )->method( 'addTags' )->with( $expectedTag );
		}
		$provider->onRecentChange_save( $rc );

		$tags = [ 'Unrelated tag' ];
		$provider->onMarkPatrolled( 1, $user, false, false, $tags );
		$this->assertSame( $expectedTag === null ? [ 'Unrelated tag' ] : [ 'Unrelated tag', $expectedTag ], $tags );
	}

	public static function provideChangeTagMetadata(): iterable {
		yield 'client credentials' => [
			[ 'consumerId' => 123, 'grantType' => ClientEntity::GRANT_TYPE_CLIENT_CREDENTIALS ], null,
		];
		yield 'authorization code' => [
			[ 'consumerId' => 123, 'grantType' => ClientEntity::GRANT_TYPE_AUTHORIZATION_CODE ], 'OAuth CID: 123',
		];
		yield 'refresh token' => [
			[ 'consumerId' => 123, 'grantType' => ClientEntity::GRANT_TYPE_REFRESH_TOKEN ], 'OAuth CID: 123',
		];
		yield 'owner only' => [ [ 'consumerId' => null, 'grantType' => 'owner_only' ], null ];
		yield 'legacy metadata' => [ [ 'consumerId' => 123 ], 'OAuth CID: 123' ];
		yield 'unknown grant type' => [ [ 'consumerId' => 123, 'grantType' => null ], 'OAuth CID: 123' ];
	}

	public function testBasics() {
		$provider = $this->getProvider();

		$this->assertInstanceOf( SessionProvider::class, $provider );
		$this->assertFalse( $provider->persistsSessionId() );
		$this->assertFalse( $provider->canChangeUser() );

		$this->assertNull( $provider->newSessionInfo() );
		$this->assertNull( $provider->newSessionInfo( 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' ) );
	}

	private function getProvider() {
		$manager = new SessionManager(
			new MultiConfig( [ $this->getConfig(), $this->getServiceContainer()->getMainConfig() ] ),
			new NullLogger,
			$this->getServiceContainer()->getCentralIdLookup(),
			$this->getServiceContainer()->getCentralIdLookupFactory()->getLocalLookup(),
			$this->getServiceContainer()->getHookContainer(),
			$this->getServiceContainer()->getObjectFactory(),
			$this->getServiceContainer()->getProxyLookup(),
			$this->getServiceContainer()->getUrlUtils(),
			$this->getServiceContainer()->getUserNameUtils(),
			$this->getServiceContainer()->getSessionStore()
		);

		$this->setService( 'SessionManager', $manager );
		// Use PlainJsonJwtCodec mock so we don't run into JWT handling errors
		$this->setService( 'JwtCodec', new PlainJsonJwtCodec() );

		return $manager->getProvider( SessionProvider::class );
	}

	private function getConfig() {
		global $wgSessionProviders;

		$emptySessionProvider = array_filter(
			$wgSessionProviders,
			static fn ( $spec ) => $spec['class'] === CookieSessionProvider::class
		);
		$sessionProviders = [
				SessionProvider::class => [
					'class' => SessionProvider::class,
					'args' => [ [ 'priority' => 40,
						'sessionCookieOptions' => [],
						'isApiRequest' => true,
					] ],
					'services' => [ 'BlockManager', 'GrantsInfo' ],
				],
			] + $emptySessionProvider;

		return new HashConfig( [
			MainConfigNames::CookiePrefix => 'wgCookiePrefix',
			MainConfigNames::BlockDisablesLogin => false,
			MainConfigNames::SessionProviders => $sessionProviders,
			MainConfigNames::SessionCookieJwtExpiration => 10,
			MainConfigNames::SecretKey => 'secret',
			MainConfigNames::JwtSessionCookieIssuer => 'http://example.org',
		] );
	}

	public function testProvideSessionInfoWithoutRequestHeaders() {
		$request = new FauxRequest;
		$provider = $this->getProvider();

		// With an empty fake request above, we won't be able to get a SessionInfo object here since
		// we can't figure out the OAuth protocol version in ::provideSessionInfo(). Figuring out the
		// OAth version needs looking at the request headers and non is available for this request.
		$this->assertNull( $provider->provideSessionInfo( $request ) );
	}

	public function testOAuth1ProvideSessionInfoWithJwtCookie() {
		$centralIdMap = &$this->mockCentralIdLookup();

		$config = $this->getConfig();
		$config->set( MainConfigNames::UseSessionCookieJwt, true );
		$config->set( OAuthConfigNames::OAuthUseJwtCookie, true );
		$startTime = 1_000_000;
		ConvertibleTimestamp::setFakeTime( $startTime );
		$jwtExpiry = $config->get( MainConfigNames::SessionCookieJwtExpiration );
		// Let's ensure this issuer matches with wgMWOAuthCentralWiki which happens to
		// be a wiki ID and must match whatever URL we set here.
		$issuer = $this->getServiceContainer()->getUrlUtils()->getCanonicalServer();

		$defaultClaims = [
			'jti' => 'random123',
			'iss' => $issuer,
			'sxp' => $startTime + $jwtExpiry,
			'sub' => 'mw:mock::123',
		];

		$provider = $this->getProvider();
		$this->initProvider( $provider, $this->logger, $config, $this->getServiceContainer()->getSessionManager() );

		$user = $this->getTestSysop()->getUser();
		$centralIdMap = [ $user->getName() => 123 ];

		$consumer = $this->createOAuth1Consumer( $user );
		// Create a new request token in preparation to authorize the consumer.
		$requestToken = Utils::newMWOAuthDataStore()->new_request_token( $consumer );
		$accessToken = $this->approveAndAuthorizeOAuth1Consumer( $consumer, $requestToken );

		// User with mismatching issuer
		$info = $provider->provideSessionInfo(
			$this->getRequestForOAuth1( [ 'iss' => 'http://evil.com' ] + $defaultClaims, $consumer, $accessToken )
		);
		// avoid printing a hundred-line diff when this assertion fails
		$this->assertNotNull( $info?->__toString() );
		$this->assertSame(
			[
				[ LogLevel::DEBUG, 'OAuth request for consumer {consumer_key} by user {user}' ],
				[ LogLevel::INFO, 'JWT validation failed: JWT error: wrong issuer' ],
			],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();

		// Anon JWT for non-anon user
		$info = $provider->provideSessionInfo( $this->getRequestForOAuth1(
			[ 'sub' => 'mw:' . SessionManager::JWT_SUB_ANON ] + $defaultClaims,
			$consumer,
			$accessToken
		) );
		$this->assertInstanceOf( SessionInfo::class, $info );
		$this->assertNotNull( $info?->__toString() );
		$this->assertNotEmpty( $info->getId() );
		$this->assertSame(
			[
				[ LogLevel::DEBUG, 'OAuth request for consumer {consumer_key} by user {user}' ],
				[ LogLevel::INFO, 'JWT validation failed: JWT error: wrong subject' ],
			],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();

		// User with valid JWT
		$info = $provider->provideSessionInfo( $this->getRequestForOAuth1( $defaultClaims, $consumer, $accessToken ) );
		$this->assertNotNull( $info?->__toString() );
		$this->assertNotEmpty( $info->getId() );
		$this->assertNotNull( $info->getUserInfo() );
		$this->assertSame( $user->getName(), $info->getUserInfo()->getName() );
		$this->assertTrue( $info->getUserInfo()->isVerified() );
		$this->assertFalse( $info->needsRefresh() );
		$this->assertFalse( $info->forceHTTPS() );
		$this->assertSame(
			[
				[ LogLevel::DEBUG, 'OAuth request for consumer {consumer_key} by user {user}' ],
			],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();

		// near-expired JWT
		ConvertibleTimestamp::setFakeTime( $startTime + $jwtExpiry - 1 );
		$info = $provider->provideSessionInfo( $this->getRequestForOAuth1( $defaultClaims, $consumer, $accessToken ) );
		$this->assertNotNull( $info );
		$this->assertTrue( $info->getProviderMetadata()['refreshJwtCookie'] );
		$this->assertSame(
			[
				[ LogLevel::DEBUG, 'OAuth request for consumer {consumer_key} by user {user}' ],
			],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();

		// JWT with valid hard-expiry
		ConvertibleTimestamp::setFakeTime( $startTime );
		$info = $provider->provideSessionInfo( $this->getRequestForOAuth1( $defaultClaims + [
				'exp' => $startTime + $jwtExpiry + ExpirationAwareness::TTL_MINUTE,
			], $consumer, $accessToken ) );
		$this->assertNotNull( $info );
		$this->assertNotNull( $info->getUserInfo() );
		$this->assertSame( $user->getName(), $info->getUserInfo()->getName() );
		$this->assertSame(
			[ [ LogLevel::DEBUG, 'OAuth request for consumer {consumer_key} by user {user}' ] ],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();

		// JWT with expired hard-expiry
		ConvertibleTimestamp::setFakeTime( $startTime + $jwtExpiry + ExpirationAwareness::TTL_MINUTE + 1 );
		$info = $provider->provideSessionInfo( $this->getRequestForOAuth1( $defaultClaims + [
				'exp' => $startTime + $jwtExpiry + ExpirationAwareness::TTL_MINUTE,
			], $consumer, $accessToken ) );
		$this->assertNotNull( $info?->__toString() );
		$this->assertSame(
			[
				[ LogLevel::DEBUG, 'OAuth request for consumer {consumer_key} by user {user}' ],
				[ LogLevel::INFO, 'JWT validation failed: The token is expired' ],
			],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();
	}

	public function testOAuth2OwnerOnlyProvideSessionInfoWithJwtCookie() {
		$centralIdMap = &$this->mockCentralIdLookup();

		$config = $this->getConfig();
		// Let's ensure this issuer matches with wgMWOAuthCentralWiki which happens to
		// be a wiki ID and must match whatever URL we set here.
		$issuer = $this->getServiceContainer()->getUrlUtils()->getCanonicalServer();
		$config->set( MainConfigNames::UseSessionCookieJwt, true );
		$config->set( OAuthConfigNames::OAuthUseJwtCookie, true );
		$config->set( MainConfigNames::CanonicalServer, $issuer );
		$startTime = 1_000_000;
		ConvertibleTimestamp::setFakeTime( $startTime );
		$jwtExpiry = $config->get( MainConfigNames::SessionCookieJwtExpiration );

		$defaultClaims = [
			'jti' => 'random123',
			'iss' => $issuer,
			'sxp' => $startTime + $jwtExpiry,
			'sub' => 'mw:mock::123',
		];

		$provider = $this->getProvider();
		$this->initProvider( $provider, $this->logger, $config, $this->getServiceContainer()->getSessionManager() );

		$user = $this->getTestSysop()->getUser();
		$centralIdMap = [ $user->getName() => 123 ];

		$status = $this->createOAuth2OwnerOnlyConsumer( $user );
		$accessToken = $status->getValue()['result']['accessToken'];

		// User with mismatching issuer
		$info = $provider->provideSessionInfo(
			$this->getRequestForOAuth2( [ 'iss' => 'http://evil.com' ] + $defaultClaims,
				(string)$accessToken
			)
		);
		// avoid printing a hundred-line diff when this assertion fails
		$this->assertNotNull( $info?->__toString() );
		$this->assertSame(
			[
				[ LogLevel::DEBUG, 'OAuth request for consumer {consumer_key} by user {user}' ],
				[ LogLevel::INFO, 'JWT validation failed: JWT error: wrong issuer' ],
			],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();

		// Anon JWT for non-anon user
		$info = $provider->provideSessionInfo( $this->getRequestForOAuth2(
			[ 'sub' => 'mw:' . SessionManager::JWT_SUB_ANON ] + $defaultClaims,
			$accessToken
		) );
		$this->assertInstanceOf( SessionInfo::class, $info );
		$this->assertNotNull( $info?->__toString() );
		$this->assertNotEmpty( $info->getId() );
		$this->assertSame(
			[
				[ LogLevel::DEBUG, 'OAuth request for consumer {consumer_key} by user {user}' ],
				[ LogLevel::INFO, 'JWT validation failed: JWT error: wrong subject' ],
			],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();

		// User with valid JWT
		$info = $provider->provideSessionInfo( $this->getRequestForOAuth2( $defaultClaims, $accessToken ) );
		$this->assertNotNull( $info?->__toString() );
		$this->assertNotEmpty( $info->getId() );
		$this->assertNotNull( $info->getUserInfo() );
		$this->assertSame( $user->getName(), $info->getUserInfo()->getName() );
		$this->assertTrue( $info->getUserInfo()->isVerified() );
		$this->assertFalse( $info->needsRefresh() );
		$this->assertFalse( $info->forceHTTPS() );
		$this->assertSame(
			[
				[ LogLevel::DEBUG, 'OAuth request for consumer {consumer_key} by user {user}' ],
			],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();

		// near-expired JWT
		ConvertibleTimestamp::setFakeTime( $startTime + $jwtExpiry - 1 );
		$info = $provider->provideSessionInfo( $this->getRequestForOAuth2( $defaultClaims, $accessToken ) );
		$this->assertNotNull( $info );
		$this->assertTrue( $info->getProviderMetadata()['refreshJwtCookie'] );
		$this->assertSame(
			[
				[ LogLevel::DEBUG, 'OAuth request for consumer {consumer_key} by user {user}' ],
			],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();

		// JWT with valid hard-expiry
		ConvertibleTimestamp::setFakeTime( $startTime );
		$info = $provider->provideSessionInfo( $this->getRequestForOAuth2( $defaultClaims + [
				'exp' => $startTime + $jwtExpiry + ExpirationAwareness::TTL_MINUTE,
			], $accessToken ) );
		$this->assertNotNull( $info );
		$this->assertNotNull( $info->getUserInfo() );
		$this->assertSame( $user->getName(), $info->getUserInfo()->getName() );
		$this->assertSame(
			[ [ LogLevel::DEBUG, 'OAuth request for consumer {consumer_key} by user {user}' ] ],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();

		// JWT with expired hard-expiry
		ConvertibleTimestamp::setFakeTime( $startTime + $jwtExpiry + ExpirationAwareness::TTL_MINUTE + 1 );
		$info = $provider->provideSessionInfo( $this->getRequestForOAuth2( $defaultClaims + [
				'exp' => $startTime + $jwtExpiry + ExpirationAwareness::TTL_MINUTE,
			], $accessToken ) );
		$this->assertNotNull( $info?->__toString() );
		$this->assertSame(
			[
				[ LogLevel::DEBUG, 'OAuth request for consumer {consumer_key} by user {user}' ],
				[ LogLevel::INFO, 'JWT validation failed: The token is expired' ],
			],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();
	}

	/**
	 * OAuth2 non-owner-only consumers shouldn't emit a JWT session cookie.
	 */
	public function testOAuth2SessionProviderDoesNotEmitJwtCookie() {
		$centralIdMap = &$this->mockCentralIdLookup();

		$config = $this->getConfig();
		// Let's ensure this issuer matches with wgMWOAuthCentralWiki which happens to
		// be a wiki ID and must match whatever URL we set here.
		$issuer = $this->getServiceContainer()->getUrlUtils()->getCanonicalServer();
		$config->set( MainConfigNames::UseSessionCookieJwt, true );
		$config->set( OAuthConfigNames::OAuthUseJwtCookie, true );
		$config->set( MainConfigNames::CanonicalServer, $issuer );

		$provider = $this->getProvider();
		$this->initProvider( $provider, $this->logger, $config, $this->getServiceContainer()->getSessionManager() );

		$user = $this->getTestSysop()->getUser();
		$centralIdMap = [ $user->getName() => 123 ];

		// Since this is a non-owner-only OAuth2 consumer, we'll need to
		// approve and authorize it.
		$status = $this->createOAuth2Consumer( $user );

		/** @var ClientEntity $consumer */
		$consumer = $status->getValue()['result']['consumer'];
		$context = RequestContext::getMain();
		// Create a new request token in preparation to authorize the consumer.
		$requestToken = Utils::newMWOAuthDataStore()->new_request_token( $consumer );
		$cmrAc = new ConsumerAcceptanceSubmitControl( $context, [], $this->getDb(), $consumer->getOAuthVersion() );
		$cmrAc->registerValidators( [] );
		$cmrAc->setInputParameters( [
			'client_id' => $consumer->getConsumerKey(),
			'requestToken' => $requestToken->key,
			'confirmUpdate' => false,
			'action' => 'accept',
		] );

		// Approve the OAuth2 consumer
		$status = $cmrAc->submit();
		// Should pass if the consumer was approved successfully.
		$this->assertStatusGood( $status );

		$cmrAc = OAuthServices::wrap( $this->getServiceContainer() )
			->getConsumerAcceptanceRepository()
			->getById( $consumer->getId() );
		$accessTokenRepo = OAuthServices::wrap( $this->getServiceContainer() )->getAccessTokenRepository();
		/** @var AccessTokenEntity $accessToken */
		$accessToken = $accessTokenRepo->getNewToken( $consumer, $consumer->getScopes(), $cmrAc->getUserId() );
		$accessToken->setExpiryDateTime( ( new DateTimeImmutable() )->add(
			new DateInterval( 'PT1H' )
		) );
		$accessToken->setPrivateKeyFromConfig();
		$accessToken->setIdentifier( bin2hex( random_bytes( 40 ) ) );
		$accessToken->setUserIdentifier( $cmrAc->getUserId() );
		$accessTokenRepo->persistNewAccessToken( $accessToken );

		$requestOAuth2 = $this->getOAuth2RequestWithNoJwtHeader( $accessToken );
		$responseOAuth2 = $requestOAuth2->response();
		$this->assertArrayNotHasKey( 'sessionJwt', $responseOAuth2->getCookies() );

		$info = $provider->provideSessionInfo( $requestOAuth2 );
		$info->getProvider()->sessionWasAttachedToRequest( $info, $requestOAuth2 );

		$responseOAuth2 = RequestContext::getMain()->getRequest()->response();
		// OAuth2 non-owner-only consumers shouldn't emit a `sessionJwt` cookie.
		$this->assertArrayNotHasKey( 'sessionJwt', $responseOAuth2->getCookies() );
	}

	/** @dataProvider provideOAuth2TokenGrantTypes */
	public function testOAuth2ClientCredentialsOwnerAuthProvideSessionInfo( array $allowedGrants, string $grantType ) {
		$centralIdMap = &$this->mockCentralIdLookup();

		$config = $this->getConfig();
		$config->set( MainConfigNames::UseSessionCookieJwt, false );
		$config->set( OAuthConfigNames::OAuthUseJwtCookie, false );
		$config->set(
			MainConfigNames::CanonicalServer,
			$this->getServiceContainer()->getUrlUtils()->getCanonicalServer()
		);

		$provider = $this->getProvider();
		$this->initProvider( $provider, $this->logger, $config, $this->getServiceContainer()->getSessionManager() );

		$user = $this->getTestSysop()->getUser();
		$centralIdMap = [ $user->getName() => 123 ];

		$status = $this->createOAuth2ClientCredentialsOwnerAuthConsumer( $user );
		/** @var ClientEntity $consumer */
		$consumer = $status->getValue()['result']['consumer'];
		// Existing clients can allow multiple grants even though new registrations cannot.
		$consumerRepository = OAuthServices::wrap( $this->getServiceContainer() )->getConsumerRepository();
		$consumer = $consumerRepository->getById( $consumer->getId(), IDBAccessObject::READ_LATEST );
		$consumer->setField( 'oauth2GrantTypes', $allowedGrants );
		$consumerRepository->save( $consumer );
		$this->assertFalse( $consumer->getOwnerOnly() );
		$this->assertTrue( $consumer->clientCredentialsAuthenticateAsOwner() );

		$accessTokenRepo = OAuthServices::wrap( $this->getServiceContainer() )->getAccessTokenRepository();
		/** @var AccessTokenEntity $accessToken */
		$accessToken = $accessTokenRepo->getNewToken( $consumer, $consumer->getScopes(), $consumer->getUserId() );
		$accessToken->setExpiryDateTime( ( new DateTimeImmutable() )->add(
			new DateInterval( 'PT1H' )
		) );
		$accessToken->setPrivateKeyFromConfig();
		$accessToken->setIdentifier( bin2hex( random_bytes( 40 ) ) );
		$accessToken->setUserIdentifier( $consumer->getUserId() );
		$accessToken->addClaim( new ClaimEntity( 'grant_type', $grantType ) );
		$accessTokenRepo->persistNewAccessToken( $accessToken );

		$info = $provider->provideSessionInfo( $this->getOAuth2RequestWithNoJwtHeader( (string)$accessToken ) );
		$this->assertInstanceOf( SessionInfo::class, $info );
		$this->assertNotNull( $info->getUserInfo() );
		$this->assertSame( $user->getName(), $info->getUserInfo()->getName() );
		$this->assertSame( $consumer->getId(), $info->getProviderMetadata()['consumerId'] );
		$this->assertSame( $grantType, $info->getProviderMetadata()['grantType'] );
		$this->assertChangeTags(
			$info->getProviderMetadata(),
			$grantType === ClientEntity::GRANT_TYPE_CLIENT_CREDENTIALS
				? null : Utils::getTagName( $consumer->getId() )
		);
		$this->assertSame(
			[ [ LogLevel::DEBUG, 'OAuth request for consumer {consumer_key} by user {user}' ] ],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();

		$consumerAcceptanceRepository = OAuthServices::wrap( MediaWikiServices::getInstance() )
			->getConsumerAcceptanceRepository();
		$acceptance = $consumerAcceptanceRepository->getByUserConsumerWiki(
			UserEntity::newFromMWUser( $consumer->getUser() ),
			$consumer,
			$consumer->getWiki(),
			0,
		);
		$this->assertInstanceOf( ConsumerAcceptance::class, $acceptance );
		$acceptance->delete( $this->getDb() );

		$info = $provider->provideSessionInfo( $this->getOAuth2RequestWithNoJwtHeader( (string)$accessToken ) );
		$this->assertNotNull( $info?->__toString() );
		$this->assertSame(
			[ [ LogLevel::INFO, 'Bad OAuth request from {ip}' ] ],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();
	}

	public static function provideOAuth2TokenGrantTypes(): iterable {
		yield 'client credentials only' => [
			[ ClientEntity::GRANT_TYPE_CLIENT_CREDENTIALS ], ClientEntity::GRANT_TYPE_CLIENT_CREDENTIALS,
		];
		$mixedGrants = [
			ClientEntity::GRANT_TYPE_CLIENT_CREDENTIALS,
			ClientEntity::GRANT_TYPE_AUTHORIZATION_CODE,
			ClientEntity::GRANT_TYPE_REFRESH_TOKEN,
		];
		foreach ( $mixedGrants as $grantType ) {
			yield 'mixed grants: ' . $grantType => [ $mixedGrants, $grantType ];
		}
	}

	#[\NoDiscard]
	private function scopedSetService( string $name, object $service ): ScopedCallback {
		$original = $this->getServiceContainer()->get( $name );
		$this->setService( $name, $service );
		return new ScopedCallback( function () use ( $original, $name ) {
			$this->setService( $name, $original );
		} );
	}

	/**
	 * @return string Access token
	 */
	private function createConsumerOnAnotherWiki( string $username ): string {
		// In a real-world scenario, this consumer would be created on another wiki, where the user
		// would be registered. To create it on *this* wiki in the test, mock a registered User object
		// with the same name.
		$mockUser = $this->createMock( User::class );
		$mockUser->method( 'getId' )->willReturn( 999 );
		$mockUser->method( 'isRegistered' )->willReturn( true );
		$mockUser->method( 'getName' )->willReturn( $username );
		$mockUser->method( 'isEmailConfirmed' )->willReturn( true );
		$mockUser->method( 'getEmail' )->willReturn( 'owner@wiki.domain' );

		// We need a more thorough mock than in other tests to allow operations using the mock User object to succeed
		$lookup = $this->createMock( CentralIdLookup::class );
		$lookup->method( 'getScope' )->willReturn( 'mock:' );
		$lookup->method( 'getProviderId' )->willReturn( 'mock' );
		$lookup->method( 'lookupOwnedUserNames' )->willReturn( [ $username => 456 ] );
		$lookup->method( 'centralIdFromName' )->willReturn( 456 );
		$lookup->method( 'centralIdFromLocalUser' )->willReturn( 456 );
		$lookup->method( 'nameFromCentralId' )->willReturn( $username );
		$lookup->method( 'localUserFromCentralId' )->willReturn( UserIdentityValue::newRegistered( 999, $username ) );
		$lookup->method( 'isAttached' )->willReturn( true );
		$lookup->method( 'isOwned' )->willReturn( true );
		$reset[] = $this->scopedSetService( 'CentralIdLookup', $lookup );

		$lookupFactory = $this->createMock( CentralIdLookupFactory::class );
		$lookupFactory->method( 'getLookup' )->willReturn( $lookup );
		$reset[] = $this->scopedSetService( 'CentralIdLookupFactory', $lookupFactory );

		// Ensure that registering the consumer doesn't create broken actor entries
		$reset[] = $this->scopedSetService( 'ActorStore', $this->createMock( ActorStore::class ) );
		$reset[] = $this->scopedSetService( 'ActorStoreFactory', $this->createMock( ActorStoreFactory::class ) );

		$status = $this->createOAuth2OwnerOnlyConsumer( $mockUser );
		$accessToken = $status->getValue()['result']['accessToken'];
		return $accessToken;
	}

	/**
	 * This should work with any kind of consumer. The test uses OAuth 2 owner-only to keep things simple.
	 */
	public function testAutocreateFromSession() {
		$config = $this->getConfig();
		// Let's ensure this issuer matches with wgMWOAuthCentralWiki which happens to
		// be a wiki ID and must match whatever URL we set here.
		$issuer = $this->getServiceContainer()->getUrlUtils()->getCanonicalServer();
		$config->set( MainConfigNames::UseSessionCookieJwt, false );
		$config->set( OAuthConfigNames::OAuthUseJwtCookie, false );
		$config->set( MainConfigNames::CanonicalServer, $issuer );

		$username = __METHOD__;
		$unregisteredUser = User::newFromName( $username );
		$this->assertFalse( $unregisteredUser->isRegistered() );

		$accessToken = $this->createConsumerOnAnotherWiki( $username );

		// Now mock an owned, non-attached user.
		$lookup = $this->createMock( CentralIdLookup::class );
		$lookup->method( 'getScope' )->willReturn( 'mock:' );
		$lookup->method( 'getProviderId' )->willReturn( 'mock' );
		$lookup->method( 'lookupOwnedUserNames' )->willReturn( [ $username => 456 ] );
		$lookup->method( 'centralIdFromName' )->willReturn( 456 );
		$lookup->method( 'centralIdFromLocalUser' )->willReturn( 0 );
		$lookup->method( 'nameFromCentralId' )->willReturn( $username );
		$lookup->method( 'localUserFromCentralId' )->willReturn( null );
		$lookup->method( 'isAttached' )->willReturn( false );
		$lookup->method( 'isOwned' )->willReturn( true );
		$this->setService( 'CentralIdLookup', $lookup );

		$lookupFactory = $this->createMock( CentralIdLookupFactory::class );
		$lookupFactory->method( 'getLookup' )->willReturn( $lookup );
		$this->setService( 'CentralIdLookupFactory', $lookupFactory );

		$provider = $this->getProvider();
		$this->initProvider( $provider, $this->logger, $config, $this->getServiceContainer()->getSessionManager() );

		$requestOAuth2 = $this->getOAuth2RequestWithNoJwtHeader( $accessToken );

		$info = $provider->provideSessionInfo( $requestOAuth2 );
		$this->assertNotNull( $info?->__toString() );
		$this->assertNotNull( $info->getUserInfo() );
		$this->assertSame( $username, $info->getUserInfo()->getName() );
		$this->assertTrue( $info->getUserInfo()->isVerified() );
		$this->assertSame(
			[
				[ LogLevel::DEBUG, 'OAuth request for missing local user {user}, will be autocreated later' ],
				[ LogLevel::DEBUG, 'OAuth request for consumer {consumer_key} by user {user}' ],
			],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();

		$sessionUser = $requestOAuth2->getSession()->getUser();
		$this->assertTrue( $sessionUser->equals( $unregisteredUser ) );
		$this->assertFalse( $sessionUser->isRegistered() );
	}

	/**
	 * OAuth1 consumers and OAuth2 owner-only consumers should emit
	 * a JWT session cookie.
	 */
	public function testSessionProviderEmitsJwtCookie() {
		$centralIdMap = &$this->mockCentralIdLookup();

		$config = $this->getConfig();
		$config->set( MainConfigNames::UseSessionCookieJwt, true );
		$config->set( OAuthConfigNames::OAuthUseJwtCookie, true );
		$config->set(
			MainConfigNames::CanonicalServer,
			$this->getServiceContainer()->getUrlUtils()->getCanonicalServer()
		);

		$provider = $this->getProvider();
		$this->initProvider(
			$provider,
			new TestLogger( true ),
			$config,
			$this->getServiceContainer()->getSessionManager()
		);

		$user = $this->getTestSysop()->getUser();
		$centralIdMap = [ $user->getName() => 123 ];

		// -- OAuth1 emission of sessionJwt cookie --
		$consumer = $this->createOAuth1Consumer( $user );
		// Create a new request token in preparation to authorize the consumer.
		$requestToken = Utils::newMWOAuthDataStore()->new_request_token( $consumer );
		$accessToken = $this->approveAndAuthorizeOAuth1Consumer( $consumer, $requestToken );

		// Confirm we don't have any sessionJwt set by now.
		$requestOAuth1 = $this->getOAuth1RequestWithNoJwtHeader( $consumer, $accessToken );
		$responseOAuth1 = $requestOAuth1->response();
		$this->assertArrayNotHasKey( 'sessionJwt', $responseOAuth1->getCookies() );

		$info = $provider->provideSessionInfo( $requestOAuth1 );
		$info->getProvider()->sessionWasAttachedToRequest( $info, $requestOAuth1 );

		$responseOAuth1 = RequestContext::getMain()->getRequest()->response();
		$this->assertArrayHasKey( 'sessionJwt', $responseOAuth1->getCookies() );

		// -- OAuth2-owner-only emission of sessionJwt cookie --
		$status = $this->createOAuth2OwnerOnlyConsumer( $user );
		$accessToken = $status->getValue()['result']['accessToken'];

		$requestOAuth2 = $this->getOAuth2RequestWithNoJwtHeader( $accessToken );
		$responseOAuth2 = $requestOAuth2->response();
		$this->assertArrayNotHasKey( 'sessionJwt', $responseOAuth2->getCookies() );

		$info = $provider->provideSessionInfo( $requestOAuth2 );
		$info->getProvider()->sessionWasAttachedToRequest( $info, $requestOAuth2 );

		$responseOAuth2 = RequestContext::getMain()->getRequest()->response();
		$this->assertArrayHasKey( 'sessionJwt', $responseOAuth2->getCookies() );
	}

	public function testProvideSessionInfoWithBadRequest() {
		$centralIdMap = &$this->mockCentralIdLookup();

		$config = $this->getConfig();
		$config->set( MainConfigNames::UseSessionCookieJwt, true );
		$config->set( OAuthConfigNames::OAuthUseJwtCookie, true );

		$provider = $this->getProvider();
		$this->initProvider( $provider, $this->logger, $config, $this->getServiceContainer()->getSessionManager() );

		$user = $this->getTestSysop()->getUser();
		$centralIdMap = [ $user->getName() => 123 ];

		$consumer = $this->createOAuth1Consumer( $user );
		// Create a new request token in preparation to authorize the consumer.
		$requestToken = Utils::newMWOAuthDataStore()->new_request_token( $consumer );
		$accessToken = $this->approveAndAuthorizeOAuth1Consumer( $consumer, $requestToken );

		$request = new FauxRequest();
		// This request doesn't have sufficient request headers, but at least it has a header
		// to detect the protocol version, which is enough to test a bad request path for OAuth1.
		// The request doesn't have an OAuth signature, so it's a bad request during validation.
		$request->setHeader(
			'Authorization',
			'OAuth oauth_version="1.0", oauth_signature_method="HMAC-SHA1",' .
			'oauth_consumer_key="' . $consumer->getConsumerKey() . '", oauth_token="' . $accessToken->key . '"'
		);

		$info = $provider->provideSessionInfo( $request );
		$this->assertNotNull( $info?->__toString() );
		$this->assertSame(
			[ [ LogLevel::INFO, 'Bad OAuth request from {ip}' ] ],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();

		// OAuth2 owner-only
		$this->createOAuth2OwnerOnlyConsumer( $user );

		$request = new FauxRequest();
		$request->setHeader( 'Authorization', 'Bearer badtoken' );
		$info = $provider->provideSessionInfo( $request );

		$this->assertNotNull( $info?->__toString() );
		$this->assertSame(
			[ [ LogLevel::INFO, 'Bad OAuth request from {ip}' ] ],
			$this->logger->getBuffer()
		);
		$this->logger->clearBuffer();
	}

	/**
	 * Make the wiki private, create a page, and send an OAuth header with a
	 * template call for that page in oauth_version. The session provider
	 * fails the request in hooks that run before the read check.
	 */
	private function provideSessionInfoForTemplateCallInVersion(): HookContainer {
		$this->setGroupPermissions( '*', 'read', false );
		$this->overrideConfigValue( MainConfigNames::WhitelistRead, [] );
		$this->editPage( 'Private page', 'PRIVATE-PAGE-MARKER' );

		$request = new FauxRequest();
		$request->setRequestURL( '/w/api.php' );
		$request->setHeader( 'Authorization', 'OAuth oauth_version="{{:Private page}}"' );
		// OAuth reads the header fields from the main request
		RequestContext::getMain()->setRequest( $request );

		$provider = $this->getProvider();
		$this->assertNotNull( $provider->provideSessionInfo( $request ) );
		return TestingAccessWrapper::newFromObject( $provider )->hookContainer;
	}

	public function testInvalidVersionIsNotParsedInApiError() {
		$hookContainer = $this->provideSessionInfoForTemplateCallInVersion();

		$context = new RequestContext();
		$context->setRequest( new FauxRequest( [ 'action' => 'query' ] ) );
		$main = new ApiMain( $context, true );
		try {
			( new HookRunner( $hookContainer ) )->onApiBeforeMain( $main );
			$this->fail( 'Expected ApiUsageException' );
		} catch ( ApiUsageException $e ) {
			$text = Message::newFromSpecifier( $e->getStatusValue()->getMessages()[0] )
				->inLanguage( 'en' )->text();
		}
		$this->assertStringContainsString( "OAuth version '{{:Private page}}' not supported", $text );
		$this->assertStringNotContainsString( 'PRIVATE-PAGE-MARKER', $text );
	}

	public function testInvalidVersionIsNotParsedInRestError() {
		$hookContainer = $this->provideSessionInfoForTemplateCallInVersion();

		$error = null;
		( new RestHookRunner( $hookContainer ) )->onRestCheckCanExecute(
			$this->createMock( Module::class ),
			$this->createMock( Handler::class ),
			'/v1/page/Main_Page',
			new RequestData(),
			$error
		);
		$this->assertInstanceOf( LocalizedHttpException::class, $error );
		$text = $this->getServiceContainer()->getMessageFormatterFactory()
			->getTextFormatter( 'en' )->format( $error->getMessageValue() );
		$this->assertStringContainsString( "OAuth version '{{:Private page}}' not supported", $text );
		$this->assertStringNotContainsString( 'PRIVATE-PAGE-MARKER', $text );
	}

	private function &mockCentralIdLookup(): array {
		// stops Echo from breaking the tests
		$this->clearHook( 'UserSaveSettings' );

		$centralIdMap = [];
		// the class is abstract but the mocked methods aren't and that apparently breaks createNoOpAbstractMock
		$lookup = $this->createNoOpMock( CentralIdLookup::class,
			[ 'lookupOwnedUserNames', 'centralIdFromName', 'getScope', 'getProviderId' ] );
		$lookup->method( 'lookupOwnedUserNames' )->willReturnCallback(
			static function ( $nameToId ) use ( &$centralIdMap ) {
				return array_intersect_key( $centralIdMap, $nameToId );
			}
		);
		// Called via User::setEmail() since core change I0eed32e6bbf3
		$lookup->method( 'centralIdFromName' )->willReturnCallback(
			static function ( $name ) use ( &$centralIdMap ) {
				return $centralIdMap[$name] ?? 0;
			}
		);
		$lookup->method( 'getScope' )->willReturn( 'mock:' );
		$lookup->method( 'getProviderId' )->willReturn( 'mock' );
		$this->setService( 'CentralIdLookup', $lookup );
		return $centralIdMap;
	}

	/**
	 * A request object that doesn't have a JWT cookie set for
	 * OAuth1 requests.
	 *
	 * @param OAuth1Consumer $consumer
	 * @param MWOAuthToken $accessToken
	 *
	 * @return FauxRequest
	 */
	private function getOAuth1RequestWithNoJwtHeader( OAuth1Consumer $consumer, MWOAuthToken $accessToken ) {
		$context = RequestContext::getMain();
		$request = new FauxRequest();
		$request->setRequestURL( '' );
		$timestamp = time();
		$nonce = md5( microtime() . mt_rand() );

		// Prepare to sign the request server-side.
		$request->setHeader(
			'Authorization',
			'OAuth oauth_nonce="' . $nonce . '", oauth_timestamp="' . $timestamp .
			'", oauth_version="1.0", oauth_signature_method="HMAC-SHA1", oauth_consumer_key="'
			. $consumer->getConsumerKey() . '", oauth_token="' . $accessToken->key . '"'
		);

		$context->setRequest( $request );
		$oauthRequest = MWOAuthRequest::fromRequest( $request );
		$sigMethod = new OAuthSignatureMethodHmacSha1();

		// OAuth request would encode the signature when doing validation checks,
		// match that here so that the signature is consistent.
		$signature = OAuthUtil::urlencode_rfc3986(
			$oauthRequest->build_signature( $sigMethod, $consumer, $accessToken )
		);

		$request->setHeader(
			'Authorization',
			'OAuth oauth_nonce="' . $nonce . '", oauth_timestamp="' . $timestamp .
			'", oauth_version="1.0", oauth_signature_method="HMAC-SHA1", oauth_consumer_key="' .
			$consumer->getConsumerKey() . '", oauth_token="' . $accessToken->key .
			'", oauth_signature="' . $signature . '"'
		);

		$context->setRequest( $request );
		return $request;
	}

	/**
	 * Get OAuth2 request with necessary headers and without sessionJwt cookie.
	 *
	 * @param string $accessToken
	 *
	 * @return FauxRequest
	 */
	private function getOAuth2RequestWithNoJwtHeader( string $accessToken ) {
		$context = RequestContext::getMain();
		$request = new FauxRequest();
		$request->setRequestURL( '' );

		$request->setHeader( 'Authorization', 'Bearer ' . $accessToken );

		$context->setRequest( $request );
		return $request;
	}

	/**
	 * Get OAuth1 request with necessary headers and sessionJwt cookie.
	 *
	 * @param array $claims
	 * @param OAuth1Consumer $consumer
	 * @param MWOAuthToken $accessToken
	 *
	 * @return FauxRequest
	 */
	private function getRequestForOAuth1( array $claims, OAuth1Consumer $consumer, MWOAuthToken $accessToken ) {
		$codec = new PlainJsonJwtCodec();
		$context = RequestContext::getMain();
		$request = new FauxRequest();
		$request->setRequestURL( '' );
		$timestamp = time();
		$nonce = md5( microtime() . mt_rand() );
		$request->setCookies( [
			'sessionJwt' => $codec->create( $claims ),
		], prefix: '' );

		// Prepare to sign the request server-side.
		$request->setHeader(
			'Authorization',
			'OAuth oauth_nonce="' . $nonce . '", oauth_timestamp="' . $timestamp .
			'", oauth_version="1.0", oauth_signature_method="HMAC-SHA1", oauth_consumer_key="'
			. $consumer->getConsumerKey() . '", oauth_token="' . $accessToken->key . '"'
		);

		$context->setRequest( $request );
		$oauthRequest = MWOAuthRequest::fromRequest( $request );
		$sigMethod = new OAuthSignatureMethodHmacSha1();

		// OAuth request would encode the signature when doing validation checks,
		// match that here so that the signature is consistent.
		$signature = OAuthUtil::urlencode_rfc3986(
			$oauthRequest->build_signature( $sigMethod, $consumer, $accessToken )
		);

		$request->setHeader(
			'Authorization',
			'OAuth oauth_nonce="' . $nonce . '", oauth_timestamp="' . $timestamp .
			'", oauth_version="1.0", oauth_signature_method="HMAC-SHA1", oauth_consumer_key="' .
			$consumer->getConsumerKey() . '", oauth_token="' . $accessToken->key .
			'", oauth_signature="' . $signature . '"'
		);

		$context->setRequest( $request );
		return $request;
	}

	/**
	 * Get OAuth2 owner-only request with necessary headers and sessionJwt cookie.
	 *
	 * @param array $claims
	 * @param string $accessToken
	 *
	 * @return FauxRequest
	 */
	private function getRequestForOAuth2( array $claims, string $accessToken ) {
		$codec = new PlainJsonJwtCodec();
		$context = RequestContext::getMain();
		$request = new FauxRequest();
		$request->setRequestURL( '' );
		$request->setCookies( [
			'sessionJwt' => $codec->create( $claims ),
		], prefix: '' );

		$request->setHeader( 'Authorization', 'Bearer ' . $accessToken );

		$context->setRequest( $request );
		return $request;
	}

	/**
	 * Create and approve OAuth1 consumer.
	 * @return OAuth1Consumer
	 */
	private function createOAuth1Consumer( User $user ) {
		$context = RequestContext::getMain();
		$user->setEmail( 'owner@wiki.domain' );
		$user->confirmEmail();
		$user->saveSettings();
		$context->setUser( $user );

		$dbw = $this->getDb();
		$control = new ConsumerSubmitControl( $context, [], $dbw );
		$control->registerValidators( [] );
		$control->setInputParameters( [
			'oauthVersion' => Consumer::OAUTH_VERSION_1,
			'name' => 'OAuth1 consumer',
			'version' => '1.0',
			'description' => 'test',
			'ownerOnly' => false,
			'callbackUrl' => 'http://example.com/callback',
			'callbackIsPrefix' => false,
			'email' => 'owner@wiki.domain',
			'wiki' => '*',
			'oauth2IsConfidential' => null,
			'oauth2GrantTypes' => [],
			'granttype' => 'normal',
			'grants' => json_encode( [ 'basic', 'editpage' ] ),
			'restrictions' => MWRestrictions::newDefault(),
			'rsaKey' => '',
			'agreement' => true,
			'action' => 'propose',
		] );
		$actualStatus = $control->submit();
		/** @var OAuth1Consumer $consumer */
		$consumer = $actualStatus->getValue()['result']['consumer'];
		$this->assertInstanceOf( OAuth1Consumer::class, $consumer );

		$control = new ConsumerSubmitControl( $context, [], $dbw );
		$control->registerValidators( [] );
		$control->setInputParameters( [
			'consumerKey' => $consumer->getConsumerKey(),
			'reason' => 'foo bar',
			'changeToken' => $consumer->getChangeToken( $context ),
			'action' => 'approve',
		] );
		$actualStatus = $control->submit();

		return $actualStatus->getValue()['result'];
	}

	/**
	 * Create and approve OAuth2 owner-only consumer.
	 * @return Status
	 */
	private function createOAuth2OwnerOnlyConsumer( User $user ) {
		$context = RequestContext::getMain();
		$user->setEmail( 'owner@wiki.domain' );
		$user->confirmEmail();
		$user->saveSettings();
		$context->setUser( $user );

		$dbw = $this->getDb();
		$control = new ConsumerSubmitControl( $context, [], $dbw );
		$control->registerValidators( [] );
		$control->setInputParameters( [
			'oauthVersion' => Consumer::OAUTH_VERSION_2,
			'name' => 'OAuth2 owner-only consumer',
			'version' => '1.0',
			'description' => 'test',
			'ownerOnly' => true,
			'callbackUrl' => 'https://example.com/callback',
			'callbackIsPrefix' => false,
			'email' => 'owner@wiki.domain',
			'wiki' => '*',
			'oauth2IsConfidential' => true,
			'oauth2GrantTypes' => [ 'client_credentials' ],
			'granttype' => 'normal',
			'grants' => json_encode( [ 'basic', 'editpage' ] ),
			'restrictions' => MWRestrictions::newDefault(),
			'rsaKey' => '',
			'agreement' => true,
			'action' => 'propose',
		] );

		// NOTE: Owner-only consumers are approved on submission automatically, so no extra
		// approval step is needed.
		$actualStatus = $control->submit();
		$this->assertStatusGood( $actualStatus );
		/** @var ClientEntity $consumer */
		$consumer = $actualStatus->getValue()['result']['consumer'];
		$this->assertInstanceOf( ClientEntity::class, $consumer );

		return $actualStatus;
	}

	/**
	 * Create and approve OAuth2 consumer. NOTE that this is
	 * a non-owner-only consumer, so it'll require separate
	 * approval and authorization steps.
	 * @return Status
	 */
	private function createOAuth2Consumer( User $user ) {
		$context = RequestContext::getMain();
		$user->setEmail( 'owner@wiki.domain' );
		$user->confirmEmail();
		$user->saveSettings();
		$context->setUser( $user );

		$dbw = $this->getDb();
		$control = new ConsumerSubmitControl( $context, [], $dbw );
		$control->registerValidators( [] );
		$control->setInputParameters( [
			'oauthVersion' => Consumer::OAUTH_VERSION_2,
			'name' => 'OAuth2 consumer',
			'version' => '1.0',
			'description' => 'test',
			'ownerOnly' => false,
			'callbackUrl' => 'https://example.com/callback',
			'callbackIsPrefix' => false,
			'email' => 'owner@wiki.domain',
			'wiki' => '*',
			'oauth2IsConfidential' => true,
			'oauth2GrantTypes' => [ 'authorization_code', 'refresh_token' ],
			'granttype' => 'normal',
			'grants' => json_encode( [ 'basic' ] ),
			'restrictions' => MWRestrictions::newDefault(),
			'rsaKey' => '',
			'agreement' => true,
			'action' => 'propose',
		] );

		// NOTE: Owner-only consumers are approved on submission automatically, so no extra
		// approval step is needed.
		$actualStatus = $control->submit();
		/** @var ClientEntity $consumer */
		$consumer = $actualStatus->getValue()['result']['consumer'];
		$this->assertInstanceOf( ClientEntity::class, $consumer );

		return $actualStatus;
	}

	/**
	 * Create and approve an OAuth2 client-credentials owner-auth consumer.
	 * @return Status
	 */
	private function createOAuth2ClientCredentialsOwnerAuthConsumer( User $user ) {
		$context = RequestContext::getMain();
		$user->setEmail( 'owner@wiki.domain' );
		$user->confirmEmail();
		$user->saveSettings();
		$context->setUser( $user );

		$dbw = $this->getDb();
		$control = new ConsumerSubmitControl( $context, [], $dbw );
		$control->registerValidators( [] );
		$control->setInputParameters( [
			'oauthVersion' => Consumer::OAUTH_VERSION_2,
			'name' => 'OAuth2 client credentials owner-auth consumer',
			'version' => '1.0',
			'description' => 'test',
			'ownerOnly' => false,
			'callbackUrl' => '',
			'callbackIsPrefix' => false,
			'email' => 'owner@wiki.domain',
			'wiki' => '*',
			'oauth2IsConfidential' => false,
			'oauth2GrantTypes' => [ 'client_credentials' ],
			'granttype' => 'normal',
			'grants' => json_encode( [ 'basic', 'editpage' ] ),
			'restrictions' => MWRestrictions::newDefault(),
			'rsaKey' => '',
			'agreement' => true,
			'action' => 'propose',
		] );

		$actualStatus = $control->submit();
		$this->assertStatusGood( $actualStatus );
		/** @var ClientEntity $consumer */
		$consumer = $actualStatus->getValue()['result']['consumer'];
		$this->assertInstanceOf( ClientEntity::class, $consumer );

		return $actualStatus;
	}

	private function approveAndAuthorizeOAuth1Consumer( OAuth1Consumer $consumer, MWOAuthToken $requestToken ) {
		$cmrAc = new ConsumerAcceptanceSubmitControl(
			RequestContext::getMain(), [], $this->getDb(), $consumer->getOAuthVersion()
		);
		$cmrAc->registerValidators( [] );
		$cmrAc->setInputParameters( [
			'consumerKey' => $consumer->getConsumerKey(),
			'requestToken' => $requestToken->key,
			'confirmUpdate' => false,
			'action' => 'accept',
		] );

		// Authorize the consumer using the request token above.
		$res = $cmrAc->submit();
		$callbackUrl = $res->getValue()['result']['callbackUrl'];
		$params = [];
		parse_str( parse_url( $callbackUrl, PHP_URL_QUERY ), $params );

		// After authorization, create an access token using the verifier URL parameter.
		// This is the access token that will be used to make requests to the server.
		$accessToken = Utils::newMWOAuthDataStore()
			->new_access_token( $requestToken, $consumer, $params['oauth_verifier'] );

		return $accessToken;
	}
}

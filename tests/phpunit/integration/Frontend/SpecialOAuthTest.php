<?php

namespace MediaWiki\Extension\OAuth\Tests\Integration\Frontend;

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\CheckUser\Services\CheckUserInsert;
use MediaWiki\Extension\OAuth\Control\ConsumerAccessControl;
use MediaWiki\Extension\OAuth\Frontend\SpecialPages\SpecialOAuth;
use MediaWiki\Extension\OAuth\Tests\ConsumerFixtureTrait;
use MediaWiki\Logging\LogEntryBase;
use MediaWiki\RecentChanges\RecentChange;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Wikimedia\TestingAccessWrapper;

/**
 * @covers \MediaWiki\Extension\OAuth\Frontend\SpecialPages\SpecialOAuth
 * @group Database
 * @group OAuth
 */
class SpecialOAuthTest extends MediaWikiIntegrationTestCase {
	use ConsumerFixtureTrait;

	private const CONSUMER_NAME = 'Test OAuth app';
	private const CONSUMER_KEY = 'abcdef0123456789abcdef0123456789';

	protected function setUp(): void {
		parent::setUp();

		$this->markTestSkippedIfExtensionNotLoaded( 'CheckUser' );

		$this->overrideConfigValues( [
			'CheckUserLogLogins' => true,
			'CheckUserLogSuccessfulBotLogins' => false,
		] );
	}

	private function newSpecialPage( ?object $checkUserInsert, bool $wasPosted = true ): SpecialOAuth {
		$services = $this->getServiceContainer();
		$specialPage = new SpecialOAuth(
			$services->getGrantsLocalization(),
			$services->getSkinFactory(),
			$services->getUrlUtils(),
			$checkUserInsert
		);
		$context = $specialPage->getContext();
		$context->setRequest( new FauxRequest( [], $wasPosted ) );
		$context->setTitle( Title::newMainPage() );

		return $specialPage;
	}

	private function newConsumerAccessControl(): ConsumerAccessControl {
		$cmrAc = $this->createNoOpMock(
			ConsumerAccessControl::class,
			[ 'getName', 'getConsumerKey' ]
		);
		$cmrAc->method( 'getName' )->willReturn( self::CONSUMER_NAME );
		$cmrAc->method( 'getConsumerKey' )->willReturn( self::CONSUMER_KEY );

		return $cmrAc;
	}

	private function invokeLogOAuthAuthorizationSuccess(
		SpecialOAuth $specialPage,
		User $user,
		ConsumerAccessControl $cmrAc
	): void {
		TestingAccessWrapper::newFromObject( $specialPage )
			->logOAuthAuthorizationSuccess( $user, $cmrAc );
	}

	public function testLogOAuthAuthorizationSuccessSendsRecentChangeToCheckUser(): void {
		$user = $this->getTestUser()->getUser();

		$recentChanges = [];
		$checkUserInsert = $this->createMock( CheckUserInsert::class );
		$checkUserInsert->expects( $this->once() )
			->method( 'updateCheckUserData' )
			->willReturnCallback( static function ( RecentChange $recentChange ) use ( &$recentChanges ) {
				$recentChanges[] = $recentChange;
			} );

		$this->invokeLogOAuthAuthorizationSuccess(
			$this->newSpecialPage( $checkUserInsert ),
			$user,
			$this->newConsumerAccessControl()
		);

		$this->assertCount( 1, $recentChanges );
		$recentChange = $recentChanges[0];
		$this->assertSame( RecentChange::SRC_LOG, $recentChange->getAttribute( 'rc_source' ) );
		$this->assertSame( 'mwoauthconsumer', $recentChange->getAttribute( 'rc_log_type' ) );
		$this->assertSame( 'authorize', $recentChange->getAttribute( 'rc_log_action' ) );
		$this->assertSame( 0, $recentChange->getAttribute( 'rc_logid' ) );
		$this->assertSame( $user->getName(), $recentChange->getAttribute( 'rc_user_text' ) );
		$this->assertSame(
			[
				'4::consumer' => self::CONSUMER_NAME,
				'5::consumer-key' => self::CONSUMER_KEY,
			],
			LogEntryBase::extractParams( $recentChange->getAttribute( 'rc_params' ) )
		);
	}

	public function testLogOAuthAuthorizationSuccessDoesNothingWithoutCheckUserInsert(): void {
		$this->invokeLogOAuthAuthorizationSuccess(
			$this->newSpecialPage( null ),
			$this->getTestUser()->getUser(),
			$this->newConsumerAccessControl()
		);

		$this->addToAssertionCount( 1 );
	}

	public function testLogOAuthAuthorizationSuccessSendsRecentChangeOnGet(): void {
		$checkUserInsert = $this->createMock( CheckUserInsert::class );
		$recentChangeMatcher = $this->isInstanceOf( RecentChange::class );
		$checkUserInsert->expects( $this->once() )->method( 'updateCheckUserData' )
			->with( $recentChangeMatcher, true );
		$this->invokeLogOAuthAuthorizationSuccess(
			$this->newSpecialPage( $checkUserInsert, false ),
			$this->getTestUser()->getUser(),
			$this->newConsumerAccessControl()
		);
	}

	/**
	 * @dataProvider provideCheckUserLoginLoggingConfig
	 */
	public function testLogOAuthAuthorizationSuccessRespectsCheckUserLoginLoggingConfig(
		bool $logLogins,
		bool $botUser,
		bool $logBotLogins,
		int $expectedCallCount
	): void {
		$this->overrideConfigValues( [
			'CheckUserLogLogins' => $logLogins,
			'CheckUserLogSuccessfulBotLogins' => $logBotLogins,
		] );
		$checkUserInsert = $this->createMock( CheckUserInsert::class );
		$checkUserInsert->expects( $this->exactly( $expectedCallCount ) )
			->method( 'updateCheckUserData' )
			->with( $this->isInstanceOf( RecentChange::class ) );

		if ( $botUser ) {
			$this->setGroupPermissions( 'bot', 'bot', true );
			$user = $this->getTestUser( 'bot' )->getUser();
		} else {
			$user = $this->getTestUser()->getUser();
		}

		$this->invokeLogOAuthAuthorizationSuccess(
			$this->newSpecialPage( $checkUserInsert ),
			$user,
			$this->newConsumerAccessControl()
		);
	}

	public static function provideCheckUserLoginLoggingConfig(): array {
		return [
			'login logging disabled' => [ false, false, false, 0 ],
			'bot login logging disabled' => [ true, true, false, 0 ],
			'bot login logging enabled' => [ true, true, true, 1 ],
		];
	}

	/**
	 * @dataProvider provideErrorFormats
	 */
	public function testErrorInNonHtmlFormatIsPlainText( string $format, callable $getMessage ): void {
		$this->setUserLang( 'qqx' );
		$specialPage = $this->newSpecialPage( null, false );
		$specialPage->getContext()->setRequest( new FauxRequest( [ 'format' => $format ] ) );

		ob_start();
		$specialPage->execute( 'nonexistent-action' );
		$message = $getMessage( ob_get_clean() );

		$this->assertStringContainsString( '(mwoauth-bad-request-invalid-action: E002)', $message );
		$this->assertStringNotContainsString( '<', $message );
		$this->assertStringNotContainsString( '&lt;', $message );
	}

	public static function provideErrorFormats(): array {
		return [
			'json' => [ 'json', static fn ( $output ) => json_decode( $output, true )['message'] ],
			'raw' => [ 'raw', static fn ( $output ) => $output ],
		];
	}

	/**
	 * Run a subpage of Special:OAuth with an OAuth header, and return the HTML of the error.
	 */
	private function getErrorHtml( string $authorizationHeader, string $subpage = 'initiate' ): string {
		$specialPage = $this->newSpecialPage( null, false );
		$request = new FauxRequest( [ 'format' => 'html' ] );
		$request->setRequestURL( "/w/index.php?title=Special:OAuth/$subpage" );
		$request->setHeader( 'Authorization', $authorizationHeader );
		// OAuth reads the header fields from the main request
		RequestContext::getMain()->setRequest( $request );
		$specialPage->getContext()->setRequest( $request );

		$specialPage->execute( $subpage );
		return $specialPage->getOutput()->getHTML();
	}

	public function testInvalidVersionIsNotParsedInError(): void {
		$this->editPage( 'OAuth test page', 'PAGE-TEXT-MARKER' );

		$html = $this->getErrorHtml( 'OAuth oauth_version="{{:OAuth test page}}"' );
		$this->assertStringContainsString( '{{:OAuth test page}}', $html );
		$this->assertStringNotContainsString( 'PAGE-TEXT-MARKER', $html );
	}

	public function testConsumerNameIsNotParsedInError(): void {
		$this->overrideConfigValues( [
			'MWOAuthCentralWiki' => WikiMap::getCurrentWikiId(),
			'MWOAuthSharedUserSource' => 'local',
		] );
		$this->editPage( 'OAuth test page', 'PAGE-TEXT-MARKER' );
		$consumer = $this->createConsumer(
			$this->getTestUser()->getUserIdentity(), '{{:OAuth test page}}', true
		);

		$html = $this->getErrorHtml(
			'OAuth oauth_consumer_key="' . $consumer->getConsumerKey() . '"'
		);
		$this->assertStringContainsString( '{{:OAuth test page}}', $html );
		$this->assertStringNotContainsString( 'PAGE-TEXT-MARKER', $html );
	}
}

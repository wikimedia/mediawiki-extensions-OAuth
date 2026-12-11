<?php

namespace MediaWiki\Extension\OAuth\Frontend\SpecialPages;

/**
 * (c) Aaron Schulz 2013, GPL
 *
 * @license GPL-2.0-or-later
 */

use InvalidArgumentException;
use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Exception\UserBlockedError;
use MediaWiki\Extension\OAuth\Backend\Consumer;
use MediaWiki\Extension\OAuth\Backend\Utils;
use MediaWiki\Extension\OAuth\Control\ConsumerAccessControl;
use MediaWiki\Extension\OAuth\Control\ConsumerSubmitControl;
use MediaWiki\Extension\OAuth\Entity\ClientEntity;
use MediaWiki\Extension\OAuth\Entity\UserEntity;
use MediaWiki\Extension\OAuth\Frontend\Pagers\ListMyConsumersPager;
use MediaWiki\Extension\OAuth\Frontend\UIUtils;
use MediaWiki\Extension\OAuth\OAuthServices;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\Field\HTMLHiddenField;
use MediaWiki\HTMLForm\Field\HTMLRestrictionsField;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\Json\FormatJson;
use MediaWiki\Logging\LogEventsList;
use MediaWiki\Logging\LogPage;
use MediaWiki\MediaWikiServices;
use MediaWiki\Message\Message;
use MediaWiki\Permissions\GrantsInfo;
use MediaWiki\Permissions\GrantsLocalization;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\User\User;
use MediaWiki\Utils\MWRestrictions;
use MediaWiki\Utils\UrlUtils;
use MediaWiki\WikiMap\WikiMap;
use stdClass;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Timestamp\TimestampFormat;

/**
 * Page that has registration request form and consumer update form
 */
class SpecialOAuthConsumerRegistration extends SpecialPage {
	// Form-only choice; persisted using ownerOnly and the client_credentials grant.
	private const FLOW_OWNER_ONLY = 'owner_only';

	public function __construct(
		private readonly PermissionManager $permissionManager,
		private readonly GrantsInfo $grantsInfo,
		private readonly GrantsLocalization $grantsLocalization,
		private readonly UrlUtils $urlUtils,
	) {
		parent::__construct( 'OAuthConsumerRegistration' );
	}

	/** @inheritDoc */
	public function doesWrites() {
		return true;
	}

	/** @inheritDoc */
	public function userCanExecute( User $user ) {
		return $user->isEmailConfirmed();
	}

	/** @inheritDoc */
	public function displayRestrictionError() {
		throw new PermissionsError( null, [ 'mwoauthconsumerregistration-need-emailconfirmed' ] );
	}

	/** @inheritDoc */
	public function execute( $par ) {
		$this->setHeaders();
		$this->getOutput()->disallowUserJs();
		$this->addHelpLink( 'Help:OAuth' );

		if ( !Utils::isCentralWiki() ) {
			$this->getOutput()->addWikiMsg( 'mwoauth-consumers-central-wiki' );
			$wiki = WikiMap::getWiki( Utils::getCentralWiki() ?: WikiMap::getCurrentWikiId() );
			if ( $wiki ) {
				$this->getOutput()->addHTML( Html::element( 'a', [
					// Cross-wiki, so don't localize
					'href' => $wiki->getUrl( 'Special:OAuthConsumerRegistration' . ( $par !== null ? "/$par" : '' ) ),
				], $this->msg( 'mwoauth-consumers-central-wiki-go', $wiki->getDisplayName() )->text() ) );
			}
			return;
		}

		$this->requireNamedUser( 'mwoauth-named-account-required-reason' );

		$this->checkPermissions();

		$consumerRepository = OAuthServices::wrap( MediaWikiServices::getInstance() )->getConsumerRepository();
		$request = $this->getRequest();
		$user = $this->getUser();
		$userEntity = UserEntity::newFromMWUser( $user );

		// Redirect to HTTPs if attempting to access this page via HTTP.
		// Proposals and updates to consumers can involve sending new secrets.
		if ( $this->getConfig()->get( 'MWOAuthSecureTokenTransfer' )
			&& $request->getProtocol() === 'http'
			&& str_starts_with( $this->urlUtils->expand( '/', PROTO_HTTPS ) ?? '', 'https://' )
		) {
			$redirUrl = str_replace( 'http://', 'https://', $request->getFullRequestURL() );
			$this->getOutput()->redirect( $redirUrl );
			$this->getOutput()->addVaryHeader( 'X-Forwarded-Proto' );
			return;
		}

		$this->getOutput()->addModules( 'mediawiki.special' );

		$block = $user->getBlock();
		if ( $block ) {
			throw new UserBlockedError( $block );
		}
		$this->checkReadOnly();

		// Format is Special:
		// OAuthConsumerRegistration[/propose/<oauth1a|oauth2>|/list|/update/<consumer key>|/copy/<consumer key>]
		$navigation = $par !== null ? explode( '/', $par ) : [];
		$action = $navigation[0] ?? '';
		$subPage = $navigation[1] ?? '';

		if ( $this->getConfig()->get( 'MWOAuthReadOnly' ) && $action !== 'list' ) {
			throw new ErrorPageError( 'mwoauth-error', 'mwoauth-db-readonly' );
		}

		switch ( $action ) {
			case 'propose':
				if ( !$this->permissionManager->userHasRight( $user, 'mwoauthproposeconsumer' ) ) {
					throw new PermissionsError( 'mwoauthproposeconsumer' );
				}

				if ( $subPage === '' ) {
					$this->getOutput()->addWikiMsg( 'mwoauthconsumerregistration-propose-text' );
					break;
				}

				$allWikis = Utils::getAllWikiNames();
				$showGrants = $this->grantsInfo->getValidGrants();
				if ( $subPage === 'oauth2' ) {
					$this->proposeOAuth( Consumer::OAUTH_VERSION_2, $user, $allWikis, $showGrants );
					break;
				} elseif ( $subPage === 'oauth1a' ) {
					$this->proposeOAuth( Consumer::OAUTH_VERSION_1, $user, $allWikis, $showGrants );
					break;
				} else {
					$this->getOutput()->redirect( $this->getPageTitle( 'propose' )->getLocalURL() );
				}
				break;
			case 'copy':
				if ( !$this->permissionManager->userHasRight( $user, 'mwoauthproposeconsumer' ) ) {
					throw new PermissionsError( 'mwoauthproposeconsumer' );
				}

				$cmrAc = ConsumerAccessControl::wrap(
					$consumerRepository->getByKey( $subPage ), $this->getContext() );
				if ( !$cmrAc ) {
					$this->getOutput()->addWikiMsg( 'mwoauth-invalid-consumer-key' );
					break;
				} elseif ( !$cmrAc->getDAO()->isOwnedBy( $userEntity ) ) {
					// Do not allow copying another user's consumer
					$this->getOutput()->addWikiMsg( 'mwoauth-consumer-not-owned-by-user' );
					break;
				}

				$allWikis = Utils::getAllWikiNames();
				$showGrants = $this->grantsInfo->getValidGrants();
				$this->proposeOAuth(
					$cmrAc->getDAO()->getOAuthVersion(), $user, $allWikis, $showGrants, $cmrAc->getDAO()
				);
				break;
			case 'update':
				if ( !$this->permissionManager->userHasRight( $user, 'mwoauthupdateownconsumer' ) ) {
					throw new PermissionsError( 'mwoauthupdateownconsumer' );
				}

				$cmrAc = ConsumerAccessControl::wrap(
					$consumerRepository->getByKey( $subPage ), $this->getContext() );
				if ( !$cmrAc ) {
					$this->getOutput()->addWikiMsg( 'mwoauth-invalid-consumer-key' );
					break;
				} elseif ( $cmrAc->getDAO()->getDeleted()
					&& !$this->permissionManager->userHasRight( $user, 'mwoauthviewsuppressed' )
				) {
					throw new PermissionsError( 'mwoauthviewsuppressed' );
				} elseif ( !$cmrAc->getDAO()->isOwnedBy( $userEntity ) ) {
					// Do not show private information to other users
					$this->getOutput()->addWikiMsg( 'mwoauth-invalid-consumer-key' );
					break;
				} elseif ( $cmrAc->getDAO()->isConfigurationBased() ) {
					$this->getOutput()->addWikiMsg( 'mwoauthconsumerregistration-error-configuration-based' );
					break;
				}
				$oldSecretKey = $cmrAc->getDAO()->getSecretKey();

				$dbw = Utils::getOAuthDB( DB_PRIMARY );
				$control = new ConsumerSubmitControl( $this->getContext(), [], $dbw );
				$form = HTMLForm::factory( 'ooui',
					$control->registerValidators( [
						'info' => [
							'type' => 'info',
							'raw' => true,
							'default' => UIUtils::generateInfoTable( [
								'mwoauth-consumer-name' => $cmrAc->getName(),
								'mwoauth-consumer-version' => $cmrAc->getVersion(),
								'mwoauth-oauth-version' => $cmrAc->getOAuthVersion() === Consumer::OAUTH_VERSION_2 ?
									$this->msg( 'mwoauth-oauth-version-2' )->text() :
									$this->msg( 'mwoauth-oauth-version-1' )->text(),
								'mwoauth-consumer-key' => $cmrAc->getConsumerKey(),
								'mwoauth-consumer-wiki' => $cmrAc->getWikiName(),
							], $this->getContext() ),
						],
						'restrictions' => [
							'class' => HTMLRestrictionsField::class,
							'required' => true,
							'default' => $cmrAc->getDAO()->getRestrictions(),
						],
						'resetSecret' => [
							'type' => 'check',
							'label-message' => 'mwoauthconsumerregistration-resetsecretkey',
							'default' => false,
						],
						'rsaKey' => $cmrAc->getOAuthVersion() === Consumer::OAUTH_VERSION_1 ? [
							'type' => 'textarea',
							'label-message' => 'mwoauth-consumer-rsakey',
							'required' => false,
							'default' => $cmrAc->getDAO()->getRsaKey(),
							'rows' => 5,
						] : [
							'type' => 'hidden',
							'default' => '',
						],
						'reason' => [
							'type' => 'text',
							'label-message' => 'mwoauth-consumer-reason',
							'required' => !$cmrAc->getOwnerOnly(),
						],
						'consumerKey' => [
							'type' => 'hidden',
							'default' => $cmrAc->getConsumerKey(),
						],
						'changeToken' => [
							'type'    => 'hidden',
							'default' => $cmrAc->getDAO()->getChangeToken( $this->getContext() ),
						],
						'action' => [
							'type'    => 'hidden',
							'default' => 'update',
						],
					] ),
					$this->getContext()
				);
				$form->setSubmitCallback(
					static function ( array $data ) use ( $control ) {
						$control->setInputParameters( $data );
						return $control->submit();
					}
				);
				$form->setWrapperLegendMsg( 'mwoauthconsumerregistration-update-legend' );
				$form->setSubmitTextMsg( 'mwoauthconsumerregistration-update-submit' );
				$form->addPreHtml(
					$this->msg( 'mwoauthconsumerregistration-update-text' )->parseAsBlock() );

				$status = $form->show();
				if ( $status instanceof Status && $status->isOK() ) {
					/** @var Consumer $cmr */
					$cmr = $status->value['result']['consumer'];
					$this->getOutput()->addWikiMsg( 'mwoauthconsumerregistration-updated' );
					$curSecretKey = $cmr->getSecretKey();
					// token reset?
					if ( $oldSecretKey !== $curSecretKey ) {
						if ( $cmr->getOwnerOnly() ) {
							$accessToken = $status->value['result']['accessToken'];
							if ( $cmr->getOAuthVersion() === Consumer::OAUTH_VERSION_2 ) {
								// If we just add raw AT to the page, it would go 3000px wide
								$accessToken = Html::element( 'span', [
									'style' => 'overflow-wrap: break-word'
								], (string)$accessToken );

								$this->getOutput()->addWikiMsg(
									'mwoauthconsumerregistration-secretreset-owner-only-oauth2',
									$cmr->getConsumerKey(),
									Utils::hmacDBSecret( $cmr->getSecretKey() ),
									Message::rawParam( $accessToken )
								);
							} else {
								$this->getOutput()->addWikiMsg(
									'mwoauthconsumerregistration-secretreset-owner-only-oauth1',
									$cmr->getConsumerKey(),
									Utils::hmacDBSecret( $curSecretKey ),
									$accessToken->key,
									Utils::hmacDBSecret( $accessToken->secret )
								);
							}
						} else {
							$this->getOutput()->addWikiMsg( 'mwoauthconsumerregistration-secretreset',
								Utils::hmacDBSecret( $curSecretKey ) );
						}
					}
					$this->getOutput()->returnToMain();
				} else {
					$out = $this->getOutput();
					// Show all of the status updates
					$logPage = new LogPage( 'mwoauthconsumer' );
					$out->addHTML( Html::element( 'h2', [], $logPage->getName()->text() ) );
					LogEventsList::showLogExtract( $out, 'mwoauthconsumer', '', '', [
						'conds'  => [
							'ls_field' => 'OAuthConsumer',
							'ls_value' => $cmrAc->getConsumerKey(),
						],
						'flags'  => LogEventsList::NO_EXTRA_USER_LINKS,
					] );
				}
				break;
			case 'list':
				$this->showConsumerListFilterForm();
				// FIXME: This class is not supposed to accept null
				$pager = new ListMyConsumersPager(
					$this,
					[],
					// @phan-suppress-next-line PhanTypeMismatchArgumentNullable
					$userEntity?->getCentralId(),
					$this->getRequest()->getVal( 'grant_type', '' ),
				);
				if ( $pager->getNumRows() ) {
					$this->getOutput()->addHTML( $pager->getNavigationBar() );
					$this->getOutput()->addHTML( $pager->getBody() );
					$this->getOutput()->addHTML( $pager->getNavigationBar() );
				} else {
					$this->getOutput()->addWikiMsg( "mwoauthconsumerregistration-none" );
				}
				# Every 30th view, prune old deleted items
				if ( mt_rand( 0, 29 ) == 0 ) {
					Utils::runAutoMaintenance( Utils::getOAuthDB( DB_PRIMARY ) );
				}
				break;
			default:
				$this->getOutput()->addWikiMsg( 'mwoauthconsumerregistration-maintext' );
		}

		$this->addSubtitleLinks( $action, $subPage );

		$this->getOutput()->addModuleStyles( 'ext.MWOAuth.styles' );
	}

	/**
	 * Show navigation links
	 *
	 * @param string $action
	 * @param string $subPage
	 * @return void
	 */
	protected function addSubtitleLinks( $action, $subPage ) {
		$listLinks = [];
		if ( $action === 'propose' && $subPage ) {
			if ( $subPage === 'oauth1a' ) {
				$listLinks[] = $this->msg( 'mwoauthconsumerregistration-propose-oauth1' )->escaped();
				$listLinks[] = $this->getLinkRenderer()->makeKnownLink(
					$this->getPageTitle( 'propose/oauth2' ),
					$this->msg( 'mwoauthconsumerregistration-propose-oauth2' )->text()
				);
			} elseif ( $subPage === 'oauth2' ) {
				$listLinks[] = $this->getLinkRenderer()->makeKnownLink(
					$this->getPageTitle( 'propose/oauth1a' ),
					$this->msg( 'mwoauthconsumerregistration-propose-oauth1' )->text()
				);
				$listLinks[] = $this->msg( 'mwoauthconsumerregistration-propose-oauth2' )->escaped();
			}
		} else {
			$listLinks[] = $this->getLinkRenderer()->makeKnownLink(
				$this->getPageTitle( 'propose/oauth1a' ),
				$this->msg( 'mwoauthconsumerregistration-propose-oauth1' )->text()
			);
			$listLinks[] = $this->getLinkRenderer()->makeKnownLink(
				$this->getPageTitle( 'propose/oauth2' ),
				$this->msg( 'mwoauthconsumerregistration-propose-oauth2' )->text()
			);
		}
		if ( $subPage || $action !== 'list' ) {
			$listLinks[] = $this->getLinkRenderer()->makeKnownLink(
				$this->getPageTitle( 'list' ),
				$this->msg( 'mwoauthconsumerregistration-list' )->text()
			);
		} else {
			$listLinks[] = $this->msg( 'mwoauthconsumerregistration-list' )->escaped();
		}
		if ( $subPage && $action === 'update' ) {
			$listLinks[] = $this->getLinkRenderer()->makeKnownLink(
				SpecialPage::getTitleFor( 'OAuthListConsumers', "view/$subPage" ),
				$this->msg( 'mwoauthconsumer-consumer-view' )->text()
			);
		}

		$linkHtml = $this->getLanguage()->pipeList( $listLinks );

		$viewall = $this->msg( 'parentheses' )->rawParams(
			$this->getLinkRenderer()->makeKnownLink(
				$this->getPageTitle(),
				$this->msg( 'mwoauthconsumerregistration-main' )->text()
			)
		)->escaped();

		$this->getOutput()->setSubtitle(
			"<strong>" . $this->msg( 'mwoauthconsumerregistration-navigation' )->escaped() .
			"</strong> [{$linkHtml}] <strong>{$viewall}</strong>" );
	}

	private function showConsumerListFilterForm(): void {
		$form = HTMLForm::factory( 'ooui', [
			'grant_type' => [
				'name' => 'grant_type',
				'type' => 'select',
				'label-message' => 'mwoauth-oauth2-flow-filter',
				'options-messages' => [
					'mwoauth-oauth2-flow-filter-any' => '',
					'mwoauth-oauth2-flow-auth-code' => ClientEntity::GRANT_TYPE_AUTHORIZATION_CODE,
					'mwoauth-oauth2-flow-client-credentials' => ClientEntity::GRANT_TYPE_CLIENT_CREDENTIALS,
				],
				'default' => $this->getRequest()->getVal( 'grant_type', '' ),
				'required' => false,
			],
		], $this->getContext() );
		$form->setAction( $this->getPageTitle( 'list' )->getFullURL() );
		$form->setSubmitCallback( static function () {
			return false;
		} );
		$form->setMethod( 'get' );
		$form->setSubmitTextMsg( 'go' );
		$form->show();
	}

	/**
	 * @param IReadableDatabase $db
	 * @param stdClass $row
	 * @return string
	 */
	public function formatRow( IReadableDatabase $db, $row ) {
		$consumerRepository = OAuthServices::wrap( MediaWikiServices::getInstance() )->getConsumerRepository();
		$cmrAc = ConsumerAccessControl::wrap(
			$consumerRepository->newFromRow( $row ), $this->getContext() );
		$cmrKey = $cmrAc->getConsumerKey();

		$links = [];
		$links[] = $this->getLinkRenderer()->makeKnownLink(
			SpecialPage::getTitleFor( 'OAuthListConsumers', "view/$cmrKey" ),
			$this->msg( 'mwoauthlistconsumers-view' )->text()
		);
		if ( !$cmrAc->getDAO()->isConfigurationBased() ) {
			$links[] = $this->getLinkRenderer()->makeKnownLink(
				$this->getPageTitle( 'update/' . $cmrKey ),
				$this->msg( 'mwoauthconsumerregistration-manage' )->text()
			);
			$links[] = $this->getLinkRenderer()->makeKnownLink(
				$this->getPageTitle( 'copy/' . $cmrKey ),
				$this->msg( 'mwoauthconsumerregistration-copy' )->text()
			);
		}

		$links = $this->getLanguage()->pipeList( $links );

		$time = htmlspecialchars( $this->getLanguage()->timeanddate(
			wfTimestamp( TimestampFormat::MW, $cmrAc->getRegistration() ), true ) );

		$stageKey = Consumer::$stageNames[$cmrAc->getStage()];
		$encStageKey = htmlspecialchars( $stageKey );

		$lang = $this->getLanguage();
		$oauthVersionMessage = $cmrAc->getOAuthVersion() === Consumer::OAUTH_VERSION_2 ?
			$this->msg( 'mwoauth-oauth-version-2' )->text() :
			$this->msg( 'mwoauth-oauth-version-1' )->text();
		$data = [
			'mwoauthconsumerregistration-name' => $cmrAc->escapeForHtml( $cmrAc->getNameAndVersion() ),
			'mwoauth-oauth-version' => $cmrAc->escapeForHtml( $oauthVersionMessage ),
			'mwoauthconsumerregistration-description' => $cmrAc->escapeForHtml(
				$cmrAc->get( 'description', static function ( $s ) use ( $lang ) {
					return $lang->truncateForVisual( $s, 10024 );
				} )
			),
			'mwoauthconsumerregistration-wiki' => $cmrAc->escapeForHtml( $cmrAc->getWikiName() ),
			'mwoauthconsumerregistration-consumerkey' => $cmrAc->escapeForHtml( $cmrAc->getConsumerKey() ),
		];
		if ( $cmrAc->getDAO()->isConfigurationBased() ) {
			$data += [
				'mwoauthconsumerregistration-stage' => $this->msg( 'mwoauth-configuration-based-notice' )->escaped(),
			];
		} else {
			// Show last log entry (@TODO: title namespace?)
			// @TODO: inject DB
			$logHtml = '';
			LogEventsList::showLogExtract( $logHtml, 'mwoauthconsumer', '', '', [
				'conds'  => [
					'ls_field' => 'OAuthConsumer',
					'ls_value' => $cmrAc->getConsumerKey(),
				],
				'lim'    => 1,
				'flags'  => LogEventsList::NO_EXTRA_USER_LINKS,
			] );

			$data += [
				// Messages: mwoauth-consumer-stage-proposed, mwoauth-consumer-stage-rejected,
				// mwoauth-consumer-stage-expired, mwoauth-consumer-stage-approved,
				// mwoauth-consumer-stage-disabled, mwoauth-consumer-stage-configuration-based
				'mwoauthconsumerregistration-stage' =>
					$this->msg( "mwoauth-consumer-stage-$stageKey" )->escaped(),
				'mwoauthconsumerregistration-email' => $cmrAc->escapeForHtml( $cmrAc->getEmail() ),
				'mwoauthconsumerregistration-lastchange' => $logHtml,
			];
		}

		$r = "<li class='mw-mwoauthconsumerregistration-{$encStageKey}'>";
		$r .= "<span class='mw-mwoauth-stage-icon'></span> ";
		$r .= "<span>$time (<strong>{$links}</strong>)</span>";
		$r .= "<table class='mw-mwoauthconsumerregistration-body mw-datatable'>";
		foreach ( $data as $msg => $encValue ) {
			$r .= '<tr>' .
				'<th>' . $this->msg( $msg )->escaped() . '</th>' .
				'<td width=\'90%\'>' . $encValue . '</td>' .
				'</tr>';
		}
		$r .= '</table>';

		$r .= '</li>';

		return $r;
	}

	/** @inheritDoc */
	protected function getGroupName() {
		return 'users';
	}

	/**
	 * @param int $oauthVersion
	 * @param User $user
	 * @param string[] $allWikis
	 * @param array $showGrants
	 * @param Consumer|null $copyFrom If set, pre-fill the form with this consumer's details
	 */
	private function proposeOAuth( int $oauthVersion, User $user, $allWikis, $showGrants, ?Consumer $copyFrom = null ) {
		if ( !in_array( $oauthVersion, [ Consumer::OAUTH_VERSION_1, Consumer::OAUTH_VERSION_2 ] ) ) {
			throw new InvalidArgumentException( 'Invalid OAuth version' );
		}
		$dbw = Utils::getOAuthDB( DB_PRIMARY );
		$control = new ConsumerSubmitControl( $this->getContext(), [], $dbw );

		$grantNames = $this->grantsLocalization->getGrantDescriptionsWithClasses(
			$showGrants, $this->getLanguage() );

		$oauth2Flows = array_filter( [
			'mwoauth-oauth2-flow-auth-code-description' => ClientEntity::GRANT_TYPE_AUTHORIZATION_CODE,
			'mwoauth-oauth2-flow-client-credentials-description' => ClientEntity::GRANT_TYPE_CLIENT_CREDENTIALS,
		], fn ( $grantType ) => in_array( $grantType, $this->getConfig()->get( 'OAuth2EnabledGrantTypes' ), true ) );
		// Owner-only registration remains available independently of enabled OAuth 2 flows.
		$oauth2Flows['mwoauth-oauth2-flow-owner-only-description'] = self::FLOW_OWNER_ONLY;

		// Hide conditions for form fields
		$ifSingleUserApp = $oauthVersion === Consumer::OAUTH_VERSION_2
			? [ '!==', 'oauth2Flow', ClientEntity::GRANT_TYPE_AUTHORIZATION_CODE ]
			: [ '!==', 'ownerOnly', '' ];

		$formDescriptor = [
			'oauthVersion' => [
				'class' => HTMLHiddenField::class,
				'default' => $oauthVersion,
			],
			'name' => [
				'type' => 'text',
				'label-message' => 'mwoauth-consumer-name',
				'size' => '45',
				'required' => true
			],
			'version' => [
				'type' => 'text',
				'label-message' => 'mwoauth-consumer-version',
				'required' => true,
				'default' => "1.0"
			],
			'description' => [
				'type' => 'textarea',
				'label-message' => 'mwoauth-consumer-description',
				'required' => true,
				'rows' => 5
			],
			'wiki' => [
				'type' => $allWikis ? 'combobox' : 'select',
				'options' => [
						$this->msg( 'mwoauth-consumer-allwikis' )->escaped() => '*',
						$this->msg( 'mwoauth-consumer-wiki-thiswiki', WikiMap::getCurrentWikiId() )
							->escaped() => WikiMap::getCurrentWikiId()
					] + array_flip( $allWikis ),
				'label-message' => 'mwoauth-consumer-wiki',
				'required' => true,
				'default' => '*'
			],
			'ownerOnly' => [
				'oauthVersion' => Consumer::OAUTH_VERSION_1,
				'type' => 'check',
				'label-message' => [ 'mwoauth-consumer-owner-only', $user->getName() ],
				'help-message' => [ 'mwoauth-consumer-owner-only-help', $user->getName() ],
			],
			'oauth2Flow' => [
				'oauthVersion' => Consumer::OAUTH_VERSION_2,
				'type' => 'radio',
				'label-message' => 'mwoauth-oauth2-flow',
				'options-messages' => $oauth2Flows,
				'options-messages-parse' => true,
				'required' => true,
				'default' => reset( $oauth2Flows ),
			],
			'callbackUrl' => [
				'type' => 'text',
				'label-message' => 'mwoauth-consumer-callbackurl',
				'validation-callback' => static function ( $value, $data, $form ) use ( $control ) {
					// OAuth 2 only validates this field for authorization code apps,
					// whose ownerOnly flag is no longer a separate form field.
					$data += [ 'ownerOnly' => false ];
					return $control->validateFieldInternal( 'callbackUrl', $value, $data, $form );
				},
				'help-messages' => ( $oauthVersion === Consumer::OAUTH_VERSION_2 )
					? [
							'mwoauth-consumer-callbackurl-help',
							'mwoauth-consumer-callbackurl-custom-scheme'
						] : null,
				'required' => true,
				'hide-if' => $ifSingleUserApp,
			],
			'callbackIsPrefix' => [
				'oauthVersion' => Consumer::OAUTH_VERSION_1,
				'type' => 'check',
				'label-message' => 'mwoauth-consumer-callbackisprefix',
				'hide-if' => $ifSingleUserApp,
			],
			'oauth2IsConfidential' => [
				'oauthVersion' => Consumer::OAUTH_VERSION_2,
				'type' => 'check',
				'label-message' => 'mwoauth-oauth2-is-confidential',
				'help-message' => 'mwoauth-oauth2-is-confidential-help',
				'default' => 1,
				'hide-if' => $ifSingleUserApp,
			],
			'granttype' => [
				'type' => 'radio',
				'options-messages' => [
					'grant-mwoauth-authonly' => 'authonly',
					'grant-mwoauth-authonlyprivate' => 'authonlyprivate',
					'mwoauth-granttype-normal' => 'normal',
				],
				'label-message' => 'mwoauth-consumer-granttypes',
				'default' => 'normal',
				'hide-if' => $ifSingleUserApp,
			],
			// HACK separate field from grants because OOUI HTMLFormField cannot position help text on top.
			// If this form is changed to Codex, this could use 'description-message' instead.
			'grantsHelp' => [
				'type' => 'info',
				'default' => '',
				'help-message' => 'mwoauth-consumer-grantshelp',
				// Keep 'hide-if' in sync between 'grants' and 'grantsHelp'
				'hide-if' => [ 'AND', [ '!==', 'granttype', 'normal' ], [ 'NOT', $ifSingleUserApp ] ],
			],
			'grants' => [
				'type' => 'checkmatrix',
				'label-message' => 'mwoauth-consumer-grantsneeded',
				// Keep 'hide-if' in sync between 'grants' and 'grantsHelp'
				'hide-if' => [ 'AND', [ '!==', 'granttype', 'normal' ], [ 'NOT', $ifSingleUserApp ] ],
				'columns' => [
					$this->msg( 'mwoauth-consumer-required-grant' )->escaped() => 'grant'
				],
				'rows' => array_combine(
					$grantNames,
					$showGrants
				),
				'tooltips-html' => array_combine(
					$grantNames,
					array_map(
						fn ( $rights ) => Html::rawElement( 'ul', [], implode( '', array_map(
							fn ( $right ) => Html::rawElement( 'li', [], $this->msg( "right-$right" )->parse() ),
							$rights
						) ) ),
						array_intersect_key( $this->grantsInfo->getRightsByGrant(),
							array_fill_keys( $showGrants, true ) )
					)
				),
				'force-options-on' => array_map(
					static function ( $g ) {
						return "grant-$g";
					},
					$this->grantsInfo->getHiddenGrants()
				),
				// different format
				'validation-callback' => null,
			],
			'restrictions' => [
				'class' => HTMLRestrictionsField::class,
				'required' => true,
				'default' => MWRestrictions::newDefault(),
			],
			'rsaKey' => [
				'oauthVersion' => Consumer::OAUTH_VERSION_1,
				'type' => 'textarea',
				'label-message' => 'mwoauth-consumer-rsakey',
				'help-message' => 'mwoauth-consumer-rsakey-help',
				'required' => false,
				'default' => '',
				'rows' => 5
			],
			'agreement' => [
				'type' => 'check',
				'label-message' => 'mwoauth-consumer-developer-agreement',
				'required' => true,
			],
			'proposeSubmit' => [
				'type' => 'submit',
				'buttonlabel-message' => 'mwoauthconsumerregistration-propose-submit',
				'hide-if' => $ifSingleUserApp,
			],
			'createSubmit' => [
				'type' => 'submit',
				'buttonlabel-message' => 'mwoauthconsumerregistration-create-submit',
				'hide-if' => [ 'NOT', $ifSingleUserApp ],
			],
			'action' => [
				'type'    => 'hidden',
				'default' => 'propose'
			]
		];

		// Pre-fill fields from an existing consumer when copying
		if ( $copyFrom !== null ) {
			$formDescriptor['name']['default'] = $copyFrom->getName();
			$formDescriptor['version']['default'] = $copyFrom->getVersion();
			$formDescriptor['description']['default'] = $copyFrom->getDescription();
			$formDescriptor['ownerOnly']['default'] = $copyFrom->getOwnerOnly();
			$formDescriptor['callbackUrl']['default'] = $copyFrom->getCallbackUrl();
			$formDescriptor['callbackIsPrefix']['default'] = $copyFrom->getCallbackIsPrefix();
			$formDescriptor['wiki']['default'] = $copyFrom->getWiki();
			$formDescriptor['rsaKey']['default'] = $copyFrom->getRsaKey();
			if ( $oauthVersion === Consumer::OAUTH_VERSION_2 ) {
				$formDescriptor['oauth2IsConfidential']['default'] = $copyFrom->get( 'oauth2IsConfidential' );
				if ( $copyFrom->getOwnerOnly() ) {
					$formDescriptor['oauth2Flow']['default'] = self::FLOW_OWNER_ONLY;
				} else {
					$formDescriptor['oauth2Flow']['default'] = in_array(
						ClientEntity::GRANT_TYPE_CLIENT_CREDENTIALS, $copyFrom->get( 'oauth2GrantTypes' ), true
					) ? ClientEntity::GRANT_TYPE_CLIENT_CREDENTIALS : ClientEntity::GRANT_TYPE_AUTHORIZATION_CODE;
				}
			}
			// Derive granttype and grants from the stored grants array
			$grants = $copyFrom->getGrants();
			if ( in_array( 'mwoauth-authonly', $grants ) ) {
				$formDescriptor['granttype']['default'] = 'authonly';
			} elseif ( in_array( 'mwoauth-authonlyprivate', $grants ) ) {
				$formDescriptor['granttype']['default'] = 'authonlyprivate';
			} else {
				$formDescriptor['granttype']['default'] = 'normal';
				// Strip hidden or implied grants. they are re-added automatically on submit
				$hiddenGrants = $this->grantsInfo->getHiddenGrants();
				$visibleGrants = array_values( array_diff( $grants, $hiddenGrants ) );
				$formDescriptor['grants']['default'] = array_map(
					static fn ( $g ) => "grant-$g",
					$visibleGrants
				);
			}
		}

		$formDescriptor = array_filter( $formDescriptor,
			static fn ( $field ) => !isset( $field['oauthVersion'] ) || $field['oauthVersion'] === $oauthVersion
		);

		$form = HTMLForm::factory( 'ooui',
			$control->registerValidators( $formDescriptor ),
			$this->getContext()
		);
		$form->setSubmitCallback(
			function ( array $data ) use ( $control ) {
				// adapt form to controller
				$data = $this->fillDefaultFields( $data );

				$data['grants'] = FormatJson::encode(
					preg_replace( '/^grant-/', '', $data['grants'] )
				);

				$control->setInputParameters( $data );
				return $control->submit();
			}
		);
		$form->suppressDefaultSubmit();
		if ( $copyFrom !== null ) {
			$form->setWrapperLegendMsg( 'mwoauthconsumerregistration-copy-legend' );
			$form->addPreHtml(
			$this->msg( 'mwoauthconsumerregistration-copy-text' )->parseAsBlock() );
		} else {
			$form->setWrapperLegendMsg( 'mwoauthconsumerregistration-propose-legend' );
			$form->addPreHtml(
				// mwoauthconsumerregistration-propose-text-oauth1
				// mwoauthconsumerregistration-propose-text-oauth2
				$this->msg( "mwoauthconsumerregistration-propose-text-oauth$oauthVersion" )->parseAsBlock() );
		}

		$status = $form->show();
		if ( $status instanceof Status && $status->isOK() ) {
			/** @var Consumer $cmr */
			$cmr = $status->value['result']['consumer'];
			if ( $cmr->getOwnerOnly() ) {
				$accessToken = $status->value['result']['accessToken'];
				if ( $oauthVersion === Consumer::OAUTH_VERSION_1 ) {
					$this->getOutput()->addWikiMsg(
						"mwoauthconsumerregistration-created-owner-only-oauth1",
						$cmr->getConsumerKey(),
						Utils::hmacDBSecret( $cmr->getSecretKey() ),
						$accessToken->key,
						Utils::hmacDBSecret( $accessToken->secret )
					);
				} else {
					// OAuth 2 access tokens are very long
					$accessToken = Html::element( 'span', [
						'style' => 'overflow-wrap: break-word'
					], (string)$accessToken );
					$this->getOutput()->addWikiMsg(
						'mwoauthconsumerregistration-created-owner-only-oauth2',
						$cmr->getConsumerKey(),
						Utils::hmacDBSecret( $cmr->getSecretKey() ),
						Message::rawParam( $accessToken )
					);
				}
			} elseif ( $cmr->getStage() === Consumer::STAGE_APPROVED ) {
				// mwoauthconsumerregistration-autoapproved-oauth1
				// mwoauthconsumerregistration-autoapproved-oauth2
				$this->getOutput()->addWikiMsg( "mwoauthconsumerregistration-autoapproved-oauth$oauthVersion",
					$cmr->getConsumerKey(),
					Utils::hmacDBSecret( $cmr->getSecretKey() )
				);
			} else {
				// mwoauthconsumerregistration-proposed-oauth1
				// mwoauthconsumerregistration-proposed-oauth2
				$this->getOutput()->addWikiMsg( "mwoauthconsumerregistration-proposed-oauth$oauthVersion",
					$cmr->getConsumerKey(),
					Utils::hmacDBSecret( $cmr->getSecretKey() ) );
			}
			$this->getOutput()->returnToMain();
		}
	}

	/**
	 * Used to adapt both OAuth forms to the same structure so SubmitControl::validateFields() doesn't fail
	 *
	 * @param array $form
	 * @return array
	 */
	private function fillDefaultFields( array $form ): array {
		if ( (int)$form['oauthVersion'] === Consumer::OAUTH_VERSION_2 ) {
			$form['ownerOnly'] = $form['oauth2Flow'] === self::FLOW_OWNER_ONLY;
			$form['oauth2GrantTypes'] = $this->getGrantTypesForOAuth2Flow( $form['oauth2Flow'] );
			if ( $form['oauth2Flow'] !== ClientEntity::GRANT_TYPE_AUTHORIZATION_CODE ) {
				$form['oauth2IsConfidential'] = true;
				$form['callbackUrl'] = '';
				$form['granttype'] = 'normal';
			}
		} elseif ( $form['ownerOnly'] ) {
			$form['oauth2GrantTypes'] = [ ClientEntity::GRANT_TYPE_CLIENT_CREDENTIALS ];
			$form['callbackUrl'] = '';
		}
		unset( $form['oauth2Flow'] );

		// These defaults are taken from the legacy form and are present regardless of OAuth version
		$defaults = [
			'callbackIsPrefix' => false,
			'oauth2IsConfidential' => true,
			'oauth2GrantTypes'  => [
				ClientEntity::GRANT_TYPE_AUTHORIZATION_CODE,
				ClientEntity::GRANT_TYPE_REFRESH_TOKEN,
			],
			'granttype' => 'normal',
			'rsaKey' => '',
		];

		return array_merge( $defaults, $form );
	}

	/**
	 * @return string[]
	 */
	private function getGrantTypesForOAuth2Flow( string $flow ): array {
		if ( $flow === ClientEntity::GRANT_TYPE_CLIENT_CREDENTIALS || $flow === self::FLOW_OWNER_ONLY ) {
			return [ ClientEntity::GRANT_TYPE_CLIENT_CREDENTIALS ];
		}

		$grantTypes = [ ClientEntity::GRANT_TYPE_AUTHORIZATION_CODE ];
		if ( in_array(
			ClientEntity::GRANT_TYPE_REFRESH_TOKEN,
			$this->getConfig()->get( 'OAuth2EnabledGrantTypes' ),
			true
		) ) {
			$grantTypes[] = ClientEntity::GRANT_TYPE_REFRESH_TOKEN;
		}
		return $grantTypes;
	}
}

<?php

declare( strict_types = 1 );

namespace EntitySchema\Tests\Integration\MediaWiki\Specials;

use EntitySchema\MediaWiki\EntitySchemaServices;
use EntitySchema\MediaWiki\Specials\NewEntitySchema;
use EntitySchema\Tests\Integration\EntitySchemaIntegrationTestCaseTrait;
use MediaWiki\Content\Content;
use MediaWiki\Content\TextContent;
use MediaWiki\Context\IContextSource;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Exception\ReadOnlyError;
use MediaWiki\Page\PageIdentity;
use MediaWiki\Page\PageIdentityValue;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Status\Status;
use MediaWiki\Tests\Specials\SpecialPageTestBase;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\User\User;
use MockHttpTrait;
use Wikibase\Lib\SettingsArray;
use Wikimedia\Rdbms\ReadOnlyMode;
use Wikimedia\Rdbms\SelectQueryBuilder;

/**
 * @covers \EntitySchema\MediaWiki\Specials\NewEntitySchema
 *
 * @group Database
 *
 * @license GPL-2.0-or-later
 */
class NewEntitySchemaTest extends SpecialPageTestBase {

	use EntitySchemaIntegrationTestCaseTrait;
	use TempUserTestTrait;
	use MockHttpTrait;

	protected function setUp(): void {
		parent::setUp();
		$this->markTestSkippedIfExtensionNotLoaded( 'WikibaseRepository' );
	}

	public function testReadOnly() {
		$readOnlyMode = $this->getMockBuilder( ReadOnlyMode::class )
			->disableOriginalConstructor()
			->getMock();
		$readOnlyMode->method( 'isReadOnly' )->willReturn( true );
		$this->setService( 'ReadOnlyMode', $readOnlyMode );
		$this->expectException( ReadOnlyError::class );
		$this->executeSpecialPage( null );
	}

	public function testNoRights() {
		$this->setGroupPermissions( [ '*' => [ 'createpage' => false ] ] );
		$this->expectException( PermissionsError::class );
		$this->executeSpecialPage( null );
	}

	/**
	 * @group slow
	 */
	public function testNewSchemaIsCreatedWithMinData() {
		$testLabel = uniqid( 'testLabel_' . __FUNCTION__ . '_' );
		$this->executeSpecialPage(
			null,
			new FauxRequest(
				[
					NewEntitySchema::FIELD_LABEL => $testLabel,
					NewEntitySchema::FIELD_LANGUAGE => 'en',
				],
				true
			)
		);
		$textOfNewestPage = $this->getLastCreatedPageText();
		$this->assertStringContainsString( $testLabel, $textOfNewestPage );
	}

	public function testNewSchemaIsNotCreatedWhenBlocked() {
		$testuser = self::getTestUser()->getUser();
		$this->getServiceContainer()->getDatabaseBlockStore()
			->insertBlockWithParams( [
				'targetUser' => $testuser,
				'reason' => 'testing in ' . __CLASS__,
				'by' => $testuser,
			] );

		$testLabel = uniqid( 'testLabel_' . __FUNCTION__ . '_' );

		try {
			$this->executeSpecialPage(
				null,
				new FauxRequest(
					[
						NewEntitySchema::FIELD_LABEL => $testLabel,
					],
					true
				),
				'en',
				$testuser
			);

			$this->fail( 'a blocked user must cause an exception!' );
		} catch ( PermissionsError $e ) {
			// we expect that
		}

		$textOfNewestPage = $this->getLastCreatedPageText();
		$this->assertStringNotContainsString(
			$testLabel,
			$textOfNewestPage ?? '',
			'Blocked User was able to create new Schema!'
		);
	}

	public function testHookRunnerFailurePropogratesStatusMessageToForm() {
		$testuser = self::getTestUser()->getUser();
		$this->setTemporaryHook( 'EditFilterMergedContent', static function (
			IContextSource $context,
			Content $content,
			Status $status,
			$summary,
			User $user,
			$minorEdit
		)  {
			$status->fatal( 'Something went wrong' );
			return false;
		} );

		$testLabel = uniqid( 'testLabel_' . __FUNCTION__ . '_' );

		[ $resultText, $resultRequest ] = $this->executeSpecialPage(
			null,
			new FauxRequest(
				[
					NewEntitySchema::FIELD_LABEL => $testLabel,
				],
				true
			),
			'qqq',
			$testuser
		);

		$this->assertStringContainsString(
			'⧼Something went wrong⧽',
			$resultText
		);
	}

	public function testNewSchemaIsNotCreatedWithInvalidData() {
		$this->setUserLang( 'qqx' );
		[ $html ] = $this->executeSpecialPage(
			null,
			new FauxRequest(
				[

				], true
			)
		);

		$this->assertStringContainsString(
			'(entityschema-error-',
			$html,
			'error status message is missing'
		);
		$this->assertStringContainsString(
			'(htmlform-required)',
			$html,
			'message about required value is missing'
		);
	}

	public function testShowWarningForAnonymousUsers() {
		$this->disableAutoCreateTempUser();
		$this->setUserLang( 'qqx' );
		[ $html ] = $this->executeSpecialPage(
			null,
			new FauxRequest(
				[

				], true
			)
		);

		$this->assertStringContainsString(
			'(entityschema-anonymouseditwarning)',
			$html,
			'anonymous edit warning is missing'
		);
	}

	public function testDoNotShowWarningForAnonymousUsersWhenTempUserEnabled() {
		$this->enableAutoCreateTempUser();
		$this->setUserLang( 'qqx' );
		[ $html ] = $this->executeSpecialPage(
			null,
			new FauxRequest(
				[

				], true
			)
		);

		$this->assertStringNotContainsString(
			'(entityschema-anonymouseditwarning)',
			$html,
			'anonymous edit warning is present'
		);
	}

	public function testCaptchaWidgetAndPrivacyNoticeAreRenderedForCreateTrigger(): void {
		$this->configureHCaptchaForCreateTrigger();

		[ $html ] = $this->executeSpecialPage( null, null, 'en' );

		$this->assertStringContainsString( 'class="captcha"', $html );
		$this->assertStringContainsString( 'h-captcha-privacy-policy', $html );
		$this->assertStringContainsString( 'https://www.hcaptcha.com/privacy', $html );
		$this->assertStringContainsString( 'https://www.hcaptcha.com/terms', $html );
	}

	public function testCaptchaWidgetIsNotRenderedForUserWhoCanSkipCaptcha(): void {
		$this->setGroupPermissions( [ '*' => [ 'skipcaptcha' => true ] ] );
		$this->configureHCaptchaForCreateTrigger();

		[ $html ] = $this->executeSpecialPage( null, null, 'en' );

		$this->assertStringNotContainsString( 'class="captcha"', $html );
	}

	public function testNewSchemaIsNotCreatedWithoutCaptchaResponse(): void {
		$this->configureHCaptchaForCreateTrigger();

		$testLabel = uniqid( 'testLabel_' . __FUNCTION__ . '_' );
		$request = new FauxRequest( [
			NewEntitySchema::FIELD_LABEL => $testLabel,
			NewEntitySchema::FIELD_LANGUAGE => 'en',
			'wpEditToken' => RequestContext::getMain()->getUser()->getEditToken(),
		], true );

		// ConfirmEdit reads the token from the global request.
		$this->setRequest( $request );

		[ , $response ] = $this->executeSpecialPage( null, $request, 'en' );

		$this->assertNull( $response->getHeader( 'location' ) );
		$this->assertStringNotContainsString(
			$testLabel,
			$this->getLastCreatedPageText() ?? ''
		);
	}

	public function testNewSchemaIsCreatedWithValidCaptchaResponse(): void {
		$this->configureHCaptchaForCreateTrigger();
		$this->installMockHttp( $this->makeFakeHttpRequest(
			json_encode( [ 'success' => true ] )
		) );

		$testLabel = uniqid( 'testLabel_' . __FUNCTION__ . '_' );
		$request = new FauxRequest( [
			NewEntitySchema::FIELD_LABEL => $testLabel,
			NewEntitySchema::FIELD_LANGUAGE => 'en',
			'h-captcha-response' => 'valid-token',
			'wpEditToken' => RequestContext::getMain()->getUser()->getEditToken(),
		], true );
		$this->setRequest( $request );

		[ , $response ] = $this->executeSpecialPage( null, $request, 'en' );

		$this->assertNotNull( $response->getHeader( 'location' ) );
		$this->assertStringContainsString(
			$testLabel,
			$this->getLastCreatedPageText() ?? ''
		);
	}

	public function testCreateTempUser(): void {
		$this->enableAutoCreateTempUser();
		$this->addTempUserHook();

		[ , $webResponse ] = $this->executeSpecialPage(
			null,
			new FauxRequest(
				[
					NewEntitySchema::FIELD_LABEL => 'label',
					NewEntitySchema::FIELD_LANGUAGE => 'en',
				],
				true
			)
		);

		$services = $this->getServiceContainer();
		$lastTitle = $this->getLastCreatedTitle();
		$revision = $services->getRevisionLookup()
			->getRevisionByTitle( $lastTitle );
		$user = $revision->getUser();
		$this->assertTrue( $services->getUserIdentityUtils()->isTemp( $user ) );
		$redirectUrl = $webResponse->getHeader( 'location' );
		$this->assertRedirectToEntitySchema( $lastTitle, $redirectUrl );
	}

	private function configureHCaptchaForCreateTrigger(): void {
		$this->markTestSkippedIfExtensionNotLoaded( 'ConfirmEdit' );

		$this->overrideConfigValues( [
			'CaptchaClass' => 'HCaptcha',
			'CaptchaTriggers' => [
				'create' => true,
				'edit' => false,
				'addurl' => false,
				'createaccount' => false,
				'badlogin' => false,
				'badloginperuser' => false,
			],
			'CaptchaTriggersOnNamespace' => [],
			'HCaptchaSiteKey' => 'test-site-key',
			'HCaptchaSecretKey' => 'test-secret-key',
			'HCaptchaEnterprise' => false,
			'HCaptchaSecureEnclave' => false,
			'HCaptchaInvisibleMode' => false,
			'HCaptchaApiUrl' => 'https://js.hcaptcha.com/1/api.js',
			'HCaptchaApiUrlIntegrityHash' => '',
		] );

		$this->getServiceContainer()->get( 'ConfirmEditCaptchaFactory' )
			->unsetGlobalInstancesForTests();
	}

	/**
	 * Gets the last created page (if any).
	 */
	private function getLastCreatedTitle(): ?PageIdentity {
		$row = $this->getDb()->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title' ] )
			->from( 'page' )
			->orderBy( [ 'page_id' ], SelectQueryBuilder::SORT_DESC )
			->caller( __METHOD__ )
			->fetchRow();
		if ( $row === false ) {
			return null;
		}
		return PageIdentityValue::localIdentity(
			(int)$row->page_id,
			(int)$row->page_namespace,
			$row->page_title
		);
	}

	/**
	 * Gets the text of the last created page (if any).
	 */
	protected function getLastCreatedPageText(): ?string {
		$lastTitle = $this->getLastCreatedTitle();
		if ( $lastTitle === null ) {
			return null;
		}
		$content = $this->getServiceContainer()
			->getRevisionLookup()
			->getRevisionByTitle( $lastTitle )
			->getContent( SlotRecord::MAIN );
		return ( $content instanceof TextContent ) ? $content->getText() : null;
	}

	protected function newSpecialPage(): NewEntitySchema {
		$services = $this->getServiceContainer();
		$captchaFactory = $services->hasService( 'ConfirmEditCaptchaFactory' )
			? $services->getService( 'ConfirmEditCaptchaFactory' )
			: null;
		return new NewEntitySchema(
			$services->getTempUserConfig(),
			new SettingsArray( [
				'dataRightsUrl' => '',
				'dataRightsText' => '',
				'tmpEnableHCaptchaIntegration' => true,
			] ),
			EntitySchemaServices::getIdGenerator( $services ),
			EntitySchemaServices::getMediaWikiPageUpdaterFactory( $services ),
			$captchaFactory
		);
	}

}

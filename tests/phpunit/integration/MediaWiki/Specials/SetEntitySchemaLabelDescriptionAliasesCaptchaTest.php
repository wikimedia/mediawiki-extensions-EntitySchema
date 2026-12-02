<?php

declare( strict_types = 1 );

namespace EntitySchema\Tests\Integration\MediaWiki\Specials;

use EntitySchema\Tests\Integration\EntitySchemaIntegrationTestCaseTrait;
use MediaWiki\Extension\ConfirmEdit\hCaptcha\HCaptcha;
use MediaWiki\Extension\ConfirmEdit\Store\CaptchaStore;
use MediaWiki\Request\FauxRequest;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Tests\Specials\SpecialPageTestBase;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;
use MockHttpTrait;
use Wikibase\Repo\WikibaseRepo;

/**
 * @covers \EntitySchema\MediaWiki\Specials\SetEntitySchemaLabelDescriptionAliases
 * @covers \EntitySchema\MediaWiki\Hooks\SpecialPageInitListHookHandler
 *
 * @group Database
 *
 * @license GPL-2.0-or-later
 */
class SetEntitySchemaLabelDescriptionAliasesCaptchaTest extends SpecialPageTestBase {
	use EntitySchemaIntegrationTestCaseTrait;
	use MockHttpTrait;
	use TempUserTestTrait;

	protected function setUp(): void {
		parent::setUp();
		$this->markTestSkippedIfExtensionNotLoaded( 'WikibaseRepository' );
		$this->markTestSkippedIfExtensionNotLoaded( 'ConfirmEdit' );
		$this->getServiceContainer()->get( 'ConfirmEditCaptchaFactory' )->unsetGlobalInstancesForTests();
		$this->disableAutoCreateTempUser();
		$this->overrideConfigValues( [
			'GroupPermissions' => [ '*' => [ 'read' => true, 'edit' => true ] ],
			// HCaptchaOutput renders the create captcha (from the special page title), not the edit one.
			'CaptchaClass' => HCaptcha::class,
			'CaptchaTriggers' => [ 'edit' => true ],
			'CaptchaTriggersOnNamespace' => [],
			'HCaptchaSiteKey' => 'test-site-key',
			'HCaptchaSecretKey' => 'test-secret',
			'HCaptchaInvisibleMode' => false,
		] );
		$this->setHCaptchaIntegration( true );
	}

	protected function tearDown(): void {
		if ( $this->getServiceContainer()->hasService( 'ConfirmEditCaptchaFactory' ) ) {
			$this->getServiceContainer()->get( 'ConfirmEditCaptchaFactory' )->unsetGlobalInstancesForTests();
			CaptchaStore::unsetInstanceForTests();
		}
		parent::tearDown();
	}

	protected function newSpecialPage(): SpecialPage {
		return $this->getServiceContainer()->getSpecialPageFactory()
			->getPage( 'SetEntitySchemaLabelDescriptionAliases' );
	}

	public static function provideInvisibleMode(): iterable {
		yield 'checkbox' => [ false ];
		yield 'invisible' => [ true ];
	}

	/**
	 * @dataProvider provideInvisibleMode
	 */
	public function testEditFormShowsWidgetAndOnePrivacyNotice( bool $invisible ): void {
		$this->createTestSchema();
		$this->overrideConfigValue( 'HCaptchaInvisibleMode', $invisible );
		[ $html ] = $this->executeSpecialPage( 'E123/en' );

		$this->assertSelectorMatchesOneElement( $html, 'form #h-captcha[data-sitekey="test-site-key"]' );
		$this->assertSelectorMatchesOneElement( $html, 'form .h-captcha-privacy-policy' );
		$this->assertSame( $invisible, str_contains( $html, 'data-size="invisible"' ) );
	}

	public function testNoWidgetWhenFeatureFlagDisabled(): void {
		$this->createTestSchema();
		$this->setHCaptchaIntegration( false );
		[ $html ] = $this->executeSpecialPage( 'E123/en' );
		$this->assertStringNotContainsString( 'h-captcha', $html );
		$this->assertSelectorMatchesOneElement( $html, 'form #entityschema-special-schema-id-submit' );
	}

	public function testNoWidgetWhenTriggerDisabled(): void {
		$this->createTestSchema();
		$this->overrideConfigValue( 'CaptchaTriggers', [ 'edit' => false ] );
		[ $html ] = $this->executeSpecialPage( 'E123/en' );
		$this->assertStringNotContainsString( 'h-captcha', $html );
	}

	public function testNoWidgetWhenUserCanSkip(): void {
		$this->createTestSchema();
		$this->setGroupPermissions( [ '*' => [ 'skipcaptcha' => true ] ] );
		[ $html ] = $this->executeSpecialPage( 'E123/en' );
		$this->assertStringNotContainsString( 'h-captcha', $html );
	}

	public function testSaveWithoutCaptchaIsRejected(): void {
		$this->createTestSchema();
		$this->installMockHttp();

		[ $html, $response ] = $this->submitLabel( '' );

		$this->assertNull( $response->getHeader( 'Location' ) );
		$this->assertStringContainsString( 'captcha-edit-fail', $html );
		$this->assertSelectorMatchesOneElement( $html, 'form #h-captcha' );
		$this->assertSame( 'Schema label', $this->getCurrentSchemaContent( 'E123' )['labels']['en'] );
	}

	public function testSaveWithValidCaptcha(): void {
		$this->createTestSchema();
		$this->installMockHttp( $this->makeFakeHttpRequest( '{"success":true}' ) );

		[ , $response ] = $this->submitLabel( 'valid-token' );

		$this->assertStringContainsString( 'EntitySchema:E123', $response->getHeader( 'Location' ) ?? '' );
		$this->assertSame( 'New label', $this->getCurrentSchemaContent( 'E123' )['labels']['en'] );
	}

	public function testWidgetShownAgainWhenAnotherFilterRejectsSolvedEdit(): void {
		$this->createTestSchema();
		$this->installMockHttp( $this->makeFakeHttpRequest( '{"success":true}' ) );
		$this->setTemporaryHook( 'EditFilterMergedContent', static function ( $context, $content, $status ) {
			$status->fatal( __CLASS__ );
			return false;
		}, false );

		[ $html, $response ] = $this->submitLabel( 'valid-token' );

		$this->assertNull( $response->getHeader( 'Location' ) );
		$this->assertStringContainsString( __CLASS__, $html );
		$this->assertSelectorMatchesOneElement( $html, 'form #h-captcha' );
		$this->assertSame( 'Schema label', $this->getCurrentSchemaContent( 'E123' )['labels']['en'] );
	}

	private function submitLabel( string $token ): array {
		$request = new FauxRequest( [
			'ID' => 'E123',
			'languagecode' => 'en',
			'label' => 'New label',
			'description' => '',
			'aliases' => '',
			'base-rev' => $this->getCurrentSchemaRevisionId( 'E123' ),
			'h-captcha-response' => $token,
		], true );
		$this->setRequest( $request );
		return $this->executeSpecialPage( '', $request, null, $this->getTestUser()->getUser() );
	}

	private function setHCaptchaIntegration( bool $enabled ): void {
		$settings = clone WikibaseRepo::getSettings( $this->getServiceContainer() );
		$settings->setSetting( 'tmpEnableHCaptchaIntegration', $enabled );
		$this->setService( 'WikibaseRepo.Settings', $settings );
	}

	private function createTestSchema(): void {
		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( Title::makeTitle( NS_ENTITYSCHEMA_JSON, 'E123' ) );
		$this->saveSchemaPageContent( $page, [
			'labels' => [ 'en' => 'Schema label' ],
			'descriptions' => [ 'en' => 'Schema description' ],
			'aliases' => [],
			'schemaText' => 'abc',
			'serializationVersion' => '3.0',
		] );
	}

}

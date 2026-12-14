<?php

declare( strict_types = 1 );

namespace EntitySchema\MediaWiki\Actions;

use EntitySchema\DataAccess\EntitySchemaStatus;
use EntitySchema\DataAccess\MediaWikiRevisionEntitySchemaUpdater;
use EntitySchema\Domain\Model\EntitySchemaId;
use EntitySchema\MediaWiki\Content\EntitySchemaContent;
use EntitySchema\MediaWiki\EntitySchemaRedirectTrait;
use EntitySchema\Presentation\InputValidator;
use EntitySchema\Services\Converter\EntitySchemaConverter;
use MediaWiki\Actions\FormAction;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\ConfirmEdit\CaptchaTriggers;
use MediaWiki\Extension\ConfirmEdit\SimpleCaptcha\SimpleCaptcha;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\Article;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;
use MediaWiki\User\Options\UserOptionsLookup;
use MediaWiki\User\TempUser\TempUserConfig;
use RuntimeException;
use Wikibase\Repo\CopyrightMessageBuilder;
use Wikibase\Repo\Specials\SpecialPageCopyrightView;
use Wikibase\Repo\View\CaptchaFormFieldsService;
use Wikimedia\Assert\Assert;

/**
 * Edit a EntitySchema via the mediawiki editing action
 *
 * @license GPL-2.0-or-later
 */
class EntitySchemaEditAction extends FormAction {

	use EntitySchemaRedirectTrait;

	public const FIELD_SCHEMA_TEXT = 'schema-text';
	public const FIELD_BASE_REV = 'base-rev';
	public const FIELD_EDIT_SUMMARY = 'edit-summary';
	public const FIELD_IGNORE_EMPTY_SUMMARY = 'ignore-blank-summary';

	private InputValidator $inputValidator;
	private string $submitMsgKey;
	private UserOptionsLookup $userOptionsLookup;
	private SpecialPageCopyrightView $copyrightView;
	private TempUserConfig $tempUserConfig;
	private CaptchaFormFieldsService $captchaFormFieldsService;
	private ?SimpleCaptcha $captcha = null;

	/**
	 * Used to stash the status between {@link self::onSubmit()} and {@link self::onSuccess()}
	 * (FormAction does not pass the status into onSuccess).
	 */
	private ?EntitySchemaStatus $status = null;

	public function __construct(
		Article $article,
		IContextSource $context,
		InputValidator $inputValidator,
		bool $editSubmitButtonLabelPublish,
		UserOptionsLookup $userOptionsLookup,
		string $dataRightsUrl,
		string $dataRightsText,
		TempUserConfig $tempUserConfig,
		CaptchaFormFieldsService $captchaFormFieldsService
	) {
		parent::__construct( $article, $context );
		$this->inputValidator = $inputValidator;
		$this->userOptionsLookup = $userOptionsLookup;
		$this->submitMsgKey = $editSubmitButtonLabelPublish ? 'publishchanges' : 'savechanges';
		$this->copyrightView = new SpecialPageCopyrightView(
			new CopyrightMessageBuilder(),
			$dataRightsUrl,
			$dataRightsText
		);
		$this->tempUserConfig = $tempUserConfig;
		$this->captchaFormFieldsService = $captchaFormFieldsService;
	}

	public function show(): void {
		parent::show();

		$output = $this->getOutput();
		$output->clearSubtitle();
		$output->addModules( [
			'ext.EntitySchema.action.edit',
		] );
		$output->addJsConfigVars(
			'wgEntitySchemaSchemaTextMaxSizeBytes',
			intval( $this->getContext()->getConfig()->get( 'EntitySchemaSchemaTextMaxSizeBytes' ) )
		);
	}

	/**
	 * Process the form on POST submission.
	 *
	 * If you don't want to do anything with the form, just return false here.
	 *
	 * This method will be passed to the HTMLForm as a submit callback (see
	 * HTMLForm::setSubmitCallback) and must return as documented for HTMLForm::trySubmit.
	 *
	 * @see HTMLForm::setSubmitCallback()
	 * @see HTMLForm::trySubmit()
	 *
	 * @param array $data
	 *
	 * @return bool|string|array|Status Must return as documented for HTMLForm::trySubmit
	 */
	public function onSubmit( $data ) {
		$request = $this->getContext()->getRequest();
		$output = $this->getOutput();
		$context = $this->getContext();
		$revisionStore = MediaWikiServices::getInstance()->getRevisionStore();
		$currentRevision = $revisionStore->getKnownLatestRevision( $context->getTitle() );
		if ( !$currentRevision ) {
			return Status::newFatal( $this->msg( 'entityschema-error-schemadeleted' ) );
		}

		$content = $currentRevision->getContent( SlotRecord::MAIN );
		if ( !$content instanceof EntitySchemaContent ) {
			return Status::newFatal( $this->msg( 'entityschema-error-schemadeleted' ) );
		}

		$user = $this->getUser();
		if (
			$data['edit-summary'] === ''
			&& $this->userOptionsLookup->getOption( $user, 'forceeditsummary' ) === '1'
			&& !$request->getBool( self::FIELD_IGNORE_EMPTY_SUMMARY )
		) {
			return $output->wrapWikiMsg( "<div id='mw-missingsummary'>\n$1\n</div>",
				[ 'missingsummary', $this->msg( $this->submitMsgKey )->text() ] );
		}
		$id = new EntitySchemaId( $this->getTitle()->getText() );
		$schemaUpdater = MediaWikiRevisionEntitySchemaUpdater::newFromContext( $this->getContext() );

		$this->status = $schemaUpdater->updateSchemaText(
			$id,
			$data[self::FIELD_SCHEMA_TEXT],
			(int)$data[self::FIELD_BASE_REV],
			trim( $data[self::FIELD_EDIT_SUMMARY] )
		);
		$this->status->replaceMessage( 'edit-conflict', 'entityschema-error-schematext-conflict' );
		return Status::wrap( $this->status );
	}

	protected function alterForm( HTMLForm $form ): void {
		$form->suppressDefaultSubmit();
		$request = $this->getContext()->getRequest();
		if ( $request->getVal( 'wpedit-summary' ) === '' ) {
			$form->addHiddenField( self::FIELD_IGNORE_EMPTY_SUMMARY, true );
		}

		$form->addFields( [ [
			'type' => 'info',
			'default' => $this->getCopyrightHTML(),
			'raw' => true,
		] ] );
		if ( $this->getUser()->isAnon() && !$this->tempUserConfig->isEnabled() ) {
			$form->addFields( [ [
				'type' => 'info',
				'default' => $this->msg(
					'entityschema-anonymouseditwarning'
				)->parse(),
				'raw' => true,
			] ] );
		}

		$form->addButton( [
			'name' => 'wpSave',
			// The IDs of the save button of the core edit form, as the hCaptcha
			// of ConfirmEdit uses them on action=edit and action=submit.
			'id' => 'wpSaveWidget',
			'value' => $this->msg( $this->submitMsgKey )->text(),
			'label' => $this->msg( $this->submitMsgKey )->text(),
			'attribs' => [
				'accessKey' => $this->msg( 'accesskey-save' )->plain(),
				'inputId' => 'wpSave',
				'infusable' => true,
			],
			'flags' => [ 'primary', 'progressive' ],
			'type' => 'submit',
		] );
		$form->addFooterHtml(
			$this->captchaFormFieldsService->getCaptchaPrivacyNoticeHtml(
				$this->captcha, $this->getContext()->getConfig(), $this, true
			)
		);
		$form->setValidationErrorMessage( [ [ 'entityschema-error-one-more-message-available' ] ] );
	}

	/**
	 * @return string HTML
	 */
	private function getCopyrightHTML() {
		return $this->copyrightView
			->getHtml( $this->getLanguage(), $this->submitMsgKey );
	}

	protected function getFormFields(): array {
		$context = $this->getContext();
		$revisionStore = MediaWikiServices::getInstance()->getRevisionStore();
		$currentRevRecord = $revisionStore->getKnownLatestRevision( $context->getTitle() );
		if ( !$currentRevRecord ) {
			throw new RuntimeException( $this->msg( 'entityschema-error-schemadeleted' )->text() );
		}

		/** @var EntitySchemaContent $content */
		$content = $currentRevRecord->getContent( SlotRecord::MAIN );
		// @phan-suppress-next-line PhanUndeclaredMethod
		$schemaText = ( new EntitySchemaConverter() )->getSchemaText( $content->getText() );
		$baseRev = $this->getContext()->getRequest()->getInt(
			'wp' . self::FIELD_BASE_REV,
			$currentRevRecord->getId()
		);

		$formFields = [
			self::FIELD_SCHEMA_TEXT => [
				'type' => 'textarea',
				'default' => $schemaText,
				'label-message' => 'entityschema-editpage-schema-inputlabel',
				'validation-callback' => [ $this->inputValidator, 'validateSchemaTextLength' ],
			],
			self::FIELD_BASE_REV => [
				'type' => 'hidden',
				'default' => $baseRev,
			],
			self::FIELD_EDIT_SUMMARY => [
				'type' => 'text',
				'default' => '',
				'label-message' => 'entityschema-summary-generated',
			],
		];
		$this->addCaptchaIfRequired( $formFields );
		return $formFields;
	}

	private function getCaptchaForPage(): ?SimpleCaptcha {
		$title = Title::makeTitle( NS_ENTITYSCHEMA_JSON, 'EditEntitySchema' );
		return $this->captchaFormFieldsService->getTriggeredCaptcha( CaptchaTriggers::EDIT, $title, $this->getUser() );
	}

	private function addCaptchaIfRequired( array &$formFields ): void {
		if ( !$this->captchaFormFieldsService->hasCaptchaFactory() ) {
			return;
		}
		$this->captcha = $captcha = $this->getCaptchaForPage();
		if ( $captcha === null ) {
			return;
		}
		$formFields['captcha'] = [
			'type' => 'info',
			// Rendered after submit so the widget can show a failed attempt.
			'nodata' => true,
			// Drop ConfirmEdit's invisible-mode privacy notice; execute() adds it below the button.
			'default' => fn (): string => preg_replace( '~<div class="h-captcha-privacy-policy">.*?</div>~s', '',
				$this->captchaFormFieldsService->renderCaptcha(
					$captcha, CaptchaTriggers::EDIT, 'entityschema-edit', $this->getOutput()
				)
			),
			'raw' => true,
		];
	}

	protected function usesOOUI(): bool {
		return true;
	}

	/**
	 * Do something exciting on successful processing of the form.  This might be to show
	 * a confirmation message (watch, rollback, etc) or to redirect somewhere else (edit,
	 * protect, etc).
	 */
	public function onSuccess(): void {
		Assert::precondition( $this->status !== null,
			'$this->status must have been set by onSubmit()' );
		$this->redirectToEntitySchema( $this->status,
			$this->getRequest()->getVal( 'redirectparams', '' ) );
	}

	/**
	 * Return the name of the action this object responds to
	 *
	 * @return string Lowercase name
	 */
	public function getName(): string {
		return 'edit';
	}

	public function getRestriction(): string {
		return $this->getName();
	}

}

<?php
namespace MediaWiki\Extension\ArticleContentArea;

use InvalidArgumentException;
use MediaWiki\Html\Html;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Parser;
use Wikimedia\Rdbms\DBError;

class Hooks implements
	\MediaWiki\Hook\MakeGlobalVariablesScriptHook,
	\MediaWiki\Hook\ParserFirstCallInitHook,
	\MediaWiki\Hook\OutputPageParserOutputHook
{

	/**
	 * Hides the error shown where a page gives an invalid content area. The
	 * error is hidden inline as well, so this is not what keeps it from
	 * readers; it marks the parser output as holding one.
	 */
	public const ERROR_STYLES = 'ext.articleContentArea.error';

	/** Shows that error again, to editors */
	public const EDITOR_ERROR_STYLES = 'ext.articleContentArea.error.editor';

	/** The tracking category of pages that give an invalid content area */
	public const INVALID_CATEGORY = 'articlecontentarea-invalid-category';

	/**
	 * Set our function hook
	 *
	 * @inheritDoc
	 */
	public function onParserFirstCallInit( $parser ): void {
		$parser->setFunctionHook( 'articlecontentarea', [ __CLASS__, 'setArticleContentArea' ] );
	}

	/**
	 * Save data from ParserOutput to OutputPage
	 *
	 * @inheritDoc
	 */
	public function onOutputPageParserOutput( $outputPage, $parserOutput ): void {
		$outputPage->setProperty(
			ArticleContentArea::$DATA_VAR, $parserOutput->getPageProperty( ArticleContentArea::$DATA_VAR )
		);

		// The parser output is the same for every viewer, and hides the error;
		// who sees it is decided here, for each request
		if ( in_array( self::ERROR_STYLES, $parserOutput->getModuleStyles(), true ) ) {
			$authority = $outputPage->getAuthority();
			if ( $authority->isRegistered() && $authority->isAllowed( 'edit' ) ) {
				$outputPage->addModuleStyles( [ self::EDITOR_ERROR_STYLES ] );
			}
		}
	}

	/**
	 * Parser hook handler for `{{#articlecontentarea}}`
	 *
	 * @param Parser &$parser : Parser instance available to render
	 *  wikitext into HTML, or parser methods.
	 * @param string $articleContentArea : the article type to set
	 *
	 * @return string|array HTML to insert in the page: nothing, or, for a
	 *  value that is not a valid content area, an error that only editors see
	 */
	public static function setArticleContentArea( Parser &$parser, string $articleContentArea ) {
		$articleContentArea = ArticleContentArea::normalizeContentArea( $articleContentArea );
		try {
			$isValid = ArticleContentArea::isValidContentArea( $articleContentArea );
		} catch ( DBError | InvalidArgumentException $e ) {
			self::keepStoredContentArea( $parser, $articleContentArea );
			return '';
		}

		$parser->getOutput()->setPageProperty(
			ArticleContentArea::$DATA_VAR, $isValid ? $articleContentArea : 'unknown'
		);

		// An empty value is no content area rather than an invalid one: the
		// page gives none, and templates have their own category for that
		if ( $isValid || $articleContentArea === '' ) {
			return '';
		}
		return self::reportInvalidContentArea( $parser, $articleContentArea );
	}

	/**
	 * Tell editors that the page gives a content area that is not valid.
	 *
	 * The page is added to a tracking category, so a page whose value became
	 * invalid later (a content area renamed or removed on the list) is listed
	 * at its next parse or links update. A preview shows a warning, and the
	 * page shows an inline error that only editors see: the parser output
	 * hides it, and onOutputPageParserOutput() shows it again for them.
	 *
	 * The error is hidden by an inline style, not only by a style module: the
	 * HTML is cached, and a cached page outlives the module where the module
	 * does not load, such as after this code is rolled back. The editors'
	 * module overrides it with `!important`.
	 *
	 * The
	 * error is also kept out of the text that other consumers read from the
	 * page HTML: `error` and `noprint` keep it out of TextExtracts, `noprint`
	 * out of ChatbotRagContent, and `navigation-not-searchable` out of the
	 * text that CirrusSearch indexes and shows in search snippets.
	 *
	 * @param Parser $parser
	 * @param string $value The value the page gives, normalized
	 * @return array Parser function result: the error, as HTML
	 */
	private static function reportInvalidContentArea( Parser $parser, string $value ): array {
		$output = $parser->getOutput();
		// Strip markers (from <nowiki>, a tag or a template) would show as
		// UNIQ…QINU once escaped, and they are not part of what an editor wrote
		$value = $parser->killMarkers( $value );
		$parser->addTrackingCategory( self::INVALID_CATEGORY );

		/** @var ValidContentAreaListLink $listLink */
		$listLink = MediaWikiServices::getInstance()->getService( 'ArticleContentArea.ValidContentAreaListLink' );
		$url = $listLink->getUrl();
		$categoryText = $listLink->getCategoryText();
		// The message parameters are wikitext; the value is shown, never read as markup
		if ( $url !== null && $categoryText !== null ) {
			$key = 'articlecontentarea-invalid';
			$params = [ wfEscapeWikiText( $value ), $url, wfEscapeWikiText( $categoryText ) ];
		} else {
			$key = 'articlecontentarea-invalid-nolink';
			$params = [ wfEscapeWikiText( $value ) ];
		}

		$output->addWarningMsg( $key, ...$params );
		$output->addModuleStyles( [ self::ERROR_STYLES ] );

		$html = Html::rawElement(
			'span',
			[
				'class' => 'error ext-articlecontentarea-error noprint navigation-not-searchable',
				'style' => 'display: none;',
			],
			$parser->msg( $key, ...$params )->parse()
		);
		return [ $html, 'isHTML' => true, 'noparse' => true ];
	}

	/**
	 * Where the list of valid content areas cannot be read, keep what the page has.
	 *
	 * This never fails the parse, so a page view never fails for it. The page
	 * keeps the content area it has stored, the same on every path: a view
	 * stores nothing, and an edit or a links update writes back the value that
	 * was already there, so no page is stored as 'unknown' because of a failed
	 * read. A page with no stored content area gets none. The output is not
	 * cached, so the next view parses again. What is lost: an edit made while
	 * the list cannot be read that changes the content area keeps the old one
	 * until the page's links are next updated; the warning names the page.
	 *
	 * @param Parser $parser
	 * @param string $written The content area the page now gives
	 */
	private static function keepStoredContentArea( Parser $parser, string $written ): void {
		$output = $parser->getOutput();
		$output->updateCacheExpiry( 0 );

		$title = Title::castFromPageReference( $parser->getPage() );
		$stored = null;
		if ( $title && $title->getArticleID() ) {
			try {
				$props = MediaWikiServices::getInstance()->getPageProps()
					->getProperties( $title, ArticleContentArea::$DATA_VAR );
				$stored = $props ? (string)reset( $props ) : null;
			} catch ( DBError $e ) {
				// Nothing stored that can be read either
			}
		}

		LoggerFactory::getInstance( 'ArticleContentArea' )->warning(
			'Could not check the content area of {page}; it keeps {stored} instead of {written}',
			[
				'page' => $title ? $title->getPrefixedText() : '(none)',
				'stored' => $stored ?? '(none)',
				'written' => $written,
			]
		);
		if ( $stored !== null ) {
			$output->setPageProperty( ArticleContentArea::$DATA_VAR, $stored );
		}
	}

	/**
	 * Save the content area as a JS variable
	 *
	 * @inheritDoc
	 */
	public function onMakeGlobalVariablesScript( &$vars, $out ): void {
		$vars['wgArticleContentArea'] = $out->getProperty( ArticleContentArea::$DATA_VAR );
	}
}

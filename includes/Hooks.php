<?php
namespace MediaWiki\Extension\ArticleContentArea;

use InvalidArgumentException;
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
	}

	/**
	 * Parser hook handler for `{{#articlecontentarea}}`
	 *
	 * @param Parser &$parser : Parser instance available to render
	 *  wikitext into HTML, or parser methods.
	 * @param string $articleContentArea : the article type to set
	 *
	 * @return string HTML to insert in the page.
	 */
	public static function setArticleContentArea( Parser &$parser, string $articleContentArea ): string {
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

		return '';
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

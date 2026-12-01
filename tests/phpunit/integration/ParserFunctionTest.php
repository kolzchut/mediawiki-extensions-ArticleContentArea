<?php

namespace MediaWiki\Extension\ArticleContentArea\Tests\Integration;

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\ArticleContentArea\ArticleContentArea;
use MediaWiki\Extension\ArticleContentArea\ValidContentAreaLookup;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use ParserOptions;
use Psr\Log\NullLogger;
use Wikimedia\Rdbms\DBConnectionError;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;

/**
 * What `{{#articlecontentarea:…}}` stores
 *
 * @covers \MediaWiki\Extension\ArticleContentArea\Hooks
 * @covers \MediaWiki\Extension\ArticleContentArea\ArticleContentArea
 * @covers \MediaWiki\Extension\ArticleContentArea\ValidContentAreaLookup
 * @group ArticleContentArea
 * @group Database
 */
class ParserFunctionTest extends MediaWikiIntegrationTestCase {

	private const CATEGORY = 'ArticleContentAreaTest areas';

	private const INVALID = 'Not a content area';

	/**
	 * @param string $value
	 * @return mixed The page property the parser function set
	 */
	private function storedContentArea( string $value ) {
		$output = $this->getServiceContainer()->getParserFactory()->getInstance()->parse(
			"{{#articlecontentarea:$value}}",
			Title::makeTitle( NS_MAIN, 'ArticleContentAreaTest page' ),
			ParserOptions::newFromAnon()
		);
		return $output->getPageProperty( ArticleContentArea::$DATA_VAR );
	}

	private function addToCategory( string $page, string $category ): void {
		$pageId = $this->getExistingTestPage( $page )->getId();
		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'categorylinks' )
			->row( [
				'cl_from' => $pageId,
				'cl_to' => str_replace( ' ', '_', $category ),
				'cl_sortkey' => strtoupper( $page ),
				'cl_sortkey_prefix' => '',
				'cl_timestamp' => $this->getDb()->timestamp(),
				'cl_collation' => 'uppercase',
				'cl_type' => 'page',
			] )
			->caller( __METHOD__ )
			->execute();
	}

	private function setUpWiki( ?string $categoryName, ?string $sourceWiki = null ): void {
		$this->overrideConfigValues( [
			'ArticleContentAreaCategoryName' => $categoryName,
			'ArticleContentAreaSourceWiki' => $sourceWiki,
		] );
	}

	public function testNoCategoryConfiguredStoresUnknown(): void {
		$this->setUpWiki( null );

		$this->assertFalse( ArticleContentArea::isValidContentArea( self::INVALID ) );
		$this->assertSame( 'unknown', $this->storedContentArea( self::INVALID ) );
		$this->assertSame( 'unknown', $this->storedContentArea( 'Housing' ) );
	}

	/**
	 * Before, an empty list made every value valid: the case of the ar and ru
	 * wikis, which have no local copy of the hub wiki's category
	 */
	public function testAnEmptyLocalCategoryStoresUnknown(): void {
		$this->setUpWiki( self::CATEGORY );

		$this->assertSame( [], ArticleContentArea::getValidContentAreas() );
		$this->assertFalse( ArticleContentArea::isValidContentArea( self::INVALID ) );
		$this->assertFalse( ArticleContentArea::isValidContentArea( 'Housing' ) );
		$this->assertFalse( ArticleContentArea::isValidContentArea( [ 'Housing' ] ) );
		$this->assertSame( 'unknown', $this->storedContentArea( self::INVALID ) );
		$this->assertSame( 'unknown', $this->storedContentArea( 'Housing' ) );
	}

	public function testAMemberOfTheLocalCategoryIsStored(): void {
		$this->addToCategory( 'ArticleContentAreaTest housing', self::CATEGORY );
		$this->setUpWiki( self::CATEGORY );

		$this->assertSame(
			'ArticleContentAreaTest housing',
			$this->storedContentArea( ' ArticleContentAreaTest housing ' )
		);
		$this->assertSame( 'unknown', $this->storedContentArea( self::INVALID ) );
		$this->assertSame( 'unknown', $this->storedContentArea( 'Housing' ) );
	}

	/**
	 * Invisible characters around the value, such as a right-to-left mark
	 * copied in with the name, do not make a listed name invalid
	 */
	public function testInvisibleCharactersAroundAMemberAreStripped(): void {
		$this->addToCategory( 'ArticleContentAreaTest housing', self::CATEGORY );
		$this->setUpWiki( self::CATEGORY );

		$this->assertSame(
			'ArticleContentAreaTest housing',
			$this->storedContentArea( "\u{200E}ArticleContentAreaTest housing\u{200F}\u{00A0}" )
		);
		$this->assertSame( 'unknown', $this->storedContentArea( "ArticleContentAreaTest\u{200F}housing" ) );
	}

	public function testThisWikiNamedAsTheSourceWikiReadsItsOwnCategory(): void {
		$this->addToCategory( 'ArticleContentAreaTest housing', self::CATEGORY );
		$this->setUpWiki( self::CATEGORY, WikiMap::getCurrentWikiId() );

		$this->assertSame( [ 'ArticleContentAreaTest housing' ], ArticleContentArea::getValidContentAreas() );
	}

	/**
	 * A wiki whose local category is empty accepts the source wiki's names, and
	 * only them
	 */
	public function testAWikiWithAnEmptyLocalCategoryStoresTheSourceWikiNames(): void {
		$this->setUpWiki( self::CATEGORY, 'hubwiki' );
		$hubDb = $this->createMock( IReadableDatabase::class );
		$hubDb->method( 'newSelectQueryBuilder' )
			->willReturnCallback( static fn () => new SelectQueryBuilder( $hubDb ) );
		$hubDb->method( 'selectFieldValues' )->willReturn( [ 'זכויות_עובדים' ] );
		$services = $this->getServiceContainer();
		$this->setService( 'ArticleContentArea.ValidContentAreaLookup', new class(
			self::CATEGORY,
			'hubwiki',
			$services->getDBLoadBalancerFactory(),
			$services->getTitleParser(),
			new NullLogger(),
			$hubDb
		) extends ValidContentAreaLookup {
			/** @var IReadableDatabase */
			private $hubDb;

			public function __construct( $categoryName, $sourceWiki, $lbFactory, $titleParser, $logger, $hubDb ) {
				parent::__construct( $categoryName, $sourceWiki, $lbFactory, $titleParser, $logger );
				$this->hubDb = $hubDb;
			}

			protected function getSourceWikiDatabase( string $sourceWiki ): IReadableDatabase {
				return $this->hubDb;
			}
		} );

		$this->assertSame( 'זכויות עובדים', $this->storedContentArea( 'זכויות עובדים' ) );
		$this->assertSame( 'unknown', $this->storedContentArea( self::INVALID ) );
	}

	/**
	 * From here on, the list cannot be read
	 */
	private function breakTheList(): void {
		$services = $this->getServiceContainer();
		$this->setService( 'ArticleContentArea.ValidContentAreaLookup', new class(
			self::CATEGORY,
			'hubwiki',
			$services->getDBLoadBalancerFactory(),
			$services->getTitleParser(),
			new NullLogger()
		) extends ValidContentAreaLookup {
			protected function getSourceWikiDatabase( string $sourceWiki ): IReadableDatabase {
				throw new DBConnectionError( null, 'hub down' );
			}
		} );
		$this->setUpWiki( self::CATEGORY, 'hubwiki' );
	}

	/**
	 * A page whose content area is stored, while the list can be read
	 *
	 * @return Title
	 */
	private function pageWithAStoredContentArea(): Title {
		$this->addToCategory( 'ArticleContentAreaTest housing', self::CATEGORY );
		$this->setUpWiki( self::CATEGORY );
		$title = Title::makeTitle( NS_MAIN, 'ArticleContentAreaTest subject' );
		$this->editPage( $title, '{{#articlecontentarea:ArticleContentAreaTest housing}}' );
		DeferredUpdates::doUpdates();
		$this->assertSame( 'ArticleContentAreaTest housing', $this->storedProperty( $title ) );
		return $title;
	}

	/**
	 * @param Title $title
	 * @return string|false The page_props row, read from the database
	 */
	private function storedProperty( Title $title ) {
		return $this->getDb()->newSelectQueryBuilder()
			->select( 'pp_value' )
			->from( 'page_props' )
			->where( [ 'pp_page' => $title->getArticleID(), 'pp_propname' => ArticleContentArea::$DATA_VAR ] )
			->caller( __METHOD__ )
			->fetchField();
	}

	/**
	 * A view while the list cannot be read does not fail, keeps the stored
	 * value, and is not cached
	 */
	public function testAViewWhileTheListCannotBeReadKeepsTheStoredValue(): void {
		$title = $this->pageWithAStoredContentArea();
		$this->breakTheList();

		$output = $this->getServiceContainer()->getParserFactory()->getInstance()->parse(
			'{{#articlecontentarea:' . self::INVALID . '}}',
			$title,
			ParserOptions::newFromAnon()
		);

		$this->assertSame(
			'ArticleContentAreaTest housing',
			$output->getPageProperty( ArticleContentArea::$DATA_VAR )
		);
		$this->assertSame( 0, $output->getCacheExpiry() );
	}

	/**
	 * A page with nothing stored gets nothing, rather than 'unknown' or an error
	 */
	public function testAViewOfAPageWithNothingStoredSetsNothing(): void {
		$this->breakTheList();

		$this->assertNull( $this->storedContentArea( 'זכויות עובדים' ) );
	}

	/**
	 * An edit while the list cannot be read saves, and stores the value the
	 * page had rather than 'unknown'
	 */
	public function testAnEditWhileTheListCannotBeReadKeepsTheStoredValue(): void {
		$title = $this->pageWithAStoredContentArea();
		$this->breakTheList();

		$status = $this->editPage(
			$title,
			"{{#articlecontentarea:" . self::INVALID . "}}\n[[Category:ArticleContentAreaTest edited]]"
		);
		DeferredUpdates::doUpdates();

		$this->assertStatusGood( $status );
		// The links update ran: the new category link is stored
		$this->assertSame( 1, (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'categorylinks' )
			->where( [ 'cl_from' => $title->getArticleID(), 'cl_to' => 'ArticleContentAreaTest_edited' ] )
			->caller( __METHOD__ )
			->fetchField() );
		$this->assertSame( 'ArticleContentAreaTest housing', $this->storedProperty( $title ) );
	}
}

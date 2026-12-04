<?php

namespace MediaWiki\Extension\ArticleContentArea\Tests\Integration;

use Interwiki;
use MediaWiki\Config\SiteConfiguration;
use MediaWiki\Extension\ArticleContentArea\ValidContentAreaListLink;
use MediaWiki\Interwiki\InterwikiLookup;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;

/**
 * Where an editor is sent for the list of valid content areas
 *
 * @covers \MediaWiki\Extension\ArticleContentArea\ValidContentAreaListLink
 * @group ArticleContentArea
 * @group Database
 */
class ValidContentAreaListLinkTest extends MediaWikiIntegrationTestCase {

	private const CATEGORY = 'קטגוריות ראשיות';

	/**
	 * @param array[] $prefixes Interwiki rows
	 * @return InterwikiLookup
	 */
	private function interwikiLookup( array $prefixes ): InterwikiLookup {
		$lookup = $this->createMock( InterwikiLookup::class );
		$lookup->method( 'getAllPrefixes' )->willReturn( $prefixes );
		$lookup->method( 'isValidInterwiki' )->willReturnCallback(
			static fn ( $prefix ) => in_array( $prefix, array_column( $prefixes, 'iw_prefix' ), true )
		);
		$lookup->method( 'fetch' )->willReturnCallback( static function ( $prefix ) use ( $prefixes ) {
			foreach ( $prefixes as $row ) {
				if ( $row['iw_prefix'] === $prefix ) {
					return new Interwiki( $prefix, $row['iw_url'] );
				}
			}
			return null;
		} );
		return $lookup;
	}

	/**
	 * @param string|null $categoryName
	 * @param string|null $sourceWiki
	 * @param array[] $prefixes
	 * @param SiteConfiguration|null $conf
	 * @return ValidContentAreaListLink
	 */
	private function listLink(
		?string $categoryName, ?string $sourceWiki, array $prefixes = [], ?SiteConfiguration $conf = null
	): ValidContentAreaListLink {
		return new ValidContentAreaListLink(
			$categoryName,
			$sourceWiki,
			$this->getServiceContainer()->getTitleFactory(),
			$this->interwikiLookup( $prefixes ),
			$conf ?? new SiteConfiguration()
		);
	}

	public function testNoCategoryNoLink(): void {
		$link = $this->listLink( null, null );

		$this->assertNull( $link->getUrl() );
		$this->assertNull( $link->getCategoryText() );
	}

	public function testThisWikisCategory(): void {
		$link = $this->listLink( self::CATEGORY, null );

		$this->assertSame( Title::makeTitle( NS_CATEGORY, 'קטגוריות_ראשיות' )->getFullURL(), $link->getUrl() );
		$this->assertSame( self::CATEGORY, $link->getCategoryText() );
	}

	public function testAnInterwikiWithTheSourceWikiId(): void {
		$link = $this->listLink( self::CATEGORY, 'hubwiki', [
			[ 'iw_prefix' => 'other', 'iw_url' => 'https://other.example/$1', 'iw_wikiid' => '' ],
			[ 'iw_prefix' => 'hub', 'iw_url' => 'https://hub.example/w/$1', 'iw_wikiid' => 'hubwiki' ],
		] );

		$this->assertSame( 'https://hub.example/w/Category:' . wfUrlencode( 'קטגוריות_ראשיות' ), $link->getUrl() );
	}

	/**
	 * Sibling-language wikis link to each other by language code, with no
	 * wiki ID on the interwiki row
	 */
	public function testAnInterwikiNamedAfterTheSourceWikisLanguage(): void {
		$conf = new SiteConfiguration();
		$conf->wikis = [ 'hubwiki', 'otherwiki' ];
		$conf->settings['wgLanguageCode'] = [ 'hubwiki' => 'he', 'otherwiki' => 'ar' ];

		$link = $this->listLink( self::CATEGORY, 'hubwiki', [
			[ 'iw_prefix' => 'ar', 'iw_url' => 'https://example.org/ar/$1', 'iw_wikiid' => '' ],
			[ 'iw_prefix' => 'he', 'iw_url' => 'https://example.org/he/$1', 'iw_wikiid' => '' ],
		], $conf );

		$this->assertSame( 'https://example.org/he/Category:' . wfUrlencode( 'קטגוריות_ראשיות' ), $link->getUrl() );
	}

	public function testASourceWikiThatCannotBeReachedHasNoLink(): void {
		$link = $this->listLink( self::CATEGORY, 'hubwiki', [
			[ 'iw_prefix' => 'he', 'iw_url' => 'https://example.org/he/$1', 'iw_wikiid' => '' ],
		] );

		$this->assertNull( $link->getUrl() );
		$this->assertSame( self::CATEGORY, $link->getCategoryText() );
	}
}

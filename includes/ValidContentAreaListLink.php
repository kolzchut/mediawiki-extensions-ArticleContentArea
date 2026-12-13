<?php

namespace MediaWiki\Extension\ArticleContentArea;

use MediaWiki\Config\SiteConfiguration;
use MediaWiki\Interwiki\InterwikiLookup;
use MediaWiki\Title\TitleFactory;
use MediaWiki\WikiMap\WikiMap;

/**
 * Where an editor finds the valid content areas: the category named by
 * $wgArticleContentAreaCategoryName, on the wiki named by
 * $wgArticleContentAreaSourceWiki (this wiki where that is null).
 *
 * The URL of a category on another wiki comes from the farm configuration
 * (WikiMap) where that knows the wiki's server. Otherwise it comes from an
 * interwiki prefix: the one whose wiki ID is the source wiki, or else the one
 * named after the source wiki's language in $wgConf, the usual prefix of a
 * sibling-language wiki. Where none of that resolves there is no URL, and the
 * editor is told that the value is not valid without being shown the list.
 */
class ValidContentAreaListLink {

	/**
	 * @param string|null $categoryName The category whose members are the valid content areas
	 * @param string|null $sourceWiki Wiki ID of the wiki that has that category, or null for this wiki
	 * @param TitleFactory $titleFactory
	 * @param InterwikiLookup $interwikiLookup
	 * @param SiteConfiguration $siteConfiguration The farm configuration ($wgConf)
	 */
	public function __construct(
		private readonly ?string $categoryName,
		private readonly ?string $sourceWiki,
		private readonly TitleFactory $titleFactory,
		private readonly InterwikiLookup $interwikiLookup,
		private readonly SiteConfiguration $siteConfiguration
	) {
	}

	/**
	 * The name of the category, as it is shown, or null where none is configured
	 *
	 * @return string|null
	 */
	public function getCategoryText(): ?string {
		$title = $this->getCategoryTitle();
		return $title ? $title->getText() : null;
	}

	/**
	 * The full URL of the category page, or null where it cannot be told
	 *
	 * @return string|null
	 */
	public function getUrl(): ?string {
		$title = $this->getCategoryTitle();
		if ( !$title ) {
			return null;
		}
		if ( $this->sourceWiki === null ) {
			return $title->getFullURL();
		}

		// The canonical namespace name, which every wiki accepts in any language
		$page = 'Category:' . $title->getDBkey();
		$url = WikiMap::getForeignURL( $this->sourceWiki, $page );
		if ( is_string( $url ) && $url !== '' ) {
			return $url;
		}

		$prefix = $this->getSourceWikiInterwikiPrefix();
		$interwiki = $prefix !== null ? $this->interwikiLookup->fetch( $prefix ) : null;
		return $interwiki ? $interwiki->getURL( $page ) : null;
	}

	/**
	 * @return \MediaWiki\Title\Title|null
	 */
	private function getCategoryTitle() {
		if ( $this->categoryName === null || $this->categoryName === '' ) {
			return null;
		}
		return $this->titleFactory->makeTitleSafe( NS_CATEGORY, $this->categoryName );
	}

	/**
	 * @return string|null
	 */
	private function getSourceWikiInterwikiPrefix(): ?string {
		foreach ( $this->interwikiLookup->getAllPrefixes() as $row ) {
			if ( ( $row['iw_wikiid'] ?? '' ) === $this->sourceWiki ) {
				return $row['iw_prefix'];
			}
		}

		$conf = $this->siteConfiguration;
		$conf->loadFullData();
		if ( !in_array( $this->sourceWiki, $conf->wikis, true ) ) {
			return null;
		}
		$language = $conf->get( 'wgLanguageCode', $this->sourceWiki );
		return is_string( $language ) && $language !== '' && $this->interwikiLookup->isValidInterwiki( $language )
			? $language
			: null;
	}
}

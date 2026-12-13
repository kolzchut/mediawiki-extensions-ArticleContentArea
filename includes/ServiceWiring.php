<?php

use MediaWiki\Config\Config;
use MediaWiki\Config\SiteConfiguration;
use MediaWiki\Extension\ArticleContentArea\ValidContentAreaListLink;
use MediaWiki\Extension\ArticleContentArea\ValidContentAreaLookup;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\WikiMap\WikiMap;

/**
 * $wgArticleContentAreaCategoryName and $wgArticleContentAreaSourceWiki, each
 * null where it is not set. This wiki, by name or by default, is null: it is
 * read through the request's own connection.
 *
 * @param Config $config
 * @return array{0: ?string, 1: ?string} The category name and the source wiki
 */
$getArticleContentAreaSource = static function ( Config $config ): array {
	$categoryName = $config->get( 'ArticleContentAreaCategoryName' );
	$sourceWiki = $config->get( 'ArticleContentAreaSourceWiki' );
	if ( !is_string( $sourceWiki ) || $sourceWiki === '' || WikiMap::isCurrentWikiId( $sourceWiki ) ) {
		$sourceWiki = null;
	}
	return [ is_string( $categoryName ) ? $categoryName : null, $sourceWiki ];
};

/** @phpcs-require-sorted-array */
return [
	'ArticleContentArea.ValidContentAreaListLink' => static function (
		MediaWikiServices $services
	) use ( $getArticleContentAreaSource ): ValidContentAreaListLink {
		[ $categoryName, $sourceWiki ] = $getArticleContentAreaSource( $services->getMainConfig() );
		// MediaWiki 1.43 has the farm configuration only as the $wgConf global,
		// which Setup.php creates before the site's settings fill it in. It is
		// not in the Config service.
		$siteConfiguration = $GLOBALS['wgConf'] ?? null;

		return new ValidContentAreaListLink(
			$categoryName,
			$sourceWiki,
			$services->getTitleFactory(),
			$services->getInterwikiLookup(),
			$siteConfiguration instanceof SiteConfiguration ? $siteConfiguration : new SiteConfiguration()
		);
	},
	'ArticleContentArea.ValidContentAreaLookup' => static function (
		MediaWikiServices $services
	) use ( $getArticleContentAreaSource ): ValidContentAreaLookup {
		[ $categoryName, $sourceWiki ] = $getArticleContentAreaSource( $services->getMainConfig() );

		return new ValidContentAreaLookup(
			$categoryName,
			$sourceWiki,
			$services->getDBLoadBalancerFactory(),
			$services->getTitleParser(),
			LoggerFactory::getInstance( 'ArticleContentArea' )
		);
	},
];

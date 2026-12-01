<?php
/**
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
 *
 * @file
 * @ingroup Maintenance
 */

namespace MediaWiki\Extension\ArticleContentArea\Maintenance;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\TextContent;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\ArticleContentArea\ArticleContentArea;
use MediaWiki\Extension\ArticleContentArea\ContentAreaWikitextFixer;
use MediaWiki\Extension\ArticleContentArea\ValidContentAreaLookup;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

// @codeCoverageIgnoreStart
$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	// Set when run through maintenance/run.php; otherwise this file is in
	// extensions/ArticleContentArea/maintenance, or one level deeper where
	// extensions are grouped in a subdirectory (extensions/<group>/ArticleContentArea)
	$IP = defined( 'MW_INSTALL_PATH' ) ? MW_INSTALL_PATH : __DIR__ . '/../../..';
	if ( !is_file( "$IP/maintenance/Maintenance.php" ) ) {
		$IP = __DIR__ . '/../../../..';
	}
}
require_once "$IP/maintenance/Maintenance.php";
// @codeCoverageIgnoreEnd

/**
 * Rewrite the content areas written in the pages of this wiki so that they are
 * valid: strip the invisible characters around each value, and rename values
 * by a mapping given on the command line. Optionally rename the category links
 * that use a renamed value too.
 *
 * It reads every page that has a content area stored, and every page in a
 * category named by an old name of the mapping. It edits only the pages whose
 * text changes, so a second run changes nothing. Every value that is still not
 * valid afterwards is listed at the end, for someone to decide on.
 */
class FixContentAreas extends Maintenance {

	/** @var array<string,true> The valid content areas */
	private array $valid = [];

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'ArticleContentArea' );
		$this->addDescription(
			'Rewrite the content areas written in pages so that they are valid: strip invisible ' .
			'characters around them and rename them by --map. Lists every value still invalid.'
		);
		$this->addOption( 'map', 'Rename a content area: "OLD=NEW". Repeat for more. ' .
			'NEW must be a valid content area.', false, true, false, true );
		$this->addOption( 'keep-category', 'An OLD name of --map that is a category rather than a ' .
			'content area: a page whose content area is renamed from it keeps it as a category ' .
			'(a link is added where the page has none), and links to it are never renamed. ' .
			'Repeat for more.', false, true, false, true );
		$this->addOption( 'rename-categories', 'Also rename the category links that use an OLD name ' .
			'of --map (except --keep-category names)' );
		$this->addOption( 'template', 'A template that sets the content area through a parameter, ' .
			'without its namespace (with --param)', false, true );
		$this->addOption( 'param', 'The parameter of --template that holds the content area', false, true );
		$this->addOption( 'dry-run', 'List every change, and change nothing' );
		$this->addOption( 'user', 'An existing user to edit as (default: the system user "Maintenance script")',
			false, true );
		$this->addOption( 'summary', 'The edit summary', false, true );
		$this->setBatchSize( 200 );
	}

	public function execute() {
		$dryRun = $this->hasOption( 'dry-run' );
		$template = $this->getOption( 'template' );
		$param = $this->getOption( 'param' );
		if ( ( $template === null ) !== ( $param === null ) ) {
			$this->fatalError( '--template and --param go together.' );
		}

		// The list itself rather than ArticleContentArea::isValidContentArea(), which
		// accepted anything while the list was empty before version 0.3.0: this
		// script runs before the wiki validates against the list, to make its
		// pages valid first.
		/** @var ValidContentAreaLookup $lookup */
		$lookup = $this->getServiceContainer()->getService( 'ArticleContentArea.ValidContentAreaLookup' );
		$validNames = $lookup->getNames();
		$this->valid = array_fill_keys( $validNames, true );
		if ( !$validNames ) {
			$this->fatalError( 'This wiki has no valid content areas: check $wgArticleContentAreaCategoryName ' .
				'and $wgArticleContentAreaSourceWiki.' );
		}
		$this->output( count( $validNames ) . " valid content areas.\n" );

		$mapping = [];
		foreach ( (array)$this->getOption( 'map', [] ) as $pair ) {
			$parts = explode( '=', $pair, 2 );
			if ( count( $parts ) !== 2 || trim( $parts[0] ) === '' ) {
				$this->fatalError( "--map \"$pair\" is not OLD=NEW." );
			}
			$new = ArticleContentArea::normalizeContentArea( $parts[1] );
			if ( !isset( $this->valid[$new] ) ) {
				$this->fatalError( "--map \"$pair\": \"$new\" is not a valid content area." );
			}
			$mapping[$parts[0]] = $new;
		}
		$keepAsCategory = (array)$this->getOption( 'keep-category', [] );
		$mappedKeys = array_map( [ ContentAreaWikitextFixer::class, 'key' ], array_keys( $mapping ) );
		foreach ( $keepAsCategory as $name ) {
			if ( !in_array( ContentAreaWikitextFixer::key( $name ), $mappedKeys, true ) ) {
				$this->fatalError( "--keep-category \"$name\" is not an OLD name of --map." );
			}
		}

		$services = $this->getServiceContainer();
		$contLang = $services->getContentLanguage();
		$namespaceInfo = $services->getNamespaceInfo();
		$isPrefixOf = static function ( int $ns ) use ( $contLang, $namespaceInfo ): callable {
			return static function ( string $prefix ) use ( $ns, $contLang, $namespaceInfo ): bool {
				$prefix = str_replace( ' ', '_', $prefix );
				return $contLang->getNsIndex( $prefix ) === $ns
					|| $namespaceInfo->getCanonicalIndex( strtolower( $prefix ) ) === $ns;
			};
		};
		$fixer = new ContentAreaWikitextFixer(
			$mapping,
			$keepAsCategory,
			$this->hasOption( 'rename-categories' ),
			$template,
			$param,
			$isPrefixOf( NS_TEMPLATE ),
			$isPrefixOf( NS_CATEGORY ),
			$contLang->getNsText( NS_CATEGORY )
		);

		$user = null;
		if ( !$dryRun ) {
			// As core's edit.php: only the default system user is taken over
			// (created, or claimed if it exists); a named user must already exist
			$userName = $this->getOption( 'user' );
			if ( $userName === null ) {
				$user = User::newSystemUser( User::MAINTENANCE_SCRIPT_USER, [ 'steal' => true ] );
			} else {
				$user = $this->getServiceContainer()->getUserFactory()->newFromName( $userName );
				if ( $user && !$user->isRegistered() ) {
					$user = null;
				}
			}
			if ( !$user ) {
				$this->fatalError( 'No such user: "' . ( $userName ?? User::MAINTENANCE_SCRIPT_USER ) . '".' );
			}
		}
		$summary = $this->getOption( 'summary', 'Content area: strip invisible characters, ' .
			'and rename to the name in the list of content areas' );

		$counts = [ 'pages' => 0, 'changed' => 0, 'saved' => 0, 'failed' => 0 ];
		$renames = [];
		/** @var array<string,string[]> $invalid Value => pages */
		$invalid = [];
		foreach ( $this->getPageIds( array_keys( $mapping ) ) as $batch ) {
			foreach ( $batch as $pageId ) {
				$counts['pages']++;
				$this->fixPage( $pageId, $fixer, $user, $summary, $dryRun, $counts, $renames, $invalid );
			}
			if ( !$dryRun ) {
				$this->waitForReplication();
			}
		}

		$this->output( "\nPages read: {$counts['pages']}; pages to change: {$counts['changed']}" .
			( $dryRun ? " (dry run: nothing saved)" : "; saved: {$counts['saved']}; failed: {$counts['failed']}" ) .
			"\n" );
		if ( $renames ) {
			arsort( $renames );
			$this->output( "\nContent areas changed (pages):\n" );
			foreach ( $renames as $rename => $count ) {
				$this->output( "  $count\t$rename\n" );
			}
		}
		if ( $invalid ) {
			uasort( $invalid, static fn ( $a, $b ) => count( $b ) <=> count( $a ) );
			$this->output( "\nStill not valid after this run (" . array_sum( array_map( 'count', $invalid ) ) .
				" pages); a page parsed with any of these stores 'unknown':\n" );
			foreach ( $invalid as $value => $pages ) {
				$this->output( '  ' . count( $pages ) . "\t\"" . self::visible( $value ) . '"' .
					"\t" . implode( ', ', array_slice( $pages, 0, 5 ) ) . ( count( $pages ) > 5 ? ', …' : '' ) . "\n" );
			}
		} else {
			$this->output( "\nEvery content area found is valid.\n" );
		}
		if ( $counts['failed'] ) {
			$this->fatalError( "{$counts['failed']} pages could not be saved; see above." );
		}
	}

	/**
	 * @param int $pageId
	 * @param ContentAreaWikitextFixer $fixer
	 * @param User|null $user
	 * @param string $summary
	 * @param bool $dryRun
	 * @param int[] &$counts
	 * @param int[] &$renames
	 * @param array<string,string[]> &$invalid
	 */
	private function fixPage(
		int $pageId, ContentAreaWikitextFixer $fixer, ?User $user, string $summary, bool $dryRun,
		array &$counts, array &$renames, array &$invalid
	): void {
		$services = $this->getServiceContainer();
		$revision = $services->getRevisionLookup()->getRevisionByPageId( $pageId );
		$content = $revision?->getContent( SlotRecord::MAIN );
		if ( !$content instanceof TextContent || $content->getModel() !== CONTENT_MODEL_WIKITEXT ) {
			return;
		}
		$title = Title::newFromPageIdentity( $revision->getPage() );
		$name = $title->getPrefixedText();

		$result = $fixer->fix( $content->getText() );
		foreach ( $result['values'] as [ 'new' => $value ] ) {
			if ( !isset( $this->valid[$value] ) ) {
				$invalid[$value][] = $name;
			}
		}
		if ( $result['missing'] ) {
			$invalid[''][] = $name;
		}
		foreach ( $result['skipped'] as $value ) {
			$this->output( "$name: skipped a content area that is not plain text: \"" .
				self::visible( $value ) . "\"\n" );
		}
		if ( $result['text'] === $content->getText() ) {
			return;
		}

		$counts['changed']++;
		$changes = [];
		foreach ( $result['values'] as [ 'old' => $old, 'new' => $new ] ) {
			if ( $old !== $new ) {
				$rename = '"' . self::visible( $old ) . '" -> "' . $new . '"';
				$changes[] = "content area $rename";
				$renames[$rename] = ( $renames[$rename] ?? 0 ) + 1;
			}
		}
		$changes = array_merge( $changes, $result['categories'] );
		$this->output( "$name: " . implode( '; ', $changes ) . "\n" );
		if ( $dryRun ) {
			return;
		}

		$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
		$parent = $updater->grabParentRevision();
		if ( !$parent || $parent->getId() !== $revision->getId() ) {
			$this->error( "$name: edited meanwhile; not saved. Run again." );
			$counts['failed']++;
			return;
		}
		$updater->setContent( SlotRecord::MAIN, new WikitextContent( $result['text'] ) );
		$updater->saveRevision(
			CommentStoreComment::newUnsavedComment( $summary ),
			EDIT_UPDATE | EDIT_MINOR | EDIT_FORCE_BOT
		);
		if ( $updater->wasSuccessful() ) {
			$counts['saved']++;
		} else {
			$this->error( "$name: not saved: " . $updater->getStatus()->getWikiText( false, false, 'en' ) );
			$counts['failed']++;
		}
	}

	/**
	 * The pages to read, in batches: every page with a content area stored, and
	 * every page in a category named by an old name of the mapping
	 *
	 * @param string[] $oldNames
	 * @return iterable<int[]>
	 */
	private function getPageIds( array $oldNames ): iterable {
		$dbr = $this->getReplicaDB();
		$categories = array_map(
			static fn ( $name ) => str_replace( ' ', '_', ContentAreaWikitextFixer::key( $name ) ),
			$oldNames
		);
		$last = 0;
		do {
			$ids = $dbr->newSelectQueryBuilder()
				->select( 'pp_page' )
				->distinct()
				->from( 'page_props' )
				->where( [ 'pp_propname' => ArticleContentArea::$DATA_VAR, $dbr->expr( 'pp_page', '>', $last ) ] )
				->orderBy( 'pp_page' )
				->limit( $this->getBatchSize() )
				->caller( __METHOD__ )
				->fetchFieldValues();
			if ( $categories ) {
				$ids = array_merge( $ids, $dbr->newSelectQueryBuilder()
					->select( 'cl_from' )
					// A page in two of the categories is one page
					->distinct()
					->from( 'categorylinks' )
					->where( [ 'cl_to' => $categories, $dbr->expr( 'cl_from', '>', $last ) ] )
					->orderBy( 'cl_from' )
					->limit( $this->getBatchSize() )
					->caller( __METHOD__ )
					->fetchFieldValues() );
			}
			$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
			sort( $ids );
			// The first batch of the union is complete: a full list has a batch of IDs up to its last one
			$ids = array_slice( $ids, 0, $this->getBatchSize() );
			if ( $ids ) {
				$last = end( $ids );
				yield $ids;
			}
		} while ( $ids );
	}

	/**
	 * The value with its invisible characters shown as \u{…}
	 *
	 * @param string $value
	 * @return string
	 */
	private static function visible( string $value ): string {
		return preg_replace_callback(
			'/[\p{Cf}\x{00A0}]/u',
			static fn ( $m ) => sprintf( '\\u{%04X}', mb_ord( $m[0] ) ),
			$value
		) ?? $value;
	}
}

// @codeCoverageIgnoreStart
$maintClass = FixContentAreas::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd

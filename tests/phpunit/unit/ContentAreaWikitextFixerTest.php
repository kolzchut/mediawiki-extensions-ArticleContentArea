<?php

namespace MediaWiki\Extension\ArticleContentArea\Tests\Unit;

use MediaWiki\Extension\ArticleContentArea\ArticleContentArea;
use MediaWiki\Extension\ArticleContentArea\ContentAreaWikitextFixer;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\ArticleContentArea\ContentAreaWikitextFixer
 * @covers \MediaWiki\Extension\ArticleContentArea\ArticleContentArea::normalizeContentArea
 * @group ArticleContentArea
 */
class ContentAreaWikitextFixerTest extends MediaWikiUnitTestCase {

	private const RLM = "\u{200F}";

	/**
	 * @param array $mapping
	 * @param string[] $keep
	 * @param bool $renameCategories
	 * @return ContentAreaWikitextFixer
	 */
	private function newFixer(
		array $mapping = [], array $keep = [], bool $renameCategories = false
	): ContentAreaWikitextFixer {
		return new ContentAreaWikitextFixer(
			$mapping,
			$keep,
			$renameCategories,
			'Meta',
			'content area',
			static fn ( $prefix ) => in_array( ucfirst( $prefix ), [ 'Template', 'T' ], true ),
			static fn ( $prefix ) => in_array( ucfirst( $prefix ), [ 'Category', 'Cat' ], true ),
			'Category'
		);
	}

	public static function provideNormalize(): array {
		return [
			'plain' => [ 'Housing', 'Housing' ],
			'ASCII whitespace' => [ " \t Housing \n", 'Housing' ],
			'trailing RLM' => [ 'Housing' . self::RLM, 'Housing' ],
			'leading LRM and BOM' => [ "\u{200E}\u{FEFF}Housing", 'Housing' ],
			'bidi embedding and isolate' => [ "\u{202B}Housing\u{202C}\u{2069}", 'Housing' ],
			'no-break space' => [ "Housing\u{00A0}", 'Housing' ],
			'zero-width space' => [ "Housing\u{200B}", 'Housing' ],
			'inner characters stay' => [ "Workers\u{00A0}rights", "Workers\u{00A0}rights" ],
			'only invisible' => [ self::RLM . ' ', '' ],
		];
	}

	/**
	 * @dataProvider provideNormalize
	 */
	public function testNormalizeContentArea( string $value, string $expected ): void {
		$this->assertSame( $expected, ArticleContentArea::normalizeContentArea( $value ) );
	}

	public function testStripsInvisibleCharactersInTheTemplateParameter(): void {
		$text = "Intro\n{{Meta\n|type = x\n|content area = Housing" . self::RLM . " \n}}\n[[Category:Housing]]";

		$result = $this->newFixer()->fix( $text );

		$this->assertSame( "Intro\n{{Meta\n|type = x\n|content area = Housing \n}}\n[[Category:Housing]]",
			$result['text'] );
		$this->assertSame( [ [ 'old' => 'Housing' . self::RLM, 'new' => 'Housing' ] ], $result['values'] );
	}

	public function testRenamesByTheMapping(): void {
		$text = "{{ template:meta |content_area=Old area|x=y}}";

		$result = $this->newFixer( [ 'Old area' => 'New area' ] )->fix( $text );

		$this->assertSame( "{{ template:meta |content_area=New area|x=y}}", $result['text'] );
		$this->assertSame( [], $result['categories'] );
	}

	public function testTheMappingMatchesAfterStripping(): void {
		$result = $this->newFixer( [ 'Old area' => 'New area' ] )
			->fix( '{{Meta|content area=Old_area' . self::RLM . '}}' );

		$this->assertSame( '{{Meta|content area=New area}}', $result['text'] );
	}

	public function testOtherTemplatesAndParametersAreLeftAlone(): void {
		$text = "{{Metadata|content area=Old area}}{{Meta|other=Old area" . self::RLM . "}}" .
			"{{Other:Meta|content area=Old area}}";

		$result = $this->newFixer( [ 'Old area' => 'New area' ] )->fix( $text );

		$this->assertSame( $text, $result['text'] );
		$this->assertSame( [], $result['values'] );
		$this->assertSame( 1, $result['missing'] );
	}

	public function testTheParserFunction(): void {
		$text = '{{#ArticleContentArea: Old area' . self::RLM . ' }} {{#articlecontentarea:Housing}}';

		$result = $this->newFixer( [ 'Old area' => 'New area' ] )->fix( $text );

		$this->assertSame( '{{#ArticleContentArea: New area }} {{#articlecontentarea:Housing}}', $result['text'] );
		$this->assertSame( [
			[ 'old' => 'Old area' . self::RLM, 'new' => 'New area' ],
			[ 'old' => 'Housing', 'new' => 'Housing' ],
		], $result['values'] );
	}

	public function testAValueThatIsNotPlainTextIsSkipped(): void {
		$text = "{{Meta|content area=[[Old area]]}}{{Meta|content area={{X}}}}{{Meta|content area=<b>Old area</b>}}";

		$result = $this->newFixer( [ 'Old area' => 'New area' ] )->fix( $text );

		$this->assertSame( $text, $result['text'] );
		$this->assertSame( [ '[[Old area]]', '{{X}}', '<b>Old area</b>' ], $result['skipped'] );
	}

	public function testNestedCallsAndLinksDoNotSplitTheArguments(): void {
		$text = "{{Meta|note={{X|content area=Old area}} [[A|b]]|content area=Old area}}";

		$result = $this->newFixer( [ 'Old area' => 'New area' ] )->fix( $text );

		$this->assertSame( "{{Meta|note={{X|content area=Old area}} [[A|b]]|content area=New area}}",
			$result['text'] );
	}

	public function testCategoryLinksAreRenamedOnlyWhenAsked(): void {
		$text = "{{Meta|content area=Old area}}\n[[Category:Old area]]\n[[Cat:Old_area|sort]]\n" .
			"[[:Category:Old area]]\n[[Other:Old area]]";

		$this->assertSame(
			"{{Meta|content area=New area}}\n[[Category:Old area]]\n[[Cat:Old_area|sort]]\n" .
				"[[:Category:Old area]]\n[[Other:Old area]]",
			$this->newFixer( [ 'Old area' => 'New area' ] )->fix( $text )['text']
		);

		$result = $this->newFixer( [ 'Old area' => 'New area' ], [], true )->fix( $text );
		$this->assertSame(
			"{{Meta|content area=New area}}\n[[Category:New area]]\n[[Cat:New area|sort]]\n" .
				"[[:Category:Old area]]\n[[Other:Old area]]",
			$result['text']
		);
		$this->assertCount( 2, $result['categories'] );
	}

	public function testAKeptNameIsAddedAsACategory(): void {
		$text = "{{Meta\n|content area = Sub area\n}}\n[[Cat:Other]]";

		$result = $this->newFixer( [ 'Sub area' => 'Area' ], [ 'Sub area' ], true )->fix( $text );

		$this->assertSame( "{{Meta\n|content area = Area\n}}\n[[Cat:Sub area]]\n[[Cat:Other]]", $result['text'] );
		$this->assertSame( [ 'added [[Cat:Sub area]]' ], $result['categories'] );
	}

	public function testAKeptNameIsNotAddedTwiceNorRenamed(): void {
		$text = "{{Meta|content area=Sub area}}\n[[Category:Sub_area]]";

		$result = $this->newFixer( [ 'Sub area' => 'Area' ], [ 'Sub area' ], true )->fix( $text );

		$this->assertSame( "{{Meta|content area=Area}}\n[[Category:Sub_area]]", $result['text'] );
		$this->assertSame( [], $result['categories'] );
	}

	public function testAKeptNameUsesTheDefaultPrefixWithoutCategoryLinks(): void {
		$result = $this->newFixer( [ 'Sub area' => 'Area' ], [ 'Sub area' ] )->fix( '{{Meta|content area=Sub area}}' );

		$this->assertSame( "{{Meta|content area=Area}}\n[[Category:Sub area]]", $result['text'] );
	}

	public function testASecondRunChangesNothing(): void {
		$fixer = $this->newFixer( [ 'Old area' => 'New area', 'Sub area' => 'Area' ], [ 'Sub area' ], true );
		$text = "{{Meta|content area=Old area" . self::RLM . "}}{{Meta|content area=Sub area}}\n" .
			"[[Category:Old area]]";

		$once = $fixer->fix( $text )['text'];

		$this->assertNotSame( $text, $once );
		$this->assertSame( $once, $fixer->fix( $once )['text'] );
	}
}

<?php

namespace MediaWiki\Extension\ArticleContentArea;

/**
 * Rewrites the content areas written in a page's wikitext: strips the
 * invisible characters around each value and renames values by a mapping.
 *
 * It finds a content area in two places: the parser function
 * `{{#articlecontentarea:…}}`, and optionally one named parameter of one
 * template (for a wiki whose pages set the content area through a template).
 * A value that is not plain text (it holds a template, a link or markup) is
 * reported and left alone.
 *
 * Optionally it also renames the category links that use a mapped name
 * (`--rename-categories`), and keeps a mapped name as a category of the page
 * where that name is a category rather than a content area (`--keep-category`).
 *
 * It has no dependencies, so that it can be unit-tested; the namespace checks
 * are passed in as callables.
 */
class ContentAreaWikitextFixer {

	/** @var array<string,string> Normalised old name => new name */
	private array $mapping = [];

	/** @var array<string,true> Normalised old names to keep as a category */
	private array $keepAsCategory = [];

	/** @var callable(string):bool */
	private $isTemplatePrefix;

	/** @var callable(string):bool */
	private $isCategoryPrefix;

	/**
	 * @param array<string,string> $mapping Old name => new name
	 * @param string[] $keepAsCategory Old names that are kept as a category of
	 *  a page whose content area is renamed from them, and whose category links
	 *  are never renamed
	 * @param bool $renameCategories Rename category links that use an old name
	 * @param string|null $templateName A template that sets the content area, without its namespace
	 * @param string|null $templateParam That template's parameter that holds the content area
	 * @param callable(string):bool $isTemplatePrefix Whether a namespace prefix is the template namespace
	 * @param callable(string):bool $isCategoryPrefix Whether a namespace prefix is the category namespace
	 * @param string $categoryPrefix The prefix for a category link this class adds, where
	 *  the page has no category link of its own to copy the prefix from
	 * @param string[] $parserFunctionNames The parser function's names, without the '#'
	 */
	public function __construct(
		array $mapping,
		array $keepAsCategory,
		private readonly bool $renameCategories,
		private readonly ?string $templateName,
		private readonly ?string $templateParam,
		callable $isTemplatePrefix,
		callable $isCategoryPrefix,
		private readonly string $categoryPrefix,
		private readonly array $parserFunctionNames = [ 'articlecontentarea' ]
	) {
		foreach ( $mapping as $old => $new ) {
			$this->mapping[self::key( (string)$old )] = ArticleContentArea::normalizeContentArea( (string)$new );
		}
		foreach ( $keepAsCategory as $name ) {
			$this->keepAsCategory[self::key( $name )] = true;
		}
		$this->isTemplatePrefix = $isTemplatePrefix;
		$this->isCategoryPrefix = $isCategoryPrefix;
	}

	/**
	 * The form two names are compared in: without the invisible characters
	 * around it, with spaces for underscores and runs of spaces collapsed.
	 *
	 * @param string $name
	 * @return string
	 */
	public static function key( string $name ): string {
		$name = ArticleContentArea::normalizeContentArea( str_replace( '_', ' ', $name ) );
		return preg_replace( '/ {2,}/', ' ', $name ) ?? $name;
	}

	/**
	 * @param string $text
	 * @return array{text:string,values:array[],skipped:string[],missing:int,categories:string[]}
	 *  - text: the rewritten wikitext
	 *  - values: every plain-text content area found, as ['old' => as written,
	 *    'new' => as rewritten] (the same where nothing changed)
	 *  - skipped: content areas that are not plain text, as written
	 *  - missing: calls of the template that do not give the parameter
	 *  - categories: a description of each category link renamed or added
	 */
	public function fix( string $text ): array {
		$edits = [];
		$values = [];
		$skipped = [];
		$categories = [];
		$keep = [];

		[ $found, $missing ] = $this->findValues( $text );
		foreach ( $found as [ $start, $length, $callEnd ] ) {
			$raw = substr( $text, $start, $length );
			// Keep the layout: only what is between the outer ASCII whitespace changes
			preg_match( '/^\s*/', $raw, $lead );
			$inner = substr( $raw, strlen( $lead[0] ) );
			preg_match( '/\s*$/', $inner, $trail );
			$inner = substr( $inner, 0, strlen( $inner ) - strlen( $trail[0] ) );

			if ( preg_match( '/\{\{|\[\[|[<{}]/', $inner ) ) {
				$skipped[] = $inner;
				continue;
			}
			$new = ArticleContentArea::normalizeContentArea( $inner );
			$key = self::key( $new );
			if ( isset( $this->mapping[$key] ) ) {
				$new = $this->mapping[$key];
				if ( isset( $this->keepAsCategory[$key] ) ) {
					$keep[$key] = $callEnd;
				}
			}
			$values[] = [ 'old' => $inner, 'new' => $new ];
			if ( $new !== $inner ) {
				$edits[] = [ $start + strlen( $lead[0] ), strlen( $inner ), $new ];
			}
		}

		$linked = [];
		$prefix = null;
		foreach ( $this->findCategoryLinks( $text ) as [ $linkPrefix, $nameStart, $name ] ) {
			$prefix ??= $linkPrefix;
			$key = self::key( $name );
			$linked[$key] = true;
			if ( $this->renameCategories && isset( $this->mapping[$key] ) && !isset( $this->keepAsCategory[$key] )
				&& $this->mapping[$key] !== $name
			) {
				$edits[] = [ $nameStart, strlen( $name ), $this->mapping[$key] ];
				$categories[] = "renamed [[$linkPrefix:$name]] to [[$linkPrefix:{$this->mapping[$key]}]]";
			}
		}

		foreach ( $keep as $key => $callEnd ) {
			if ( isset( $linked[$key] ) ) {
				continue;
			}
			$link = '[[' . ( $prefix ?? $this->categoryPrefix ) . ':' . $key . ']]';
			$edits[] = [ $callEnd, 0, "\n" . $link ];
			$categories[] = "added $link";
		}

		// Apply from the end, so that each edit's offset still holds
		usort( $edits, static fn ( $a, $b ) => $b[0] <=> $a[0] );
		foreach ( $edits as [ $start, $length, $replacement ] ) {
			$text = substr_replace( $text, $replacement, $start, $length );
		}

		return [
			'text' => $text,
			'values' => $values,
			'skipped' => $skipped,
			'missing' => $missing,
			'categories' => $categories,
		];
	}

	/**
	 * Where the content areas are written
	 *
	 * @param string $text
	 * @return array{0:array<int,array{0:int,1:int,2:int}>,1:int} For each
	 *  value, its byte offset, its length, and the offset just after the call
	 *  that holds it; and the number of template calls without the parameter
	 */
	private function findValues( string $text ): array {
		$found = [];
		$missing = 0;
		preg_match_all( '/(?<!\{)\{\{(?!\{)/', $text, $matches, PREG_OFFSET_CAPTURE );
		foreach ( $matches[0] as [ , $open ] ) {
			$end = self::findCallEnd( $text, $open );
			if ( $end === null ) {
				continue;
			}
			$parts = self::splitArguments( $text, $open + 2, $end - 2 );
			[ $nameStart, $nameLength ] = $parts[0];
			$name = substr( $text, $nameStart, $nameLength );

			// {{#articlecontentarea:value}}
			if ( preg_match( '/^\s*#([^:]+):/u', $name, $m ) ) {
				if ( in_array( mb_strtolower( trim( $m[1] ) ), $this->parserFunctionNames, true ) ) {
					$valueStart = $nameStart + strlen( $m[0] );
					$found[] = [ $valueStart, $nameLength - strlen( $m[0] ), $end ];
				}
				continue;
			}

			// {{Template|…|param = value|…}}
			if ( $this->templateName === null || $this->templateParam === null
				|| !$this->isTemplateName( $name )
			) {
				continue;
			}
			$given = false;
			foreach ( array_slice( $parts, 1 ) as [ $argStart, $argLength ] ) {
				$arg = substr( $text, $argStart, $argLength );
				$equals = strpos( $arg, '=' );
				if ( $equals === false
					|| self::key( substr( $arg, 0, $equals ) ) !== self::key( $this->templateParam )
				) {
					continue;
				}
				$found[] = [ $argStart + $equals + 1, $argLength - $equals - 1, $end ];
				$given = true;
			}
			if ( !$given ) {
				$missing++;
			}
		}
		return [ $found, $missing ];
	}

	/**
	 * Whether the name part of a template call names our template
	 *
	 * @param string $name
	 * @return bool
	 */
	private function isTemplateName( string $name ): bool {
		$name = self::key( $name );
		if ( str_starts_with( $name, ':' ) ) {
			return false;
		}
		$colon = strpos( $name, ':' );
		if ( $colon !== false ) {
			if ( !( $this->isTemplatePrefix )( self::key( substr( $name, 0, $colon ) ) ) ) {
				return false;
			}
			$name = self::key( substr( $name, $colon + 1 ) );
		}
		return self::ucfirst( $name ) === self::ucfirst( self::key( (string)$this->templateName ) );
	}

	/**
	 * @param string $s
	 * @return string
	 */
	private static function ucfirst( string $s ): string {
		return mb_strtoupper( mb_substr( $s, 0, 1 ) ) . mb_substr( $s, 1 );
	}

	/**
	 * The category links in the text
	 *
	 * @param string $text
	 * @return array<int,array{0:string,1:int,2:string}> For each link, its
	 *  namespace prefix as written, the byte offset of its category name, and
	 *  that name as written
	 */
	private function findCategoryLinks( string $text ): array {
		$links = [];
		preg_match_all(
			'/\[\[\s*([^\[\]{}|:]+?)\s*:\s*([^\[\]{}|]+?)\s*(?:\|[^\[\]]*)?\]\]/u',
			$text,
			$matches,
			PREG_SET_ORDER | PREG_OFFSET_CAPTURE
		);
		foreach ( $matches as $match ) {
			if ( ( $this->isCategoryPrefix )( self::key( $match[1][0] ) ) ) {
				$links[] = [ $match[1][0], $match[2][1], $match[2][0] ];
			}
		}
		return $links;
	}

	/**
	 * The offset just after the `}}` that closes the `{{` at $open
	 *
	 * @param string $text
	 * @param int $open
	 * @return int|null Null where it is never closed
	 */
	private static function findCallEnd( string $text, int $open ): ?int {
		$depth = 0;
		$length = strlen( $text );
		for ( $i = $open; $i < $length - 1; ) {
			$pair = substr( $text, $i, 2 );
			if ( $pair === '{{' ) {
				$depth++;
				$i += 2;
			} elseif ( $pair === '}}' ) {
				$depth--;
				$i += 2;
				if ( $depth === 0 ) {
					return $i;
				}
			} else {
				$i++;
			}
		}
		return null;
	}

	/**
	 * Split a call's inside at the pipes that are not inside a nested call or a link
	 *
	 * @param string $text
	 * @param int $start
	 * @param int $end
	 * @return array<int,array{0:int,1:int}> Offset and length of each part; the first is the name
	 */
	private static function splitArguments( string $text, int $start, int $end ): array {
		$parts = [];
		$braces = 0;
		$brackets = 0;
		$partStart = $start;
		for ( $i = $start; $i < $end; ) {
			$pair = substr( $text, $i, 2 );
			if ( $pair === '{{' ) {
				$braces++;
				$i += 2;
			} elseif ( $pair === '}}' ) {
				$braces--;
				$i += 2;
			} elseif ( $pair === '[[' ) {
				$brackets++;
				$i += 2;
			} elseif ( $pair === ']]' ) {
				$brackets--;
				$i += 2;
			} elseif ( $text[$i] === '|' && $braces <= 0 && $brackets <= 0 ) {
				$parts[] = [ $partStart, $i - $partStart ];
				$partStart = ++$i;
			} else {
				$i++;
			}
		}
		$parts[] = [ $partStart, $end - $partStart ];
		return $parts;
	}
}

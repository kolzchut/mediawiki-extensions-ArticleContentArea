ArticleContentArea extension for MediaWiki
=============================================

The ArticleContentArea extension allows users to set the main content area of an article through
a parser hook named "articlecontentarea". The extension inserts said content area in a few places:

- the page_props table, which allows querying through the API
- Javascript config variables, as wgArticleContentArea

## Usage
- Use `{{#articlecontentarea:the_actual_article_type}}` in an article.
- You can read the property from PHP this way:
  ```php
    ArticleContentArea::getArticleContentArea( $this->getTitle() );
  ```
- You can read the article's content area from JS using `mw.config.get('wgArticleContentArea')`.
- You can read the article's content area using the API this way:
  ```
  api.php?action=query&titles=__article_title__&prop=pageprops&ppprop=ArticleContentArea
  ```
- You can use ArticleContentArea::getJoin( $contentArea ) in other queries to get the content area.
  This assumes the existence of the `page` table in the original query. A field aliased 'content_area'
  is added.
  $contentArea is null by default, and if passed the join is an inner join, for filtering.

## Configuration
- `$wgArticleContentAreaCategoryName` - this is the name of a category whose members are valid content
  areas. A value that is not one of them is stored as `unknown`. By default, it is null, and so is
  every content area stored as `unknown`; the same goes for a category with no members.
- `$wgArticleContentAreaSourceWiki` - the wiki ID (database name) of the wiki that has that category.
  In a wiki farm that stores one wiki's content-area names on every wiki, set it on the other wikis to
  that wiki, so that they accept the same names. By default, it is null, which means this wiki. A read
  of the list that fails is logged to the `ArticleContentArea` channel and is not taken for an empty
  list: the page keeps the content area it has stored (none if it has none), the parse is not
  cached, and the view does not fail. An edit that changes the content area while the list cannot
  be read keeps the old one until the page's links are next updated.

Whitespace and invisible format characters (such as a right-to-left mark copied in with the name)
around the value are stripped before it is validated and stored.

## Invalid values
A value that is not a valid content area is still saved, and stored as `unknown`, but editors are
told:
- the page is added to the tracking category "Pages with an invalid content area"
  (`articlecontentarea-invalid-category`, listed on Special:TrackingCategories). A page whose value
  became invalid later, such as after a content area was renamed on the list, is added at its next
  parse or links update (`refreshLinks.php`). Make the category page `__HIDDENCAT__`, or readers see
  it in the page's category links;
- a preview shows a warning that names the value and links to the category that lists the valid
  content areas, on `$wgArticleContentAreaSourceWiki` where that is another wiki. That link comes
  from the farm configuration, or else from an interwiki prefix whose wiki ID is the source wiki, or
  else from one named after the source wiki's language in `$wgConf`; without one, the warning names
  no list;
- the page shows the same text inline, in a `<span class="error ext-articlecontentarea-error">`
  that only logged-in users with the `edit` right see. The style module
  `ext.articleContentArea.error` hides it for everyone, and `ext.articleContentArea.error.editor`,
  added for each such viewer, shows it again. Its `noprint` and `navigation-not-searchable` classes
  keep it out of TextExtracts extracts, the content served by ChatbotRagContent, and the text that
  CirrusSearch indexes and shows in search results.

An empty value is not reported: the page gives no content area. Nothing is reported while the list
cannot be read.

## Maintenance: fixing the content areas written in pages
`maintenance/fixContentAreas.php` rewrites the content areas written in the pages of one wiki so
that they are valid. It strips the invisible characters around each value and renames values by
a mapping. It reads every page that has a content area stored, and every page in a category named
by an old name of the mapping, and edits only the pages whose text changes, with a minor bot edit
as the system user "Maintenance script" (or as an existing user named by `--user`). A second run changes nothing. At the end
it lists every value that is still not valid, with its pages, for someone to decide on.

| Option | |
|---|---|
| `--map "OLD=NEW"` | Rename a content area (repeatable). `NEW` must be valid, or the script stops. |
| `--keep-category "OLD"` | An `OLD` name of `--map` that is a category rather than a content area: a page whose content area is renamed from it keeps it as a category (a category link is added if the page has none), and links to it are never renamed. |
| `--rename-categories` | Also rename the category links that use an `OLD` name, on those pages. |
| `--template NAME --param PARAM` | Also read the content area from parameter `PARAM` of template `NAME`, for a wiki whose pages set it through a template. `{{#articlecontentarea:…}}` itself is always read. |
| `--dry-run` | List every page and change, and save nothing. |
| `--user`, `--summary` | An existing user to edit as instead of "Maintenance script", and the edit summary. |

A value that is not plain text (it holds a template, a link or markup) is reported and left alone.

From the MediaWiki directory, with the extension in `extensions/ArticleContentArea`:

```
php maintenance/run.php ArticleContentArea:fixContentAreas --wiki=<wiki> \
  --template='Meta' --param='content area' --map='Old name=New name' --rename-categories --dry-run
```

Where the extension sits deeper, as in `extensions/<group>/ArticleContentArea`, name the file
instead: `php maintenance/run.php ./extensions/<group>/ArticleContentArea/maintenance/fixContentAreas.php …`.

## Changelog
### 0.3.0
- No content area is valid while there is no list of valid content areas. Before, an empty list
  (no category configured, or an empty category) made every value valid.
- `$wgArticleContentAreaSourceWiki`: validate against another wiki's category.
- Whitespace and invisible format characters around a value are stripped before it is validated.
- A list that cannot be read never fails a page view, and never stores `unknown`: the page keeps
  the content area it has stored, and the parse is not cached.
- An invalid value is reported to editors: a tracking category, a preview warning, and an inline
  error that readers do not see.

### 0.2.1
- `maintenance/fixContentAreas.php`: rewrite the content areas written in pages so that they are
  valid against a list, which may be another wiki's (`$wgArticleContentAreaSourceWiki`).
  Validation while parsing is unchanged.
- Requires MediaWiki 1.43.

### 0.1.2
bugfix: the wrong page property was used (copied over from extension:ArticleType)
### 0.1.1
Internal refactoring and some syntactic sugar in public functions

### 0.1.0
Initial release

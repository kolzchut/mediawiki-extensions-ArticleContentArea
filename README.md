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
  areas. By default, it is null, and any content area is valid.
- `$wgArticleContentAreaSourceWiki` - the wiki ID (database name) of the wiki that has that category,
  for a wiki farm that stores one wiki's content-area names on every wiki. By default, it is null,
  which means this wiki. `maintenance/fixContentAreas.php` reads the list from there. A read that
  fails is logged to the `ArticleContentArea` channel and the error is thrown, not taken for an
  empty list.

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

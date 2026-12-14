# Recreating synthetic test cases on a local wiki

Most test cases in this directory are snapshots of real production pages, and their
sources are listed at the bottom of README.txt. Some test cases are *synthetic*: they
were written by hand to cover a specific parsing or markup situation that is awkward to
find in production. Synthetic cases have a `.wikitext` file next to the HTML fixture
which is their source of truth.

`maintenance/refetchTestCases.php` recreates these cases by saving the wikitext to a page
on a local wiki and then fetching the rendered HTML back with the same APIs used for
production fixtures:

* Parsoid-format fixtures: `GET /rest.php/v1/revision/{revid}/html`
* Legacy parser fixtures: `action=parse&prop=parseroutput&parser=legacy`

The local page is saved directly with `WikiPage::newPageUpdater()`; only the HTML is
fetched over HTTP.

Legacy parser fixtures store the fetched HTML as-is, **without** the
`<div class="mw-parser-output">` wrapper (`prop=parseroutput` returns the output before
the pipeline that adds it runs).

The local page title is taken from the test case listings (the JSON files in this
directory) so that namespaces and localized aliases behave as in production; cases
without a listing entry fall back to `DiscussionTools test cases/<fixture basename>`
(e.g. `cases/split-list2/split-list2.html` → page `DiscussionTools test cases/split-list2`).
Titles with localized namespace aliases can only be created when `$wgLanguageCode`
matches the case's source wiki language — see "Language-specific rebuilds" below.

## Setting up the local wiki

Any recent MediaWiki core checkout with this extension works (a SQLite database is fine).
The script builds its fetch URLs from `$wgServer` + `$wgScriptPath` of the wiki it runs
in, so set `$wgServer` to the address of your dev wiki (e.g. `http://localhost:4000`).
A `$wgArticlePath` of `/wiki/$1` is expected so links look like production.

In `LocalSettings.php`:

```php
wfLoadExtension( 'Cite' );          // <ref> / <references /> render as real output

$wgArticlePath = "/wiki/$1";
$wgServer = "http://localhost:4000";

// Keep DiscussionTools' own markup out of the fetched parser output: with the
// post-processing cache, DT's legacy transform runs in the post-cache pipeline,
// after action=parse&prop=parseroutput has serialized the HTML. Without it,
// refetched fixtures would gain data-mw-thread-id and reply-button markup on
// every talk-namespace page.
$wgUsePostprocCacheLegacy = true;

// Only needed for the HTML-to-wikitext conversion described in "Authoring new .wikitext
// sources" below; large fixtures otherwise fail with HTTP 413.
$wgParsoidSettings['html2wtLimits']['htmlSize'] = 2 * 1024 * 1024;
```

Then run `php maintenance/update.php --quick` and start a server from the core root:

    php -S localhost:4000

## One-time helper page seeding

The fixtures reference a few templates and users that must exist on the local wiki, or
they render as red links (or escaped markup) instead of their production rendering.
Create these pages once, by hand or via the API:

| Page | Content model | Content | Why |
| --- | --- | --- | --- |
| `Template:1x` | wikitext | `{{{1}}}` | Used by e.g. span-about-group. |
| `Template:Echo` | wikitext | `#REDIRECT [[Template:1x]]` | In the original fixture, `{{echo}}` was an alias of `{{1x}}`. |
| `Template:Hi` | wikitext | `== Hi ==` | heading-templated-parsoid transcludes it in a heading. |
| `Template:Z13` | wikitext | `<noinclude>Expands to nothing; mirrors the production rendering in the test fixture.</noinclude>` | signatures-comments renders it to nothing. |
| `User:Matma Rex`, `User:Bob`, `User:Yatu`, `User:Admin`, `User:DTDummyUserAlice`, `User:DTDummyUserBob`, `User:DTDummyUserEve` | wikitext | `Test user page used by DiscussionTools integration test fixtures.` | Signature links must resolve, not render red. |
| The matching `User talk:` pages for all of the above | wikitext | `Test user talk page used by DiscussionTools integration test fixtures.` | Same. |

## Language-specific rebuilds

The local wiki's language affects system messages used inside fixtures — most importantly
aliases for special pages, which otherwise render as red links — and the localized namespace
prefixes used in the listings' page titles, which are invalid (and so cannot be created) in
the wrong language. Rebuild each non-English synthetic case with `$wgLanguageCode`
temporarily set to the language of its source wiki (as given by the `data` file in
tests/cases/comments.json), then set it back. Wait a few seconds after changing
`$wgLanguageCode`: with opcache enabled, the HTTP server may keep serving the old settings,
so requests would still use the previous language (failing with `missingtitle`).

| Case | Language |
| --- | --- |
| `cases/lrm-signature/lrm-signature.html` | nl |
| `cases/selflink-signature/selflink-signature.html` | pl |
| `cases/fallback-encoding-link/fallback-encoding-link.html` | hu |
| `cases/signatures-comments/signatures-contribs-alias-underscore.html` | hu |

## Rebuild workflow

1. Recreate the fixture (paths are relative to `tests/`; without arguments *all* cases,
   including production ones, are processed):

       MW_SKIP_EXTERNAL_DEPENDENCIES=1 php extensions/DiscussionTools/maintenance/refetchTestCases.php cases/split-list2/split-list2.html

   Use `--dry-run` to preview.
2. Check the output for warnings. "Text content changed (N to M characters)" means the
   visible text differs from the previous fixture; expected when you intentionally edit
   a `.wikitext` source, otherwise investigate.
3. Regenerate the expected outputs and verify:

       MW_SKIP_EXTERNAL_DEPENDENCIES=1 DISCUSSIONTOOLS_OVERWRITE_TESTS=1 php vendor/phpunit/phpunit/phpunit -c phpunit.xml extensions/DiscussionTools/tests/phpunit/
       MW_SKIP_EXTERNAL_DEPENDENCIES=1 php vendor/phpunit/phpunit/phpunit -c phpunit.xml extensions/DiscussionTools/tests/phpunit/

   The overwrite run may report failures because it writes new expected files while the
   assertions still run against previously loaded copies; the second, plain run should be
   green.
4. If you changed the script itself, run phpcs on it.

## Acceptable environment differences

Locally recreated fixtures inevitably differ from production snapshots in ways that do
not affect what the tests assert: `localhost` URLs, small sequential revision ids,
`<mw:editsection>` markers pointing at local page titles (DiscussionTools strips these
when parsing), and attribute order/quoting. Changes in current parser output — for
example Cite now wrapping references in `<span class="cite-bracket">` — are wanted: the
fixtures should track what today's software produces.

## Authoring new .wikitext sources

A convenient starting point is converting an existing fixture with the local wiki's
`POST /rest.php/v1/transform/html/to/wikitext` endpoint (JSON body `{"html": "..."}`,
returns plain text wikitext). The conversion needs cleanup, though — known traps:

* Rendered `<span class="mw-editsection">…[ edit source]</span>` markup inside headings
  leaks into the heading text and pollutes `data-mw-anchor` (and thus thread ids). Delete
  it; the parser adds its own edit-section markers.
* Links without `href` are dropped. The selflink case must be re-expressed as a wikilink
  to the fixture's own local page title (`[[Dyskusja_wikipedysty:Ed|label]]` for
  selflink-signature, whose listing title is that page), which the parser renders back as
  `<a class="mw-selflink selflink">`.
* Pre-rendered reference HTML should become real `<ref>…</ref>` + `<references />` markup.

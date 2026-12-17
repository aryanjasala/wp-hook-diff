# wp-hook-diff

Which actions, filters and functions WordPress core added, deprecated or removed in each release, from 5.0 to the current one. Every release tag is scanned, minor releases included.

The data is plain JSON on GitHub Pages, so you can fetch it from a browser, a script or CI without an API key. I use it for the hook change pages at [aryanx.in/tools/hook-diff/](https://aryanx.in/tools/hook-diff/).

## Use the data

Base URL: `https://aryanjasala.github.io/wp-hook-diff/data/`

| File | What it holds |
|---|---|
| `versions.json` | Every release tag scanned, oldest first |
| `hooks/<version>.json` | Every hook and deprecated function in one release, for example `hooks/6.8.json` or `hooks/6.8.1.json` |
| `diff/<from>...<to>.json` | Changes between two major releases: each major against the next one, and each major against the latest release |
| `meta.json` | Latest release in the data and the extractor fingerprint |

GitHub Pages sends `Access-Control-Allow-Origin: *`, so `fetch()` works from any site.

```sh
# Hooks added in WordPress 6.8
curl -s https://aryanjasala.github.io/wp-hook-diff/data/diff/6.7...6.8.json | jq '.added'

# Where a hook is fired, and since when
curl -s https://aryanjasala.github.io/wp-hook-diff/data/hooks/6.8.json | jq '.hooks.wp_body_open'
```

For a pair of releases that has no diff file (two minor releases, or 5.3 against 6.1), load both hooks files and compare the keys. The rules are in [src/Diff.php](src/Diff.php).

## Data format

JSON schemas for all three files are in [schema/](schema/) and are served next to the data.

`versions.json`:

```json
[ { "version": "6.8", "tag": "6.8", "date": "2025-04-15", "major": true } ]
```

`major` is true for an x.y release and false for an x.y.z one. `date` is the date of the release commit.

`hooks/<version>.json`:

```json
{
  "version": "6.8",
  "hooks": {
    "wp_body_open": {
      "type": "action",
      "files": ["wp-includes/general-template.php:3224"],
      "dynamic": false,
      "since": "5.2.0",
      "deprecated": null
    }
  },
  "deprecated_functions": {
    "wp_make_content_images_responsive": { "version": "5.5.0", "replacement": "wp_filter_content_tags()" }
  }
}
```

- `type` is `action` for `do_action*` calls and `filter` for `apply_filters*` calls.
- `files` lists every place the hook is called, as `path:line`.
- `dynamic` is true when part of the name is a variable. The name is written the way developer.wordpress.org writes it: `'pre_option_' . $option` and `"pre_option_{$option}"` both become `pre_option_{$option}`.
- `since` is the first `@since` in the hook's docblock, or null when no call has its own docblock. `@since MU (3.0.0)` becomes `3.0.0`.
- `deprecated` comes from `do_action_deprecated()` and `apply_filters_deprecated()`: the version and the replacement hook (null when none is named).
- `deprecated_functions` comes from `_deprecated_function()` calls, keyed by the function they sit in (`Class::method` for methods).

`diff/<from>...<to>.json`:

```json
{
  "from": "6.7",
  "to": "6.8",
  "added": ["..."],
  "removed": ["..."],
  "deprecated": ["..."],
  "changed": [ { "name": "postbox_classes_{$screen_id}_{$box_id}", "what": "renamed from postbox_classes_{$page}_{$id}" } ],
  "deprecated_functions_added": ["..."]
}
```

- `deprecated` lists hooks that are deprecated in `to` and were not deprecated in `from`. WordPress 5.4 moved many long-deprecated hooks to the `_deprecated` functions, so they show up there with older versions.
- `changed` holds hooks whose type changed (`action -> filter`) and dynamic hooks where only the variable in the braces was renamed. Those are not listed as removed and added.

## How it works

`bin/build.php` reads the release tags of [WordPress/WordPress](https://github.com/WordPress/WordPress) (the build repository, so paths match an installed site). It fetches each tag at depth 1 without file contents, then downloads only the PHP files it has not parsed yet. Files that did not change between releases are parsed once.

Each file is parsed with [nikic/php-parser](https://github.com/nikic/PHP-Parser). Bundled libraries are skipped: `wp-content/`, ID3, SimplePie, PHPMailer, Requests, sodium_compat, random_compat, Text_Diff, IXR, PclZip, the FTP classes and `js/`. A call whose name is only a variable, such as `do_action( $hook_name )` inside `do_action_deprecated()`, is not counted as a hook.

GitHub Actions builds on every push and once a day. The daily run asks `api.wordpress.org/core/version-check/1.7/` for the latest release and checks the tag list, and builds only when a release is missing from `data/`. Old releases are never scanned again unless the extractor code changes.

## Run it yourself

PHP 8.2+, Composer and git.

```sh
composer install
php bin/build.php                 # every tag from 5.0, incremental
php bin/build.php --only=6.7,6.8  # just these tags
php bin/build.php --force         # rebuild everything
vendor/bin/phpunit                # unit tests, schemas and known facts
```

The first full build takes about two minutes and keeps about 75 MB in `.cache/`. The built `data/` folder is about 170 MB, 441 releases at the time of writing.

## Licence

Code: GPL-2.0-or-later, see [LICENSE](LICENSE). Data in `data/`: [CC BY 4.0](data/LICENSE.md). Please credit "wp-hook-diff by Aryan Jasala" with a link to this repository.

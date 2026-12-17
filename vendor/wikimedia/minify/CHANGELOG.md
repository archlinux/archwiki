# Changelog

## 2.13.0 (2026-12-13)

Fixed:

* CSSMin: Fix `getLocalFileReferences()` to find refs after a data URI (Umherirrender) [T448653](https://phabricator.wikimedia.org/T448653)

Added:

* JavaScriptMinifier: Support ES2023 hashbang comments (Siddharth VP) [T425102](https://phabricator.wikimedia.org/T425102)
* JavaScriptMinifier: Update class documentation for ES2025 support (Siddharth VP) [T425104](https://phabricator.wikimedia.org/T425104)

## 2.12.0 (2026-09-21)

Added:

* JavaScriptMinifier: Support ES2022 class fields (Siddharth VP) [T317502](https://phabricator.wikimedia.org/T317502)
* JavaScriptMinifier: Update class documentation for ES2022 support (Siddharth VP) [T425100](https://phabricator.wikimedia.org/T425100)

## 2.11.0 (2026-06-26)

Fixed:

* JavaScriptMinifier: Fix state bug after `if (foo.async)` (Timo Tijhof) [T429402](https://phabricator.wikimedia.org/T429402)

Added:

* JavaScriptMinifier: Minify space after exponent and implied zero fraction (Timo Tijhof) [T386530](https://phabricator.wikimedia.org/T386530)
* JavaScriptMinifier: Support ES2020 BigInt literals (Siddharth VP) [T386530](https://phabricator.wikimedia.org/T386530)
* JavaScriptMinifier: Support ES2020 new forms of import/export (Siddharth VP) [T386530](https://phabricator.wikimedia.org/T386530)
* JavaScriptMinifier: Support ES2020 optional chaining operator (Siddharth VP) [T386530](https://phabricator.wikimedia.org/T386530)
* JavaScriptMinifier: Support ES2021 logical assignment operators (Siddharth VP) [T425099](https://phabricator.wikimedia.org/T425099)
* JavaScriptMinifier: Support ES2021 numeric separators (Siddharth VP) [T425099](https://phabricator.wikimedia.org/T425099)
* JavaScriptMinifier: Update class documentation for ES2021 support (Siddharth VP) [T425099](https://phabricator.wikimedia.org/T425099)

## 2.10.0 (2026-01-08)

Fixed:

* JavaScriptMinifier: Optimize static property access with local variables (Ori Livneh)
* JavaScriptMinifier: Optimize operator parsing with direct lookahead (Ori Livneh)
* Cli: Fix jsdebug labels for states in generator functions (Timo Tijhof)

Added:

* JavaScriptMinifier: Add support for ES2018 `for-await-of` (Hannah Okwelum) [T387122](https://phabricator.wikimedia.org/T387122)

Changed:

* Raise required PHP to >= 8.1 (James D. Forrester)

## 2.9.0 (2025-03-25)

Fixed:

* Fix compat with PCRE 10.45, e.g. on Debian 13 or Ubuntu 25, and likely PHP 8.3+ (Reedy) [T388335](https://phabricator.wikimedia.org/T388335)

Added:

* JavaScriptMinifier: Add support for async function as property value (Hannah Okwelum) [T386139](https://phabricator.wikimedia.org/T386139)
* JavaScriptMinifier: Add support for optional catch binding (Hannah Okwelum) [T387432](https://phabricator.wikimedia.org/T387432)
* Cli: Add `jsdebug` command (Timo Tijhof)

Changed:

* JavaScriptMinifier: Update class documentation for ES2017 support (Hannah Okwelum) [T277675](https://phabricator.wikimedia.org/T277675)

## 2.8.1 (2025-02-27)

Fixed:

* JavaScriptMinifier: Reject "5..0" as invalid syntax (Timo Tijhof)
* JavaScriptMinifier: Remove new line insertion (Hannah Okwelum) [T368204](https://phabricator.wikimedia.org/T368204)

## 2.8.0 (2024-08-20)

Added:

* JavaScriptMinifier: Add support for ES2020 `??` nullish operator (Hannah Okwelum) [T351610](https://phabricator.wikimedia.org/T351610)
* JavaScriptMinifier: Add support for ES2016 `**=` operator (Timo Tijhof) [T277675](https://phabricator.wikimedia.org/T277675)
* JavaScriptMinifier: Add optional `onError` callback to `minify()` (Timo Tijhof) [T357477](https://phabricator.wikimedia.org/T357477)
* Cli: Append "onError" result to minify command output (Timo Tijhof)

Changed:

* Raise required PHP to >= 7.4.3 (Sam Reed)

Fixed:

* JavaScriptMinifier: Fix treatment of `yield` in expressions (Roan Kattouw) [T371938](https://phabricator.wikimedia.org/T371938)

## 2.7.0 (2023-11-14)

* JavaScriptMinifier: Add basic ES2017 async-await syntax support (Hannah Okwelum)
* JavaScriptMinifier: Update debug() to remove $lastType (Timo Tijhof)

## 2.5.1 (2023-10-06)

* Fix source map output for multi-line templates. (Tim Starling) [T348280](https://phabricator.wikimedia.org/T348280)

## 2.5.0 (2023-08-11)

Added:

* bin: Add `css-remap` command. (Timo Tijhof)
* IdentityMinifierState and JavaScriptMinifier::createIdentityMinifier(). (Tim Starling)
* MinifierState::ensureNewline()
* IndexMap class, for generating a combined source map

## 2.4.0 (2023-03-20)

Added:

* JavaScriptMinifier: Add ES2016 syntax support. (Siddharth VP) [T277675](https://phabricator.wikimedia.org/T277675)

Changed:

* package: Require `ext-fileinfo` in composer.json. (Sam Reed)

## 2.3.0 (2022-04-19)

Added:

* JavaScriptMinifier: Add support for source maps. (Tim Starling) [T47514](https://phabricator.wikimedia.org/T47514)
   Use via the `createMinifier()` and `createSourceMapState()` methods,
   see `/tests/data/sourcemap/combine.php` for an example.
* bin: Add `jsmap-web` and `jsmap-raw` commands. (Tim Starling)

Fixed:

* JavaScriptMinifier: Fix handling of property on dotless number literal. (Timo Tijhof) [T303827](https://phabricator.wikimedia.org/T303827)

## 2.2.6 (2021-11-18)

Fixed:

* JavaScriptMinifier: Correctly recognize `\` in template strings. (Roan Kattouw) [T296058](https://phabricator.wikimedia.org/T296058)

## 2.2.5 (2021-10-20)

Fixed:

* bin: Fix `minify` CLI autoload when run from a vendor directory. (Timo Tijhof)

## 2.2.4 (2021-07-28)

Fixed:

* JavaScriptMinifer: Recognize `...` as a single token. (Roan Kattouw) [T287526](https://phabricator.wikimedia.org/T287526)

## 2.2.3 (2021-06-07)

Fixed:

* JavaScriptMinifer: Fix handling of `.delete` as object property. (Roan Kattouw) [T283244](https://phabricator.wikimedia.org/T283244)

## 2.2.2 (2021-05-07)

Fixed:

* CSSMin: Fix remapping of path-only URL when base dir is server-less root. (Timo Tijhof) [T282280](https://phabricator.wikimedia.org/T282280)

## 2.2.1 (2021-03-15)

Fixed:

* JavaScriptMinifier: Fix handling of keywords used as object properties. (Roan Kattouw) [T277161](https://phabricator.wikimedia.org/T277161)

## 2.2.0 (2021-03-09)

Added:

* JavaScriptMinifier: Add ES6 syntax support. (Roan Kattouw) [T272882](https://phabricator.wikimedia.org/T272882)
* JavaScriptMinifier: Support true/false minification in more situations. (Roan Kattouw)
* bin: Add `minify` CLI. (Timo Tijhof)

Changed:

* JavaScriptMinifier: Improve latency through various optimisations. (Daimona Eaytoy)

Fixed:

* JavaScriptMinifier: Fix semicolon insertion logic for `throw new Error`. (Roan Kattouw)

## 2.1.0 (2021-02-12)

Added:

* CSSMin: Add global class alias for `CSSMin` for MediaWiki compatibility.
  This is deprecated on arrival and will be removed in a future major release.

## 2.0.0 (2021-02-08)

This release requires PHP 7.2+, and drops support for Internet Explorer 6-10.

Added:

* CSSMin: Support multiple `url()` values in one rule. (Bartosz Dziewoński)
* CSSMin: Support embedding of SVG files. (m4tx)

Removed:

* JavaScriptMinifier: Remove support for the `$statementsOnOwnLine` option.
* JavaScriptMinifier: Remove support for the `$maxLineLength` option.
* CSSMin: Remove data URI fallback, previously for IE 6 and IE 7 support.

Changed:

* CSSMin: Reduce SVG embed size by using URL-encoding instead of base64-encoding. (Bartosz Dziewoński)
* CSSMin: Improve SVG compression by preserving safe literals. (Roan Kattouw, Volker E, Fomafix)

Fixed:

* CSSMin: Fix non-embedded URLs that are proto-relative or have query part. (Bartosz Dziewoński) [T60338](https://phabricator.wikimedia.org/T60338)
* CSSMin: Avoid corruption when CSS comments contain curly braces. (Stephan Gambke) [T62077](https://phabricator.wikimedia.org/T62077)
* CSSMin: Avoid corrupting parenthesis and quotes in URLs. (Timo Tijhof) [T60473](https://phabricator.wikimedia.org/T60473)
* CSSMin: Skip remapping for special `url(#default#behaviorName)` values. (Julien Girault)
* JavaScriptMinifier: Fix "Uninitialized offset" in string and regexp parsing. (Timo Tijhof) [T75556](https://phabricator.wikimedia.org/T75556)
* JavaScriptMinifier: Fix "Uninitialized offset" in regexp char class parsing. (Timo Tijhof) [T75556](https://phabricator.wikimedia.org/T75556)
* JavaScriptMinifier: Fix possible broken `return` statement after a ternary in a property value. (Timo Tijhof) [T201606](https://phabricator.wikimedia.org/T201606)

## 1.0.0 (2011-11-23)

Initial release, originally bundled with MediaWiki 1.19.


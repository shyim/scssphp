# Changelog

## Unreleased

- `@import` no longer searches the working directory, or loads absolute paths,
  when no import path is set. This matches `@use` and Dart Sass. Add `getcwd()`
  as an import path to keep the previous behaviour.
- Loading a stylesheet outside the root of a filesystem now fails with a
  `SassException` instead of an `InvalidArgumentException` or `RuntimeException`.

## 1.0.0

Initial release of `shyim/scssphp`, a PHP 8.2+ compiler based on
[scssphp 1.13.0](https://github.com/scssphp/scssphp/tree/v1.13.0).

- Compile SCSS from PHP or the `scss` command line. Load indented `.sass`
  files and generate expanded or compressed CSS with optional source maps.
- Keep Sass 1.x as the default or opt into experimental Sass 2.0 semantics
  with `SassVersion::V2` or `--sass-version=2`. The new mode supports
  slash-separated lists and stricter syntax and selector checks.
- Organize stylesheets with `@use`, `@forward` and the built-in Sass modules.
  Existing stylesheets can still use `@import`.
- Evaluate CSS calculations, CSS Color 4 functions and nested selectors.
- Configure variables, functions, importers and warning handlers from PHP.
- Load stylesheets from local files, memory or custom storage. Layer
  filesystems to override individual theme files.
- Set `cacheDir` to cache parsed stylesheets, functions and mixins as PHP.
  Each build evaluates the stylesheets with the current inputs.
- Test CSS, warnings and error messages against the December 2026 Sass
  specification suite.

See the [user guide](USER_GUIDE.md) for examples and
[compatibility notes](USER_GUIDE.md#compatibility-with-dart-sass).

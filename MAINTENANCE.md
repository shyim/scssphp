This file contains documentation targeted at the maintainers of the package.

## Running the tests

Run `composer install` and then `vendor/bin/phpunit` from the repository root.

- `InputTest.php` compares `tests/inputs` with `tests/outputs`. Run
  `BUILD=1 vendor/bin/phpunit tests/InputTest.php` to regenerate the CSS
  fixtures and review the diff before committing.
- `SassSpecTest.php` compares CSS, warnings and errors with the pinned Sass
  suite in `SassVersion::V2` mode. `SassVersionTest.php` covers switching
  between versions and `CacheTest.php` checks shared cache directories.
  Run `TEST_SASS_SPEC=1 vendor/bin/phpunit tests/SassSpecTest.php`
  to include locally excluded cases.
- `ModuleTest.php` covers Sass modules. `FrameworkTest.php` compiles Bootstrap 4,
  Bootstrap 5 and Foundation.
- `CodeCacheTest.php` compares generated PHP with tree evaluation, including
  source maps and diagnostics. `GeneratedCodeRuntimeTest.php` checks calls
  to the generated code's runtime.
- `ApiTest.php`, `CompilerTest.php` and `ExceptionTest.php` cover the PHP API.

Run the suite once without caching, then twice with the same temporary
directory to exercise cold and warm PHP caches.

```sh
vendor/bin/phpunit
cache_dir=$(mktemp -d)
SCSS_NEXT_TREE_CACHE="$cache_dir" vendor/bin/phpunit
SCSS_NEXT_TREE_CACHE="$cache_dir" vendor/bin/phpunit
```

Remove the temporary directory after testing. The environment variable
supplies `cacheDir` to compilers constructed without explicit options.
When changing the generated PHP format or its runtime semantics, bump
`TreeDumper::FORMAT` so the compiler ignores incompatible entries.

Run `vendor/bin/phpstan analyse --memory-limit=2G` without a baseline. The
Sass value and selector types are documented in `src/Type.php`.

## Release process

### Prepare the release

1. Check that `README.md` and `USER_GUIDE.md` are up to date
2. Add a version section to `CHANGELOG.md` and move any unreleased entries into it
3. Open a PR with these changes

### Do the release

1. Merge the PR preparing the release
2. Tag the release as `vX.Y.Z`
3. Push the tag to GitHub
4. Create a GitHub release for the tag, with the changelog in the description

## Update of the sass-spec repository

The testsuite uses a pinned version of the official [sass-spec](https://github.com/sass/sass-spec) repository. This pinned version should be updated regularly, to follow what the reference implementation does.

1. Update the repository definition in the `composer.json`:
    1. Update the commit reference. This appears 3 times (the `reference` fields for `dist` and `source`, and in the source URL).
    2. Update the version number. The version is set based on the date of the commit.
2. Run `composer update sass/sass-spec` to install the pinned version.
3. Run `BUILD=1 vendor/bin/phpunit tests/SassSpecTest.php` to rebuild the exclusion lists.
4. Review any changes to the exclusion lists for regressions.
5. Submit the updated config in a PR.

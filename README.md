<p align="center">
  <a href="" rel="noopener">
  <img width=200px height=200px src="logo.png" alt="Snapshot logo"></a>
</p>

<h1 align="center">Directory snapshot, diff, and patch system useful for test fixtures</h1>

<div align="center">

[![GitHub Issues](https://img.shields.io/github/issues/alexskrypnyk/snapshot.svg)](https://github.com/alexskrypnyk/snapshot/issues)
[![GitHub Pull Requests](https://img.shields.io/github/issues-pr/alexskrypnyk/snapshot.svg)](https://github.com/alexskrypnyk/snapshot/pulls)
[![Test PHP](https://github.com/alexskrypnyk/snapshot/actions/workflows/test-php.yml/badge.svg)](https://github.com/alexskrypnyk/snapshot/actions/workflows/test-php.yml)
[![codecov](https://codecov.io/gh/alexskrypnyk/snapshot/graph/badge.svg?token=7WEB1IXBYT)](https://codecov.io/gh/alexskrypnyk/snapshot)
![GitHub release (latest by date)](https://img.shields.io/github/v/release/alexskrypnyk/snapshot)
![LICENSE](https://img.shields.io/github/license/alexskrypnyk/snapshot)
![Renovate](https://img.shields.io/badge/renovate-enabled-green?logo=renovatebot)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/AlexSkrypnyk/snapshot/badge)](https://scorecard.dev/viewer/?uri=github.com/AlexSkrypnyk/snapshot)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/17600/badge)](https://www.bestpractices.dev/projects/17600)

</div>

---

Snapshot is a PHP library for developers who test code that writes files. It compares the directory your code produced with the files you expect, and your PHPUnit test fails with a diff when they differ.

## ✨ Features

- **Directory comparison** - Compare the structure and content of 2 directories
- **Baseline + diff architecture** - Store a baseline once, then only the diffs for each test scenario
- **Unified diff format** - Review snapshot changes as readable patch files in pull requests
- **Auto-update snapshots** - Update snapshots when tests fail
- **Batch update CLI** - Regenerate many snapshots in parallel, with timeouts and retries
- **Version normalization** - Replace volatile versions and hashes before snapshots are written
- **Flexible ignore rules** - Skip files and directories, or ignore their content
- **PHPUnit integration** - Compare directories with 2 assertions from a trait

## 🎯 Use Cases

Use Snapshot to test systems that generate files:

- **Template repositories** - Check that scaffolds, skeletons and boilerplate generators create the expected files for each customization option
- **Code generators** - Check that the generated code matches the expected output for each configuration
- **Build tools** - Check that compilation or transformation produces the correct artifacts
- **Migration scripts** - Check that file transformations work correctly

For example, a project template might let you choose a database driver or enable optional features. With Snapshot, you can test that each combination of options creates the correct files.

## 🧩 Concepts

### Baseline

A **baseline** is a directory that holds the files you expect and their content. Name it `_baseline` and put it next to your snapshot directories, because [auto-update](#auto-update-snapshots) reads it from there:

```
fixtures/
└── _baseline/           # The baseline directory
    ├── composer.json
    ├── src/
    │   └── App.php
    └── README.md
```

### Snapshot (Scenario)

A **snapshot** (or scenario) holds the differences from the baseline for 1 test case. You store only the files that differ from the baseline:

```
fixtures/
├── _baseline/           # Shared baseline
│   └── ...
├── scenario_mysql/      # Only files that differ for MySQL option
│   └── config/
│       └── database.php
└── scenario_postgres/   # Only files that differ for PostgreSQL option
    └── config/
        └── database.php
```

### Diff Files

A snapshot directory contains **diff files** in the unified diff format. Each diff file describes how a file differs from its baseline version:

```diff
@@ -1,8 +1,8 @@
 <?php

 return [
-    'driver' => 'sqlite',
-    'database' => ':memory:',
+    'driver' => 'mysql',
+    'host' => 'localhost',
+    'database' => 'app',
 ];
```

A snapshot directory can also contain the following files:

- **New files** - The full content of a file that isn't in the baseline
- **Deletion markers** - Empty files whose names start with `-`. For example, `-README.md` means that `README.md` shouldn't exist in this scenario.

Snapshot stores a new file as a diff that adds every line when the file contains `@@` or its name starts with `-`. A file whose name starts with `-` is read as a diff when its first line is a hunk header, such as `@@ -1,0 +1 @@`.

`diff()` throws a `SnapshotException` when a deletion marker needs the path of a new or changed file. For example, a snapshot can't store both the deletion of `README.md` and a new file named `-README.md`. Add the new file to the baseline, or [skip](#ignore-rules) it.

A text diff can't describe a symlink. When a file is a symlink in the baseline or in the actual directory, Snapshot stores the changed file or symlink the same way as a new file.

## 📦 Installation

Snapshot needs PHP 8.3 or later. The assertions also need PHPUnit, which you install separately. To install Snapshot, run the following command in your project's root:

    composer require --dev alexskrypnyk/snapshot

## 🚀 Usage

### Basic Directory Comparison

Add `SnapshotTrait` to your test class, then call `assertDirectoriesIdentical()` to compare 2 directories:

```php
use AlexSkrypnyk\Snapshot\Testing\SnapshotTrait;
use PHPUnit\Framework\TestCase;

class MyTest extends TestCase {
    use SnapshotTrait;

    public function testGeneratorOutput(): void {
        // Run your code generator
        $generator->generate($output_dir);

        // Compare against expected output
        $this->assertDirectoriesIdentical($expected_dir, $output_dir);
    }
}
```

When the directories differ, the failure message lists the missing, extra and changed files. By default, it includes the diffs of the first 10 changed files. Snapshot doesn't compare empty directories, broken symlinks or file permissions.

`assertDirectoriesIdentical()` also takes the following optional arguments, in this order:

- `$rules` - The [rules](#programmatic-rules) that select which files to compare
- `$file_filter` - A callback that gets each file as an `IndexedFile` and returns `FALSE` to exclude it
- `$show_diff` - Whether the failure message includes diffs (default: `TRUE`)
- `$message` - The text to print before the list of differences

### Baseline + Diff Testing

When several test scenarios share files, compare each scenario against a common baseline and its own diffs:

```php
public function testScenarioA(): void {
    $generator->generate($output_dir, ['option' => 'A']);

    $this->assertSnapshotMatchesBaseline(
        $baseline_dir,          // Common baseline
        $scenario_a_diffs_dir,  // Diffs specific to scenario A
        $output_dir             // Actual output
    );
}
```

`assertSnapshotMatchesBaseline()` applies the diffs to a copy of the baseline, then compares the result with the actual output. It takes 2 more optional arguments:

- `$expected` - The directory to create the result in (default: a unique directory in the system's temporary directory). The assertion deletes this directory first.
- `$message` - Your own failure message

This approach has the following benefits:

- Test fixtures hold fewer duplicate files.
- The differences between scenarios are explicit.
- Reviewers can read the diff files in pull requests.

### Auto-Update Snapshots

To update a snapshot when its test fails, call `snapshotUpdateOnFailure()` from `tearDown()`:

```php
protected function tearDown(): void {
    // Updates snapshots when UPDATE_SNAPSHOTS=1 is set
    $this->snapshotUpdateOnFailure($snapshots_dir, $actual_dir);
    parent::tearDown();
}
```

For `$snapshots_dir`, pass the snapshot directory of the current test. If the directory's name is `_baseline`, the update rewrites the baseline. Otherwise, the update rewrites the diff files in that directory. It creates them by comparing the actual output with the `_baseline` directory next to it.

To update the snapshots, set the `UPDATE_SNAPSHOTS` environment variable when you run the tests:

```bash
UPDATE_SNAPSHOTS=1 ./vendor/bin/phpunit
```

The run that updates a snapshot still fails, because the assertion fails before `tearDown()` rewrites the files. The update runs only when a directory comparison or a patch fails. If the rewritten directory has a `.ignorecontent` file, the update keeps that file.

### Batch Snapshot Updates

If a PHPUnit data provider feeds your test many datasets, 1 per snapshot, use the `update-snapshots` CLI tool. It runs PHPUnit separately for each dataset with `UPDATE_SNAPSHOTS=1`, so your test needs the `tearDown()` method from [Auto-Update Snapshots](#auto-update-snapshots):

```bash
# Update all datasets for a test
vendor/bin/update-snapshots testMySnapshot tests/snapshots

# Update specific datasets
vendor/bin/update-snapshots testMySnapshot tests/snapshots baseline scenario1

# Run with 8 parallel jobs
vendor/bin/update-snapshots --jobs=8 testMySnapshot tests/snapshots

# Specify project root (useful when running from subdirectory)
vendor/bin/update-snapshots --root=../.. testMySnapshot tests/snapshots
```

The snapshots path is relative to the project root. On Linux and macOS, the tool needs a `timeout` command that supports `--foreground`, such as the one in GNU coreutils.

The tool takes the following options:

- `--root=<path>` - Project root directory (default: current directory)
- `--test-dir=<path>` - Directory containing tests (default: `tests`)
- `--timeout=<seconds>` - Timeout per test run (default: 30)
- `--retries=<count>` - Maximum number of runs for a dataset that times out, including the first run (default: 12)
- `--jobs=<count>` - Number of parallel jobs for scenarios (default: 4)
- `--debug` - Show PHPUnit output for each dataset that was updated, failed or timed out
- `--help`, `-h` - Show the usage summary and exit

To suppress the tool's output, set the `SCRIPT_QUIET=1` environment variable.

#### Exit Codes

The following table lists the exit codes:

| Code | Meaning |
|------|---------|
| `0` | Every dataset passed or was updated. |
| `1` | A dataset failed for a reason other than a snapshot mismatch, a dataset timed out on every run or the tool couldn't start. |
| `130` | `SIGINT` stopped the tool. |
| `143` | `SIGTERM` stopped the tool. |

With the `pcntl` extension, the tool ends every PHPUnit process it started before it exits on a signal.

#### Parallel Execution

Without dataset names, the tool updates every dataset of the test:

1. It finds the datasets in PHPUnit's test list.
2. It runs the dataset named `baseline` first, because the other datasets are compared against the baseline. If the baseline changed, the tool commits it.
3. It runs the remaining datasets in parallel, up to the number of jobs set by `--jobs`.
4. It commits the changed snapshots. If step 2 created a commit, the tool amends that commit.

Each commit includes everything that's staged in Git, so unstage unrelated changes before you run the tool.

With dataset names, the tool runs those datasets one at a time and leaves the changes uncommitted.

In a terminal, a live display shows the status of every dataset. To scroll it, press <kbd>↑</kbd>, <kbd>↓</kbd>, <kbd>Page Up</kbd> or <kbd>Page Down</kbd>. Elsewhere, such as in CI, the tool prints each result when its dataset finishes.

### Ignore Rules

Create a `.ignorecontent` file in your baseline directory to control which files are compared and how:

```
# Skip by file name, anywhere in the tree
*.log
.DS_Store

# Skip by path, relative to this directory
node_modules/
build/cache/

# Include a file that a path rule would otherwise skip
!build/cache/manifest.json

# Ignore content differences - verify the file exists, but allow any content
^composer.lock
^package-lock.json
```

Snapshot matches each kind of rule in a different way:

- **A pattern without a `/`** is matched against the filename, so `*.log` skips every `.log` file at any depth.
- **A pattern with a `/`** is matched against the path relative to the directory being scanned, so `build/cache/` skips only that directory. A pattern that ends with `/` is a literal path without wildcards. In a pattern that contains `/*`, each `*` matches within 1 directory level, so `src/*.php` skips `src/a.php` and keeps `src/sub/a.php`. In any other pattern, `*` also matches across directories.
- **A `!` rule** applies when either the filename or the relative path matches. It overrides both kinds of skip rule, so `!important.log` keeps that file when `*.log` skips the others.
- **A `^` rule** is matched against the relative path only. `^composer.lock` applies to the file at the root, and `^*/composer.lock` applies to the files in subdirectories, at any depth.
- **A `!^` rule** is also matched against the relative path only. It overrides a `^` rule, so `!^composer.lock` compares that file's content.

Snapshot always skips the `.ignorecontent` file and the `.git/` directory at the root of the scanned directory. A `!` rule can't include them.

Write patterns with a forward slash on every platform. Snapshot also reports relative paths with a forward slash. A symlink never matches a regular file, unless a `^` rule ignores the file's content. 2 symlinks match when their targets match. For a target inside the scanned directory, Snapshot compares the path from the link's directory to the target. A link such as `dir/link.txt -> target.txt` then has the same target on Windows and Linux.

A snapshot directory can have its own `.ignorecontent` file, which applies to the files stored in that directory. For example, it can skip a `.gitkeep` file.

#### Why Ignore Content?

Some files should exist, but their content changes between runs or environments:

- **Lock files** - The content of `composer.lock` and `package-lock.json` depends on the versions available when the dependencies were resolved
- **Generated files** - Files that contain build dates or version hashes
- **Environment configs** - Files that differ between CI and local environments

A `^` rule checks that the file exists and accepts any content. By default, `sync()` and `patch()` copy such a file with its content. An [auto-update](#auto-update-snapshots) of the baseline writes `content_ignored` in place of the file's content, so the stored file stays the same between updates.

#### Pattern Reference

The following table shows the effect of each kind of pattern:

| Pattern | Effect |
|---------|--------|
| `*.log` | Skip every file whose name matches the glob, at any depth |
| `cache/` | Skip the directory and everything under it |
| `cache/*` | Skip the files directly in the directory and keep its subdirectories |
| `src/*.php` | Skip the `.php` files directly in the directory |
| `*/cache/*` | Skip the files directly in the `cache` directory of each top-level directory |
| `!cache/keep.txt` | Include this file when another rule skips it |
| `^composer.lock` | Check that the file exists and accept any content |
| `^cache/` | Check that the files under the directory exist and accept any content |
| `!^composer.lock` | Compare this file's content when a `^` rule ignores it |

### Programmatic API

To compare, diff, patch or sync directories outside a PHPUnit assertion, use the `Snapshot` class:

```php
use AlexSkrypnyk\Snapshot\Snapshot;

// Scan a directory
$index = Snapshot::scan($directory);

// Compare directories
$comparer = Snapshot::compare($baseline, $actual);
echo $comparer->render();

// Create diff files
Snapshot::diff($baseline, $actual, $output_dir);

// Apply diffs to the baseline
Snapshot::patch($baseline, $diffs, $destination);

// Sync directories
Snapshot::sync($source, $destination);
```

`render()` returns `NULL` when the directories match. To read the differences in code, call the following methods on `$comparer`:

- `getAbsentLeftDiffs()` - Files that exist only in the actual directory
- `getAbsentRightDiffs()` - Files that exist only in the baseline
- `getContentDiffs()` - Files that exist in both directories with different content, or as a symlink in 1 directory and a regular file in the other

### Fluent Builder API

To use the same settings for several operations, configure a `SnapshotBuilder`. It holds rules and 2 callbacks: a file filter and a content processor.

```php
use AlexSkrypnyk\Snapshot\Index\IndexedFile;
use AlexSkrypnyk\Snapshot\Rules\Rules;
use AlexSkrypnyk\Snapshot\SnapshotBuilder;

// Create a reusable builder with configuration
$builder = SnapshotBuilder::create()
    ->withRules(Rules::phpProject())
    ->addSkip('custom/')
    ->addIgnoreContent('custom.lock')
    ->addInclude('custom/keep.txt')
    ->addIncludeContent('custom/keep.log')
    // Drop every generated file from the index
    ->withFileFilter(fn(IndexedFile $file) => !str_contains(
        $file->getPathnameFromBasepath(), 'generated/'
    ))
    // Normalise the content of every file written by patch()
    ->withContentProcessor(fn(string $content) => trim($content));

// Use the builder for multiple operations
$index = $builder->scan($directory);
$comparer = $builder->compare($dir1, $dir2);
$builder->sync($source, $destination);
$builder->diff($baseline, $actual, $output);
$builder->patch($baseline, $diffs, $destination);
```

The following table compares the 2 callbacks:

| Callback | Used by | Receives | Effect |
|----------|---------|----------|--------|
| `withFileFilter()` | `scan()`, `compare()`, `diff()`, `sync()` | An `IndexedFile` | Returning `FALSE` excludes the file from the index |
| `withContentProcessor()` | `patch()` | The content of each file in the destination, as a string | The returned string is written back to the file |

To exclude files from `patch()`, use rules.

### Programmatic Rules

To set the rules in code, use the `Rules` class. Rules that you pass to an operation replace the `.ignorecontent` file:

```php
use AlexSkrypnyk\Snapshot\Rules\Rules;
use AlexSkrypnyk\Snapshot\Snapshot;

// Use preset rules for common project types
$rules = Rules::phpProject();  // Skips vendor/, ignores composer.lock
$rules = Rules::nodeProject(); // Skips node_modules/, ignores lock files

// Or create custom rules with fluent API
$rules = Rules::create()
    ->skip('vendor/', 'node_modules/', '.git/')
    ->ignoreContent('composer.lock', 'package-lock.json', 'reports/')
    // Keeps this one file even though vendor/ is skipped
    ->include('vendor/autoload.php')
    // Compares this one file's content even though reports/ is content-ignored
    ->includeContent('reports/summary.json');

// Or load them from an existing .ignorecontent file
$rules = Rules::fromFile($baseline . '/.ignorecontent');

// Use rules with Snapshot operations
$comparer = Snapshot::compare($baseline, $actual, $rules);
```

The following table lists the patterns in each preset:

| Preset | Skips | Ignores the content of |
|--------|-------|------------------------|
| `Rules::phpProject()` | `vendor/`, `.phpunit.cache/`, `.phpcs-cache`, `.php-cs-fixer.cache`, `.phpbench/` | `composer.lock` |
| `Rules::nodeProject()` | `node_modules/`, `.npm/`, `.yarn/`, `dist/`, `build/`, `.next/`, `.nuxt/`, `.cache/` | `package-lock.json`, `npm-shrinkwrap.json`, `yarn.lock`, `pnpm-lock.yaml`, `bun.lockb`, `bun.lock`, `deno.lock` |

Each preset comes from a rule set, a class that holds patterns. To define a rule set of your own, extend `AbstractRuleSet` and pass it to `Rules::fromRuleSet()`:

```php
use AlexSkrypnyk\Snapshot\Rules\AbstractRuleSet;
use AlexSkrypnyk\Snapshot\Rules\Rules;

class MyProjectRuleSet extends AbstractRuleSet {

    protected const SKIP_PATTERNS = ['dist/', '.cache/'];

    protected const IGNORE_CONTENT_PATTERNS = ['reports/'];

    protected const GLOBAL_PATTERNS = ['*.log'];

    protected const INCLUDE_PATTERNS = ['dist/keep.txt'];

    protected const INCLUDE_CONTENT_PATTERNS = ['reports/summary.json'];

}

$rules = Rules::fromRuleSet(new MyProjectRuleSet());
```

Define only the constants your set needs. The others default to an empty list.

The following table shows how to write each kind of rule in the file and in code:

| `.ignorecontent` line | `Rules` method | `SnapshotBuilder` method | Rule set constant |
|-----------------------|----------------|--------------------------|-------------------|
| `*.log` | `global()` | `addGlobal()` | `GLOBAL_PATTERNS` |
| `build/cache/` | `skip()` | `addSkip()` | `SKIP_PATTERNS` |
| `!important.log` | `include()` | `addInclude()` | `INCLUDE_PATTERNS` |
| `^composer.lock` | `ignoreContent()` | `addIgnoreContent()` | `IGNORE_CONTENT_PATTERNS` |
| `!^composer.lock` | `includeContent()` | `addIncludeContent()` | `INCLUDE_CONTENT_PATTERNS` |

`skip()` matches the relative path even when the pattern has no `/`. To skip a filename at any depth, use `global()`.

### Version Normalization

Version numbers and commit hashes change often, so they add noise to snapshot updates. By default, Snapshot replaces them in the actual output with placeholders before an update. It uses the `Replacer` class from the `alexskrypnyk/file` package, which Composer installs with Snapshot.

The assertions compare the output as is. If your output contains versions or hashes, run the [default replacements](#default-behavior) on it before you call an assertion.

#### Default Behavior

`snapshotUpdateOnFailure()` calls the `snapshotUpdateBefore()` hook, which applies the default replacements:

```php
// This happens automatically in snapshotUpdateOnFailure()
File::getReplacer()->addVersionReplacements()->replaceInDir($actual);
```

The following table lists the default replacements:

| Content | Example | Result |
|---------|---------|--------|
| Semantic versions | `v1.2.3-beta.1` | `__VERSION__` |
| Package versions and constraints in JSON | `"^1.2.3"` | `"__VERSION__"` |
| Git hashes prefixed with `@` or `#` | `@abc123...` | `@__HASH__` |
| `sha512` integrity hashes | `sha512-...` | `__INTEGRITY__` |
| Docker image tags, including `canary` | `library/nginx:1.21.0` | `library/nginx:__VERSION__` |
| Docker image digests | `nginx@sha256:...` | `nginx@__HASH__` |
| GitHub Actions versions | `actions/checkout@v4` | `actions/checkout@__VERSION__` |
| GitHub Actions digests | `actions/checkout@abc123... # v4` | `actions/checkout@__HASH__ # __VERSION__` |
| GitHub Actions runner labels | `ubuntu-latest` | `ubuntu-__VERSION__` |
| Node.js versions in workflows | `node-version: 20.1.0` | `node-version: __VERSION__` |

#### Customizing Version Replacement

To change the replacements, override `snapshotUpdateBefore()` in your test class. Import `AlexSkrypnyk\File\File` and `AlexSkrypnyk\File\Replacer\Replacement` for this example:

```php
protected function snapshotUpdateBefore(string $actual): void {
    // Use default patterns but add custom ones
    $build = Replacement::create('build', '/BUILD-\d+/', '__BUILD__');

    File::getReplacer()
        ->addVersionReplacements()
        ->setMaxReplacements(0)
        ->addReplacement($build)
        ->replaceInDir($actual);
}
```

To keep versions as they are, override the method with an empty body:

```php
protected function snapshotUpdateBefore(string $actual): void {
    // Do nothing - keep versions as-is
}
```

#### Standalone Usage

To replace content outside a snapshot update, use `Replacer` directly:

```php
use AlexSkrypnyk\File\File;
use AlexSkrypnyk\File\Replacer\Replacement;

// Use preset version patterns
$replacer = File::getReplacer()->addVersionReplacements();
$replacer->replaceInDir($directory);

// Or create custom replacer
$version = Replacement::create('version', '/v\d+\.\d+\.\d+/', '__VERSION__');
$date = Replacement::create('date', '/\d{4}-\d{2}-\d{2}/', '__DATE__');

$replacer = File::getReplacer()
    ->addReplacement($version)
    ->addReplacement($date);

// Apply to string content
$content = 'Version: v1.2.3';
$replacer->replace($content);  // $content is now 'Version: __VERSION__'

// Apply to directory
$replacer->replaceInDir($directory);
```

## ⬆️ Upgrading

Version 1.5.0 changed the public API. If you upgrade from an earlier version, check your code for the following changes:

- **`assertSnapshotMatchesBaseline()` takes its paths in a different order.** The order is `($baseline, $diffs, $actual)`. Before 1.5.0, it was `($actual, $baseline, $diffs)`. PHP reports no error for a call in the old order, because every path is a string. The call then compares the wrong directories, so update every call.
- **`assertDirectoriesIdentical()` takes `$rules` third and `$message` last.** A call that passes a message third throws a `TypeError`.
- **`sync()` copies content-ignored files as is.** Before 1.5.0, `Snapshot::sync()` and `SnapshotBuilder::sync()` wrote `content_ignored` in place of the content of every file matched by a `^` rule. To write that placeholder, pass `placeholder_ignored_content: TRUE`.

The following table lists the renamed and changed symbols:

| Old | New |
|-----|-----|
| `assertSnapshotMatchesBaseline($actual, $baseline, $diffs, $expected, $message)` | `assertSnapshotMatchesBaseline($baseline, $diffs, $actual, $expected, $message)` |
| `assertDirectoriesIdentical($dir1, $dir2, $message, $match_content, $show_diff)` | `assertDirectoriesIdentical($expected, $actual, $rules, $file_filter, $show_diff, $message)` |
| `Snapshot::scan/compare/diff(..., $content_processor)` | `Snapshot::scan/compare/diff(..., $file_filter)` |
| `Snapshot::sync($source, $destination, $permissions, $copy_empty_dirs)` | `Snapshot::sync($source, $destination, $permissions, $copy_empty_dirs, $rules, $file_filter, $placeholder_ignored_content)` |
| `Snapshot::patch($baseline, $patches, $destination, $content_processor)` | `Snapshot::patch($baseline, $diffs, $destination, $rules, $content_processor)` |
| `SnapshotBuilder::patch($baseline, $patches, ...)` | `SnapshotBuilder::patch($baseline, $diffs, ...)` |
| `SnapshotBuilder::withContentProcessor()` fed every operation | `withContentProcessor()` feeds `patch()` only; new `withFileFilter()` feeds `scan()`, `compare()`, `diff()`, `sync()` |
| `SnapshotBuilder::withContentProcessor(callable $processor)` | `SnapshotBuilder::withContentProcessor(callable $content_processor)` |
| `Index::__construct(..., $beforeMatchContent)` | `Index::__construct(..., $fileFilter)` |
| `Index::getFiles($cb)` | `Index::getFiles($transformer)` |
| `Comparer::getAbsentLeftDiffs/getAbsentRightDiffs/getContentDiffs($cb)` | the same methods taking `$transformer` |
| `Comparer::addLeftFile/addRightFile(): void` | the same methods returning `static`, on `ComparerInterface` too |
| `IndexedFile::setBasepath/setContent/setIgnoreContent(): void` | the same methods returning `static`, on `IndexedFileInterface` too |
| `RuleSetInterface::getSkipPatterns()` | `RuleSetInterface::getSkip()` |
| `RuleSetInterface::getIgnoreContentPatterns()` | `RuleSetInterface::getIgnoreContent()` |
| `RuleSetInterface::toRules()` | Removed; use `Rules::fromRuleSet($set)` or `$set->applyTo()` |
| `RuleSetInterface::applyTo(?Rules $rules): Rules` | `applyTo(?RulesInterface $rules): RulesInterface` |
| `Rules::create/fromRuleSet/phpProject/nodeProject/fromFile(): self` | the same factories returning `static` |
| `?Rules` parameters and returns across `Snapshot`, `SnapshotBuilder`, `SnapshotTrait` and `Index` | `?RulesInterface` |
| `PatchException::$file_path/$line_number/$line_content` | `$filePath/$lineNumber/$lineContent`; the getters are unchanged |
| `RulesInterface::addSkip/addIgnoreContent/addGlobal/addInclude(string $pattern)` | the same methods taking `string ...$patterns` |
| `SyncerInterface::sync($dst, $permissions, $copy_empty_dirs)` | `sync($dst, $permissions, $copy_empty_dirs, $placeholder_ignored_content)` |

If a class of yours implements 1 of the following interfaces directly, add or change these methods. Classes that extend `Rules`, `AbstractRuleSet` or `Syncer` inherit them.

- `RulesInterface` - `global()`, `includeContent()`, `addIncludeContent()`, `getIncludeContent()` and the `add*()` methods with `string ...$patterns`
- `RuleSetInterface` - `getGlobal()`, `getInclude()` and `getIncludeContent()`
- `SyncerInterface` - `sync()` with the fourth parameter, `$placeholder_ignored_content`

Version 1.5.0 also added `SnapshotBuilder::addGlobal()`, `SnapshotBuilder::addIncludeContent()`, `SnapshotBuilder::withFileFilter()`, `SnapshotBuilder::getFileFilter()` and the `Rules::PATTERN_SEPARATOR` constant. Rule sets gained the `GLOBAL_PATTERNS`, `INCLUDE_PATTERNS` and `INCLUDE_CONTENT_PATTERNS` constants.

## 🤝 Contributing

To report a bug or request a feature, [open an issue](https://github.com/alexskrypnyk/snapshot/issues/new). Search the [existing issues](https://github.com/alexskrypnyk/snapshot/issues) first.

[`CONTRIBUTING.md`](CONTRIBUTING.md) lists the commands that install the dependencies and run the linters, tests and performance benchmarks. [`RELEASING.md`](RELEASING.md) lists the steps to release a version.

## 🔒 Security

Snapshot treats every directory it reads as trusted test input, such as your own fixtures. Run it only on directories you control.

When it compares, diffs, patches or syncs directories, Snapshot handles its input this way:

- It reads file content and runs none of it.
- `patch()` takes each patched file's path from the diff file's location in the diffs directory. The text inside a diff sets no path.
- A deletion marker such as `-README.md` removes that file or directory from the destination.
- It copies a symlink as a link, so a link in a fixture can point outside the destination. A later patch, copy or deletion under that link changes files outside the destination.
- A `.ignorecontent` file only selects which files to skip or compare.

To report a vulnerability privately, follow [`SECURITY.md`](SECURITY.md). It also lists the versions that get security fixes.

---
_This repository was created using the [Scaffold](https://getscaffold.dev/) project template_

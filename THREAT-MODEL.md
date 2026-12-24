# Threat model: Snapshot
<!-- threat-model-format: 1 -->

## System
Snapshot is a PHP library, installed with Composer as a development dependency (assumed). PHPUnit tests use it to compare, diff, patch and sync directories.
It also ships a command-line tool, `bin/update-snapshots`, that runs PHPUnit and commits the changed snapshots.
Developers and CI jobs run it on directories they control. It has no network listener and no accounts.
Tests, benchmarks and the GitHub workflows don't ship in the Composer package.

## Principals
- P1 Fixture author: a contributor whose fixture directories, diff files or rules files are used in a test run. Controls: file names, file content, symlinks and ignore patterns. Trusted for: test input, as stated in `README.md` under **Security**.
- P2 Developer: the person or CI job that calls the API or the command-line tool. Controls: directory paths, rules, callbacks and command-line arguments. Trusted for: running code.
- P3 Pull request author: anyone who opens a pull request on the repository. Controls: the code and dependencies that pull request jobs run. Trusted for: nothing.

## Assets
- A1 Developer and CI files: a write or deletion outside the destination directory damages files that don't belong to the test.
- A2 Test integrity: a silently wrong comparison or patch lets a defect pass.
- A3 Repository write access: the workflow tokens, `GH_PAT` and `CODECOV_TOKEN`.

## Wanted
- W1 Fixture content that runs as code or as a shell command (assumed). Where: S1, S2. Why: the library only reads content.
- W2 A diff file that writes or deletes outside the destination without a symlink in the fixtures (assumed). Where: S1. Why: paths come from file locations only.
- W3 A command-line argument or dataset name that runs a shell command other than the intended one (assumed). Where: S2. Why: dataset names come from test code.
- W4 A pull request job that exposes a secret or a write token to dependency code (assumed). Where: S3. Why: pull requests are untrusted.

## Not wanted

## Validation
- V1 A finding names the fixture file, argument or workflow event that triggers it, and the code path to the operation.
- V2 Run `composer test` to check a finding about the library or the command-line tool.

## Surfaces
### S1 Directory operations
- paths: `src/**`
- reached by: P1, P2
- input: file names, file content, symlinks, diff files and `.ignorecontent` rules
- invariants:
  - I1 The path of a patched file comes from the location of the diff file. The text of a diff sets no path. This includes a diff that creates a file. Enforced: `src/Snapshot.php` `patch`.
  - I2 A hunk is applied only when its source lines match the source file, apart from line endings. Enforced: `src/Patch/Patcher.php` `applyHunk`.
  - I3 A content processor doesn't write through a symlink. Enforced: `src/Snapshot.php` `patch`.
  - I9 `diff()` and `patch()` replace a symlink at a path they write, and don't write to its target. A symlinked parent directory is still followed. Enforced: `src/Snapshot.php` `diff` and `patch`, `src/Patch/Patcher.php` `updateDestinations`.
  - I4 A `!` rule can't include the root `.ignorecontent` file or the root `.git/` directory. Enforced: `src/Index/Index.php` `scan`.
- sinks: file writes, file deletion, symlink creation

### S2 Snapshot update tool
- paths: `bin/update-snapshots`
- reached by: P2
- input: command-line arguments, dataset names from PHPUnit's test list
- invariants:
  - I5 Paths and commit messages are escaped before they reach a shell. Enforced: `bin/update-snapshots` `commit_changes`.
  - I6 PHPUnit arguments are escaped, or passed as an array without a shell. Enforced: `bin/update-snapshots` `build_phpunit_command`.
- sinks: `proc_open()`, `exec()`, `passthru()`, `shell_exec()`, `git commit`

### S3 GitHub workflows
- paths: `.github/workflows/**`
- reached by: P2, P3
- input: pull request code, dependencies, artifacts
- invariants:
  - I7 A job that installs Composer dependencies has no write permission and no secret. Enforced: `tests/phpunit/Unit/ProjectConfigTest.php` `testDependencyJobsAreUnprivileged`.
  - I8 A baseline artifact with anything other than plain phpbench XML is rejected before the push. Enforced: `.github/workflows/benchmark-php.yml` `Check baseline files`.
- sinks: repository pushes, pull request comments, releases

## Global invariants
- G1 The library runs no content that it reads from a directory. Enforced: `src/Index/IndexedFile.php` `readContent`.

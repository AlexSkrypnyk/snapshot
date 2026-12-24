# Contributing

Thank you for considering a contribution to this project. Follow this guide to install the dependencies and run the same linters and tests that CI runs on your pull request. Run the section for each stack your change touches, from the repository root. To release a version, follow [`RELEASING.md`](RELEASING.md).

## PHP

Install the dependencies, then run the linters and the tests:

```bash
composer install
composer lint
composer test
```

To fix the PHP_CodeSniffer and Rector issues that the linters report, run `composer lint-fix`. To write a coverage report to `.logs/`, enable the PCOV or Xdebug extension and run `composer test-coverage`. Xdebug also needs `XDEBUG_MODE=coverage`.

To run a single test file or a single test method:

```bash
vendor/bin/phpunit tests/phpunit/Unit/SnapshotTest.php
vendor/bin/phpunit --filter testMethodName
```

## Performance benchmarks

PHPBench measures the core operations against a stored baseline. CI fails when a benchmark runs more than 5% slower than the baseline. The following commands run the benchmarks and update the baseline:

```bash
# Run benchmarks against the stored baseline.
composer benchmark

# Create or update the stored baseline.
composer benchmark-baseline

# Verify a benchmark runs, without the full suite.
vendor/bin/phpbench run benchmarks/SnapshotBench.php --iterations=1 --revs=1
```

Timings depend on the machine. To measure the baseline on the machines that CI uses, a maintainer can run the `Benchmark PHP` workflow on your branch with **Refresh baseline (only works on PR branches)** selected. The workflow commits the new baseline to that branch.

## Submit a change

Follow these rules for every pull request:

- Open the pull request against `main`.
- Add tests with every feature and every bug fix. A test for a bug fix fails without the fix.
- Follow the Drupal and DrevOps coding standards. Run `composer lint` and `composer test` before you push.
- Make every check on the pull request pass.

The `main` branch ruleset blocks the merge until these checks pass:

- Every PHP version job of `Test PHP`, such as `PHP 8.4, Deps normal, ubuntu-latest`
- `Benchmarks, PHP 8.3`, from `Benchmark PHP`
- `codecov/patch` and `codecov/project`
- `Audit`, which rates the repository's security practices with OpenSSF Scorecard
- `Security`, from `Audit`, which scans the workflows with CodeQL and the PHP code with Semgrep
- The `CodeQL`, `Semgrep OSS` and `Scorecard` code scanning results

The ruleset also blocks the merge while CodeQL or Semgrep finds a high or critical security alert, or any error-level alert, in the pull request's changes. Scorecard alerts don't block the merge.

To report a security issue, follow [`SECURITY.md`](SECURITY.md) instead of opening a pull request.

## Maintain the project

Only the project's maintainers need the steps in this section.

### Update from the template

To pull the latest infrastructure from the Scaffold template into this project, ask Claude Code to "update scaffold". Claude Code follows the instructions in [`AGENTS.md`](AGENTS.md).

### Configure the GitHub repository

To apply the Scaffold repository settings, labels, security settings and rulesets to this project's GitHub repository, run the following commands in the project's root directory:

1. Download the installer of the latest template release:

   ```bash
   curl -fsSL --create-dirs https://getscaffold.dev/install.sh -o .artifacts/tmp/install.sh
   ```

2. Verify that the template's release workflow built the installer. If the command fails, stop and don't run the installer:

   ```bash
   gh attestation verify .artifacts/tmp/install.sh --repo AlexSkrypnyk/scaffold --signer-workflow AlexSkrypnyk/scaffold/.github/workflows/scaffold-release-installer.yml
   ```

3. Run the installer:

   ```bash
   bash .artifacts/tmp/install.sh github --no-github-labels-prune
   ```

The `--no-github-labels-prune` flag keeps the labels outside the Scaffold list, such as the `A1`-`A8` labels. Without the flag, the command deletes those labels from the repository and from every issue and pull request.

The commands need [GitHub CLI](https://cli.github.com) and a GitHub token in `SCAFFOLD_GITHUB_TOKEN`. Only the installer uses that token, so sign in with `gh auth login` or set `GH_TOKEN` for the verification in step 2. The [GitHub repository setup](https://getscaffold.dev/github) page lists the permissions the token needs.

After the repository is configured, follow [Harden your project](https://getscaffold.dev/harden) for the security steps that only the project's owner can take, such as earning the OpenSSF Best Practices badge.

<?php

declare(strict_types=1);

namespace AlexSkrypnyk\Snapshot\Tests\Unit;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\Snapshot\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * Checks the project's CI, dependency and documentation configuration.
 */
#[CoversNothing]
final class ProjectConfigTest extends UnitTestCase {

  /**
   * Test that a job running dependency code holds no write token or secret.
   */
  #[DataProvider('dataProviderDependencyJobsAreUnprivileged')]
  public function testDependencyJobsAreUnprivileged(string $workflow): void {
    $violations = [];

    foreach (self::jobs($workflow) as $id => $job) {
      $content = json_encode($job, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

      if (!preg_match('/composer (install|update)|vendor\/bin/', $content)) {
        continue;
      }

      if (($job['permissions'] ?? NULL) !== ['contents' => 'read']) {
        $violations[] = $id . ' has more than read access to the contents.';
      }

      if (str_contains($content, 'secrets.')) {
        $violations[] = $id . ' reads a secret.';
      }
    }

    $this->assertSame([], $violations);
  }

  public static function dataProviderDependencyJobsAreUnprivileged(): \Iterator {
    foreach (glob(dirname(__DIR__, 3) . '/.github/workflows/*.yml') ?: [] as $file) {
      yield basename($file) => [basename($file)];
    }
  }

  /**
   * Test that a reporting job downloads the artifact its source job uploads.
   */
  #[DataProvider('dataProviderReportArtifact')]
  public function testReportArtifact(string $workflow, string $source_job, string $report_job, array $replacements): void {
    $jobs = self::jobs($workflow);

    $uploaded = self::artifactName($jobs[$source_job], 'actions/upload-artifact@');
    $downloaded = self::artifactName($jobs[$report_job], 'actions/download-artifact@');

    $this->assertSame($source_job, $jobs[$report_job]['needs']);
    $this->assertSame($downloaded, strtr($uploaded, $replacements + ['${{github.job}}' => $source_job]));
  }

  public static function dataProviderReportArtifact(): \Iterator {
    yield 'coverage' => [
      'test-php.yml',
      'test-php',
      'report-coverage',
      [
        '${{ matrix.php-versions }}' => '8.4',
        '${{ matrix.deps }}' => 'normal',
        '${{ matrix.os }}' => 'ubuntu-latest',
      ],
    ];
    yield 'benchmark' => ['benchmark-php.yml', 'benchmark-php', 'benchmark-php-report', []];
    yield 'benchmark baseline' => ['benchmark-php.yml', 'benchmark-php-refresh', 'benchmark-php-refresh-push', []];
  }

  public function testBenchmarksIssueIsSelectedByOwner(): void {
    $script = self::stepScript('benchmark-php.yml', 'benchmark-php-report', 'Find performance benchmarks issue');

    $this->assertStringContainsString('--author "${GITHUB_REPOSITORY_OWNER}"', $script);
    $this->assertStringContainsString('--repo "${GITHUB_REPOSITORY}"', $script);
  }

  /**
   * Test the check of the downloaded benchmark baseline.
   */
  #[DataProvider('dataProviderBaselineCheck')]
  public function testBaselineCheck(string $file, string $content, bool $expected): void {
    if (PHP_OS_FAMILY === 'Windows') {
      $this->markTestSkipped('The workflow step runs on Linux.');
    }

    File::dump(self::$sut . '/.phpbench/storage/' . $file, $content);

    $script = self::stepScript('benchmark-php.yml', 'benchmark-php-refresh-push', 'Check baseline files');
    $process = new Process(['bash', '-e', '-c', $script], self::$sut);
    $process->run();

    $this->assertSame($expected, $process->isSuccessful(), $process->getOutput() . $process->getErrorOutput());
  }

  public static function dataProviderBaselineCheck(): \Iterator {
    yield 'plain values' => ['a/b.xml', '<phpbench><parameter name="a" value="1" type="integer"/></phpbench>', TRUE];
    yield 'serialized value' => ['a/b.xml', '<phpbench><parameter name="a" type="serialized">aTowOw==</parameter></phpbench>', FALSE];
    yield 'serialized value with an encoded type' => ['a/b.xml', '<phpbench><parameter name="a" type="&#115;erialized">aTowOw==</parameter></phpbench>', FALSE];
    yield 'invalid XML' => ['a/b.xml', '<phpbench>', FALSE];
    yield 'unexpected file' => ['a/b.txt', 'content', FALSE];
  }

  public function testStoredBaselinePassesCheck(): void {
    $files = glob(self::$root . '/.phpbench/storage/*/*/*/*.xml') ?: [];

    $this->assertNotEmpty($files);

    foreach ($files as $file) {
      $this->assertStringNotContainsString('type="serialized"', File::read($file));
    }
  }

  /**
   * Test that Release Drafter escapes the Markdown syntax in a title.
   */
  #[DataProvider('dataProviderReleaseTitleEscapes')]
  public function testReleaseTitleEscapes(string $character): void {
    $config = Yaml::parseFile(self::$root . '/.github/release-drafter.yml');

    $this->assertIsArray($config);
    $this->assertIsString($config['change-title-escapes']);
    $this->assertStringContainsString($character, $config['change-title-escapes']);
  }

  public static function dataProviderReleaseTitleEscapes(): \Iterator {
    foreach (['\\', '<', '*', '_', '&', '[', '@', '`', ':', '.'] as $character) {
      yield $character => [$character];
    }
  }

  /**
   * Test that Renovate updates GitHub Actions in a group without automerge.
   */
  public function testActionsUpdatesAreNotAutomerged(): void {
    $renovate = json_decode(File::read(self::$root . '/renovate.json'), TRUE, flags: JSON_THROW_ON_ERROR);

    $this->assertIsArray($renovate);
    $this->assertIsArray($renovate['packageRules']);

    // Renovate applies the rules in order, so the last rule takes precedence.
    $rule = end($renovate['packageRules']);

    $this->assertIsArray($rule);
    $this->assertSame(['github-actions'], $rule['matchManagers']);
    $this->assertSame('github-actions', $rule['groupSlug']);
    $this->assertFalse($rule['automerge']);
  }

  /**
   * Test that the documented setup verifies the installer before running it.
   */
  #[DataProvider('dataProviderInstallerIsVerified')]
  public function testInstallerIsVerified(string $file): void {
    $content = File::read(self::$root . '/' . $file);

    $this->assertDoesNotMatchRegularExpression('/curl[^\n]*\|\s*(ba)?sh/', $content);

    $verify = strpos($content, 'gh attestation verify .artifacts/tmp/install.sh --repo AlexSkrypnyk/scaffold --signer-workflow AlexSkrypnyk/scaffold/.github/workflows/scaffold-release-installer.yml');
    $run = strpos($content, 'bash .artifacts/tmp/install.sh github --no-github-labels-prune');

    $this->assertIsInt($verify);
    $this->assertIsInt($run);
    $this->assertLessThan($run, $verify);
  }

  public static function dataProviderInstallerIsVerified(): \Iterator {
    yield 'AGENTS.md' => ['AGENTS.md'];
    yield 'CONTRIBUTING.md' => ['CONTRIBUTING.md'];
  }

  /**
   * Reads the jobs of a workflow.
   *
   * @param string $workflow
   *   The workflow's file name.
   *
   * @return array<string, array<mixed>>
   *   The jobs, keyed by their ID.
   */
  protected static function jobs(string $workflow): array {
    $config = Yaml::parseFile(dirname(__DIR__, 3) . '/.github/workflows/' . $workflow);

    if (!is_array($config) || !is_array($config['jobs'] ?? NULL)) {
      throw new \RuntimeException(sprintf('The workflow %s has no jobs.', $workflow));
    }

    $jobs = [];

    foreach ($config['jobs'] as $id => $job) {
      if (is_array($job)) {
        $jobs[(string) $id] = $job;
      }
    }

    return $jobs;
  }

  /**
   * Reads the artifact name in the first step that uses an action.
   *
   * @param array<mixed> $job
   *   The job to search.
   * @param string $action
   *   The start of the step's 'uses' value.
   *
   * @return string
   *   The artifact name.
   */
  protected static function artifactName(array $job, string $action): string {
    foreach ((array) $job['steps'] as $step) {
      if (is_array($step) && is_string($step['uses'] ?? NULL) && str_starts_with($step['uses'], $action) && is_array($step['with'] ?? NULL) && is_string($step['with']['name'] ?? NULL)) {
        return $step['with']['name'];
      }
    }

    throw new \RuntimeException(sprintf('No step uses %s.', $action));
  }

  /**
   * Reads the script of a named step.
   *
   * @param string $workflow
   *   The workflow's file name.
   * @param string $job
   *   The job ID.
   * @param string $name
   *   The step's name.
   *
   * @return string
   *   The script.
   */
  protected static function stepScript(string $workflow, string $job, string $name): string {
    foreach ((array) self::jobs($workflow)[$job]['steps'] as $step) {
      if (is_array($step) && ($step['name'] ?? NULL) === $name && is_string($step['run'] ?? NULL)) {
        return $step['run'];
      }
    }

    throw new \RuntimeException(sprintf('No step is named "%s".', $name));
  }

}

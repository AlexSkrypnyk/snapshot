<?php

declare(strict_types=1);

namespace AlexSkrypnyk\Snapshot\Testing;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\Snapshot\Exception\PatchException;
use AlexSkrypnyk\Snapshot\Rules\RulesInterface;
use AlexSkrypnyk\Snapshot\Snapshot;
use PHPUnit\Framework\TestStatus\Error;
use PHPUnit\Framework\TestStatus\Failure;

/**
 * PHPUnit trait for directory snapshot testing.
 *
 * Provides assertions for comparing directories and automatic snapshot updates
 * when tests fail due to directory comparison mismatches.
 *
 * @mixin \PHPUnit\Framework\TestCase
 */
trait SnapshotTrait {

  /**
   * Environment variable to trigger snapshot updates.
   */
  protected static string $snapshotUpdateEnvVar = 'UPDATE_SNAPSHOTS';

  /**
   * Error messages that trigger snapshot updates.
   *
   * @var array<int, string>
   */
  protected static array $snapshotUpdateTriggers = [
    'Differences between directories',
    'Failed to apply patch',
  ];

  /**
   * Assert that two directories have identical structure and content.
   *
   * @param string $expected
   *   Expected directory path.
   * @param string $actual
   *   Actual directory path.
   * @param \AlexSkrypnyk\Snapshot\Rules\RulesInterface|null $rules
   *   Optional comparison rules.
   * @param callable|null $file_filter
   *   Optional callback receiving each candidate file as an IndexedFile;
   *   returning FALSE excludes the file from both indexes.
   * @param bool $show_diff
   *   Whether to include diff output in failure messages.
   * @param string|null $message
   *   Optional custom failure message.
   */
  public function assertDirectoriesIdentical(string $expected, string $actual, ?RulesInterface $rules = NULL, ?callable $file_filter = NULL, bool $show_diff = TRUE, ?string $message = NULL): void {
    $text = Snapshot::compare($expected, $actual, $rules, $file_filter)->render(['show_diff' => $show_diff]);
    if (!empty($text)) {
      $this->fail($message ? $message . PHP_EOL . $text : $text);
    }
    $this->addToAssertionCount(1);
  }

  /**
   * Assert that a directory is equal to the patched baseline (baseline + diff).
   *
   * This method applies patch files to a baseline directory and then compares
   * the resulting directory with an actual directory to verify they match.
   *
   * @param string $baseline
   *   Baseline directory path.
   * @param string $diffs
   *   Directory containing diff files produced by Snapshot::diff().
   * @param string $actual
   *   Actual directory path to compare.
   * @param string|null $expected
   *   Optional path where to create the expected directory. If NULL, a
   *   directory unique to this invocation is created under the system temp
   *   directory.
   * @param string|null $message
   *   Optional custom failure message.
   */
  public function assertSnapshotMatchesBaseline(string $baseline, string $diffs, string $actual, ?string $expected = NULL, ?string $message = NULL): void {
    if (!is_dir($baseline)) {
      $this->fail($message ?: sprintf('The baseline directory does not exist: %s', $baseline));
    }

    // Use a unique temp directory per invocation to avoid collisions when
    // multiple PHPUnit processes run snapshot tests in parallel.
    $expected = $expected ?: sys_get_temp_dir() . DIRECTORY_SEPARATOR . '.snapshot-expected-' . getmypid() . '-' . hrtime(TRUE);
    File::rmdir($expected);

    try {
      Snapshot::patch($baseline, $diffs, $expected);
    }
    catch (PatchException $patch_exception) {
      $this->fail($message ?: sprintf('Failed to apply patch: %s', $patch_exception->getMessage()));
    }

    // The patch skips the rules file, so restore the baseline's copy for the
    // comparison below.
    $this->snapshotCopyIgnoreContent($baseline, $expected);

    $this->assertDirectoriesIdentical($expected, $actual, message: $message);
  }

  /**
   * Update snapshots if test failed due to directory comparison.
   *
   * Call in tearDown() before parent::tearDown().
   *
   * @param string $snapshots
   *   Current test's snapshot directory.
   * @param string $actual
   *   Actual output directory (SUT).
   * @param string|null $tmp
   *   Optional temp directory.
   *
   * @codeCoverageIgnore
   */
  protected function snapshotUpdateOnFailure(string $snapshots, string $actual, ?string $tmp = NULL): void {
    if (!$this->snapshotShouldUpdate($snapshots)) {
      return;
    }

    $tmp ??= sys_get_temp_dir();
    $baseline = Snapshot::getBaselinePath($snapshots);

    $this->snapshotUpdateBefore($actual);

    if (Snapshot::isBaseline($snapshots)) {
      $this->snapshotUpdateBaseline($baseline, $actual, $tmp);
    }
    else {
      $this->snapshotUpdateDiffs($baseline, $snapshots, $actual, $tmp);
    }
  }

  /**
   * Check if snapshot update should run.
   *
   * @param string $snapshots
   *   Path to the snapshots directory.
   *
   * @return bool
   *   TRUE if snapshot update should run.
   *
   * @codeCoverageIgnore
   */
  protected function snapshotShouldUpdate(string $snapshots): bool {
    if (!getenv(static::$snapshotUpdateEnvVar)) {
      return FALSE;
    }

    $status = $this->status();
    if (!($status instanceof Failure) && !($status instanceof Error)) {
      return FALSE;
    }

    foreach (static::$snapshotUpdateTriggers as $snapshot_update_trigger) {
      if (str_contains($status->message(), $snapshot_update_trigger)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Update baseline snapshot.
   *
   * @param string $baseline
   *   Path to the baseline directory.
   * @param string $actual
   *   Path to the actual output directory.
   * @param string $tmp
   *   Path to the temp directory.
   *
   * @codeCoverageIgnore
   */
  protected function snapshotUpdateBaseline(string $baseline, string $actual, string $tmp): void {
    fwrite(STDERR, PHP_EOL . '[SNAPSHOT] Updating baseline' . PHP_EOL);

    $this->snapshotCopyIgnoreContent($baseline, $actual);
    $rules_dir = File::tmpdir($tmp, '.snapshot-rules-');
    $this->snapshotCopyIgnoreContent($baseline, $rules_dir);

    try {
      File::rmdir($baseline);
      Snapshot::sync($actual, $baseline, placeholder_ignored_content: TRUE);
    }
    finally {
      $this->snapshotCopyIgnoreContent($rules_dir, $baseline);
      File::rmdir($rules_dir);
    }

    fwrite(STDERR, '[SNAPSHOT] Baseline updated' . PHP_EOL);
  }

  /**
   * Update scenario snapshot (diff from baseline).
   *
   * @param string $baseline
   *   Path to the baseline directory.
   * @param string $snapshots
   *   Path to the snapshots directory.
   * @param string $actual
   *   Path to the actual output directory.
   * @param string $tmp
   *   Path to the temp directory.
   *
   * @codeCoverageIgnore
   */
  protected function snapshotUpdateDiffs(string $baseline, string $snapshots, string $actual, string $tmp): void {
    fwrite(STDERR, PHP_EOL . '[SNAPSHOT] Updating diffs' . PHP_EOL);

    $rules_dir = File::tmpdir($tmp, '.snapshot-rules-');
    $this->snapshotCopyIgnoreContent($snapshots, $rules_dir);

    try {
      File::rmdir($snapshots);
      Snapshot::diff($baseline, $actual, $snapshots);
    }
    finally {
      $this->snapshotCopyIgnoreContent($rules_dir, $snapshots);
      File::rmdir($rules_dir);
    }

    fwrite(STDERR, '[SNAPSHOT] Diffs updated' . PHP_EOL);
  }

  /**
   * Copies the ignore rules file between directories when the source has one.
   *
   * @param string $source
   *   Directory to copy the file from.
   * @param string $destination
   *   Directory to copy the file to.
   */
  protected function snapshotCopyIgnoreContent(string $source, string $destination): void {
    File::copyIfExists($this->snapshotIgnoreContentPath($source), $this->snapshotIgnoreContentPath($destination));
  }

  /**
   * Builds the path to the ignore rules file within a directory.
   *
   * @param string $directory
   *   The directory holding the file.
   *
   * @return string
   *   Path to the ignore rules file.
   */
  protected function snapshotIgnoreContentPath(string $directory): string {
    return $directory . DIRECTORY_SEPARATOR . Snapshot::IGNORECONTENT;
  }

  /**
   * Hook: Called before snapshot update.
   *
   * By default, applies version normalization patterns to replace volatile
   * content (version numbers, hashes, etc.) with placeholders.
   *
   * A class method of the same name replaces this implementation rather than
   * wrapping it, so an override that needs the default must alias the trait
   * method and call the alias:
   *
   * @code
   * use SnapshotTrait {
   *   snapshotUpdateBefore as snapshotUpdateBeforeDefault;
   * }
   *
   * protected function snapshotUpdateBefore(string $actual): void {
   *   $this->snapshotUpdateBeforeDefault($actual);
   * }
   * @endcode
   *
   * @param string $actual
   *   Path to the actual output directory.
   *
   * @codeCoverageIgnore
   */
  protected function snapshotUpdateBefore(string $actual): void {
    File::getReplacer()->addVersionReplacements()->replaceInDir($actual);
  }

}

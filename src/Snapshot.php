<?php

declare(strict_types=1);

namespace AlexSkrypnyk\Snapshot;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\Snapshot\Compare\Comparer;
use AlexSkrypnyk\Snapshot\Compare\Diff;
use AlexSkrypnyk\Snapshot\Index\Index;
use AlexSkrypnyk\Snapshot\Index\IndexedFileInterface;
use AlexSkrypnyk\Snapshot\Patch\Patcher;
use AlexSkrypnyk\Snapshot\Rules\RulesInterface;
use AlexSkrypnyk\Snapshot\Sync\Syncer;

/**
 * Static facade for directory snapshot operations.
 *
 * Provides quick access to snapshot functionality for one-off operations.
 * For configured operations with rules, a file filter or a content processor,
 * use SnapshotBuilder instead.
 *
 * @code
 * // Quick one-off operations
 * Snapshot::compare($baseline, $actual);
 * Snapshot::scan($directory);
 * Snapshot::sync($src, $dest);
 *
 * // For configured operations, use SnapshotBuilder
 * SnapshotBuilder::create()
 *     ->withRules(Rules::phpProject())
 *     ->compare($dir1, $dir2);
 * @endcode
 *
 * @see \AlexSkrypnyk\Snapshot\SnapshotBuilder
 */
class Snapshot {

  /**
   * Default directory name for baseline snapshots.
   */
  public const BASELINE_DIR = '_baseline';

  /**
   * Filename for ignore content rules.
   */
  public const IGNORECONTENT = '.ignorecontent';

  /**
   * Prefix marking a deleted file inside a diff directory.
   *
   * A diff directory records the deletion of a baseline file with an empty
   * marker file that carries this prefix before the deleted file's name.
   */
  public const DELETION_MARKER = '-';

  /**
   * Scan a directory and create an index.
   *
   * @param string $directory
   *   Directory to scan.
   * @param \AlexSkrypnyk\Snapshot\Rules\RulesInterface|null $rules
   *   Optional comparison rules.
   * @param callable|null $file_filter
   *   Optional callback receiving each candidate file as an IndexedFile;
   *   returning FALSE excludes the file from the index.
   *
   * @return \AlexSkrypnyk\Snapshot\Index\Index
   *   The directory index.
   */
  public static function scan(string $directory, ?RulesInterface $rules = NULL, ?callable $file_filter = NULL): Index {
    return new Index($directory, $rules, $file_filter);
  }

  /**
   * Compare two directories and return comparison result.
   *
   * @param string $baseline
   *   Baseline directory path (expected).
   * @param string $actual
   *   Actual directory path.
   * @param \AlexSkrypnyk\Snapshot\Rules\RulesInterface|null $rules
   *   Optional comparison rules.
   * @param callable|null $file_filter
   *   Optional callback receiving each candidate file as an IndexedFile;
   *   returning FALSE excludes the file from both indexes.
   *
   * @return \AlexSkrypnyk\Snapshot\Compare\Comparer
   *   Comparison result object.
   */
  public static function compare(string $baseline, string $actual, ?RulesInterface $rules = NULL, ?callable $file_filter = NULL): Comparer {
    $baseline_index = new Index($baseline, $rules, $file_filter);

    File::mkdir($actual);
    $actual_index = new Index($actual, $rules ?: $baseline_index->getRules(), $file_filter);

    return (new Comparer($baseline_index, $actual_index))->compare();
  }

  /**
   * Create diff files between baseline and actual directories.
   *
   * @param string $baseline
   *   Baseline directory path.
   * @param string $actual
   *   Actual directory path.
   * @param string $output
   *   Directory to write diff files to.
   * @param \AlexSkrypnyk\Snapshot\Rules\RulesInterface|null $rules
   *   Optional comparison rules.
   * @param callable|null $file_filter
   *   Optional callback receiving each candidate file as an IndexedFile;
   *   returning FALSE excludes the file from both indexes.
   */
  public static function diff(string $baseline, string $actual, string $output, ?RulesInterface $rules = NULL, ?callable $file_filter = NULL): void {
    File::mkdir($output);

    $comparer = self::compare($baseline, $actual, $rules, $file_filter);

    $absent_left = $comparer->getAbsentLeftDiffs();
    $absent_right = $comparer->getAbsentRightDiffs();
    $content_diffs = $comparer->getContentDiffs();

    if (empty($absent_left) && empty($absent_right) && empty($content_diffs)) {
      return;
    }

    // Files in actual but not in baseline - copy to output. The './' prefix
    // makes File::copy() always read the list as paths.
    $added_paths = array_map(static fn(int|string $path): string => './' . $path, array_keys($absent_left));
    File::copy(File::realpath($actual), $output, filter: $added_paths, symlink_mode: File::SYMLINK_MODE_RELATIVE);

    // Files in baseline but not in actual - create deletion marker.
    foreach (array_keys($absent_right) as $file) {
      $destination = $output . DIRECTORY_SEPARATOR . dirname((string) $file);
      File::mkdir($destination);
      File::dump($destination . DIRECTORY_SEPARATOR . self::DELETION_MARKER . basename((string) $file), '');
    }

    foreach ($content_diffs as $file => $diff) {
      if ($diff instanceof Diff) {
        $rendered = $diff->render();
        if ($rendered !== NULL) {
          File::dump($output . DIRECTORY_SEPARATOR . $file, $rendered);
        }
      }
    }
  }

  /**
   * Apply patches to baseline and write to destination.
   *
   * @param string $baseline
   *   Baseline directory path.
   * @param string $diffs
   *   Directory containing diff files produced by self::diff().
   * @param string $destination
   *   Destination directory for patched output.
   * @param \AlexSkrypnyk\Snapshot\Rules\RulesInterface|null $rules
   *   Optional rules applied to the baseline sync and the diffs scan.
   * @param callable|null $content_processor
   *   Optional callback to process content after patching.
   */
  public static function patch(string $baseline, string $diffs, string $destination, ?RulesInterface $rules = NULL, ?callable $content_processor = NULL): void {
    File::mkdir($destination);

    self::sync($baseline, $destination, 0755, FALSE, $rules);

    $patcher = new Patcher($baseline, $destination);

    // A new link in the diffs can point at a file that exists only in the
    // baseline, so it is dangling until the baseline is synced.
    $diffs_index = new Index($diffs, $rules, NULL, TRUE);
    $new_paths = [];
    foreach ($diffs_index->getFiles() as $file) {
      // getFiles() allows a transform callback to return non-file values;
      // skip anything that is not a file since none is passed here.
      if (!$file instanceof IndexedFileInterface) {
        // @codeCoverageIgnoreStart
        continue;
        // @codeCoverageIgnoreEnd
      }

      $basename = $file->getBasename();
      $relative_path = $file->getPathnameFromBasepath();

      if (str_starts_with($basename, self::DELETION_MARKER)) {
        $target = $destination . DIRECTORY_SEPARATOR . $file->getPathFromBasepath() . DIRECTORY_SEPARATOR . substr($basename, strlen(self::DELETION_MARKER));
        File::remove($target);
      }
      elseif (!Patcher::isPatchFile($file->getPathname())) {
        // New file - copy to destination. The './' prefix makes File::copy()
        // always read the list as paths.
        $new_paths[] = './' . $relative_path;
      }
      else {
        $patcher->addPatchFile($file);
      }
    }
    File::copy(File::realpath($diffs), $destination, filter: $new_paths, symlink_mode: File::SYMLINK_MODE_RELATIVE);

    $patcher->patch();

    if ($content_processor !== NULL) {
      // Writing through a symlink would process its target a second time, or
      // a file outside the destination.
      $files = File::scandir($destination, follow_symlinks: FALSE);
      foreach ($files as $file_path) {
        if (is_file($file_path) && !is_link($file_path)) {
          $content = file_get_contents($file_path);
          if ($content !== FALSE) {
            $processed = $content_processor($content);
            if ($processed !== $content) {
              file_put_contents($file_path, $processed);
            }
          }
        }
      }
    }
  }

  /**
   * Sync source directory to destination.
   *
   * @param string $source
   *   Source directory path.
   * @param string $destination
   *   Destination directory path.
   * @param int $permissions
   *   Directory permissions.
   * @param bool $copy_empty_dirs
   *   Whether to copy empty directories.
   * @param \AlexSkrypnyk\Snapshot\Rules\RulesInterface|null $rules
   *   Optional comparison rules.
   * @param callable|null $file_filter
   *   Optional callback receiving each candidate file as an IndexedFile;
   *   returning FALSE excludes the file from the sync.
   * @param bool $placeholder_ignored_content
   *   Whether to write a fixed placeholder in place of the content of files
   *   matched by an ignore-content rule. Keeps volatile files stable in a
   *   committed baseline. When FALSE, every file is copied verbatim.
   */
  public static function sync(string $source, string $destination, int $permissions = 0755, bool $copy_empty_dirs = FALSE, ?RulesInterface $rules = NULL, ?callable $file_filter = NULL, bool $placeholder_ignored_content = FALSE): void {
    $index = self::scan($source, $rules, $file_filter);
    (new Syncer($index))->sync($destination, $permissions, $copy_empty_dirs, $placeholder_ignored_content);
  }

  /**
   * Get the baseline directory path from a snapshot path.
   *
   * @param string $snapshot_path
   *   Path to a snapshot directory.
   *
   * @return string
   *   Path to the baseline directory.
   */
  public static function getBaselinePath(string $snapshot_path): string {
    return File::dir($snapshot_path . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . self::BASELINE_DIR);
  }

  /**
   * Check if a path is a baseline directory.
   *
   * @param string $path
   *   Path to check.
   *
   * @return bool
   *   TRUE if path is a baseline directory.
   */
  public static function isBaseline(string $path): bool {
    return basename($path) === self::BASELINE_DIR;
  }

}

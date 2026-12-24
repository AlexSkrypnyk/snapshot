<?php

declare(strict_types=1);

namespace AlexSkrypnyk\Snapshot;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\Snapshot\Compare\Comparer;
use AlexSkrypnyk\Snapshot\Compare\Diff;
use AlexSkrypnyk\Snapshot\Exception\SnapshotException;
use AlexSkrypnyk\Snapshot\Index\Index;
use AlexSkrypnyk\Snapshot\Index\IndexedFile;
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
   * marker file that carries this prefix before the deleted file's name. A
   * file with this prefix that starts with a hunk header is a diff.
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
   * A new file is copied as is, unless self::patch() would read the copy as a
   * diff or as a deletion marker. Such a file is written as a diff that adds
   * every line. A file that is a symlink on either side is stored the same way,
   * because a text diff cannot describe a symlink.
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
   *
   * @throws \AlexSkrypnyk\Snapshot\Exception\SnapshotException
   *   If a deletion marker and a changed or new file need the same path.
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

    $markers = [];
    foreach (array_keys($absent_right) as $file) {
      $marker = self::deletionMarkerPath((string) $file);

      if (isset($absent_left[$marker]) || isset($content_diffs[$marker])) {
        throw new SnapshotException(sprintf('Cannot store the deletion of "%s", because its deletion marker has the same path as the file "%s".', $file, $marker));
      }

      $markers[] = $marker;
    }

    // An output directory can hold an earlier diff. File::copy() keeps an
    // existing file when it copies a symlink, and both File::copy() and
    // File::dump() write through an existing symlink.
    foreach ([...$markers, ...array_keys($absent_left), ...array_keys($content_diffs)] as $file) {
      $output_path = $output . DIRECTORY_SEPARATOR . $file;
      if (is_link($output_path) || is_file($output_path)) {
        File::remove($output_path);
      }
    }

    // Files in actual but not in baseline, and files that are a symlink on
    // either side.
    $whole_files = array_keys($absent_left);
    foreach ($content_diffs as $file => $diff) {
      if ($diff instanceof Diff && ($diff->getLeft()->isLink() || $diff->getRight()->isLink())) {
        $whole_files[] = $file;
        unset($content_diffs[$file]);
      }
    }

    // Copy to output. The './' prefix makes File::copy() always read the list
    // as paths.
    $added_paths = [];
    foreach ($whole_files as $file) {
      $path = $actual . DIRECTORY_SEPARATOR . $file;

      if (is_link($path) || (!str_starts_with(basename((string) $file), self::DELETION_MARKER) && !Patcher::isPatchFile($path))) {
        $added_paths[] = './' . $file;
        continue;
      }

      // Read the file again, because an ignore-content rule replaces the
      // content in the index.
      $rendered = (string) (new Diff())->setRight(new IndexedFile($path, $actual))->render();
      File::dump($output . DIRECTORY_SEPARATOR . $file, $rendered === '' ? Patcher::EMPTY_FILE_DIFF : $rendered);
    }
    File::copy(File::realpath($actual), $output, filter: $added_paths, symlink_mode: File::SYMLINK_MODE_RELATIVE);

    // Files in baseline but not in actual - create deletion marker.
    foreach ($markers as $marker) {
      File::dump($output . DIRECTORY_SEPARATOR . $marker, '');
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
   * Builds the path of the deletion marker for a file.
   *
   * @param string $path
   *   The path of the deleted file, relative to the baseline directory.
   *
   * @return string
   *   The path of the marker, relative to the diff directory.
   */
  protected static function deletionMarkerPath(string $path): string {
    $directory = dirname($path);

    return ($directory === '.' ? '' : $directory . '/') . self::DELETION_MARKER . basename($path);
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

      $starts_with_hunk = Patcher::startsWithHunk($file->getPathname());
      $baseline_path = $baseline . DIRECTORY_SEPARATOR . $relative_path;
      $is_in_baseline = is_file($baseline_path) && !is_link($baseline_path);

      if (str_starts_with($basename, self::DELETION_MARKER) && !$file->isLink() && !$starts_with_hunk) {
        $target = $destination . DIRECTORY_SEPARATOR . $file->getPathFromBasepath() . DIRECTORY_SEPARATOR . substr($basename, strlen(self::DELETION_MARKER));
        File::remove($target);
        continue;
      }

      // File::copy() keeps an existing file when it copies a symlink, and
      // writes through an existing symlink when it copies a file.
      $destination_path = $destination . DIRECTORY_SEPARATOR . $relative_path;
      if (is_link($destination_path) || ($file->isLink() && is_file($destination_path))) {
        File::remove($destination_path);
      }

      if ($is_in_baseline && Patcher::isPatchFile($file->getPathname())) {
        $patcher->addPatchFile($file);
      }
      elseif ($starts_with_hunk) {
        // Read the file again, because an ignore-content rule replaces the
        // content in the index.
        $patcher->addDiff(File::read($file->getPathname()), $relative_path);
      }
      else {
        // New file - copy to destination. The './' prefix makes File::copy()
        // always read the list as paths.
        $new_paths[] = './' . $relative_path;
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

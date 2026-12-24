<?php

declare(strict_types=1);

namespace AlexSkrypnyk\Snapshot\Patch;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\Snapshot\Compare\Diff;
use AlexSkrypnyk\Snapshot\Exception\PatchException;
use AlexSkrypnyk\Snapshot\Index\IndexedFileInterface;

/**
 * Applies unified diffs to files.
 *
 * A limited implementation of the patch command. Does not handle file
 * removals or renames.
 */
class Patcher implements PatcherInterface {

  /**
   * Diff that creates an empty file.
   */
  public const EMPTY_FILE_DIFF = "@@ -0,0 +0,0 @@\n";

  /**
   * Regular expression matching a hunk header.
   */
  protected const HUNK_HEADER_REGEX = '/@@ -(\\d+)(,(\\d+))?\\s+\\+(\\d+)(,(\\d+))?\\s+@@($)/A';

  /**
   * Array of diff lines, keyed by the source file path.
   *
   * @var array<string, array<int, string>>
   */
  protected array $diffs = [];

  /**
   * Array of source files lines, keyed by the source file path.
   *
   * @var array<string, array<int, string>>
   */
  protected array $srcLines = [];

  /**
   * Array of destination files lines, keyed by the destination file path.
   *
   * @var array<string, array<int, string>>
   */
  protected array $dstLines = [];

  public function __construct(
    protected string $source,
    protected string $destination,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function isPatchFile(string $filepath): bool {
    if (!File::exists($filepath) || is_dir($filepath) || is_link($filepath)) {
      return FALSE;
    }
    return File::contains($filepath, '@@');
  }

  /**
   * Checks if a file starts with a hunk header.
   *
   * @param string $filepath
   *   The file path.
   *
   * @return bool
   *   TRUE if the first line of the file is a hunk header, FALSE otherwise.
   */
  public static function startsWithHunk(string $filepath): bool {
    if (!static::isPatchFile($filepath)) {
      return FALSE;
    }

    $line = explode("\n", File::read($filepath), 2)[0];

    return preg_match(static::HUNK_HEADER_REGEX, static::stripCarriageReturn($line)) === 1;
  }

  /**
   * {@inheritdoc}
   */
  public function addPatchFile(IndexedFileInterface $file): static {
    if (!static::isPatchFile($file->getPathname())) {
      throw new PatchException('Invalid patch file', $file->getPathname());
    }

    return $this->addDiff($file->getContent(), $file->getPathnameFromBasepath());
  }

  /**
   * {@inheritdoc}
   */
  public function addDiff(string|array $diff, string $pathname): static {
    $lines = is_array($diff) ? $diff : static::splitLines($diff);

    // A hunk header is always written with a line feed, so a carriage return
    // here means that the line endings of the whole diff were converted.
    if (str_ends_with($lines[0] ?? '', "\r")) {
      $lines = array_map(static::stripCarriageReturn(...), $lines);
    }

    $this->diffs[$pathname] = $lines;

    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function patch(): int {
    foreach ($this->diffs as $path => $diff) {
      $src = $this->source . DIRECTORY_SEPARATOR . $path;
      $dst = $this->destination . DIRECTORY_SEPARATOR . $path;

      while ($info = $this->findHunk($diff)) {
        $this->applyHunk($diff, $src, $dst, $info);
      }
    }

    return $this->updateDestinations();
  }

  /**
   * Find a hunk in a diff.
   *
   * @param array<int, string> $lines
   *   The diff lines.
   *
   * @return array{src_idx: int, src_size: int, dst_idx: int, dst_size: int}|null
   *   The hunk info or NULL if no hunk is found.
   *   The hunk info is an array with the following keys:
   *   - src_idx: (int) The source line index.
   *   - src_size: (int) The source line size.
   *   - dst_idx: (int) The destination line index.
   *   - dst_size: (int) The destination line size.
   *
   * @throws \AlexSkrypnyk\Snapshot\Exception\PatchException
   *   When unexpected EOF is encountered.
   */
  protected function findHunk(array &$lines): ?array {
    $line = current($lines);

    if (!preg_match(static::HUNK_HEADER_REGEX, (string) $line, $m)) {
      return NULL;
    }

    $src_idx = (int) $m[1];
    $src_size = $m[3] !== '' ? (int) $m[3] : 1;

    $dst_idx = (int) $m[4];
    $dst_size = $m[6] !== '' ? (int) $m[6] : 1;

    if (next($lines) === FALSE) {
      $current_key = key($lines);
      $src_file = count($this->diffs) > 0 ? array_key_first($this->diffs) : '';
      throw new PatchException('Unexpected EOF', $src_file, $current_key);
    }

    return [
      'src_idx' => $src_idx,
      'src_size' => $src_size,
      'dst_idx' => $dst_idx,
      'dst_size' => $dst_size,
    ];
  }

  /**
   * Applies a patch hunk to an array of lines.
   *
   * @param array<int, string> $lines
   *   Array of file lines to modify.
   * @param string $src
   *   Source file path.
   * @param string $dst
   *   Destination file path.
   * @param array{src_idx: int, src_size: int, dst_idx: int, dst_size: int} $info
   *   Hunk information containing src_idx, src_size, dst_idx, dst_size.
   */
  protected function applyHunk(array &$lines, string $src, string $dst, array $info): void {
    $src_idx = $info['src_idx'];
    $src_size = $info['src_size'];
    $dst_idx = $info['dst_idx'];
    $dst_size = $info['dst_size'];

    // A hunk that creates a file can start at line 0.
    $src_idx = max(0, $src_idx - 1);
    $dst_idx = max(0, $dst_idx - 1);

    // A hunk without source lines can create a file, so the source file is
    // optional. The created file can replace a symlink, whose target is not the
    // source of the hunk.
    $is_new = $src_size === 0 && (!File::exists($src) || is_link($src));
    $this->srcLines[$src] ??= static::splitLines($is_new ? '' : File::read($src));
    // The result is built from the source lines only. An existing destination
    // file is overwritten.
    $this->dstLines[$dst] ??= $this->srcLines[$src];

    $src_hunk = [];
    $dst_hunk = [];
    $context = [];
    $src_remaining = $src_size;
    $dst_remaining = $dst_size;
    $operation = '';
    $src_unterminated = FALSE;
    $dst_unterminated = FALSE;

    while (($line = current($lines)) !== FALSE) {
      // The marker follows the line it describes, so it can come after the
      // last line of the hunk.
      if ($line === Diff::NO_NEWLINE_MARKER) {
        $src_unterminated = $src_unterminated || $operation !== '+';
        $dst_unterminated = $dst_unterminated || $operation !== '-';
        next($lines);
        continue;
      }

      if ($src_remaining === 0 && $dst_remaining === 0) {
        break;
      }

      $operation = $line[0] ?? '';
      $content = substr((string) $line, 1);

      switch ($operation) {
        case '-':
          if ($src_remaining <= 0) {
            throw new PatchException('Unexpected removal line', $src, key($lines), (string) $line);
          }
          $src_hunk[] = $content;
          $src_remaining--;
          $src_unterminated = FALSE;
          break;

        case '+':
          if ($dst_remaining <= 0) {
            throw new PatchException('Unexpected addition line', $src, key($lines), (string) $line);
          }
          $dst_hunk[] = $content;
          $dst_remaining--;
          $dst_unterminated = FALSE;
          break;

        default:
          $context[count($dst_hunk)] = count($src_hunk);
          $src_hunk[] = $content;
          $dst_hunk[] = $content;
          $src_remaining--;
          $dst_remaining--;
          $src_unterminated = FALSE;
          $dst_unterminated = FALSE;
          break;
      }

      next($lines);
    }

    if ($src_remaining !== 0 || $dst_remaining !== 0) {
      throw new PatchException('Hunk mismatch', $src, key($lines));
    }

    $src_hunk_slice = array_slice($this->srcLines[$src], $src_idx, count($src_hunk));
    if ($src_hunk_slice !== $src_hunk) {
      if (array_map(static::stripCarriageReturn(...), $src_hunk_slice) !== array_map(static::stripCarriageReturn(...), $src_hunk)) {
        throw new PatchException('Source file verification failed', $src, key($lines));
      }

      // The source and the diff differ only in line endings, so one of them
      // was converted. The result keeps the line endings of the source.
      $dst_hunk = static::convertLineEndings($dst_hunk, $src_hunk_slice, $dst_unterminated);

      foreach ($context as $dst_line => $src_line) {
        $dst_hunk[$dst_line] = $src_hunk_slice[$src_line];
      }
    }

    array_splice($this->dstLines[$dst], $dst_idx, count($src_hunk), $dst_hunk);

    // Lines are joined with a line feed, so an empty last line stands for the
    // final newline. Without a marker, the final newline of the source is kept.
    $has_final_newline = end($this->srcLines[$src]) === '';
    if ($dst_unterminated && $has_final_newline) {
      array_pop($this->dstLines[$dst]);
    }
    elseif ($src_unterminated && !$dst_unterminated && !$has_final_newline) {
      $this->dstLines[$dst][] = '';
    }
  }

  /**
   * Converts lines to the line endings of other lines.
   *
   * @param array<int, string> $lines
   *   The lines to convert.
   * @param array<int, string> $reference
   *   The lines to take the line endings from.
   * @param bool $is_unterminated
   *   Whether the last line to convert has no line ending.
   *
   * @return array<int, string>
   *   The converted lines.
   */
  protected static function convertLineEndings(array $lines, array $reference, bool $is_unterminated): array {
    $ending = array_filter($reference, static fn(string $line): bool => str_ends_with($line, "\r")) === [] ? '' : "\r";
    $last = $is_unterminated ? array_pop($lines) : NULL;
    $lines = array_map(static fn(string $line): string => static::stripCarriageReturn($line) . $ending, $lines);

    if ($last !== NULL) {
      $lines[] = $last;
    }

    return $lines;
  }

  /**
   * Removes 1 carriage return from the end of a line.
   *
   * @param string $line
   *   The line.
   *
   * @return string
   *   The line without the carriage return.
   */
  protected static function stripCarriageReturn(string $line): string {
    return str_ends_with($line, "\r") ? substr($line, 0, -1) : $line;
  }

  /**
   * Writes all modified destination files to disk.
   *
   * @return int
   *   Number of files updated.
   */
  protected function updateDestinations(): int {
    foreach ($this->dstLines as $file => $content) {
      $buffer = implode("\n", $content);

      // File::dump() writes through an existing symlink.
      if (is_link($file)) {
        File::remove($file);
      }

      File::dump($file, $buffer);
    }

    return count($this->dstLines);
  }

  /**
   * Splits a string into lines.
   *
   * Lines end with a line feed only, so a carriage return stays in its line.
   *
   * @param string $content
   *   The content to split.
   *
   * @return array<int, string>
   *   Array of lines.
   */
  protected static function splitLines(string $content): array {
    return explode("\n", $content);
  }

}

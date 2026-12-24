<?php

declare(strict_types=1);

namespace AlexSkrypnyk\Snapshot\Compare;

use AlexSkrypnyk\Snapshot\Index\IndexedFileInterface;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\UnifiedDiffOutputBuilder;

/**
 * File difference implementation.
 *
 * Compares two files and provides access to diff information.
 */
class Diff implements DiffInterface {

  /**
   * Unified diff line that follows a line without a final newline.
   */
  public const NO_NEWLINE_MARKER = '\\ No newline at end of file';

  /**
   * The left (source) file.
   */
  protected IndexedFileInterface $left;

  /**
   * The right (destination) file.
   */
  protected IndexedFileInterface $right;

  /**
   * {@inheritdoc}
   */
  public function setLeft(IndexedFileInterface $file): static {
    $this->left = $file;

    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function setRight(IndexedFileInterface $file): static {
    $this->right = $file;

    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getLeft(): IndexedFileInterface {
    return $this->left;
  }

  /**
   * {@inheritdoc}
   */
  public function getRight(): IndexedFileInterface {
    return $this->right;
  }

  /**
   * {@inheritdoc}
   */
  public function existsLeft(): bool {
    return !empty($this->left);
  }

  /**
   * {@inheritdoc}
   */
  public function existsRight(): bool {
    return !empty($this->right);
  }

  /**
   * {@inheritdoc}
   *
   * Content is considered the same if:
   * - Both files exist, and
   * - Either the content is ignored for at least one file, or
   * - Both files are symlinks or neither is, and the content hashes match.
   */
  public function isSameContent(): bool {
    if (!$this->existsLeft() || !$this->existsRight()) {
      return FALSE;
    }

    $is_ignore_content = $this->left->isIgnoreContent() || $this->right->isIgnoreContent();
    if ($is_ignore_content) {
      return TRUE;
    }

    if ($this->hasDifferentTypes()) {
      return FALSE;
    }

    // Skip for symlinks as metadata may not work reliably.
    if (!$this->left->isLink() && !$this->right->isLink()) {
      try {
        $left_size = $this->left->getSize();
        $right_size = $this->right->getSize();

        // Different sizes mean different content.
        if ($left_size !== $right_size) {
          return FALSE;
        }

        // The same inode means the same file (hard link).
        $left_inode = $this->left->getInode();
        $right_inode = $this->right->getInode();
        if ($left_inode === $right_inode && $left_inode !== FALSE) {
          return TRUE;
        }
      }
      // @codeCoverageIgnoreStart
      catch (\RuntimeException) {
        // If metadata access fails, fall through to hash comparison.
      }
      // @codeCoverageIgnoreEnd
    }

    return $this->left->getHash() === $this->right->getHash();
  }

  /**
   * {@inheritdoc}
   */
  public function render(array $options = [], ?callable $renderer = NULL): ?string {
    return call_user_func($renderer ?? static::doRender(...), $this, $options);
  }

  /**
   * Default renderer for diff content.
   *
   * @param \AlexSkrypnyk\Snapshot\Compare\Diff $diff
   *   The diff to render.
   * @param array<string, mixed> $options
   *   Rendering options.
   *
   * @return string
   *   The rendered diff.
   */
  protected static function doRender(Diff $diff, array $options = []): string {
    if ($diff->isSameContent()) {
      return $diff->getLeft()->getContent();
    }

    // A one-sided diff (a file present on only one side) renders as a pure
    // addition or deletion; treat the missing side as empty content rather than
    // reading an uninitialized property.
    $left_content = $diff->existsLeft() ? $diff->getLeft()->getContent() : '';
    $right_content = $diff->existsRight() ? $diff->getRight()->getContent() : '';

    $left_lines = static::splitLines($left_content);
    $right_lines = static::splitLines($right_content);

    $builder = new UnifiedDiffOutputBuilder('', TRUE);

    // A symlink target and file text are not versions of the same content, and
    // equal lines would produce an empty diff.
    if ($diff->hasDifferentTypes()) {
      return $builder->getDiff([
        ...array_map(static fn(string $line): array => [$line, Differ::REMOVED], $left_lines),
        ...array_map(static fn(string $line): array => [$line, Differ::ADDED], $right_lines),
      ]);
    }

    $entries = (new Differ($builder))->diffToArray($left_lines, $right_lines);

    // The builder writes the line ending warning inside a hunk, which makes
    // the hunk invalid.
    $entries = array_filter($entries, static fn(array $entry): bool => $entry[1] !== Differ::DIFF_LINE_END_WARNING);

    return $builder->getDiff(array_values($entries));
  }

  /**
   * Checks if one file is a symlink and the other is not.
   *
   * @return bool
   *   TRUE if both files exist and exactly one of them is a symlink, FALSE
   *   otherwise.
   */
  public function hasDifferentTypes(): bool {
    return $this->existsLeft() && $this->existsRight() && $this->left->isLink() !== $this->right->isLink();
  }

  /**
   * Checks if the files use different line endings.
   *
   * @return bool
   *   TRUE if both files have line endings and the kinds of line endings
   *   differ, FALSE otherwise.
   */
  public function hasDifferentLineEndings(): bool {
    if (!$this->existsLeft() || !$this->existsRight()) {
      return FALSE;
    }

    $left = static::lineEndings($this->left->getContent());
    $right = static::lineEndings($this->right->getContent());

    return $left !== [] && $right !== [] && $left !== $right;
  }

  /**
   * Splits content into the lines of a unified diff.
   *
   * Lines end with a line feed only, so a carriage return stays in its line.
   *
   * @param string $content
   *   The content to split.
   *
   * @return list<string>
   *   Array of lines with their line endings. An unterminated last line
   *   includes the marker of a missing final newline.
   */
  protected static function splitLines(string $content): array {
    if ($content === '') {
      return [];
    }

    $lines = explode("\n", $content);
    $last = array_pop($lines);
    $lines = array_map(static fn(string $line): string => $line . "\n", $lines);

    if ($last !== '') {
      $lines[] = $last . "\n" . static::NO_NEWLINE_MARKER . "\n";
    }

    return $lines;
  }

  /**
   * Collects the kinds of line endings used in content.
   *
   * @param string $content
   *   The content to check.
   *
   * @return array<int, string>
   *   Sorted array of unique line endings.
   */
  protected static function lineEndings(string $content): array {
    preg_match_all('/\r?\n/', $content, $matches);
    $endings = array_unique($matches[0]);
    sort($endings);

    return $endings;
  }

}

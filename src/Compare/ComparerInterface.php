<?php

declare(strict_types=1);

namespace AlexSkrypnyk\Snapshot\Compare;

use AlexSkrypnyk\Snapshot\Index\IndexedFileInterface;

/**
 * Interface for directory comparer.
 */
interface ComparerInterface extends RenderableInterface {

  /**
   * Compares the left and right directories.
   *
   * @return $this
   *   Return self for chaining.
   */
  public function compare(): static;

  /**
   * Adds a file from the left (source) directory to the diff collection.
   *
   * @param \AlexSkrypnyk\Snapshot\Index\IndexedFileInterface $file
   *   The file to add.
   *
   * @return $this
   *   Return self for chaining.
   */
  public function addLeftFile(IndexedFileInterface $file): static;

  /**
   * Adds a file from the right (destination) directory to the diff collection.
   *
   * @param \AlexSkrypnyk\Snapshot\Index\IndexedFileInterface $file
   *   The file to add.
   *
   * @return $this
   *   Return self for chaining.
   */
  public function addRightFile(IndexedFileInterface $file): static;

  /**
   * Get an array of absent left diffs.
   *
   * @param callable|null $transformer
   *   Optional transformation callback.
   *
   * @return array<string, \AlexSkrypnyk\Snapshot\Compare\Diff|mixed>
   *   An array of diffs that are present in the right directory but not in
   *   the left.
   */
  public function getAbsentLeftDiffs(?callable $transformer = NULL): array;

  /**
   * Get an array of absent right diffs.
   *
   * @param callable|null $transformer
   *   Optional transformation callback.
   *
   * @return array<string, \AlexSkrypnyk\Snapshot\Compare\Diff|mixed>
   *   An array of diffs that are present in the left directory but not in
   *   the right.
   */
  public function getAbsentRightDiffs(?callable $transformer = NULL): array;

  /**
   * Get an array of content diffs.
   *
   * @param callable|null $transformer
   *   Optional transformation callback.
   *
   * @return array<string, \AlexSkrypnyk\Snapshot\Compare\Diff|mixed>
   *   An array of diffs that are present in both directories but have different
   *   content, or are a symlink in one directory and a regular file in the
   *   other.
   */
  public function getContentDiffs(?callable $transformer = NULL): array;

}

<?php

declare(strict_types=1);

namespace AlexSkrypnyk\Snapshot\Tests\Unit;

use AlexSkrypnyk\File\Exception\FileException;
use AlexSkrypnyk\File\File;
use AlexSkrypnyk\Snapshot\Compare\Comparer;
use AlexSkrypnyk\Snapshot\Compare\Diff;
use AlexSkrypnyk\Snapshot\Exception\SnapshotException;
use AlexSkrypnyk\Snapshot\Index\IndexedFile;
use AlexSkrypnyk\Snapshot\Patch\Patcher;
use AlexSkrypnyk\Snapshot\Rules\Rules;
use AlexSkrypnyk\Snapshot\Snapshot;
use AlexSkrypnyk\Snapshot\Sync\Syncer;
use AlexSkrypnyk\Snapshot\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

// @phpcs:disable Squiz.Arrays.ArrayDeclaration.KeySpecified
#[CoversClass(Comparer::class)]
#[CoversClass(Diff::class)]
#[CoversClass(Patcher::class)]
#[CoversClass(Snapshot::class)]
#[CoversClass(Syncer::class)]
final class SnapshotTest extends UnitTestCase {

  #[DataProvider('dataProviderCompare')]
  public function testCompare(array $expected_diffs = []): void {
    $dir1 = File::dir($this->locationsFixtureDir() . DIRECTORY_SEPARATOR . 'directory1');
    $dir2 = File::dir($this->locationsFixtureDir() . DIRECTORY_SEPARATOR . 'directory2');

    $comparer = Snapshot::compare($dir1, $dir2);

    $absent_dir1 = $comparer->getAbsentLeftDiffs();
    $absent_dir2 = $comparer->getAbsentRightDiffs();
    $content = $comparer->getContentDiffs(fn(Diff $diff): array => [
      'dir1' => $diff->getLeft()->getContent(),
      'dir2' => $diff->getRight()->getContent(),
    ]);

    $this->assertSame($expected_diffs['absent_dir1'] ?? [], array_keys($absent_dir1));
    $this->assertSame($expected_diffs['absent_dir2'] ?? [], array_keys($absent_dir2));
    $this->assertSame($expected_diffs['content'] ?? [], $content);
  }

  public static function dataProviderCompare(): \Iterator {
    yield 'files_equal' => [];
    yield 'files_not_equal' => [
      [
        'absent_dir1' => [
          'f4.txt',
        ],
        'absent_dir2' => [
          'f3.txt',
        ],
        'content' => [
          'f2.txt' => [
            'dir1' => "f2l1\n",
            'dir2' => "f2l1-changed\n",
          ],
        ],
      ],
    ];
    yield 'files_equal_ignorecontent' => [];
    yield 'files_not_equal_ignorecontent' => [
      [
        'absent_dir1' => [
          'f4.txt',
        ],
        'absent_dir2' => [
          'f3.txt',
        ],
        'content' => [
          'f2.txt' => [
            'dir1' => "f2l1\n",
            'dir2' => "f2l1-changed\n",
          ],
        ],
      ],
    ];
    yield 'files_equal_advanced' => [];
    yield 'files_not_equal_advanced' => [
      [
        'absent_dir1' => [
          'dir2_flat-present-dst/d2f1.txt',
          'dir2_flat-present-dst/d2f2.txt',
          'dir3_subdirs/dir31/f4-new-file-notignore-everywhere.txt',
          'dir3_subdirs/dir32-unignored/d32f2-ignore-ext-only-dst.log',
          'dir5_content_ignore/dir51/d51f2-new-file.txt',
          'f4-new-file-notignore-everywhere.txt',
        ],
        'absent_dir2' => [
          'd32f2_symlink_deep.txt',
          'dir1_flat/d1f1_symlink.txt',
          'dir1_flat/d1f3-only-src.txt',
          'dir3_subdirs/dir32-unignored/d32f1_symlink.txt',
          'dir3_subdirs/dir32-unignored/d32f2-only-src.log',
          'dir3_subdirs_symlink',
          'f2_symlink.txt',
        ],
        'content' => [
          'dir3_subdirs/dir32-unignored/d32f2.txt' => [
            'dir1' => "d32f2l1\n",
            'dir2' => "d32f2l1-changed\n",
          ],
        ],
      ],
    ];
  }

  /**
   * Test the rendered comparison of a fixture directory pair.
   *
   * @param array $expected
   *   Strings that must appear in the render. An empty array expects no
   *   render at all.
   * @param array $unexpected
   *   Strings that must not appear in the render, pinning the branch that
   *   renders nothing for an empty absent-file list.
   */
  #[DataProvider('dataProviderCompareRender')]
  public function testCompareRender(array $expected, array $unexpected = []): void {
    $dir1 = File::dir($this->locationsFixtureDir('compare') . DIRECTORY_SEPARATOR . 'directory1');
    $dir2 = File::dir($this->locationsFixtureDir('compare') . DIRECTORY_SEPARATOR . 'directory2');

    $content = Snapshot::compare($dir1, $dir2)->render();

    if ($expected === []) {
      $this->assertNull($content);
      return;
    }

    if ($content === NULL) {
      $this->fail('Expected content, but got NULL.');
    }

    foreach ($expected as $expected_line) {
      $this->assertStringContainsString($expected_line, $content);
    }

    foreach ($unexpected as $unexpected_line) {
      $this->assertStringNotContainsString($unexpected_line, $content);
    }
  }

  public static function dataProviderCompareRender(): \Iterator {
    yield 'files_equal' => [
      [],
    ];
    yield 'files_content_only' => [
      [
        'Differences between directories',
        'Files that differ in content:',
        'f2.txt' => <<<DIFF_WRAP
          --- DIFF START ---
          @@ -1 +1 @@
          -f2l1
          +f2l1-changed
          --- DIFF END ---
          DIFF_WRAP,
      ],
      [
        'Files absent in [left]:',
        'Files absent in [right]:',
      ],
    ];
    yield 'files_not_equal' => [
      [
        'Differences between directories',
        <<<ABSENT
          Files absent in [left]:
            f4.txt
          ABSENT,
        <<<ABSENT
          Files absent in [right]:
            f3.txt
          ABSENT,
        'Files that differ in content:',
        'f2.txt' => <<<DIFF_WRAP
          --- DIFF START ---
          @@ -1 +1 @@
          -f2l1
          +f2l1-changed
          --- DIFF END ---
          DIFF_WRAP,
      ],
    ];
    yield 'files_equal_ignorecontent' => [
      [],
    ];
    yield 'files_not_equal_ignorecontent' => [
      [
        'Differences between directories',
        <<<ABSENT
          Files absent in [left]:
            f4.txt
          ABSENT,
        <<<ABSENT
          Files absent in [right]:
            f3.txt
          ABSENT,
        'Files that differ in content:',
        'f2.txt' => <<<DIFF_WRAP
          --- DIFF START ---
          @@ -1 +1 @@
          -f2l1
          +f2l1-changed
          --- DIFF END ---
          DIFF_WRAP,
      ],
    ];
    yield 'files_equal_advanced' => [
      [],
    ];
    yield 'files_not_equal_advanced' => [
      [
        'Differences between directories',
        "Files absent in [left]:\n",
        <<<ABSENT
            dir2_flat-present-dst/d2f1.txt
            dir2_flat-present-dst/d2f2.txt
            dir3_subdirs/dir31/f4-new-file-notignore-everywhere.txt
            dir3_subdirs/dir32-unignored/d32f2-ignore-ext-only-dst.log
            dir5_content_ignore/dir51/d51f2-new-file.txt
            f4-new-file-notignore-everywhere.txt
          ABSENT,
        "Files absent in [right]:\n",
        <<<ABSENT
            d32f2_symlink_deep.txt
            dir1_flat/d1f1_symlink.txt
            dir1_flat/d1f3-only-src.txt
            dir3_subdirs/dir32-unignored/d32f1_symlink.txt
            dir3_subdirs/dir32-unignored/d32f2-only-src.log
            dir3_subdirs_symlink
            f2_symlink.txt
          ABSENT,
        'Files that differ in content:',
        'dir3_subdirs/dir32-unignored/d32f2.txt' => <<<DIFF_WRAP
          --- DIFF START ---
          @@ -1 +1 @@
          -d32f2l1
          +d32f2l1-changed
          --- DIFF END ---
          DIFF_WRAP,
      ],
    ];
  }

  #[DataProvider('dataProviderDiff')]
  public function testDiff(): void {
    $baseline = File::dir($this->locationsFixtureDir() . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'baseline');
    $dst = File::dir($this->locationsFixtureDir() . DIRECTORY_SEPARATOR . 'result');

    Snapshot::diff($baseline, $dst, self::$sut);

    $expected = File::dir($this->locationsFixtureDir() . DIRECTORY_SEPARATOR . 'diff');

    $this->assertDirectoriesIdentical($expected, self::$sut);
  }

  public static function dataProviderDiff(): \Iterator {
    yield 'files_equal' => [];
    yield 'files_not_equal' => [];
  }

  public function testSync(): void {
    $src = File::dir($this->locationsFixtureDir('compare') . DIRECTORY_SEPARATOR . 'files_equal' . DIRECTORY_SEPARATOR . 'directory2');
    $expected = File::dir($this->locationsFixtureDir('compare') . DIRECTORY_SEPARATOR . 'files_equal' . DIRECTORY_SEPARATOR . 'directory1');

    copy($expected . DIRECTORY_SEPARATOR . Snapshot::IGNORECONTENT, self::$sut . DIRECTORY_SEPARATOR . Snapshot::IGNORECONTENT);

    Snapshot::sync($src, self::$sut);

    $this->assertDirectoriesIdentical($expected, self::$sut);
  }

  public function testSyncFile(): void {
    $this->expectException(FileException::class);
    $src = File::dir($this->locationsFixtureDir('compare') . DIRECTORY_SEPARATOR . 'files_equal' . DIRECTORY_SEPARATOR . 'directory2');

    $dst = self::$sut . DIRECTORY_SEPARATOR . 'file.txt';
    touch($dst);

    Snapshot::sync($src, $dst);
  }

  #[DataProvider('dataProviderPatch')]
  public function testPatch(): void {
    $baseline = File::dir($this->locationsFixtureDir('diff') . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'baseline');
    $diff = File::dir($this->locationsFixtureDir('diff') . DIRECTORY_SEPARATOR . 'diff');

    Snapshot::patch($baseline, $diff, self::$sut);

    $expected = File::dir($this->locationsFixtureDir('diff') . DIRECTORY_SEPARATOR . 'result');

    $this->assertDirectoriesIdentical($expected, self::$sut);
  }

  public static function dataProviderPatch(): \Iterator {
    yield 'files_equal' => [];
    yield 'files_not_equal' => [];
  }

  public function testScan(): void {
    $src = File::dir($this->locationsFixtureDir('compare') . DIRECTORY_SEPARATOR . 'files_equal' . DIRECTORY_SEPARATOR . 'directory1');

    $index = Snapshot::scan($src);

    $this->assertGreaterThan(0, count($index->getFiles()));
  }

  #[DataProvider('dataProviderFileNamesAreOnlyPaths')]
  public function testFileNamesAreOnlyPaths(string $operation): void {
    $src = self::$sut . '/src';
    $empty = self::$sut . '/empty';
    $dst = self::$sut . '/dst';
    File::mkdir($empty);
    File::dump($src . '/DateTime', 'content1');
    File::dump($src . '/createFromFormat', 'content2');

    match ($operation) {
      'sync' => Snapshot::sync($src, $dst),
      'diff' => Snapshot::diff($empty, $src, $dst),
      default => Snapshot::patch($empty, $src, $dst),
    };

    $this->assertDirectoriesIdentical($src, $dst);
  }

  public static function dataProviderFileNamesAreOnlyPaths(): \Iterator {
    yield 'sync' => ['sync'];
    yield 'diff' => ['diff'];
    yield 'patch' => ['patch'];
  }

  public function testPatchWithContentProcessor(): void {
    $baseline = File::dir($this->locationsFixtureDir('diff') . DIRECTORY_SEPARATOR . 'baseline');
    $diff = File::dir($this->locationsFixtureDir('diff') . DIRECTORY_SEPARATOR . 'files_equal' . DIRECTORY_SEPARATOR . 'diff');

    $processor_called = FALSE;
    $processor = function (string $content) use (&$processor_called): string {
      $processor_called = TRUE;
      return $content;
    };

    Snapshot::patch($baseline, $diff, self::$sut, NULL, $processor);

    $this->assertTrue($processor_called, 'Content processor should be called');
  }

  public function testPatchWithContentProcessorThatModifies(): void {
    $baseline = File::dir($this->locationsFixtureDir('diff') . DIRECTORY_SEPARATOR . 'baseline');
    $diff = File::dir($this->locationsFixtureDir('diff') . DIRECTORY_SEPARATOR . 'files_equal' . DIRECTORY_SEPARATOR . 'diff');

    $processor = fn(string $content): string => str_replace('f1l1', 'REPLACED', $content);

    Snapshot::patch($baseline, $diff, self::$sut, NULL, $processor);

    $files = File::scandir(self::$sut);
    $modified = FALSE;
    foreach ($files as $file_path) {
      if (is_file($file_path) && str_contains((string) file_get_contents($file_path), 'REPLACED')) {
        $modified = TRUE;
        break;
      }
    }
    $this->assertTrue($modified, 'Content processor should have modified file content on disk');
  }

  #[DataProvider('dataProviderPatchWithContentProcessorSymlink')]
  public function testPatchWithContentProcessorSymlink(string $link, string $target): void {
    if (!function_exists('symlink')) {
      $this->markTestSkipped('Symlinks are not supported on this system.');
    }

    $baseline = self::$sut . '/baseline';
    $diffs = self::$sut . '/diffs';
    $dst = self::$sut . '/dst';
    File::dump($baseline . '/release/file.txt', 'content');
    File::dump(self::$sut . '/outside/file.txt', 'content');
    File::mkdir($diffs);
    $this->createRelativeSymlink($baseline . '/' . $link, $target);

    Snapshot::patch($baseline, $diffs, $dst, NULL, fn(string $content): string => $content . '+');

    $this->assertSame('content+', file_get_contents($dst . '/release/file.txt'), 'A file inside the tree is processed once.');
    $this->assertSame('content', file_get_contents(self::$sut . '/outside/file.txt'), 'A file outside the tree is not processed.');
    $this->assertTrue(is_link($dst . '/' . $link));
  }

  public static function dataProviderPatchWithContentProcessorSymlink(): \Iterator {
    yield 'file symlink inside the tree' => ['file_link.txt', 'release/file.txt'];
    yield 'directory symlink inside the tree' => ['current', 'release'];
    yield 'file symlink outside the tree' => ['file_link.txt', '../outside/file.txt'];
    yield 'directory symlink outside the tree' => ['external', '../outside'];
  }

  public function testGetBaselinePath(): void {
    $parent = self::$sut;
    $baseline_dir = $parent . DIRECTORY_SEPARATOR . Snapshot::BASELINE_DIR;
    $snapshot_dir = $parent . DIRECTORY_SEPARATOR . 'snapshot';
    mkdir($baseline_dir, 0777, TRUE);
    mkdir($snapshot_dir, 0777, TRUE);

    $result = Snapshot::getBaselinePath($snapshot_dir);

    $this->assertSame($baseline_dir, $result);
  }

  #[DataProvider('dataProviderIsBaseline')]
  public function testIsBaseline(string $path, bool $expected): void {
    $this->assertSame($expected, Snapshot::isBaseline($path));
  }

  public static function dataProviderIsBaseline(): \Iterator {
    yield 'baseline directory' => ['snapshots' . DIRECTORY_SEPARATOR . Snapshot::BASELINE_DIR, TRUE];
    yield 'baseline directory with trailing separator' => ['snapshots' . DIRECTORY_SEPARATOR . Snapshot::BASELINE_DIR . DIRECTORY_SEPARATOR, TRUE];
    yield 'bare baseline directory' => [Snapshot::BASELINE_DIR, TRUE];
    yield 'file inside baseline directory' => ['snapshots' . DIRECTORY_SEPARATOR . Snapshot::BASELINE_DIR . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'App.php', FALSE];
    yield 'sibling directory with baseline prefix' => ['snapshots' . DIRECTORY_SEPARATOR . Snapshot::BASELINE_DIR . '_backup', FALSE];
    yield 'file inside sibling directory with baseline prefix' => ['snapshots' . DIRECTORY_SEPARATOR . Snapshot::BASELINE_DIR . '_old' . DIRECTORY_SEPARATOR . 'x', FALSE];
    yield 'regular scenario directory' => ['snapshots' . DIRECTORY_SEPARATOR . 'scenario_one', FALSE];
  }

  public function testCompareWithRules(): void {
    $dir1 = File::dir($this->locationsFixtureDir('compare') . DIRECTORY_SEPARATOR . 'files_equal' . DIRECTORY_SEPARATOR . 'directory1');
    $dir2 = File::dir($this->locationsFixtureDir('compare') . DIRECTORY_SEPARATOR . 'files_equal' . DIRECTORY_SEPARATOR . 'directory2');

    $rules = Rules::create();
    $comparer = Snapshot::compare($dir1, $dir2, $rules);

    $this->assertInstanceOf(Comparer::class, $comparer);
  }

  public function testDiffWithRules(): void {
    $baseline = File::dir($this->locationsFixtureDir('diff') . DIRECTORY_SEPARATOR . 'files_equal' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'baseline');
    $dst = File::dir($this->locationsFixtureDir('diff') . DIRECTORY_SEPARATOR . 'files_equal' . DIRECTORY_SEPARATOR . 'result');

    $rules = Rules::create();
    Snapshot::diff($baseline, $dst, self::$sut, $rules);

    // Equal directories generate no diff.
    $files = glob(self::$sut . '/*');
    $this->assertEmpty($files);
  }

  public function testScanWithRulesAndFileFilter(): void {
    $src = File::dir($this->locationsFixtureDir('compare') . DIRECTORY_SEPARATOR . 'files_equal' . DIRECTORY_SEPARATOR . 'directory1');

    $rules = Rules::create();
    $file_filter = fn(IndexedFile $file): bool => TRUE;

    $index = Snapshot::scan($src, $rules, $file_filter);

    $this->assertGreaterThan(0, count($index->getFiles()));
  }

  public function testComparerCacheInvalidation(): void {
    $dir1 = self::$sut . DIRECTORY_SEPARATOR . 'dir1';
    $dir2 = self::$sut . DIRECTORY_SEPARATOR . 'dir2';
    mkdir($dir1, 0777, TRUE);
    mkdir($dir2, 0777, TRUE);

    file_put_contents($dir1 . DIRECTORY_SEPARATOR . 'f1.txt', 'content1');
    file_put_contents($dir2 . DIRECTORY_SEPARATOR . 'f1.txt', 'content1');

    $comparer = Snapshot::compare($dir1, $dir2);

    // The directories are identical, so the first call returns empty results.
    $this->assertEmpty($comparer->getAbsentLeftDiffs());
    $this->assertEmpty($comparer->getAbsentRightDiffs());
    $this->assertEmpty($comparer->getContentDiffs());

    // The second call returns the same cached results.
    $this->assertEmpty($comparer->getAbsentLeftDiffs());
    $this->assertEmpty($comparer->getContentDiffs());
  }

  public function testComparerCacheInvalidatedOnAddFile(): void {
    $dir1 = self::$sut . DIRECTORY_SEPARATOR . 'dir1';
    $dir2 = self::$sut . DIRECTORY_SEPARATOR . 'dir2';
    mkdir($dir1, 0777, TRUE);
    mkdir($dir2, 0777, TRUE);

    file_put_contents($dir1 . DIRECTORY_SEPARATOR . 'f1.txt', 'content1');
    file_put_contents($dir2 . DIRECTORY_SEPARATOR . 'f1.txt', 'content1');

    $comparer = Snapshot::compare($dir1, $dir2);

    // The first read populates the cache.
    $this->assertEmpty($comparer->getAbsentLeftDiffs());

    // Adding a file to the left side invalidates the cache.
    $new_file_path = $dir1 . DIRECTORY_SEPARATOR . 'f2.txt';
    file_put_contents($new_file_path, 'new content');
    $new_file = new IndexedFile($new_file_path, $dir1);
    $comparer->addLeftFile($new_file);

    $absent_right = $comparer->getAbsentRightDiffs();
    $this->assertArrayHasKey('f2.txt', $absent_right);
  }

  public function testComparerAddFileMutatorsReturnSelf(): void {
    $dir1 = self::$sut . DIRECTORY_SEPARATOR . 'dir1';
    $dir2 = self::$sut . DIRECTORY_SEPARATOR . 'dir2';
    mkdir($dir1, 0777, TRUE);
    mkdir($dir2, 0777, TRUE);

    file_put_contents($dir1 . DIRECTORY_SEPARATOR . 'f1.txt', 'content1');
    file_put_contents($dir2 . DIRECTORY_SEPARATOR . 'f1.txt', 'content1');

    $comparer = Snapshot::compare($dir1, $dir2);
    $left_file = new IndexedFile($dir1 . DIRECTORY_SEPARATOR . 'f1.txt', $dir1);
    $right_file = new IndexedFile($dir2 . DIRECTORY_SEPARATOR . 'f1.txt', $dir2);

    $this->assertSame($comparer, $comparer->addLeftFile($left_file));
    $this->assertSame($comparer, $comparer->addRightFile($right_file));
  }

  public function testSyncCopiesContentIgnoredFilesVerbatim(): void {
    $src = self::$sut . DIRECTORY_SEPARATOR . 'src';
    $dst = self::$sut . DIRECTORY_SEPARATOR . 'dst';
    mkdir($src, 0777, TRUE);

    file_put_contents($src . DIRECTORY_SEPARATOR . 'regular.txt', 'regular content');
    file_put_contents($src . DIRECTORY_SEPARATOR . 'ignored.txt', 'actual secret content');
    file_put_contents($src . DIRECTORY_SEPARATOR . Snapshot::IGNORECONTENT, "^ignored.txt\n");

    Snapshot::sync($src, $dst);

    $this->assertFileExists($dst . DIRECTORY_SEPARATOR . 'regular.txt');
    $this->assertSame('regular content', file_get_contents($dst . DIRECTORY_SEPARATOR . 'regular.txt'));
    $this->assertFileExists($dst . DIRECTORY_SEPARATOR . 'ignored.txt');
    $this->assertSame('actual secret content', file_get_contents($dst . DIRECTORY_SEPARATOR . 'ignored.txt'));
  }

  public function testSyncPlaceholdersContentIgnoredFilesOnRequest(): void {
    $src = self::$sut . DIRECTORY_SEPARATOR . 'src';
    $dst = self::$sut . DIRECTORY_SEPARATOR . 'dst';
    mkdir($src, 0777, TRUE);

    file_put_contents($src . DIRECTORY_SEPARATOR . 'regular.txt', 'regular content');
    file_put_contents($src . DIRECTORY_SEPARATOR . 'ignored.txt', 'actual secret content');
    file_put_contents($src . DIRECTORY_SEPARATOR . Snapshot::IGNORECONTENT, "^ignored.txt\n");

    Snapshot::sync($src, $dst, placeholder_ignored_content: TRUE);

    $this->assertSame('regular content', file_get_contents($dst . DIRECTORY_SEPARATOR . 'regular.txt'));
    $this->assertSame(IndexedFile::CONTENT_IGNORED_MARKER, file_get_contents($dst . DIRECTORY_SEPARATOR . 'ignored.txt'));
  }

  public function testSyncUsesFileCopy(): void {
    if (!function_exists('symlink')) {
      $this->markTestSkipped('Symlinks are not supported on this system.');
    }

    $src = self::$sut . DIRECTORY_SEPARATOR . 'src';
    $dst = self::$sut . DIRECTORY_SEPARATOR . 'dst';
    mkdir($src, 0777, TRUE);

    file_put_contents($src . DIRECTORY_SEPARATOR . 'regular.txt', 'regular content');
    mkdir($src . DIRECTORY_SEPARATOR . 'subdir', 0777, TRUE);
    file_put_contents($src . DIRECTORY_SEPARATOR . 'subdir' . DIRECTORY_SEPARATOR . 'nested.txt', 'nested content');
    symlink($src . DIRECTORY_SEPARATOR . 'regular.txt', $src . DIRECTORY_SEPARATOR . 'link.txt');

    Snapshot::sync($src, $dst);

    $this->assertFileExists($dst . DIRECTORY_SEPARATOR . 'regular.txt');
    $this->assertSame('regular content', file_get_contents($dst . DIRECTORY_SEPARATOR . 'regular.txt'));
    $this->assertFileExists($dst . DIRECTORY_SEPARATOR . 'subdir' . DIRECTORY_SEPARATOR . 'nested.txt');
    $this->assertSame('nested content', file_get_contents($dst . DIRECTORY_SEPARATOR . 'subdir' . DIRECTORY_SEPARATOR . 'nested.txt'));
    $this->assertTrue(is_link($dst . DIRECTORY_SEPARATOR . 'link.txt'));
  }

  #[DataProvider('dataProviderSyncRelativeSymlink')]
  public function testSyncRelativeSymlink(string $link, string $target, string $expected_path): void {
    if (!function_exists('symlink')) {
      $this->markTestSkipped('Symlinks are not supported on this system.');
    }

    $src = self::$sut . '/src';
    $dst = self::$sut . '/dst';
    File::dump($src . '/library/provision.sh', 'provision');
    File::dump($src . '/hooks/run.sh', 'run');
    File::dump($src . '/hooks/update/script.sh', 'script');
    File::mkdir(dirname($src . '/' . $link));
    $this->createRelativeSymlink($src . '/' . $link, $target);

    Snapshot::sync($src, $dst);

    $this->assertSame([], Snapshot::compare($src, $dst)->getContentDiffs());

    File::remove($src);

    $this->assertTrue(is_link($dst . '/' . $link), 'Copied symlink is a symlink.');
    $this->assertSame(realpath($dst . '/' . $expected_path), realpath($dst . '/' . $link), 'Copied symlink resolves inside the destination.');
  }

  public static function dataProviderSyncRelativeSymlink(): \Iterator {
    yield 'file symlink to a sibling directory' => ['hooks/1.provision.sh', '../library/provision.sh', 'library/provision.sh'];
    yield 'file symlink in the same directory' => ['hooks/alias.sh', 'run.sh', 'hooks/run.sh'];
    yield 'file symlink from a nested directory' => ['hooks/a/b/link.sh', '../../../library/provision.sh', 'library/provision.sh'];
    yield 'directory symlink to a sibling directory' => ['hooks/deploy', 'update', 'hooks/update'];
  }

  public function testSyncFromSymlinkedSourceDirectory(): void {
    if (!function_exists('symlink')) {
      $this->markTestSkipped('Symlinks are not supported on this system.');
    }

    $real = self::$sut . '/release';
    $src = self::$sut . '/current';
    $dst = self::$sut . '/dst';
    File::dump($real . '/dir/file.txt', 'content');
    $this->createRelativeSymlink($real . '/dir/link.txt', 'file.txt');
    $this->createRelativeSymlink($src, 'release');

    Snapshot::sync($src, $dst);

    $this->assertSame('content', file_get_contents($dst . '/dir/file.txt'));
    $this->assertTrue(is_link($dst . '/dir/link.txt'));
    $this->assertSame(realpath($dst . '/dir/file.txt'), realpath($dst . '/dir/link.txt'));
  }

  #[DataProvider('dataProviderSyncRestoresSymlinkMode')]
  public function testSyncRestoresSymlinkMode(string $mode): void {
    $src = self::$sut . DIRECTORY_SEPARATOR . 'src';
    $dst = self::$sut . DIRECTORY_SEPARATOR . 'dst';
    mkdir($src, 0777, TRUE);
    file_put_contents($src . DIRECTORY_SEPARATOR . 'file.txt', 'content');

    File::setSymlinkMode($mode);

    try {
      Snapshot::sync($src, $dst);

      $this->assertSame($mode, File::getSymlinkMode());
      $this->assertFileExists($dst . DIRECTORY_SEPARATOR . 'file.txt');
    }
    finally {
      File::resetSymlinkMode();
    }
  }

  public static function dataProviderSyncRestoresSymlinkMode(): \Iterator {
    yield 'native' => [File::SYMLINK_MODE_NATIVE];
    yield 'relative' => [File::SYMLINK_MODE_RELATIVE];
  }

  public function testPatchWithRules(): void {
    $baseline = self::$sut . DIRECTORY_SEPARATOR . 'baseline';
    $diffs = self::$sut . DIRECTORY_SEPARATOR . 'diffs';
    $destination = self::$sut . DIRECTORY_SEPARATOR . 'destination';
    mkdir($baseline, 0777, TRUE);
    mkdir($diffs, 0777, TRUE);

    file_put_contents($baseline . DIRECTORY_SEPARATOR . 'keep.txt', 'keep content');
    file_put_contents($baseline . DIRECTORY_SEPARATOR . 'skip.txt', 'secret baseline content');
    file_put_contents($diffs . DIRECTORY_SEPARATOR . 'newfile.txt', 'new content');
    file_put_contents($diffs . DIRECTORY_SEPARATOR . 'skip.txt', 'secret diff content');

    $rules = Rules::create()->skip('skip.txt');

    Snapshot::patch($baseline, $diffs, $destination, $rules);

    $this->assertFileExists($destination . DIRECTORY_SEPARATOR . 'keep.txt');
    $this->assertFileExists($destination . DIRECTORY_SEPARATOR . 'newfile.txt');
    $this->assertFileDoesNotExist($destination . DIRECTORY_SEPARATOR . 'skip.txt');
  }

  public function testSyncWithRulesAndProcessor(): void {
    $src = self::$sut . DIRECTORY_SEPARATOR . 'src';
    $dst = self::$sut . DIRECTORY_SEPARATOR . 'dst';
    mkdir($src, 0777, TRUE);

    file_put_contents($src . DIRECTORY_SEPARATOR . 'keep.txt', 'keep content');
    file_put_contents($src . DIRECTORY_SEPARATOR . 'skip.txt', 'secret content');
    file_put_contents($src . DIRECTORY_SEPARATOR . 'excluded.txt', 'exclude-me content');

    $rules = Rules::create()->skip('skip.txt');
    $processor = fn(IndexedFile $file): bool => !str_contains($file->getContent(), 'exclude-me');

    Snapshot::sync($src, $dst, 0755, FALSE, $rules, $processor);

    $this->assertFileExists($dst . DIRECTORY_SEPARATOR . 'keep.txt');
    $this->assertFileDoesNotExist($dst . DIRECTORY_SEPARATOR . 'skip.txt');
    $this->assertFileDoesNotExist($dst . DIRECTORY_SEPARATOR . 'excluded.txt');
  }

  #[DataProvider('dataProviderDiffPatchContent')]
  public function testDiffPatchContent(string $baseline_content, string $actual_content): void {
    $this->assertDiffPatchRoundTrip(['file.txt' => $baseline_content], ['file.txt' => $actual_content]);
  }

  public static function dataProviderDiffPatchContent(): \Iterator {
    $contents = [
      'empty' => '',
      'newline only' => "\n",
      'LF' => "a\nb\n",
      'LF, no final newline' => "a\nb",
      'LF, changed' => "a\nc\n",
      'LF, changed, no final newline' => "a\nc",
      'LF, shorter' => "a\n",
      'LF, shorter, no final newline' => 'a',
      'LF, blank last line' => "a\nb\n\n",
      'CRLF' => "a\r\nb\r\n",
      'CRLF, no final newline' => "a\r\nb",
      'CRLF, changed' => "a\r\nc\r\n",
      'mixed' => "a\r\nb\nc\r\n",
      'CR' => "a\rb\r",
      'long' => implode("\n", range(1, 40)) . "\n",
      'long, changed twice, no final newline' => implode("\n", array_replace(range(1, 40), [2 => 'x', 39 => 'y'])),
      'ignored content marker' => 'content_ignored',
      'ignored content marker, same length' => 'content_IGNORED',
      'marker text' => "\\ No newline at end of file\n",
      'hunk text' => "@@ -1 +1 @@\n-a\n+b\n",
    ];

    foreach ($contents as $baseline_name => $baseline_content) {
      foreach ($contents as $actual_name => $actual_content) {
        if ($baseline_name !== $actual_name) {
          yield $baseline_name . ' to ' . $actual_name => [$baseline_content, $actual_content];
        }
      }
    }
  }

  #[DataProvider('dataProviderDiffPatchFiles')]
  public function testDiffPatchFiles(array $baseline_files, array $actual_files): void {
    $this->assertDiffPatchRoundTrip($baseline_files, $actual_files);
  }

  public static function dataProviderDiffPatchFiles(): \Iterator {
    $same = ['a.txt' => "a\n"];

    foreach (['new.txt', '-new.txt', '--new.txt', 'dir/new.txt', 'dir/-new.txt', '-dir/new.txt'] as $path) {
      yield $path . ', empty' => [$same, $same + [$path => '']];
      yield $path . ', plain' => [$same, $same + [$path => 'n']];
      yield $path . ', final newline' => [$same, $same + [$path => "n\n"]];
      yield $path . ', with @@' => [$same, $same + [$path => 'x @@ y']];
      yield $path . ', diff' => [$same, $same + [$path => "@@ -1 +1 @@\n-a\n+b\n"]];
      yield $path . ', empty file diff' => [$same, $same + [$path => Patcher::EMPTY_FILE_DIFF]];
      yield $path . ', CRLF with @@' => [$same, $same + [$path => "x\r\n@@\r\n"]];
      yield $path . ', changed' => [$same + [$path => "a\n"], $same + [$path => "b\n"]];
      yield $path . ', deleted' => [$same + [$path => "a\n"], $same];
    }

    yield 'deleted next to an unchanged file with the prefix' => [['x' => 'a', '-x' => 'b'], ['-x' => 'b']];
  }

  #[DataProvider('dataProviderDiffMarkerCollision')]
  public function testDiffMarkerCollision(array $baseline_files, array $actual_files): void {
    $this->createFiles(self::$sut . '/baseline', $baseline_files);
    $this->createFiles(self::$sut . '/actual', $actual_files);

    try {
      Snapshot::diff(self::$sut . '/baseline', self::$sut . '/actual', self::$sut . '/diffs');
      $this->fail('Expected an exception.');
    }
    catch (SnapshotException $snapshot_exception) {
      $this->assertStringContainsString('Cannot store the deletion of "dir/x"', $snapshot_exception->getMessage());
      $this->assertStringContainsString('"dir/-x"', $snapshot_exception->getMessage());
    }

    $this->assertSame([], glob(self::$sut . '/diffs/*'), 'Nothing is written.');
  }

  public static function dataProviderDiffMarkerCollision(): \Iterator {
    yield 'new file' => [['dir/x' => 'a'], ['dir/-x' => 'a', 'new.txt' => 'n']];
    yield 'changed file' => [['dir/x' => 'a', 'dir/-x' => 'a'], ['dir/-x' => 'b', 'new.txt' => 'n']];
  }

  public function testDiffPatchNewSymlinkWithDeletionPrefix(): void {
    if (!function_exists('symlink')) {
      $this->markTestSkipped('Symlinks are not supported on this system.');
    }

    $this->createFiles(self::$sut . '/baseline', ['a.txt' => "a\n"]);
    $this->createFiles(self::$sut . '/actual', ['a.txt' => "a\n"]);
    $this->createRelativeSymlink(self::$sut . '/actual/-link.txt', 'a.txt');

    Snapshot::diff(self::$sut . '/baseline', self::$sut . '/actual', self::$sut . '/diffs');
    Snapshot::patch(self::$sut . '/baseline', self::$sut . '/diffs', self::$sut . '/patched');

    $this->assertTrue(is_link(self::$sut . '/patched/-link.txt'));
    $this->assertDirectoriesIdentical(self::$sut . '/actual', self::$sut . '/patched');
  }

  /**
   * Test changes to and from a symlink.
   *
   * A path in the lists of links maps to the target of the link.
   */
  #[DataProvider('dataProviderDiffPatchSymlinkChange')]
  public function testDiffPatchSymlinkChange(array $baseline_files, array $baseline_links, array $actual_files, array $actual_links): void {
    if (!function_exists('symlink')) {
      $this->markTestSkipped('Symlinks are not supported on this system.');
    }

    $same = ['t.txt' => "target\n", 'u.txt' => "other\n", 'dir/t.txt' => "nested\n"];

    foreach (['baseline' => [$baseline_files, $baseline_links], 'actual' => [$actual_files, $actual_links]] as $name => [$files, $links]) {
      $this->createFiles(self::$sut . '/' . $name, $same + $files);
      foreach ($links as $link => $target) {
        $this->createRelativeSymlink(self::$sut . '/' . $name . '/' . $link, $target);
      }
    }

    $this->assertNotNull(Snapshot::compare(self::$sut . '/baseline', self::$sut . '/actual')->render());

    Snapshot::diff(self::$sut . '/baseline', self::$sut . '/actual', self::$sut . '/diffs');
    Snapshot::patch(self::$sut . '/baseline', self::$sut . '/diffs', self::$sut . '/patched');

    foreach (array_keys($actual_links) as $link) {
      $this->assertTrue(is_link(self::$sut . '/patched/' . $link), sprintf('%s is a symlink.', $link));
    }
    foreach ($same + $actual_files as $path => $content) {
      $this->assertFalse(is_link(self::$sut . '/patched/' . $path), sprintf('%s is a regular file.', $path));
      $this->assertSame($content, file_get_contents(self::$sut . '/patched/' . $path));
      $this->assertSame($content, file_get_contents(self::$sut . '/actual/' . $path));
    }
    foreach ($same + $baseline_files as $path => $content) {
      $this->assertSame($content, file_get_contents(self::$sut . '/baseline/' . $path));
    }
    $this->assertDirectoriesIdentical(self::$sut . '/actual', self::$sut . '/patched');
    $this->assertSnapshotMatchesBaseline(self::$sut . '/baseline', self::$sut . '/diffs', self::$sut . '/actual', self::$sut . '/expected');
  }

  public static function dataProviderDiffPatchSymlinkChange(): \Iterator {
    $contents = [
      'same text' => 't.txt',
      'different text' => "a\nb\n",
      'empty' => '',
      'text of the target' => "target\n",
      '@@' => 'x @@ y',
      'diff' => "@@ -1 +1 @@\n-target\n+b\n",
    ];

    foreach (['l.txt', '-l.txt', 'dir/l.txt'] as $path) {
      foreach ($contents as $name => $content) {
        yield $path . ', file to link, ' . $name => [[$path => $content], [], [], [$path => 't.txt']];
        yield $path . ', link to file, ' . $name => [[], [$path => 't.txt'], [$path => $content], []];
      }

      yield $path . ', link to another target' => [[], [$path => 't.txt'], [], [$path => dirname($path) === '.' ? 'u.txt' : '../u.txt']];
    }

    yield 'link to a directory, to file' => [[], ['l' => 'dir'], ['l' => 'dir'], []];
    yield 'file to link to a directory' => [['l' => 'dir'], [], [], ['l' => 'dir']];
  }

  public function testDiffReplacesEarlierDiffOfSymlinkChange(): void {
    if (!function_exists('symlink')) {
      $this->markTestSkipped('Symlinks are not supported on this system.');
    }

    $this->createFiles(self::$sut . '/baseline', ['t.txt' => 't', 'to_link.txt' => 'a', 'changed.txt' => "a\n", 'deleted.txt' => 'a']);
    $this->createRelativeSymlink(self::$sut . '/baseline/to_file.txt', 't.txt');
    $this->createFiles(self::$sut . '/actual', ['t.txt' => 't', 'to_file.txt' => 'b', 'changed.txt' => "b\n"]);
    $this->createRelativeSymlink(self::$sut . '/actual/to_link.txt', 't.txt');
    $this->createFiles(self::$sut . '/diffs', ['to_link.txt' => 'old', 'outside.txt' => 'outside']);
    foreach (['to_file.txt', 'changed.txt', '-deleted.txt'] as $link) {
      $this->createRelativeSymlink(self::$sut . '/diffs/' . $link, 'outside.txt');
    }

    Snapshot::diff(self::$sut . '/baseline', self::$sut . '/actual', self::$sut . '/diffs');

    $this->assertTrue(is_link(self::$sut . '/diffs/to_link.txt'));
    foreach (['to_file.txt' => 'b', 'changed.txt' => "@@ -1 +1 @@\n-a\n+b\n", '-deleted.txt' => ''] as $path => $content) {
      $this->assertFalse(is_link(self::$sut . '/diffs/' . $path));
      $this->assertSame($content, file_get_contents(self::$sut . '/diffs/' . $path));
    }
    $this->assertSame('outside', file_get_contents(self::$sut . '/diffs/outside.txt'));
  }

  public function testDiffPatchDeletedNextToUnchangedSymlinkWithPrefix(): void {
    if (!function_exists('symlink')) {
      $this->markTestSkipped('Symlinks are not supported on this system.');
    }

    $this->createFiles(self::$sut . '/baseline', ['t.txt' => 't', 'x' => 'a']);
    $this->createFiles(self::$sut . '/actual', ['t.txt' => 't']);
    $this->createRelativeSymlink(self::$sut . '/baseline/-x', 't.txt');
    $this->createRelativeSymlink(self::$sut . '/actual/-x', 't.txt');

    Snapshot::diff(self::$sut . '/baseline', self::$sut . '/actual', self::$sut . '/diffs');
    Snapshot::patch(self::$sut . '/baseline', self::$sut . '/diffs', self::$sut . '/patched');

    $this->assertTrue(is_link(self::$sut . '/patched/-x'));
    $this->assertDirectoriesIdentical(self::$sut . '/actual', self::$sut . '/patched');
  }

  #[DataProvider('dataProviderCompareRenderDifferentTypes')]
  public function testCompareRenderDifferentTypes(string $link_directory, string $file_directory, string $expected): void {
    if (!function_exists('symlink')) {
      $this->markTestSkipped('Symlinks are not supported on this system.');
    }

    $this->createFiles(self::$sut . '/' . $link_directory, ['t.txt' => "a\n"]);
    $this->createFiles(self::$sut . '/' . $file_directory, ['t.txt' => "a\n", 'l.txt' => 't.txt']);
    $this->createRelativeSymlink(self::$sut . '/' . $link_directory . '/l.txt', 't.txt');

    $comparer = Snapshot::compare(self::$sut . '/baseline', self::$sut . '/actual');

    $this->assertSame(['l.txt'], array_keys($comparer->getContentDiffs()));
    $this->assertStringContainsString("  l.txt\n" . $expected . "--- DIFF START ---\n@@ -1 +1 @@\n-t.txt\n", (string) $comparer->render());
    $this->assertStringEndsWith("  l.txt\n" . $expected, (string) $comparer->render(['show_diff' => FALSE]));

    $rules = Rules::create()->ignoreContent('l.txt');
    $this->assertNull(Snapshot::compare(self::$sut . '/baseline', self::$sut . '/actual', $rules)->render());
  }

  public static function dataProviderCompareRenderDifferentTypes(): \Iterator {
    yield 'file to link' => ['actual', 'baseline', "  The file is a symlink in [right] and a regular file in [left].\n"];
    yield 'link to file' => ['baseline', 'actual', "  The file is a symlink in [left] and a regular file in [right].\n"];
  }

  public function testDiffPatchNewFileWithIgnoredContent(): void {
    $this->createFiles(self::$sut . '/baseline', ['a.txt' => "a\n"]);
    $this->createFiles(self::$sut . '/actual', ['a.txt' => "a\n", 'new.lock' => 'x @@ y']);
    $rules = Rules::create()->ignoreContent('new.lock');

    Snapshot::diff(self::$sut . '/baseline', self::$sut . '/actual', self::$sut . '/diffs', $rules);
    Snapshot::patch(self::$sut . '/baseline', self::$sut . '/diffs', self::$sut . '/patched', $rules);

    $this->assertSame('x @@ y', file_get_contents(self::$sut . '/patched/new.lock'));
  }

  /**
   * Test files in a diff directory that Snapshot::diff() does not write.
   */
  #[DataProvider('dataProviderPatchHandWrittenDiffs')]
  public function testPatchHandWrittenDiffs(array $diffs, array $expected): void {
    $this->createFiles(self::$sut . '/baseline', ['a.txt' => "a\n"]);
    $this->createFiles(self::$sut . '/diffs', $diffs);
    $this->createFiles(self::$sut . '/expected', $expected);
    File::mkdir(self::$sut . '/expected');

    Snapshot::patch(self::$sut . '/baseline', self::$sut . '/diffs', self::$sut . '/patched');

    $this->assertDirectoriesIdentical(self::$sut . '/expected', self::$sut . '/patched');
  }

  public static function dataProviderPatchHandWrittenDiffs(): \Iterator {
    yield 'new file with @@ and no hunk' => [['new.txt' => 'x @@ y'], ['a.txt' => "a\n", 'new.txt' => 'x @@ y']];
    yield 'deletion marker with content' => [['-a.txt' => "deleted\n"], []];
    yield 'deletion marker with @@' => [['-a.txt' => 'x @@ y'], []];
  }

  public function testCompareRenderDifferentLineEndings(): void {
    $this->createFiles(self::$sut . '/baseline', ['a.txt' => "a\nb\n", 'b.txt' => "a\n"]);
    $this->createFiles(self::$sut . '/actual', ['a.txt' => "a\r\nb\r\n", 'b.txt' => "b\n"]);

    $rendered = (string) Snapshot::compare(self::$sut . '/baseline', self::$sut . '/actual')->render();

    $this->assertStringContainsString("  a.txt\n  The files use different line endings.\n--- DIFF START ---\n@@ -1,2 +1,2 @@\n-a\n", $rendered);
    $this->assertStringContainsString("  b.txt\n--- DIFF START ---\n", $rendered);
  }

  /**
   * Asserts that patching a baseline with its diff recreates the actual files.
   *
   * @param array<string, string> $baseline_files
   *   Content of the baseline files, keyed by path.
   * @param array<string, string> $actual_files
   *   Content of the actual files, keyed by path.
   */
  protected function assertDiffPatchRoundTrip(array $baseline_files, array $actual_files): void {
    $this->createFiles(self::$sut . '/baseline', $baseline_files);
    $this->createFiles(self::$sut . '/actual', $actual_files);

    Snapshot::diff(self::$sut . '/baseline', self::$sut . '/actual', self::$sut . '/diffs');
    Snapshot::patch(self::$sut . '/baseline', self::$sut . '/diffs', self::$sut . '/patched');

    $patched_files = Snapshot::scan(self::$sut . '/patched')->getFiles(static fn(IndexedFile $file): string => $file->getContent());
    ksort($actual_files);

    $this->assertSame($actual_files, $patched_files);
  }

  /**
   * Creates files in a directory.
   *
   * @param string $directory
   *   The directory.
   * @param array<string, string> $files
   *   Content of the files, keyed by path.
   */
  protected function createFiles(string $directory, array $files): void {
    foreach ($files as $path => $content) {
      File::dump($directory . '/' . $path, $content);
    }
  }

}

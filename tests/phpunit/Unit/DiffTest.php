<?php

declare(strict_types=1);

namespace AlexSkrypnyk\Snapshot\Tests\Unit;

use AlexSkrypnyk\Snapshot\Compare\Diff;
use AlexSkrypnyk\Snapshot\Index\IndexedFile;
use AlexSkrypnyk\Snapshot\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(Diff::class)]
final class DiffTest extends UnitTestCase {

  public function testSetGetLeft(): void {
    $diff = new Diff();
    $file_path = self::$sut . DIRECTORY_SEPARATOR . 'test.txt';
    file_put_contents($file_path, 'test content');

    $indexed_file = new IndexedFile($file_path, self::$sut);

    $result = $diff->setLeft($indexed_file);

    $this->assertInstanceOf(Diff::class, $result);
    $this->assertSame($indexed_file, $diff->getLeft());
  }

  public function testSetGetRight(): void {
    $diff = new Diff();
    $file_path = self::$sut . DIRECTORY_SEPARATOR . 'test.txt';
    file_put_contents($file_path, 'test content');

    $indexed_file = new IndexedFile($file_path, self::$sut);

    $result = $diff->setRight($indexed_file);

    $this->assertInstanceOf(Diff::class, $result);
    $this->assertSame($indexed_file, $diff->getRight());
  }

  public function testExistsLeft(): void {
    $diff = new Diff();

    $this->assertFalse($diff->existsLeft());

    $file_path = self::$sut . DIRECTORY_SEPARATOR . 'test.txt';
    file_put_contents($file_path, 'test content');
    $indexed_file = new IndexedFile($file_path, self::$sut);

    $diff->setLeft($indexed_file);
    $this->assertTrue($diff->existsLeft());
  }

  public function testExistsRight(): void {
    $diff = new Diff();

    $this->assertFalse($diff->existsRight());

    $file_path = self::$sut . DIRECTORY_SEPARATOR . 'test.txt';
    file_put_contents($file_path, 'test content');
    $indexed_file = new IndexedFile($file_path, self::$sut);

    $diff->setRight($indexed_file);
    $this->assertTrue($diff->existsRight());
  }

  public function testIsSameContentWhenMissingFiles(): void {
    $diff = new Diff();

    $this->assertFalse($diff->isSameContent());

    $file_path = self::$sut . DIRECTORY_SEPARATOR . 'test.txt';
    file_put_contents($file_path, 'test content');
    $indexed_file = new IndexedFile($file_path, self::$sut);

    $diff->setLeft($indexed_file);
    $this->assertFalse($diff->isSameContent());

    $diff = new Diff();
    $diff->setRight($indexed_file);
    $this->assertFalse($diff->isSameContent());
  }

  public function testIsSameContentWithSameContent(): void {
    $diff = new Diff();

    $file_path1 = self::$sut . DIRECTORY_SEPARATOR . 'test1.txt';
    $file_path2 = self::$sut . DIRECTORY_SEPARATOR . 'test2.txt';

    file_put_contents($file_path1, 'test content');
    file_put_contents($file_path2, 'test content');

    $indexed_file1 = new IndexedFile($file_path1, self::$sut);
    $indexed_file2 = new IndexedFile($file_path2, self::$sut);

    $diff->setLeft($indexed_file1);
    $diff->setRight($indexed_file2);

    $this->assertTrue($diff->isSameContent());
  }

  public function testIsSameContentWithDifferentContent(): void {
    $diff = new Diff();

    $file_path1 = self::$sut . DIRECTORY_SEPARATOR . 'test1.txt';
    $file_path2 = self::$sut . DIRECTORY_SEPARATOR . 'test2.txt';

    file_put_contents($file_path1, 'test content 1');
    file_put_contents($file_path2, 'test content 2');

    $indexed_file1 = new IndexedFile($file_path1, self::$sut);
    $indexed_file2 = new IndexedFile($file_path2, self::$sut);

    $diff->setLeft($indexed_file1);
    $diff->setRight($indexed_file2);

    $this->assertFalse($diff->isSameContent());
  }

  public function testIsSameContentWithIgnoreContent(): void {
    $diff = new Diff();

    $file_path1 = self::$sut . DIRECTORY_SEPARATOR . 'test1.txt';
    $file_path2 = self::$sut . DIRECTORY_SEPARATOR . 'test2.txt';

    file_put_contents($file_path1, 'test content 1');
    file_put_contents($file_path2, 'test content 2');

    $indexed_file1 = new IndexedFile($file_path1, self::$sut);
    $indexed_file2 = new IndexedFile($file_path2, self::$sut);

    $indexed_file1->setIgnoreContent(TRUE);

    $diff->setLeft($indexed_file1);
    $diff->setRight($indexed_file2);

    $this->assertTrue($diff->isSameContent());

    $diff = new Diff();
    $indexed_file1 = new IndexedFile($file_path1, self::$sut);
    $indexed_file2 = new IndexedFile($file_path2, self::$sut);
    $indexed_file2->setIgnoreContent(TRUE);

    $diff->setLeft($indexed_file1);
    $diff->setRight($indexed_file2);

    $this->assertTrue($diff->isSameContent());
  }

  public function testRender(): void {
    $diff = new Diff();

    $file_path1 = self::$sut . DIRECTORY_SEPARATOR . 'test1.txt';
    $file_path2 = self::$sut . DIRECTORY_SEPARATOR . 'test2.txt';

    file_put_contents($file_path1, 'test content');
    file_put_contents($file_path2, 'test content');

    $indexed_file1 = new IndexedFile($file_path1, self::$sut);
    $indexed_file2 = new IndexedFile($file_path2, self::$sut);

    $diff->setLeft($indexed_file1);
    $diff->setRight($indexed_file2);

    $rendered = $diff->render();
    $this->assertSame('test content', $rendered);

    $custom_renderer = fn(Diff $diff, array $options = []): string => 'Custom rendered content';

    $rendered = $diff->render([], $custom_renderer);
    $this->assertSame('Custom rendered content', $rendered);
  }

  public function testDoRender(): void {
    $diff = new Diff();

    $file_path1 = self::$sut . DIRECTORY_SEPARATOR . 'test1.txt';
    $file_path2 = self::$sut . DIRECTORY_SEPARATOR . 'test2.txt';

    file_put_contents($file_path1, 'test content');
    file_put_contents($file_path2, 'test content');

    $indexed_file1 = new IndexedFile($file_path1, self::$sut);
    $indexed_file2 = new IndexedFile($file_path2, self::$sut);

    $diff->setLeft($indexed_file1);
    $diff->setRight($indexed_file2);

    $result = self::callProtectedMethod(Diff::class, 'doRender', [$diff]);
    $this->assertSame('test content', $result);

    file_put_contents($file_path1, "line1\n");
    file_put_contents($file_path2, "line2\n");

    $indexed_file1 = new IndexedFile($file_path1, self::$sut);
    $indexed_file2 = new IndexedFile($file_path2, self::$sut);

    $diff->setLeft($indexed_file1);
    $diff->setRight($indexed_file2);

    $result = self::callProtectedMethod(Diff::class, 'doRender', [$diff]);
    $this->assertIsString($result);
    $this->assertStringContainsString('@@ -1 +1 @@', $result);
    $this->assertStringContainsString('-line1', $result);
    $this->assertStringContainsString('+line2', $result);
  }

  public function testDoRenderWithAbsentSide(): void {
    $file_path = self::$sut . DIRECTORY_SEPARATOR . 'one-side.txt';
    file_put_contents($file_path, "one side line\n");
    $indexed_file = new IndexedFile($file_path, self::$sut);

    // Absent left (an added file) renders as a pure addition instead of
    // throwing on the uninitialized side.
    $added = new Diff();
    $added->setRight($indexed_file);
    $rendered_added = self::callProtectedMethod(Diff::class, 'doRender', [$added]);
    $this->assertIsString($rendered_added);
    $this->assertStringContainsString('+one side line', $rendered_added);

    // Absent right (a removed file) renders as a pure deletion.
    $removed = new Diff();
    $removed->setLeft($indexed_file);
    $rendered_removed = self::callProtectedMethod(Diff::class, 'doRender', [$removed]);
    $this->assertIsString($rendered_removed);
    $this->assertStringContainsString('-one side line', $rendered_removed);
  }

  public function testIsSameContentWithDifferentSizes(): void {
    $diff = new Diff();

    $file_path1 = self::$sut . DIRECTORY_SEPARATOR . 'test1.txt';
    $file_path2 = self::$sut . DIRECTORY_SEPARATOR . 'test2.txt';

    file_put_contents($file_path1, 'short');
    file_put_contents($file_path2, 'much longer content');

    $indexed_file1 = new IndexedFile($file_path1, self::$sut);
    $indexed_file2 = new IndexedFile($file_path2, self::$sut);

    $diff->setLeft($indexed_file1);
    $diff->setRight($indexed_file2);

    // A size mismatch returns FALSE without reading content (optimization).
    $this->assertFalse($diff->isSameContent(), 'Files with different sizes should not be same');
  }

  public function testIsSameContentWithSameSizeDifferentContent(): void {
    $diff = new Diff();

    $file_path1 = self::$sut . DIRECTORY_SEPARATOR . 'test1.txt';
    $file_path2 = self::$sut . DIRECTORY_SEPARATOR . 'test2.txt';

    file_put_contents($file_path1, 'abcde');
    file_put_contents($file_path2, 'fghij');

    $indexed_file1 = new IndexedFile($file_path1, self::$sut);
    $indexed_file2 = new IndexedFile($file_path2, self::$sut);

    $diff->setLeft($indexed_file1);
    $diff->setRight($indexed_file2);

    // The comparison returns FALSE after checking the hash.
    $this->assertFalse($diff->isSameContent(), 'Files with same size but different content should not be same');
  }

  public function testIsSameContentWithSymlinks(): void {
    if (!function_exists('symlink')) {
      $this->markTestSkipped('Symlinks are not supported on this system.');
    }

    $diff = new Diff();

    $target_path = self::$sut . DIRECTORY_SEPARATOR . 'target.txt';
    file_put_contents($target_path, 'target content');

    $link_path1 = self::$sut . DIRECTORY_SEPARATOR . 'link1.txt';
    $link_path2 = self::$sut . DIRECTORY_SEPARATOR . 'link2.txt';
    symlink($target_path, $link_path1);
    symlink($target_path, $link_path2);

    $indexed_file1 = new IndexedFile($link_path1, self::$sut);
    $indexed_file2 = new IndexedFile($link_path2, self::$sut);

    $diff->setLeft($indexed_file1);
    $diff->setRight($indexed_file2);

    $this->assertTrue($diff->isSameContent(), 'Symlinks with same targets should be same');
  }

  public function testIsSameContentSkipsSizeCheckForSymlinks(): void {
    if (!function_exists('symlink')) {
      $this->markTestSkipped('Symlinks are not supported on this system.');
    }

    $diff = new Diff();

    // Link metadata is unreliable, so the isLink() guard short-circuits
    // before any size comparison.
    $dir1 = self::$sut . DIRECTORY_SEPARATOR . 'dir1';
    $dir2 = self::$sut . DIRECTORY_SEPARATOR . 'dir2';
    mkdir($dir1, 0777, TRUE);
    mkdir($dir2, 0777, TRUE);

    $link_path1 = self::$sut . DIRECTORY_SEPARATOR . 'link1';
    $link_path2 = self::$sut . DIRECTORY_SEPARATOR . 'link2';
    symlink($dir1, $link_path1);
    symlink($dir2, $link_path2);

    $indexed_file1 = new IndexedFile($link_path1, self::$sut);
    $indexed_file2 = new IndexedFile($link_path2, self::$sut);

    $diff->setLeft($indexed_file1);
    $diff->setRight($indexed_file2);

    // Should not throw exception from getSize() and compare by hash.
    $this->assertFalse($diff->isSameContent(), 'Symlinks to different directories should not be same');
  }

  #[DataProvider('dataProviderDifferentTypes')]
  public function testDifferentTypes(string $content, bool $link_is_left, string $expected): void {
    if (!function_exists('symlink')) {
      $this->markTestSkipped('Symlinks are not supported on this system.');
    }

    file_put_contents(self::$sut . '/target.txt', 'target content');
    file_put_contents(self::$sut . '/file.txt', $content);
    $this->createRelativeSymlink(self::$sut . '/link.txt', 'target.txt');

    $file = new IndexedFile(self::$sut . '/file.txt', self::$sut);
    $link = new IndexedFile(self::$sut . '/link.txt', self::$sut);
    $diff = (new Diff())->setLeft($link_is_left ? $link : $file)->setRight($link_is_left ? $file : $link);

    $this->assertTrue($diff->hasDifferentTypes());
    $this->assertFalse($diff->isSameContent());
    $this->assertSame($expected, $diff->render());

    $file->setIgnoreContent();
    $this->assertTrue($diff->isSameContent(), 'An ignored file matches a file of any type.');
  }

  public static function dataProviderDifferentTypes(): \Iterator {
    $marker = "\n\\ No newline at end of file\n";

    yield 'file to link, same text' => ['target.txt', FALSE, '@@ -1 +1 @@' . "\n-target.txt" . $marker . '+target.txt' . $marker];
    yield 'link to file, same text' => ['target.txt', TRUE, '@@ -1 +1 @@' . "\n-target.txt" . $marker . '+target.txt' . $marker];
    yield 'file to link, different text' => ["a\nb\n", FALSE, "@@ -1,2 +1 @@\n-a\n-b\n+target.txt" . $marker];
    yield 'link to empty file' => ['', TRUE, "@@ -1 +1,0 @@\n-target.txt" . $marker];
  }

  public function testHasDifferentTypesWithSameTypeOrAbsentSide(): void {
    $this->assertFalse((new Diff())->hasDifferentTypes());
    $this->assertFalse($this->createDiff('a', 'b')->hasDifferentTypes());
  }

  #[DataProvider('dataProviderRenderFinalNewline')]
  public function testRenderFinalNewline(string $left, string $right, string $expected): void {
    $this->assertSame($expected, $this->createDiff($left, $right)->render());
  }

  public static function dataProviderRenderFinalNewline(): \Iterator {
    yield 'added' => ['a', "a\n", "@@ -1 +1 @@\n-a\n\\ No newline at end of file\n+a\n"];
    yield 'removed' => ["a\n", 'a', "@@ -1 +1 @@\n-a\n+a\n\\ No newline at end of file\n"];
    yield 'absent on both sides' => ["a\nb", "c\nb", "@@ -1,2 +1,2 @@\n-a\n+c\n b\n\\ No newline at end of file\n"];
  }

  #[DataProvider('dataProviderHasDifferentLineEndings')]
  public function testHasDifferentLineEndings(string $left, string $right, bool $expected): void {
    $this->assertSame($expected, $this->createDiff($left, $right)->hasDifferentLineEndings());
  }

  public static function dataProviderHasDifferentLineEndings(): \Iterator {
    yield 'LF' => ["a\n", "b\n", FALSE];
    yield 'CRLF' => ["a\r\n", "b\r\n", FALSE];
    yield 'LF and CRLF' => ["a\n", "a\r\n", TRUE];
    yield 'LF and mixed' => ["a\nb\n", "a\r\nb\n", TRUE];
    yield 'mixed in a different order' => ["a\nb\r\n", "a\r\nb\n", FALSE];
    yield 'no line ending on one side' => ['a', "a\r\n", FALSE];
  }

  public function testHasDifferentLineEndingsWithAbsentSide(): void {
    $this->assertFalse((new Diff())->hasDifferentLineEndings());
  }

  /**
   * Creates a diff of 2 files.
   */
  protected function createDiff(string $left, string $right): Diff {
    file_put_contents(self::$sut . '/left.txt', $left);
    file_put_contents(self::$sut . '/right.txt', $right);

    return (new Diff())
      ->setLeft(new IndexedFile(self::$sut . '/left.txt', self::$sut))
      ->setRight(new IndexedFile(self::$sut . '/right.txt', self::$sut));
  }

}

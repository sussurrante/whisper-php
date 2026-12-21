<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sussurrante\Whisper\Core\Unpacker;
use Sussurrante\Whisper\ErrorCategory;
use Sussurrante\Whisper\Exception\WhisperException;
use Sussurrante\Whisper\Tests\Support\TarBuilder;

/** Archive extraction is a security surface (ADR 0006): only plain, flat, size-capped files come out. */
final class ArchiveExtractionTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whisper-unpack-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/out', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function archive(TarBuilder $tar, bool $terminate = true): string
    {
        return $tar->write($this->dir . '/a.tar.gz', $terminate);
    }

    /** @return list<string> */
    private function written(): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir . '/out', \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $out[] = substr($f->getPathname(), strlen($this->dir . '/out/'));
        }
        sort($out);

        return $out;
    }

    private function assertRefused(string $archive, string $mentions = '', ?Unpacker $unpacker = null): void
    {
        try {
            ($unpacker ?? new Unpacker())->unpack($archive, $this->dir . '/out');
            $this->fail('the archive should have been refused');
        } catch (WhisperException $e) {
            $this->assertSame(ErrorCategory::CoreVerificationFailed, $e->category());
            $this->assertStringContainsString($mentions, $e->getMessage());
        }
        $this->assertSame([], $this->written(), 'a refused archive leaves nothing behind');
    }

    public function test_plain_flat_files_are_extracted_with_their_bytes(): void
    {
        $a = $this->archive((new TarBuilder())->file('sussurrante-whisper', "cli\0bytes", 0755)->file('lib.so', str_repeat('x', 1500))->file('LICENSE', 'text'));

        $names = (new Unpacker())->unpack($a, $this->dir . '/out');

        $this->assertSame(['LICENSE', 'lib.so', 'sussurrante-whisper'], $names);
        $this->assertSame("cli\0bytes", file_get_contents($this->dir . '/out/sussurrante-whisper'));
        $this->assertSame(str_repeat('x', 1500), file_get_contents($this->dir . '/out/lib.so'));
        $this->assertSame(0600, fileperms($this->dir . '/out/lib.so') & 0777, 'the archive does not choose the mode: the installer sets the final modes');
    }

    /** @return iterable<string, array{string}> */
    public static function badNames(): iterable
    {
        yield 'parent traversal' => ['../evil'];
        yield 'deep traversal' => ['a/../../evil'];
        yield 'an absolute path' => ['/etc/cron.d/evil'];
        yield 'a nested path' => ['dir/file'];
        yield 'a dot-dot name' => ['..'];
        yield 'a dot name' => ['.'];
        yield 'a hidden dot-slash path' => ['./file'];
        yield 'a backslash' => ['a\\b'];
        yield 'a leading dash' => ['-rf'];
        yield 'an empty name' => [''];
    }

    #[DataProvider('badNames')]
    public function test_a_name_that_is_not_a_flat_file_name_is_refused(string $name): void
    {
        $this->assertRefused($this->archive((new TarBuilder())->file('good', 'ok')->file($name, 'evil')), 'entry');
        $this->assertFileDoesNotExist($this->dir . '/evil');
        $this->assertFileDoesNotExist($this->dir . '/../evil');
    }

    /** @return iterable<string, array{string, string}> */
    public static function badTypes(): iterable
    {
        yield 'a symlink' => ['2', 'symlink'];
        yield 'a hard link' => ['1', 'link'];
        yield 'a character device' => ['3', 'device'];
        yield 'a block device' => ['4', 'device'];
        yield 'a directory' => ['5', 'directory'];
        yield 'a fifo' => ['6', 'fifo'];
        yield 'a pax extended header' => ['x', 'header'];
        yield 'a pax global header' => ['g', 'header'];
        yield 'a GNU long name' => ['L', 'header'];
        yield 'a GNU long link' => ['K', 'header'];
        yield 'a sparse file' => ['S', 'sparse'];
    }

    #[DataProvider('badTypes')]
    public function test_only_regular_files_are_extracted(string $type, string $mentions): void
    {
        $tar = (new TarBuilder())->file('good', 'ok')->entry('thing', $type, '', 0644, $type === '2' || $type === '1' ? '/etc/passwd' : '');

        $this->assertRefused($this->archive($tar), $mentions);
    }

    public function test_a_symlink_that_a_later_entry_would_write_through_never_exists(): void
    {
        $tar = (new TarBuilder())->entry('out', '2', '', 0777, '/tmp')->file('payload', 'evil');

        $this->assertRefused($this->archive($tar), 'symlink');
        $this->assertFileDoesNotExist('/tmp/payload');
    }

    public function test_a_duplicate_name_is_refused(): void
    {
        $this->assertRefused($this->archive((new TarBuilder())->file('a', '1')->file('a', '2')), 'twice');
    }

    public function test_a_file_over_the_size_cap_is_refused_by_its_declared_size_before_any_byte_is_written(): void
    {
        $tar = (new TarBuilder())->entry('big', '0', 'x', declaredSize: 10_000_000);

        $this->assertRefused($this->archive($tar), 'cap', new Unpacker(maxFileBytes: 1000));
    }

    public function test_the_total_size_is_capped(): void
    {
        $tar = (new TarBuilder())->file('a', str_repeat('a', 600))->file('b', str_repeat('b', 600));

        $this->assertRefused($this->archive($tar), 'cap', new Unpacker(maxFileBytes: 1000, maxTotalBytes: 1000));
    }

    public function test_the_entry_count_is_capped(): void
    {
        $tar = new TarBuilder();
        foreach (range(1, 5) as $n) {
            $tar->file("f$n", 'x');
        }

        $this->assertRefused($this->archive($tar), 'entries', new Unpacker(maxEntries: 4));
    }

    public function test_a_truncated_archive_is_refused(): void
    {
        $tar = (new TarBuilder())->entry('a', '0', 'short', declaredSize: 5000);

        $this->assertRefused($this->archive($tar, terminate: false), 'truncated');
    }

    public function test_a_header_with_a_bad_checksum_is_refused(): void
    {
        $this->assertRefused($this->archive((new TarBuilder())->entry('a', '0', 'x', badChecksum: true)), 'checksum');
    }

    public function test_a_file_that_is_not_gzip_is_refused(): void
    {
        file_put_contents($this->dir . '/a.tar.gz', 'not gzip at all');

        $this->assertRefused($this->dir . '/a.tar.gz');
    }

    public function test_an_archive_with_no_end_marker_but_no_more_entries_is_still_refused_when_truncated_mid_block(): void
    {
        $bytes = (new TarBuilder())->file('a', 'x')->bytes(false) . 'junk';
        file_put_contents($this->dir . '/a.tar.gz', gzencode($bytes));

        $this->assertRefused($this->dir . '/a.tar.gz');
    }

    public function test_a_name_with_a_nul_in_the_middle_is_refused(): void
    {
        $this->assertRefused($this->archive((new TarBuilder())->file("good\0.so", 'x')), 'entry');
    }

    public function test_a_nonzero_ustar_prefix_is_refused(): void
    {
        $this->assertRefused($this->archive((new TarBuilder())->entry('file', '0', 'x', prefix: '../../etc')), 'prefix');
    }

    public function test_a_nul_type_flag_is_refused(): void
    {
        $this->assertRefused($this->archive((new TarBuilder())->entry('file', "\0", 'x')), 'type');
    }

    public function test_data_after_the_end_marker_is_refused(): void
    {
        $bytes = (new TarBuilder())->file('a', 'x')->bytes() . str_pad('smuggled', 512, 'z');
        file_put_contents($this->dir . '/a.tar.gz', gzencode($bytes));

        $this->assertRefused($this->dir . '/a.tar.gz', 'after the end');
    }

    public function test_a_second_gzip_member_is_refused(): void
    {
        $first = gzencode((new TarBuilder())->file('a', 'x')->bytes());
        $second = gzencode((new TarBuilder())->file('b', 'evil')->bytes());
        file_put_contents($this->dir . '/a.tar.gz', $first . $second);

        $this->assertRefused($this->dir . '/a.tar.gz');
    }

    public function test_an_empty_archive_is_refused(): void
    {
        $this->assertRefused($this->archive(new TarBuilder()), 'no entries');
    }

    public function test_names_that_differ_only_in_case_are_duplicates(): void
    {
        $this->assertRefused($this->archive((new TarBuilder())->file('Lib.so', '1')->file('lib.so', '2')), 'twice');
    }

    public function test_a_size_field_far_over_the_cap_is_refused_without_reading_on(): void
    {
        $tar = (new TarBuilder())->entry('big', '0', 'x', sizeField: '77777777777');

        $this->assertRefused($this->archive($tar), 'cap');
    }

    public function test_a_planted_symlink_at_a_name_is_never_written_through(): void
    {
        file_put_contents($this->dir . '/victim', 'original');
        symlink($this->dir . '/victim', $this->dir . '/out/a');
        $a = $this->archive((new TarBuilder())->file('a', 'overwritten'));

        try {
            (new Unpacker())->unpack($a, $this->dir . '/out');
            $this->fail('expected a refusal');
        } catch (WhisperException $e) {
            $this->assertSame(ErrorCategory::CacheUnusable, $e->category());
        }
        $this->assertSame('original', file_get_contents($this->dir . '/victim'));
        $this->assertTrue(is_link($this->dir . '/out/a'), 'the planted entry is left alone, not followed');
    }

    public function test_a_planted_dangling_symlink_is_not_created_through(): void
    {
        symlink($this->dir . '/not-yet', $this->dir . '/out/a');
        $a = $this->archive((new TarBuilder())->file('a', 'x'));

        try {
            (new Unpacker())->unpack($a, $this->dir . '/out');
            $this->fail('expected a refusal');
        } catch (WhisperException) {
        }
        $this->assertFileDoesNotExist($this->dir . '/not-yet');
    }

    public function test_files_are_created_private_whatever_the_umask(): void
    {
        $a = $this->archive((new TarBuilder())->file('lib.so', 'x'));
        $before = umask(0);
        try {
            (new Unpacker())->unpack($a, $this->dir . '/out');
        } finally {
            umask($before);
        }

        $this->assertSame(0600, fileperms($this->dir . '/out/lib.so') & 0777, 'the installer decides the final modes');
    }
}

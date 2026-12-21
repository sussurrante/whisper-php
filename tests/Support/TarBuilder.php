<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Support;

/** Builds .tar.gz files byte by byte, hostile ones included: PHP's own PharData would refuse to. */
final class TarBuilder
{
    /** @var list<string> */
    private array $blocks = [];

    public function file(string $name, string $content, int $mode = 0644): self
    {
        return $this->entry($name, '0', $content, $mode);
    }

    public function entry(string $name, string $type, string $content = '', int $mode = 0644, string $link = '', ?int $declaredSize = null, bool $badChecksum = false, string $prefix = '', ?string $sizeField = null): self
    {
        $header = str_pad($name, 100, "\0")
            . sprintf('%07o', $mode) . "\0" . sprintf('%07o', 0) . "\0" . sprintf('%07o', 0) . "\0"
            . ($sizeField ?? sprintf('%011o', $declaredSize ?? strlen($content))) . "\0" . sprintf('%011o', 0) . "\0"
            . '        ' . $type . str_pad($link, 100, "\0") . "ustar\0" . '00' . str_repeat("\0", 32 + 32 + 8 + 8) . str_pad($prefix, 155, "\0") . str_repeat("\0", 12);
        $sum = array_sum(array_map('ord', str_split($header)));
        $header = substr($header, 0, 148) . sprintf('%06o', $badChecksum ? $sum + 1 : $sum) . "\0 " . substr($header, 156);
        $this->blocks[] = $header;
        if ($content !== '') {
            $this->blocks[] = str_pad($content, (int) (ceil(strlen($content) / 512) * 512), "\0");
        }

        return $this;
    }

    public function bytes(bool $terminate = true): string
    {
        return implode('', $this->blocks) . ($terminate ? str_repeat("\0", 1024) : '');
    }

    public function write(string $path, bool $terminate = true): string
    {
        file_put_contents($path, gzencode($this->bytes($terminate), 9));

        return $path;
    }
}

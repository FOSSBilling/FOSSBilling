<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Filesystem;

use PhpZip\Constants\ZipCompressionMethod;
use PhpZip\Constants\ZipPlatform;
use PhpZip\Exception\ZipException;
use PhpZip\Model\Data\ZipSourceFileData;
use PhpZip\ZipFile;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

final readonly class ZipExtractor
{
    public function __construct(private Filesystem $filesystem = new Filesystem())
    {
    }

    /**
     * Validate the entire archive before writing, then restore its Unix modes.
     * The caller supplies the path/type policy for core or extension packages.
     *
     * @param callable(string, int): void $validateEntry
     * @param (callable(): void)|null     $beforeWrite   Called after validation and preparation, before extracting the remaining archive entries
     * @param string|null                 $prepareFile   Trusted destination-relative file safe to install before the write callback if missing
     */
    public function extract(string $archive, string $destination, callable $validateEntry, int $maxEntries = PHP_INT_MAX, int $maxBytes = PHP_INT_MAX, ?callable $beforeWrite = null, ?string $prepareFile = null): void
    {
        $zip = class_exists(\ZipArchive::class) ? new \ZipArchive() : new ZipFile();
        $opened = false;

        try {
            if ($zip instanceof ZipFile) {
                $zip->openFile($archive);
            } else {
                $result = @$zip->open($archive, \ZipArchive::RDONLY | \ZipArchive::CHECKCONS);
                if ($result !== true) {
                    throw new \RuntimeException(sprintf('Unable to open ZIP archive (error %s).', $result));
                }
            }

            $opened = true;
            $filesystem = $this->filesystem;
            $count = $zip instanceof ZipFile ? count($zip->getEntries()) : $zip->numFiles;
            if ($count > $maxEntries) {
                throw new \RuntimeException('The ZIP archive exceeds its entry limit.');
            }
            $rawNames = $this->validateRawNames($archive, $zip);
            $fallbackEntries = $zip instanceof ZipFile ? array_values($zip->getEntries()) : [];
            // PhpZip normalizes some names and collapses duplicates. Reject any
            // mismatch so validation always covers exactly what will be written.
            if ($zip instanceof ZipFile && $rawNames !== $zip->getListFiles()) {
                throw new \RuntimeException('The ZIP archive contains ambiguous file names.');
            }
            $entries = [];
            $remainingBytes = $maxBytes;
            for ($index = 0; $index < $count; ++$index) {
                if ($zip instanceof ZipFile) {
                    $metadata = $fallbackEntries[$index];
                    if (!$metadata->isEncrypted() && $metadata->getCompressionMethod() === ZipCompressionMethod::STORED
                        && $metadata->getCompressedSize() !== $metadata->getUncompressedSize()) {
                        throw new \RuntimeException('Stored ZIP entry sizes do not match.');
                    }
                    $entry = [
                        'name' => $metadata->getName(),
                        'size' => $metadata->getUncompressedSize(),
                        'crc' => $metadata->getCrc(),
                        'mtime' => $metadata->getTime(),
                    ];
                    $platform = $metadata->getCreatedOS();
                    $attributes = $metadata->getExternalAttributes();
                } else {
                    $entry = $zip->statIndex($index);
                    if ($entry === false || !$zip->getExternalAttributesIndex($index, $platform, $attributes)) {
                        throw new \RuntimeException('Unable to read ZIP entry metadata.');
                    }
                    // Builds without encryption support omit this metadata field.
                    $entry += ['encryption_method' => 0];
                    if ($entry['encryption_method'] === 0 && $entry['comp_method'] === \ZipArchive::CM_STORE && $entry['comp_size'] !== $entry['size']) {
                        throw new \RuntimeException('Stored ZIP entry sizes do not match.');
                    }
                }

                $name = $entry['name'];
                $directory = str_ends_with(str_replace('\\', '/', $name), '/') || ($attributes & 0x10) !== 0;
                $mode = in_array($platform, [ZipPlatform::OS_UNIX, ZipPlatform::OS_MAC_OSX], true) ? ($attributes >> 16) & 0xFFFF : 0;
                $mode = $mode ?: ($directory ? 0o040755 : 0o100644);
                $directory = $directory || ($mode & 0o170000) === 0o040000;
                $validateEntry($name, $mode);
                if (!$directory && ($mode & 0o170000) !== 0o120000) {
                    if ($entry['size'] < 0 || $entry['size'] > $remainingBytes) {
                        throw new \RuntimeException('The ZIP archive exceeds its extracted size limit.');
                    }
                    $remainingBytes -= $entry['size'];
                }
                $entries[] = $entry + ['mode' => $mode, 'directory' => $directory];
            }

            if (!is_dir($destination) || !is_writable($destination)) {
                throw new \RuntimeException('The ZIP extraction destination must be a writable directory.');
            }

            $directories = [];
            $hasEntries = $entries !== [];
            if ($prepareFile !== null && $hasEntries) {
                $path = $destination . '/' . $prepareFile;
                $directory = Path::getDirectory($path);
                $this->createDirectory($directory, rtrim($destination, '/'), $filesystem, $directories);

                if (!$filesystem->exists($path) && !is_link($path)) {
                    foreach ($entries as $index => $entry) {
                        if (!$entry['directory'] && ($entry['mode'] & 0o170000) !== 0o120000
                            && str_replace('\\', '/', $entry['name']) === $prepareFile) {
                            $this->extractFile($zip, $entry, $path, $filesystem, $archive, overwrite: false);
                            unset($entries[$index]);

                            break;
                        }
                    }
                }

                if (isset($directories[$directory]) && !$filesystem->exists($path)) {
                    // The archive may omit the prepared file.
                    // A suffix keeps Symfony from falling back to the system temp directory.
                    $probe = $filesystem->tempnam($directory, '.fossbilling-zip-', '.tmp');

                    try {
                        $filesystem->appendToFile($probe, 'probe');
                    } finally {
                        $filesystem->remove($probe);
                    }
                }
            }

            // Core updates publish the recovery marker before writing the remaining entries.
            if ($beforeWrite !== null && $hasEntries) {
                $beforeWrite();
            }

            foreach ($entries as $entry) {
                // Core updates skip symlinks; extension validation rejects them.
                if (($entry['mode'] & 0o170000) === 0o120000) {
                    continue;
                }

                $path = $destination . '/' . str_replace('\\', '/', $entry['name']);
                $directory = $entry['directory'] ? rtrim($path, '/') : Path::getDirectory($path);
                $this->createDirectory($directory, rtrim($destination, '/'), $filesystem, $directories);

                if ($entry['directory']) {
                    if (isset($directories[$directory])) {
                        $directories[$directory] = $entry['mode'] & 0o7777;
                    }

                    continue;
                }

                if (is_link($path)) {
                    throw new \RuntimeException('Cannot extract a ZIP entry over a symbolic link.');
                }

                $this->extractFile($zip, $entry, $path, $filesystem, $archive);
            }

            // Apply directory modes last so a read-only archived directory does
            // not prevent its children being extracted. Existing dirs keep theirs.
            uksort($directories, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));
            foreach ($directories as $directory => $mode) {
                $filesystem->chmod($directory, $mode);
            }
        } catch (ZipException $e) {
            throw new \RuntimeException('Unable to extract ZIP archive: ' . $e->getMessage(), 0, $e);
        } finally {
            if ($opened) {
                $zip->close();
            }
        }
    }

    /** @param array{name: string, index?: int, size: int, crc: int, mode: int, mtime: int} $entry */
    private function extractFile(\ZipArchive|ZipFile $zip, array $entry, string $path, Filesystem $filesystem, string $archive, bool $overwrite = true): void
    {
        $temporary = $filesystem->tempnam(Path::getDirectory($path), '.fossbilling-zip-');

        try {
            $input = false;
            $output = false;

            try {
                $output = @fopen($temporary, 'wb');
                if ($output === false) {
                    throw new \RuntimeException('Unable to stage ZIP entry contents.');
                }
                if ($zip instanceof ZipFile) {
                    $written = $this->copyFallbackEntry($zip, $entry['name'], $archive, $output);
                    $extra = '';
                } else {
                    $input = @$zip->getStreamIndex($entry['index']);
                    if ($input === false) {
                        throw new \RuntimeException('Unable to read ZIP entry contents.');
                    }
                    // Bound the actual write as well as checking the declared size.
                    $written = @stream_copy_to_stream($input, $output, $entry['size']);
                    $extra = @fread($input, 1);
                }
            } finally {
                if ($input !== false) {
                    fclose($input);
                }
                if ($output !== false) {
                    fclose($output);
                }
            }

            if ($written !== $entry['size'] || $extra !== '' || filesize($temporary) !== $entry['size']
                || hash_file('crc32b', $temporary) !== sprintf('%08x', $entry['crc'])) {
                throw new \RuntimeException('ZIP entry failed its size or CRC check.');
            }

            $filesystem->chmod($temporary, $entry['mode'] & 0o7777);
            $filesystem->touch($temporary, $entry['mtime']);
            $filesystem->rename($temporary, $path, $overwrite);
        } finally {
            $filesystem->remove($temporary);
        }
    }

    /**
     * Decode bounded compressed chunks without PhpZip's declared-length truncation
     * or its archive-wide decoded stream cache.
     *
     * @param resource $output
     */
    private function copyFallbackEntry(ZipFile $zip, string $name, string $archive, $output): int
    {
        $entry = $zip->getEntry($name);
        $data = $entry->getData();
        $method = $entry->getCompressionMethod();
        if (!$data instanceof ZipSourceFileData || $entry->isEncrypted()
            || !in_array($method, [ZipCompressionMethod::STORED, ZipCompressionMethod::DEFLATED], true)) {
            throw new \RuntimeException('Unsupported ZIP entry encoding.');
        }
        $input = @fopen($archive, 'rb');
        if ($input === false) {
            throw new \RuntimeException('Unable to read ZIP entry contents.');
        }

        try {
            if (fseek($input, $data->getOffset()) !== 0) {
                throw new \RuntimeException('Unable to seek ZIP entry contents.');
            }
            $remaining = $data->getCompressedSize();
            $decoder = $method === ZipCompressionMethod::DEFLATED ? inflate_init(ZLIB_ENCODING_RAW) : null;
            if ($decoder === false) {
                throw new \RuntimeException('Unable to initialize ZIP decoder.');
            }
            $written = 0;
            while ($remaining > 0) {
                $chunk = fread($input, min(1024, $remaining));
                if ($chunk === false || $chunk === '') {
                    throw new \RuntimeException('Incomplete ZIP entry contents.');
                }
                $remaining -= strlen($chunk);
                $decoded = $decoder === null ? $chunk : @inflate_add($decoder, $chunk, $remaining === 0 ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
                if ($decoded === false || strlen($decoded) > $entry->getUncompressedSize() - $written) {
                    throw new \RuntimeException('ZIP entry failed its decoded size check.');
                }
                $written += strlen($decoded);
                if (fwrite($output, $decoded) !== strlen($decoded)) {
                    throw new \RuntimeException('Unable to stage ZIP entry contents.');
                }
                if ($decoder !== null && inflate_get_status($decoder) === ZLIB_STREAM_END && $remaining !== 0) {
                    throw new \RuntimeException('ZIP entry contains trailing compressed data.');
                }
            }
            if ($decoder !== null && (inflate_get_status($decoder) !== ZLIB_STREAM_END
                || inflate_get_read_len($decoder) !== $data->getCompressedSize())) {
                throw new \RuntimeException('ZIP entry has an incomplete or oversized compressed stream.');
            }

            return $written;
        } finally {
            fclose($input);
        }
    }

    /**
     * Older libzip versions replace NUL bytes with spaces before exposing names.
     *
     * @return list<string>
     */
    private function validateRawNames(string $archive, \ZipArchive|ZipFile $zip): array
    {
        $stream = @fopen($archive, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('Unable to read ZIP entry names.');
        }

        try {
            $comment = $zip instanceof ZipFile ? ($zip->getArchiveComment() ?? '') : $zip->getArchiveComment(\ZipArchive::FL_ENC_RAW);
            if (fseek($stream, -22 - strlen($comment), SEEK_END) !== 0) {
                throw new \RuntimeException('Unable to read the ZIP central directory.');
            }
            $footer = fread($stream, 22);
            if ($footer === false || strlen($footer) !== 22 || !str_starts_with($footer, "PK\x05\x06")) {
                throw new \RuntimeException('Invalid ZIP central directory footer.');
            }
            $declaredCount = unpack('vcount', substr($footer, 10, 2))['count'];
            $offset = unpack('Voffset', substr($footer, 16, 4))['offset'];

            $locator = false;
            if ($offset === 0xFFFFFFFF || $declaredCount === 0xFFFF) {
                // A maximum classic count is valid without a ZIP64 locator.
                if (fseek($stream, -42 - strlen($comment), SEEK_END) === 0) {
                    $locator = fread($stream, 20);
                }
            }
            $hasLocator = is_string($locator) && strlen($locator) === 20 && str_starts_with($locator, "PK\x06\x07");
            if ($offset === 0xFFFFFFFF && !$hasLocator) {
                throw new \RuntimeException('Invalid ZIP64 central directory locator.');
            }
            if ($hasLocator) {
                $footerOffset = unpack('Poffset', substr($locator, 8, 8))['offset'];
                if (fseek($stream, $footerOffset) !== 0) {
                    throw new \RuntimeException('Unable to read the ZIP64 footer.');
                }
                $footer = fread($stream, 56);
                if ($footer === false || strlen($footer) !== 56 || !str_starts_with($footer, "PK\x06\x06")) {
                    throw new \RuntimeException('Invalid ZIP64 central directory footer.');
                }
                $declaredCount = unpack('Pcount', substr($footer, 32, 8))['count'];
                $offset = unpack('Poffset', substr($footer, 48, 8))['offset'];
            }

            if (fseek($stream, $offset) !== 0) {
                throw new \RuntimeException('Unable to read the ZIP central directory.');
            }
            $count = $zip instanceof ZipFile ? count($zip->getEntries()) : $zip->numFiles;
            if ($count !== $declaredCount) {
                throw new \RuntimeException('The ZIP archive contains ambiguous file names.');
            }
            $names = [];
            for ($index = 0; $index < $count; ++$index) {
                $header = fread($stream, 46);
                if ($header === false || strlen($header) !== 46 || !str_starts_with($header, "PK\x01\x02")) {
                    throw new \RuntimeException('Invalid ZIP central directory entry.');
                }
                $lengths = unpack('vname/vextra/vcomment', substr($header, 28, 6));
                $name = $lengths['name'] > 0 ? fread($stream, $lengths['name']) : '';
                if ($name === false || strlen($name) !== $lengths['name'] || str_contains($name, "\0")) {
                    throw new \RuntimeException('The ZIP archive contains an invalid file name.');
                }
                $names[] = $name;
                if (fseek($stream, $lengths['extra'] + $lengths['comment'], SEEK_CUR) !== 0) {
                    throw new \RuntimeException('Unable to read the next ZIP directory entry.');
                }
            }

            return $names;
        } finally {
            fclose($stream);
        }
    }

    /** @param array<string, int> $directories */
    private function createDirectory(string $path, string $root, Filesystem $filesystem, array &$directories): void
    {
        $missing = [];
        for ($directory = $path; $directory !== $root && $directory !== ''; $directory = $parent) {
            if (is_link($directory)) {
                throw new \RuntimeException('Cannot extract a ZIP entry through a symbolic link.');
            }
            if (!is_dir($directory)) {
                $missing[] = $directory;
            }
            $parent = Path::getDirectory($directory);
            if ($parent === $directory) {
                break;
            }
        }

        foreach (array_reverse($missing) as $directory) {
            $filesystem->mkdir($directory, 0o755);
            $filesystem->chmod($directory, 0o755);
            $directories[$directory] = 0o755;
        }
    }
}

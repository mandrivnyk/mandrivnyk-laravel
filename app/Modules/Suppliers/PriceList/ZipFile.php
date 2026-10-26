<?php

namespace App\Modules\Suppliers\PriceList;

/**
 * P-486: the smallest possible ZIP reader, carried over from `shopStocksyncZip` (154 lines, nothing of
 * Webasyst in it). An .xlsx IS a zip, and the legacy needed this because `ext/zip` is missing on some
 * hosting. Ours has it, so {@see XlsxFile} uses `ZipArchive` and falls back here - and the test reads a
 * real .xlsx through BOTH, so this is not a path nobody walks.
 *
 * No library: ADR 0019, ADR 0033. The central directory is read once and kept; an entry is inflated on
 * demand with `gzinflate`, which is PHP's own.
 */
class ZipFile
{
    private const EOCD_SIGNATURE = "\x50\x4b\x05\x06";

    private const CDH_SIGNATURE = "\x50\x4b\x01\x02";

    /** @var array<string, array{offset: int, compression: int, compressed_size: int, size: int}>|null */
    private ?array $entries = null;

    public function __construct(private readonly string $path) {}

    /** @return list<string> the names of the files inside the archive */
    public function names(): array
    {
        $this->readCentralDirectory();

        return array_keys($this->entries);
    }

    public function has(string $name): bool
    {
        $this->readCentralDirectory();

        return isset($this->entries[$name]);
    }

    /** @return string|false the entry's content, or false when the archive has no such entry */
    public function read(string $name): string|false
    {
        $this->readCentralDirectory();
        if (! isset($this->entries[$name])) {
            return false;
        }
        $entry = $this->entries[$name];

        $handle = $this->open();
        try {
            fseek($handle, $entry['offset']);
            $local = fread($handle, 30);
            if (strlen($local) < 30 || substr($local, 0, 4) !== "\x50\x4b\x03\x04") {
                throw new PriceListException('Пошкоджений ZIP: немає локального заголовка для '.$name);
            }
            $header = unpack('vname_len/vextra_len', substr($local, 26, 4));
            fseek($handle, $entry['offset'] + 30 + $header['name_len'] + $header['extra_len']);
            $data = $entry['compressed_size'] > 0 ? fread($handle, $entry['compressed_size']) : '';
        } finally {
            fclose($handle);
        }

        if ($entry['compression'] === 0) {
            return $data;
        }
        if ($entry['compression'] === 8) {
            $inflated = @gzinflate($data);
            if ($inflated === false) {
                throw new PriceListException('Не вдалося розпакувати '.$name.' — файл пошкоджений.');
            }

            return $inflated;
        }
        throw new PriceListException('Непідтримуваний метод стиснення ('.$entry['compression'].') у файлі '.$name);
    }

    /** @return resource */
    private function open()
    {
        $handle = @fopen($this->path, 'rb');
        if (! $handle) {
            throw new PriceListException('Не вдалося відкрити файл: '.$this->path);
        }

        return $handle;
    }

    private function readCentralDirectory(): void
    {
        if ($this->entries !== null) {
            return;
        }
        $handle = $this->open();
        $size = (int) filesize($this->path);
        if ($size < 22) {
            fclose($handle);
            throw new PriceListException('Файл занадто малий, щоб бути .xlsx');
        }

        // The end record (EOCD) lies in the last 64 KB of the file.
        $tailLength = min($size, 65557);
        fseek($handle, $size - $tailLength);
        $tail = (string) fread($handle, $tailLength);
        $eocd = strrpos($tail, self::EOCD_SIGNATURE);
        if ($eocd === false) {
            fclose($handle);
            throw new PriceListException('Це не ZIP-архів: не знайдено кінцевий запис каталогу.');
        }
        $end = unpack('vdisk/vdisk_cd/ventries_disk/ventries/Vcd_size/Vcd_offset', substr($tail, $eocd + 4, 18));

        fseek($handle, $end['cd_offset']);
        $directory = $end['cd_size'] > 0 ? (string) fread($handle, $end['cd_size']) : '';
        fclose($handle);

        $entries = [];
        $offset = 0;
        $length = strlen($directory);
        while ($offset + 46 <= $length && substr($directory, $offset, 4) === self::CDH_SIGNATURE) {
            $header = unpack(
                'vversion/vversion_needed/vflags/vcompression/vtime/vdate/Vcrc/Vcompressed_size/Vsize'
                .'/vname_len/vextra_len/vcomment_len/vdisk/vinternal/Vexternal/Vlocal_offset',
                substr($directory, $offset + 4, 42)
            );
            $name = substr($directory, $offset + 46, $header['name_len']);
            $entries[$name] = [
                'offset' => $header['local_offset'],
                'compression' => $header['compression'],
                'compressed_size' => $header['compressed_size'],
                'size' => $header['size'],
            ];
            $offset += 46 + $header['name_len'] + $header['extra_len'] + $header['comment_len'];
        }

        $this->entries = $entries;
    }
}

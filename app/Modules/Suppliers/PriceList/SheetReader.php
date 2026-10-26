<?php

namespace App\Modules\Suppliers\PriceList;

/**
 * P-486: the one door to a price list, carried over from `shopStocksyncReader`. It picks the reader by
 * the file's SIGNATURE first and by its extension only as a fallback - suppliers send .xlsx named .xls
 * and the other way round, and the legacy learned that the hard way.
 */
class SheetReader
{
    public static function open(string $path): Sheet
    {
        $head = '';
        $handle = @fopen($path, 'rb');
        if ($handle) {
            $head = (string) fread($handle, 512);
            fclose($handle);
        }
        if (substr($head, 0, 4) === "PK\x03\x04") {
            return new XlsxFile($path);
        }
        if (substr($head, 0, 8) === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            return new XlsFile($path);
        }
        // YML (Yandex/Prom) - XML with yml_catalog; a BOM at the start is possible.
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $sniff = ltrim($head, "\xEF\xBB\xBF \t\r\n");
        if ($extension === 'yml' || $extension === 'xml'
            || stripos($head, 'yml_catalog') !== false
            || str_starts_with($sniff, '<?xml')
        ) {
            return new YmlFile($path);
        }
        if ($extension === 'xls') {
            return new XlsFile($path);
        }

        return new XlsxFile($path);
    }

    public static function isSupported(string $name): bool
    {
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['xlsx', 'xls', 'yml', 'xml'], true);
    }
}

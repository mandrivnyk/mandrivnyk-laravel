<?php

namespace App\Modules\Suppliers\Enrichment;

use App\Modules\Suppliers\Models\StockSyncItem;
use App\Modules\Suppliers\PriceList\PriceListException;
use App\Modules\Suppliers\PriceList\Source\PriceListFetcher;
use XMLReader;

/**
 * P-682 on P-681's finding: Tramp's own YML price list carries the photos (`<picture>`) and the
 * characteristics (`<param name="...">`) of every offer, so nothing but the price list is read.
 *
 * The offer is found by its `<vendorCode>`, EQUAL to the row's `vendor_code` (2 115 of 2 115 rows of run
 * #17 found theirs) - never by the offer's `id`, which differs in 21 of them. Two offers with one code is
 * «not sure», and then nothing is attached.
 *
 * The price list is NOT kept after a run when its source is a url (only an upload is, SavedPriceFile), so
 * it is fetched here, the way the sync fetches it. {@see EnrichmentCache} holds the answer for a few
 * minutes: the window asks twice (to show, then to create) and the 4 MB must not go over the wire twice.
 */
class TrampEnricher implements SupplierEnricher
{
    public function enrich(StockSyncItem $item): EnrichedRow
    {
        $code = trim((string) $item->vendor_code);
        if ($code === '') {
            throw new EnrichmentFailed('У рядка немає артикула, за яким шукати офер у прайсі.');
        }

        return EnrichmentCache::remember($item, function () use ($item, $code): EnrichedRow {
            try {
                $file = PriceListFetcher::fetch($item->supplier);
            } catch (PriceListException $failure) {
                throw new EnrichmentFailed('Прайс не завантажено: '.$failure->getMessage());
            }

            try {
                return $this->fromFile($file->path, $code);
            } finally {
                $file->cleanup();
            }
        });
    }

    private function fromFile(string $path, string $code): EnrichedRow
    {
        $reader = new XMLReader;
        if (! @$reader->open($path)) {
            throw new EnrichmentFailed('Прайс не вдалося відкрити як YML.');
        }

        $found = [];
        $previous = libxml_use_internal_errors(true);
        try {
            while ($reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'offer') {
                    continue;
                }
                $xml = simplexml_load_string($reader->readOuterXml());
                if ($xml !== false && trim((string) $xml->vendorCode) === $code) {
                    $found[] = $xml;
                }
                $reader->next();
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($found === []) {
            throw new EnrichmentFailed('У прайсі немає офера з артикулом «'.$code.'».');
        }
        if (count($found) > 1) {
            throw new EnrichmentFailed('У прайсі кілька оферів з артикулом «'.$code.'» — не зрозуміло, чиї фото брати.');
        }

        $offer = $found[0];

        $images = [];
        foreach ($offer->picture as $picture) {
            $url = trim((string) $picture);
            if (preg_match('~^https?://[^\s]+$~i', $url) && ! in_array($url, $images, true)) {
                $images[] = $url;
            }
        }

        $attributes = [];
        foreach ($offer->param as $param) {
            $name = trim((string) $param['name']);
            $value = trim((string) $param);
            if ($name !== '' && $value !== '') {
                $attributes[] = ['name' => $name, 'value' => $value];
            }
        }

        // P-687: the supplier's words, raw, as a reference. The CDATA is read as it stands; only the ends are trimmed.
        // Read BEFORE the guard below, and counted by it: an offer carrying a description and nothing else is not
        // «nothing found» - the description is the very thing a person needs to write ours from.
        $description = trim((string) $offer->description);

        if ($images === [] && $attributes === [] && $description === '') {
            throw new EnrichmentFailed('Офер «'.$code.'» є, але ні фото, ні характеристик, ні опису в ньому немає.');
        }

        return new EnrichedRow($images, $attributes, $description === '' ? null : $description);
    }
}

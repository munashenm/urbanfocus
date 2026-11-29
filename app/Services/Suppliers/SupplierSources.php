<?php

namespace App\Services\Suppliers;

use App\Services\AstrumApi;
use XMLReader;

/**
 * Reads what this server already knows about each supplier, from LOCAL files only:
 * storage/app/<supplier>/skus.txt (our SKUs the supplier sync manages), the cached
 * feed the sync downloaded (feed.xml), and an optional pricelist.csv. Never downloads
 * a feed and never reads or prints a feed URL. The Astrum catalogue is only read from
 * the API when explicitly asked (loadAstrumApi), using the key the sync already uses.
 *
 * INTERNAL ONLY: costs and supplier names never go to customer-facing output.
 */
class SupplierSources
{
    /** @return array<string,array> key => source config */
    public function configs(): array
    {
        return (array) config('suppliers.sources', []);
    }

    public static function norm(?string $s): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $s)) ?? '';
    }

    public static function ean(?string $s): string
    {
        $d = ltrim(preg_replace('/\D/', '', (string) $s) ?? '', '0');

        return strlen($d) >= 8 ? $d : '';
    }

    /** Map an existing products.supplier_name to a canonical key, or null. */
    public function keyForName(?string $name): ?string
    {
        $n = strtolower(trim((string) $name));
        if ($n === '') {
            return null;
        }
        foreach ($this->configs() as $key => $cfg) {
            if ($n === strtolower($key) || $n === strtolower((string) ($cfg['name'] ?? ''))) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Load every configured supplier.
     *
     * @return array<string,array{key:string,listed:array<string,?string>,rows:array,updated_at:?int,notes:list<string>}>
     */
    public function loadAll(bool $astrumApi = false): array
    {
        $out = [];
        foreach ($this->configs() as $key => $cfg) {
            $out[$key] = $this->load($key, $cfg, $astrumApi);
        }

        return $out;
    }

    public function load(string $key, array $cfg, bool $astrumApi = false): array
    {
        $src = ['key' => $key, 'listed' => [], 'rows' => self::emptyRows(), 'updated_at' => null, 'notes' => []];
        $src['listed'] = $this->readSkuList((string) ($cfg['sku_file'] ?? ''));
        $src['notes'][] = 'skus.txt: '.($src['listed'] ? count($src['listed']).' SKUs' : 'none');

        $trustCost = (bool) ($cfg['reprices'] ?? false) || $key === 'pinnacle'; // Pinnacle cost is ex-VAT (report only)
        if (! empty($cfg['feed']['path'])) {
            $feed = $cfg['feed'];
            if (is_readable($feed['path'])) {
                try {
                    [$rows, $lastUpdated] = $this->parseXmlFeed($feed, $trustCost);
                    $src['rows'] = $rows;
                    $mtime = (int) filemtime($feed['path']);
                    // Freshness = when the sync downloaded the feed, or the feed's own
                    // newest LastUpdated if that is older (Pinnacle).
                    $src['updated_at'] = $lastUpdated !== null ? min($mtime, $lastUpdated) : $mtime;
                    $src['notes'][] = 'feed: '.count($rows['exact']).' rows, updated '.date('Y-m-d H:i', $src['updated_at']);
                } catch (\Throwable $e) {
                    $src['notes'][] = 'feed unreadable ('.$e->getMessage().')';
                }
            } else {
                $src['notes'][] = 'feed: no cached file';
            }
        }
        if (! empty($cfg['pricelist']) && is_readable($cfg['pricelist'])) {
            $src['rows'] = $this->parsePricelist($cfg['pricelist']);
            $src['updated_at'] = (int) filemtime($cfg['pricelist']);
            $src['notes'][] = 'pricelist: '.count($src['rows']['exact']).' rows';
        } elseif (! empty($cfg['pricelist'])) {
            $src['notes'][] = 'pricelist: none';
        }
        if (($cfg['api'] ?? null) === 'astrum') {
            if ($astrumApi) {
                $api = $this->loadAstrumApi();
                if ($api !== null) {
                    $src['rows'] = $api;
                    $src['updated_at'] = time();
                    $src['notes'][] = 'api: '.count($api['exact']).' catalogue rows';
                } else {
                    $src['notes'][] = 'api: unavailable';
                }
            } else {
                $src['notes'][] = 'api: not requested (--astrum-api)';
            }
        }

        return $src;
    }

    public static function emptyRows(): array
    {
        return ['exact' => [], 'norm' => [], 'ean' => []];
    }

    /** Add one row to the lookup indexes. A normalised key or EAN shared by two codes is marked ambiguous (false). */
    public static function addRow(array &$rows, array $row): void
    {
        $code = strtoupper(trim((string) $row['code']));
        if ($code === '') {
            return;
        }
        $rows['exact'][$code] = $row;
        $n = self::norm($code);
        if ($n !== '') {
            $rows['norm'][$n] = (isset($rows['norm'][$n]) && ($rows['norm'][$n] === false || $rows['norm'][$n]['code'] !== $row['code'])) ? false : $row;
        }
        $e = self::ean($row['ean'] ?? '');
        if ($e !== '') {
            $rows['ean'][$e] = (isset($rows['ean'][$e]) && ($rows['ean'][$e] === false || $rows['ean'][$e]['code'] !== $row['code'])) ? false : $row;
        }
    }

    /** One line per product: OUR_SKU [TAB SUPPLIER_CODE]. Blank and # lines skipped. Keys upper-cased. */
    public function readSkuList(string $file): array
    {
        if ($file === '' || ! is_readable($file)) {
            return [];
        }
        $out = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            $parts = explode("\t", rtrim($line, "\r"));
            $sku = strtoupper(trim($parts[0]));
            if ($sku !== '') {
                $out[$sku] = isset($parts[1]) && trim($parts[1]) !== '' ? trim($parts[1]) : null;
            }
        }

        return $out;
    }

    /** @return array{0: array, 1: ?int} rows, newest <updated> timestamp */
    public function parseXmlFeed(array $feed, bool $trustCost): array
    {
        $rows = self::emptyRows();
        $last = null;
        $take = function (\SimpleXMLElement $x) use (&$rows, &$last, $feed, $trustCost) {
            $code = trim((string) $x->{$feed['code']});
            if ($code === '') {
                return;
            }
            $qty = 0;
            foreach ((array) $feed['qty'] as $q) {
                $qty += (int) floor((float) $x->{$q});
            }
            $cost = round((float) $x->{$feed['cost']}, 2);
            self::addRow($rows, [
                'code' => $code,
                'stock' => max(0, $qty),
                'cost' => $trustCost && $cost > 0 ? $cost : null,
                'ean' => ! empty($feed['ean']) ? (string) $x->{$feed['ean']} : '',
            ]);
            if (! empty($feed['updated'])) {
                $ts = strtotime(trim((string) $x->{$feed['updated']}));
                if ($ts !== false && ($last === null || $ts > $last)) {
                    $last = $ts;
                }
            }
        };

        if (empty($feed['item'])) {
            $prev = libxml_use_internal_errors(true);
            $xml = simplexml_load_file($feed['path'], 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT);
            libxml_use_internal_errors($prev);
            if ($xml === false) {
                throw new \RuntimeException('not valid XML');
            }
            foreach ($xml->xpath('//*['.$feed['code'].']') ?: [] as $x) {
                $take($x);
            }

            return [$rows, $last];
        }

        $r = new XMLReader;
        if (! $r->open($feed['path'], null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new \RuntimeException('cannot open');
        }
        while ($r->read()) {
            if ($r->nodeType !== XMLReader::ELEMENT || $r->name !== $feed['item'] || $r->depth < (int) ($feed['min_depth'] ?? 0)) {
                continue;
            }
            $x = @simplexml_load_string($r->readOuterXml());
            if ($x) {
                $take($x);
            }
        }
        $r->close();

        return [$rows, $last];
    }

    /** CSV with a header: sku|code|part (required), cost_excl|cost|price (optional), stock|qty (optional), ean (optional). */
    public function parsePricelist(string $path): array
    {
        $rows = self::emptyRows();
        $fh = fopen($path, 'rb');
        if (! $fh) {
            return $rows;
        }
        $header = array_map(fn ($c) => strtolower(trim((string) $c, " \t\n\r\0\x0B\xEF\xBB\xBF")), fgetcsv($fh) ?: []);
        $find = function (array $names) use ($header) {
            foreach ($names as $n) {
                $i = array_search($n, $header, true);
                if ($i !== false) {
                    return $i;
                }
            }

            return null;
        };
        $iCode = $find(['sku', 'code', 'part', 'part_number', 'stock_code']);
        $iCost = $find(['cost_excl', 'cost', 'price_excl', 'price']);
        $iQty = $find(['stock', 'qty', 'stock_qty', 'quantity']);
        $iEan = $find(['ean', 'barcode']);
        while ($iCode !== null && ($row = fgetcsv($fh)) !== false) {
            $cost = $iCost !== null ? round((float) ($row[$iCost] ?? 0), 2) : 0.0;
            self::addRow($rows, [
                'code' => (string) ($row[$iCode] ?? ''),
                'stock' => $iQty !== null ? max(0, (int) ($row[$iQty] ?? 0)) : null,
                'cost' => $cost > 0 ? $cost : null,
                'ean' => $iEan !== null ? (string) ($row[$iEan] ?? '') : '',
            ]);
        }
        fclose($fh);

        return $rows;
    }

    /** Astrum catalogue (cost only; stock comes from /stock in offers-refresh). Null when unavailable. */
    public function loadAstrumApi(): ?array
    {
        if (! AstrumApi::key()) {
            return null;
        }
        $res = (new AstrumApi)->allProducts();
        if (! $res['ok']) {
            return null;
        }
        $rows = self::emptyRows();
        foreach ($res['products'] as $p) {
            if (! is_array($p) || empty($p['sku'])) {
                continue;
            }
            $cost = round((float) ($p['your_price_excl_vat'] ?? 0), 2);
            self::addRow($rows, ['code' => (string) $p['sku'], 'stock' => null, 'cost' => $cost > 0 ? $cost : null,
                'ean' => (string) ($p['barcode'] ?? $p['ean'] ?? '')]);
        }

        return $rows;
    }
}

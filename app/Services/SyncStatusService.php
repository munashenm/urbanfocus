<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\Schema;

/**
 * Reads the sync reports the existing commands already write.
 * Supplier costs are not included in the result.
 */
class SyncStatusService
{
    /**
     * @return list<array<string, mixed>>
     */
    public function suppliers(): array
    {
        $rows = [];
        foreach ($this->definitions() as $key => $def) {
            $report = $this->readReport($def['dir'].'/last_sync_report.txt');
            $feed = $this->feedAge($def);
            $name = (string) ($def['supplier_name'] ?? $def['label']);
            $rows[] = [
                'key' => $key,
                'label' => $def['label'],
                'last_run' => $report['ran_at'],
                'result' => $report['result'],
                'updated' => $report['updated'],
                'summary' => $report['summary'],
                'feed_age' => $feed['label'],
                'feed_hours' => $feed['hours'],
                'import_new' => $this->latestImportReport($def['dir']),
                'stale_products' => $this->staleForSupplier($name),
            ];
        }

        return $rows;
    }

    /**
     * @return array{stale: int, blank_supplier: int, stale_and_blank: int}
     */
    public function catalogue(): array
    {
        if (! Schema::hasTable('products')) {
            return ['stale' => 0, 'blank_supplier' => 0, 'stale_and_blank' => 0];
        }

        $stale = $this->staleQuery();
        $blank = Product::query()->where(function ($query) {
            $query->whereNull('supplier_name')->orWhere('supplier_name', '');
        });

        return [
            'stale' => (clone $stale)->count(),
            'blank_supplier' => (clone $blank)->count(),
            'stale_and_blank' => (clone $stale)->where(function ($query) {
                $query->whereNull('supplier_name')->orWhere('supplier_name', '');
            })->count(),
        ];
    }

    /**
     * @return array{loss_check: bool, reprice: bool}
     */
    public function pending(): array
    {
        $dir = storage_path('app/pricing');

        return [
            'loss_check' => is_file($dir.'/pending_loss_check'),
            'reprice' => is_file($dir.'/pending_reprice'),
        ];
    }

    /**
     * @return array{path: ?string, counts: array<string, int>, rows: list<array<string, string>>}
     */
    public function latestReport(string $prefix): array
    {
        $files = glob(storage_path('app/reports/'.$prefix.'-*.csv')) ?: [];
        if ($files === []) {
            return ['path' => null, 'counts' => [], 'rows' => []];
        }
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        $path = $files[0];
        $fh = fopen($path, 'r');
        if (! $fh) {
            return ['path' => null, 'counts' => [], 'rows' => []];
        }
        $header = fgetcsv($fh) ?: [];
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), $header);
        $counts = [];
        $rows = [];
        while (($line = fgetcsv($fh)) !== false) {
            $row = [];
            foreach ($header as $i => $column) {
                if (! in_array($column, ['sku', 'old', 'new', 'floor', 'reason'], true)) {
                    continue;
                }
                $row[$column] = (string) ($line[$i] ?? '');
            }
            $reason = $row['reason'] ?? '';
            $counts[$reason] = ($counts[$reason] ?? 0) + 1;
            if ($reason === 'unknown_cost' || count($rows) >= 40) {
                continue;
            }
            $rows[] = $row;
        }
        fclose($fh);

        return [
            'path' => basename($path),
            'counts' => $counts,
            'rows' => $rows,
        ];
    }

    public function queue(string $flag): void
    {
        $dir = storage_path('app/pricing');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        file_put_contents($dir.'/'.$flag, date('c')."\n");
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function definitions(): array
    {
        return [
            'syntech' => [
                'label' => 'Syntech',
                'supplier_name' => (string) config('syntech.supplier_name', 'Syntech'),
                'dir' => (string) config('syntech.storage_dir', storage_path('app/syntech')),
                'feed' => 'feed.xml',
            ],
            'esquire' => [
                'label' => 'Esquire',
                'supplier_name' => (string) config('esquire.supplier_name', 'Esquire'),
                'dir' => (string) config('esquire.storage_dir', storage_path('app/esquire')),
                'feed' => 'feed.xml',
            ],
            'pinnacle' => [
                'label' => 'Pinnacle',
                'supplier_name' => (string) config('pinnacle.supplier_name', 'Pinnacle'),
                'dir' => (string) config('pinnacle.storage_dir', storage_path('app/pinnacle')),
                'feed' => 'feed.xml',
            ],
            'astrum' => [
                'label' => 'Astrum',
                'supplier_name' => 'Astrum',
                'dir' => (string) config('astrum.storage_dir', storage_path('app/astrum')),
                'feed' => null,
                'api' => true,
            ],
            'miro' => [
                'label' => 'MiRO',
                'supplier_name' => (string) config('miro.supplier_name', 'MiRO'),
                'dir' => (string) config('miro.storage_dir', storage_path('app/miro')),
                'feed' => null,
                'csv' => true,
            ],
        ];
    }

    /**
     * @return array{ran_at: ?string, result: string, updated: ?int, summary: string}
     */
    private function readReport(string $path): array
    {
        if (! is_file($path)) {
            return ['ran_at' => null, 'result' => 'no report', 'updated' => null, 'summary' => ''];
        }
        $text = (string) file_get_contents($path);
        $ran = null;
        if (preg_match('/\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+\-]\d{2}:\d{2})?/', $text, $match)) {
            $ran = $match[0];
        }
        $updated = null;
        if (preg_match('/\{.*\}/s', $text, $jsonMatch)) {
            $json = json_decode($jsonMatch[0], true);
            if (is_array($json)) {
                if (isset($json['updated'])) {
                    $updated = (int) $json['updated'];
                } elseif (isset($json['stock_changed'])) {
                    $updated = (int) $json['stock_changed'];
                }
            }
        }
        $result = 'ok';
        if (preg_match('/ERROR|ABORTED|safety stop/i', $text)) {
            $result = 'stopped';
        } elseif (str_contains($text, 'DRY RUN')) {
            $result = 'dry-run';
        }
        $summary = trim(strtok($text, "\n") ?: '');
        if (strlen($summary) > 180) {
            $summary = substr($summary, 0, 180).'…';
        }

        return ['ran_at' => $ran, 'result' => $result, 'updated' => $updated, 'summary' => $summary];
    }

    /**
     * @param  array<string, mixed>  $def
     * @return array{label: string, hours: ?float}
     */
    private function feedAge(array $def): array
    {
        if (! empty($def['api'])) {
            return ['label' => 'Live API (no file)', 'hours' => null];
        }
        $dir = (string) $def['dir'];
        if (! empty($def['csv'])) {
            $files = glob($dir.'/*.csv') ?: [];
            if ($files === []) {
                return ['label' => 'No CSV dropped', 'hours' => null];
            }
            usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
            $hours = (time() - filemtime($files[0])) / 3600;

            return ['label' => $this->ageLabel($hours), 'hours' => round($hours, 1)];
        }
        $path = $dir.'/'.($def['feed'] ?? 'feed.xml');
        if (! is_file($path)) {
            return ['label' => 'No cached feed', 'hours' => null];
        }
        $hours = (time() - filemtime($path)) / 3600;

        return ['label' => $this->ageLabel($hours), 'hours' => round($hours, 1)];
    }

    private function ageLabel(float $hours): string
    {
        if ($hours < 1) {
            return round($hours * 60).' min';
        }
        if ($hours < 48) {
            return round($hours, 1).' h';
        }

        return round($hours / 24, 1).' days';
    }

    private function latestImportReport(string $dir): ?string
    {
        $files = glob($dir.'/import_new_report_*.csv') ?: [];
        if ($files === []) {
            return null;
        }
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));

        return date('c', filemtime($files[0]));
    }

    private function staleForSupplier(string $name): int
    {
        if (! Schema::hasTable('products') || ! Schema::hasColumn('products', 'last_synced_at')) {
            return 0;
        }

        return $this->staleQuery()->where('supplier_name', $name)->count();
    }

    private function staleQuery()
    {
        $before = now()->subDays(7);

        return Product::query()->where(function ($query) use ($before) {
            $query->whereNull('last_synced_at')->orWhere('last_synced_at', '<', $before);
        });
    }
}

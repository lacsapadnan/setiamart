<?php

namespace App\Console\Commands;

use App\Services\CostPriceService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class FillSellCostPrice extends Command
{
    protected $signature = 'sells:fill-cost-price
        {--from= : First sale date, Y-m-d}
        {--to= : Last sale date, Y-m-d}
        {--product= : Only this product id}
        {--dry-run : Show the effect without saving}';

    protected $description = 'Fill sell_details.cost_price from the purchase history. Safe to run again after a purchase price is corrected';

    public function handle(CostPriceService $costPrices): int
    {
        if (! Carbon::hasFormat((string) $this->option('from'), 'Y-m-d') || ! Carbon::hasFormat((string) $this->option('to'), 'Y-m-d')) {
            $this->error('Isi --from dan --to dengan format Y-m-d.');

            return self::FAILURE;
        }

        $from = Carbon::parse($this->option('from'))->startOfDay();
        $to = Carbon::parse($this->option('to'))->endOfDay();
        $productId = $this->option('product');
        $history = $costPrices->history($productId ? [(int) $productId] : null);

        $months = [];
        $lines = $changed = $untraced = 0;

        DB::table('sells')->whereBetween('created_at', [$from, $to])->where('status', '!=', 'draft')->select('id')
            ->chunkById(1000, function ($sells) use ($costPrices, $history, $productId, &$months, &$lines, &$changed, &$untraced) {
                $rows = DB::table('sell_details as sd')
                    ->join('sells as s', 's.id', '=', 'sd.sell_id')
                    ->join('products as p', 'p.id', '=', 'sd.product_id')
                    ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
                    ->whereIn('sd.sell_id', $sells->pluck('id'))
                    ->when($productId, fn ($query) => $query->where('sd.product_id', $productId))
                    ->select('sd.id', 'sd.product_id', 'sd.cost_price', 's.created_at', 's.status', 'w.isOutOfTown', 'p.lastest_price_eceran', 'p.lastest_price_eceran_out_of_town')
                    ->selectRaw(CostPriceService::ECERAN_SQL.' as eceran')
                    ->selectRaw(CostPriceService::COST_SQL.' as old_cost')
                    ->get();

                $updates = [];
                foreach ($rows as $row) {
                    $cost = $costPrices->costAt($history[$row->product_id] ?? [], (bool) $row->isOutOfTown, $row->created_at);
                    $untraced += $cost === null ? 1 : 0;
                    $cost = number_format($cost ?? $costPrices->currentCost($row, (bool) $row->isOutOfTown), 4, '.', '');
                    $lines++;

                    if ($row->cost_price === null || number_format((float) $row->cost_price, 4, '.', '') !== $cost) {
                        $updates[$cost][] = $row->id;
                        $changed++;
                    }
                    if ($row->status === 'lunas') {
                        $month = substr($row->created_at, 0, 7);
                        $months[$month] ??= [0, 0];
                        $months[$month][0] += $row->eceran * $row->old_cost;
                        $months[$month][1] += $row->eceran * $cost;
                    }
                }

                if (! $this->option('dry-run') && $updates) {
                    DB::transaction(function () use ($updates) {
                        foreach ($updates as $cost => $ids) {
                            DB::table('sell_details')->whereIn('id', $ids)->update(['cost_price' => $cost]);
                        }
                    });
                }
            });

        ksort($months);
        $format = fn ($value) => number_format($value, 0, ',', '.');
        $this->table(['Bulan', 'HPP sebelum', 'HPP sesudah', 'Selisih'], array_map(
            fn ($month, $cogs) => [$month, $format($cogs[0]), $format($cogs[1]), $format($cogs[1] - $cogs[0])],
            array_keys($months), $months
        ));
        $this->info("Baris: {$format($lines)}, tanpa riwayat pembelian: {$format($untraced)}, ".($this->option('dry-run') ? 'akan diubah' : 'diubah').": {$format($changed)}");

        return self::SUCCESS;
    }
}

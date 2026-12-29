<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductReport;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class ProductReportController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $warehouses = Warehouse::all();
        $users = User::all();
        $products = Product::all();
        return view('pages.product.report', compact('warehouses', 'users', 'products'));
    }

    public function data(Request $request)
    {
        $role = auth()->user()->getRoleNames();
        $user_id = $request->input('user_id');
        $fromDate = $request->input('from_date') ?? now()->format('Y-m-d');
        $toDate = $request->input('to_date') ?? now()->format('Y-m-d');
        $for = $request->input('for');
        $product = $request->input('product');

        // Kolom dikualifikasi karena sorting kolom relasi menambahkan join.
        // whereBetween (bukan whereDate) supaya index created_at bisa dipakai.
        $query = ProductReport::with(['user:id,name', 'supplier:id,name', 'customer:id,name', 'product:id,name', 'warehouse:id,name'])
            ->whereBetween('product_reports.created_at', [
                Carbon::parse($fromDate)->startOfDay(),
                Carbon::parse($toDate)->endOfDay(),
            ]);

        if ($role->first() !== 'master') {
            $query->where('product_reports.user_id', auth()->user()->id)
                ->where('product_reports.warehouse_id', auth()->user()->warehouse_id);
        } else {
            if ($warehouse = $request->input('warehouse')) {
                $query->where('product_reports.warehouse_id', $warehouse);
            }
        }

        if ($user_id) {
            $query->where('product_reports.user_id', $user_id);
        }

        if ($for) {
            $query->where('product_reports.for', $for);
        }

        if ($product) {
            $query->where('product_reports.product_id', $product);
        }

        $totals = (clone $query)->toBase()->selectRaw("
            COALESCE(SUM(price * qty), 0) as nilai,
            COALESCE(SUM(CASE WHEN unit_type = 'DUS' THEN qty END), 0) as dus,
            COALESCE(SUM(CASE WHEN unit_type = 'PAK' THEN qty END), 0) as pak,
            COALESCE(SUM(CASE WHEN unit_type = 'ECERAN' THEN qty END), 0) as eceran
        ")->first();

        $query->select('product_reports.*')
            ->selectRaw('product_reports.qty as total_qty, product_reports.price * product_reports.qty as total_value');

        if (! $request->input('order')) {
            $query->orderBy('product_reports.created_at')->orderBy('product_reports.id');
        }

        // Server-side paging: hanya satu halaman yang dimuat ke memori, berapa pun rentang tanggalnya.
        return DataTables::of($query)
            ->orderColumn('total_value', 'product_reports.price * product_reports.qty $1')
            ->with([
                'totalNilai' => (float) $totals->nilai,
                'totalDus' => (float) $totals->dus,
                'totalPak' => (float) $totals->pak,
                'totalEceran' => (float) $totals->eceran,
            ])
            ->make(true);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        try {
            $productReport = ProductReport::findOrFail($id);

            // Check if user has permission to delete this record
            $userRoles = auth()->user()->getRoleNames();
            if ($userRoles->first() !== 'master') {
                // Non-master users can only delete their own records from their warehouse
                if (
                    $productReport->user_id !== auth()->user()->id ||
                    $productReport->warehouse_id !== auth()->user()->warehouse_id
                ) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Anda tidak memiliki izin untuk menghapus data ini'
                    ], 403);
                }
            }

            $productReport->delete();

            return response()->json([
                'success' => true,
                'message' => 'Data laporan produk berhasil dihapus'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat menghapus data: ' . $e->getMessage()
            ], 500);
        }
    }
}

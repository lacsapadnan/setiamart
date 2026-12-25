<?php

namespace App\Http\Controllers;

use App\Models\Settlement;
use App\Models\TreasuryMutation;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashflowService;
use App\Http\Requests\SettlementRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SettlementController extends Controller
{
    private CashflowService $cashflowService;

    public function __construct(CashflowService $cashflowService)
    {
        $this->cashflowService = $cashflowService;
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $warehouses = Warehouse::all();
        $roles = auth()->user()->roles->pluck('name')->implode(',');
        $cashiers = User::orderBy('id', 'asc')->get();
        return view('pages.settlement.index', compact('warehouses', 'roles', 'cashiers'));
    }

    public function data()
    {
        $settlements = Settlement::with('mutation', 'cashier', 'cashflow:id,settlement_id,description')->orderBy('id', 'desc')->get();
        return response()->json($settlements);
    }

    public function combinedData()
    {
        $combinedData = TreasuryMutation::with(['fromWarehouse', 'toWarehouse', 'inputCashier', 'outputCashier'])
            ->orderBy('input_date', 'desc')
            ->get()
            ->map(function ($mutation) {
                $settlement = Settlement::where('mutation_id', $mutation->id)->first();

                // Handle both old and new column names
                $totalReceived = 0;
                $outstanding = 0;

                if ($settlement) {
                    $totalReceived = $settlement->total_received ?? 0;
                    $outstanding = $settlement->outstanding ?? 0;

                    // If outstanding is 0 or not calculated properly, recalculate
                    if ($outstanding == 0 && $totalReceived > 0) {
                        $outstanding = (float)$mutation->amount - (float)$totalReceived;
                    }
                }

                return [
                    'id' => $mutation->id,
                    'input_date' => $mutation->input_date,
                    'from_warehouse' => $mutation->fromWarehouse->name,
                    'output_cashier' => $mutation->outputCashier->name,
                    'from_treasury' => $mutation->from_treasury,
                    'description' => $mutation->description,
                    'amount' => (float)$mutation->amount,
                    'total_received' => (float)$totalReceived,
                    'outstanding' => (float)$outstanding,
                ];
            });

        return response()->json($combinedData);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('pages.settlement.all-data');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        DB::beginTransaction();

        try {
            $inputRequests = $request->input('requests');

            if (empty($inputRequests)) {
                return response()->json(['error' => 'No requests to process'], 400);
            }

            foreach ($inputRequests as $inputRequest) {
                if (!isset($inputRequest['mutation_id']) || !isset($inputRequest['total_received'])) {
                    DB::rollBack();
                    return response()->json(['error' => 'Invalid input format'], 400);
                }

                $mutationId = $inputRequest['mutation_id'];
                $mutation = TreasuryMutation::lockForUpdate()->find($mutationId);

                if (!$mutation) {
                    DB::rollBack();
                    return response()->json(['error' => 'Mutation not found for mutation_id ' . $mutationId], 404);
                }

                // Amount received in this payment (not cumulative), same as actionStore
                $totalReceived = (float) $inputRequest['total_received'];
                $mutationAmount = (float) $mutation->amount;
                $existingTotalReceived = (float) Settlement::where('mutation_id', $mutationId)->sum('total_received');
                $remaining = $mutationAmount - $existingTotalReceived;

                if ($totalReceived <= 0 || $totalReceived > $remaining) {
                    DB::rollBack();
                    return response()->json([
                        'error' => 'Jumlah untuk mutasi #' . $mutationId . ' harus lebih dari 0 dan maksimal Rp ' . number_format($remaining, 0, ',', '.'),
                    ], 422);
                }

                Settlement::create([
                    'mutation_id' => $mutationId,
                    'cashier_id' => $mutation->output_cashier,
                    'total_received' => $totalReceived,
                    'outstanding' => $remaining - $totalReceived,
                    'to_treasury' => $mutation->from_treasury,
                ]);

                $this->cashflowService->handleSettlement(
                    warehouseId: (int) $mutation->from_warehouse,
                    description: 'Settlement - ' . $mutation->from_treasury,
                    totalReceived: $totalReceived,
                    outputCashier: (int) $mutation->output_cashier
                );
            }

            DB::commit();

            return response()->json(['message' => 'Settlements created successfully'], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error in store method: ' . $e->getMessage());
            return response()->json(['error' => 'An error occurred while processing the request'], 500);
        }
    }

    public function actionStore(SettlementRequest $request)
    {

        DB::beginTransaction();

        try {
            // Find the mutation record with proper error handling
            $mutation = TreasuryMutation::find($request->mutation_id);

            if (!$mutation) {
                return redirect()->back()->withErrors(['error' => 'Mutasi treasury tidak ditemukan.']);
            }

            // Validate that the mutation amount is available
            if (!$mutation->amount || !is_numeric($mutation->amount)) {
                return redirect()->back()->withErrors(['error' => 'Jumlah mutasi tidak valid.']);
            }

            // Use the amount from request as the total received
            $totalReceived = (float) $request->amount;
            $mutationAmount = (float) $mutation->amount;

            // Validate that total received doesn't exceed mutation amount
            if ($totalReceived > $mutationAmount) {
                return redirect()->back()->withErrors(['error' => 'Total yang diterima tidak boleh melebihi jumlah mutasi.']);
            }

            // Check total existing settlements for this mutation
            $existingTotalReceived = Settlement::where('mutation_id', $request->mutation_id)
                ->sum('total_received');

            // Check if new settlement would exceed mutation amount
            // if (($existingTotalReceived + $totalReceived) > $mutationAmount) {
            //     $remainingAmount = $mutationAmount - $existingTotalReceived;
            //     return redirect()->back()->withErrors([
            //         'error' => 'Total jumlah settlement akan melebihi jumlah mutasi. Sisa jumlah yang harus diselesaikan: Rp ' . number_format($remainingAmount, 0, ',', '.')
            //     ]);
            // }

            // Calculate outstanding after this settlement
            $newTotalReceived = $existingTotalReceived + $totalReceived;
            $outstanding = $mutationAmount - $newTotalReceived;

            $settlement = new Settlement();
            $settlement->mutation_id = $request->mutation_id;
            $settlement->cashier_id = $request->output_cashier;
            $settlement->total_received = $totalReceived;
            $settlement->outstanding = $outstanding;
            $settlement->to_treasury = $request->from_treasury;
            $settlement->save();

            // Use injected service with error handling
            if ($totalReceived > 0) {
                $this->cashflowService->handleSettlement(
                    warehouseId: (int) $request->from_warehouse,
                    description: $request->description ?? 'Settlement - ' . $mutation->from_treasury,
                    totalReceived: $totalReceived,
                    outputCashier: (int) $request->output_cashier,
                    settlementId: $settlement->id
                );
            }

            DB::commit();

            return redirect()->route('settlement.index')->with('success', 'Settlement berhasil dibuat');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error in actionStore method: ' . $e->getMessage(), [
                'request_data' => $request->all(),
                'stack_trace' => $e->getTraceAsString()
            ]);

            return redirect()->back()->withErrors(['error' => 'Terjadi kesalahan saat memproses settlement. Silakan coba lagi.']);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        abort(404);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        abort(404);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        abort(404);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $settlement = Settlement::findOrFail($id);

        DB::transaction(function () use ($settlement) {
            $settlement->cashflow?->delete();
            $settlement->delete();
        });

        return redirect()->back()->with('success', 'Settlement berhasil dihapus');
    }

    public function serverSide(Request $request)
    {
        $draw = $request->input('draw');
        $start = $request->input('start');
        $length = $request->input('length');
        $searchValue = $request->input('search.value');

        // Sum of every settlement on a mutation; fully settled mutations drop off the list
        $settledSql = '(select coalesce(sum(total_received), 0) from settlements where settlements.mutation_id = treasury_mutations.id)';

        // Base query
        $query = TreasuryMutation::with(['fromWarehouse', 'toWarehouse', 'inputCashier', 'outputCashier'])
            ->select('treasury_mutations.*')
            ->selectRaw("{$settledSql} as settled_total")
            ->whereRaw("treasury_mutations.amount > {$settledSql}")
            ->orderBy('input_date', 'desc');

        // Get total records (outstanding only, before search and date filter)
        $totalRecords = $query->count();

        $request->validate([
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date',
        ]);

        if ($request->filled('from_date')) {
            $query->whereDate('input_date', '>=', $request->input('from_date'));
        }

        if ($request->filled('to_date')) {
            $query->whereDate('input_date', '<=', $request->input('to_date'));
        }

        // Apply search if provided
        if (!empty($searchValue)) {
            $query->where(function ($q) use ($searchValue) {
                $q->where('input_date', 'like', "%{$searchValue}%")
                    ->orWhere('from_treasury', 'like', "%{$searchValue}%")
                    ->orWhere('amount', 'like', "%{$searchValue}%")
                    ->orWhereHas('fromWarehouse', function ($warehouse) use ($searchValue) {
                        $warehouse->where('name', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('outputCashier', function ($cashier) use ($searchValue) {
                        $cashier->where('name', 'like', "%{$searchValue}%");
                    });
            });
        }

        $filteredRecords = $query->count();

        // Apply pagination
        $mutations = $query->skip($start)->take($length)->get();

        // Transform data
        $data = $mutations->map(function ($mutation) {
            $totalReceived = (float) $mutation->settled_total;
            $outstanding = (float) $mutation->amount - $totalReceived;

            return [
                'id' => $mutation->id,
                'input_date' => $mutation->input_date,
                'from_warehouse' => $mutation->fromWarehouse->name,
                'output_cashier' => $mutation->outputCashier->name,
                'from_treasury' => $mutation->from_treasury,
                'description' => $mutation->description,
                'amount' => (float)$mutation->amount,
                'total_received' => (float)$totalReceived,
                'outstanding' => (float)$outstanding,
            ];
        });

        return response()->json([
            'draw' => intval($draw),
            'recordsTotal' => $totalRecords,
            'recordsFiltered' => $filteredRecords,
            'data' => $data
        ]);
    }
}

<?php

namespace App\Http\Middleware;

use App\Http\Controllers;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks the permission of every signed-in route, so hiding a menu is not the only protection.
 * A route that is missing from the map is refused: add new controller methods here.
 */
class AuthorizeRoute
{
    /** For methods every signed-in user may call, or that already check permissions themselves. */
    private const ANYONE = '*';

    private const STOCK_LOOKUP = 'baca inventory|baca pindah stok|simpan pindah stok|update pindah stok|baca penjualan|simpan penjualan|update penjualan|baca draft|baca pembelian|simpan pembelian|update pembelian|simpan retur';

    public const PRODUCT_LOOKUP = 'baca produk|baca laporan|baca penjualan|baca pembelian|simpan pembelian|update pembelian|baca penerimaan barang|simpan penerimaan barang|update penerimaan barang';

    /**
     * Controller => permission (any of, separated by "|") => methods.
     * Permission names follow the menus and buttons that lead to each method.
     */
    private const MAP = [
        // Master data
        Controllers\BankController::class => [
            'baca bank' => ['index', 'data'],
            'simpan bank' => ['store'],
            'update bank' => ['edit', 'update'],
            'hapus bank' => ['destroy'],
        ],
        Controllers\SupplierController::class => [
            'baca supplier' => ['index', 'data'],
            'simpan supplier' => ['store'],
            'update supplier' => ['edit', 'update'],
            'hapus supplier' => ['destroy'],
            'import supplier' => ['import', 'download'],
        ],
        Controllers\CustomerController::class => [
            'baca customer' => ['index', 'data'],
            'simpan customer' => ['store'],
            'update customer' => ['edit', 'update'],
            'hapus customer' => ['destroy'],
            'import customer' => ['import', 'download'],
        ],
        Controllers\WarehouseController::class => [
            'baca cabang' => ['index'],
            'simpan cabang' => ['store'],
            'update cabang' => ['edit', 'update'],
            'hapus cabang' => ['destroy'],
        ],
        Controllers\EmployeeController::class => [
            'baca karyawan' => ['index', 'data'],
            'simpan karyawan' => ['store'],
            'update karyawan' => ['edit', 'update', 'toggleActive'],
            'hapus karyawan' => ['destroy'],
        ],
        Controllers\ProductController::class => [
            'baca produk' => ['index', 'data', 'category', 'export', 'generateBarcodePDF', 'downloadBarcodePDF', 'listBarcodePDFs'],
            self::PRODUCT_LOOKUP => ['dataSearch', 'select2Search'],
            'simpan produk' => ['store'],
            'update produk' => ['edit', 'update'],
            'hapus produk' => ['destroy', 'deleteBarcodePDF'],
            'import produk' => ['import', 'download'],
        ],

        // Users and access
        Controllers\UserController::class => [
            'baca user' => ['index', 'data'],
            'simpan user' => ['store'],
            'update user' => ['edit', 'update'],
            'hapus user' => ['destroy'],
            self::ANYONE => ['password', 'passwordUpdate'], // own password only
        ],
        Controllers\RolePermissionController::class => [
            'baca role' => ['index', 'data'],
            'simpan role' => ['store'],
            'update role' => ['edit', 'update'],
            'hapus role' => ['destroy'],
        ],
        Controllers\PermissionController::class => [
            'baca permission' => ['index', 'data'],
            'simpan permission' => ['store'],
            'update permission' => ['edit', 'update'],
            'hapus permission' => ['destroy'],
        ],

        // Sales
        Controllers\SellController::class => [
            'baca penjualan' => ['index', 'data', 'exportExcel'],
            'baca penjualan|baca retur|baca piutang' => ['show'],
            'print penjualan|baca penjualan|simpan penjualan' => ['print'],
            'simpan penjualan' => ['create', 'store', 'addCart', 'updateCartQuantity', 'destroyCart'],
            'update penjualan' => ['edit', 'update'],
            'hapus penjualan' => ['destroy'],
            'baca piutang' => ['credit'],
            'bayar piutang' => ['payCredit'],
            'baca piutang|baca hutang' => ['dataCredit'],
            'baca penjualan|simpan penjualan|update penjualan' => ['checkCustomerStatus', 'validateMasterPassword'],
        ],
        Controllers\SellDraftController::class => [
            'baca draft' => ['index', 'data'],
            'simpan penjualan|update penjualan' => ['create', 'store', 'show', 'edit', 'update', 'destroy', 'addCart', 'updateCartQuantity', 'destroyCart'],
        ],
        Controllers\SellReturController::class => [
            'baca retur' => ['index', 'data', 'dataDetail', 'show', 'print', 'dataSell', 'viewReturnPenjualan'],
            'baca retur|baca penjualan' => ['dataBySaleId'],
            'simpan retur' => ['create', 'store', 'addCart', 'updateCartQuantity', 'destroyCart', 'getAvailableReturnQuantities'],
            'simpan retur|update retur' => ['edit', 'update', 'konfirmReturn'],
            'hapus retur' => ['destroy'],
        ],

        // Purchases
        Controllers\PurchaseController::class => [
            'baca pembelian' => ['index', 'data'],
            'baca pembelian|baca retur|baca hutang' => ['show'],
            'simpan pembelian' => ['create', 'store', 'receiptsForCart', 'availableDeductions', 'addCartFromReceipt'],
            'simpan pembelian|update pembelian' => ['addCart', 'updateCartQuantity', 'destroyCart'],
            'update pembelian' => ['edit', 'update'],
            'hapus pembelian' => ['destroy'],
            'baca hutang' => ['debt'],
            'bayar hutang' => ['payDebtPage', 'payDebt'],
            'baca hutang|baca piutang' => ['dataDebt'],
        ],
        Controllers\PurchaseDraftController::class => [
            'baca pembelian|simpan pembelian|baca draft' => ['index', 'data'],
            'simpan pembelian|update pembelian' => ['create', 'store', 'show', 'edit', 'update', 'destroy', 'addCart', 'updateCartQuantity', 'destroyCart'],
        ],
        Controllers\PurchaseReturController::class => [
            'baca retur' => ['index', 'data', 'dataDetail', 'show', 'print', 'dataPurchase', 'viewReturnPembelian'],
            'baca retur|baca pembelian' => ['dataByPurchaseId'],
            'simpan retur' => ['create', 'store', 'addCart', 'updateCartQuantity', 'destroyCart', 'getAvailableReturnQuantities'],
            'simpan retur|update retur' => ['edit', 'update', 'konfirmReturnPembelian'],
            'hapus retur' => ['destroy'],
        ],

        // Stock
        Controllers\InventoryController::class => [
            'baca inventory' => ['index', 'data', 'show', 'exportData'],
            self::STOCK_LOOKUP => ['dataAll'],
            'simpan inventory' => ['create', 'store'],
            'update inventory' => ['edit', 'update'],
            'hapus inventory' => ['destroy'],
            self::ANYONE => ['lowStock', 'lowStockPage'], // navbar bell and its page, limited to the user's branch
        ],
        Controllers\SendStockController::class => [
            'baca pindah stok' => ['index', 'data', 'show', 'print'],
            'simpan pindah stok' => ['create', 'store', 'addCart', 'updateCartQuantity', 'destroyCart'],
            'update pindah stok' => ['edit', 'update'],
            'hapus pindah stok' => ['destroy'],
        ],
        Controllers\SendStockDraftController::class => [
            'baca pindah stok' => ['index', 'data', 'show'],
            'simpan pindah stok|update pindah stok' => ['store', 'edit', 'update', 'destroy', 'complete', 'addToExistingDraft', 'addCart', 'updateCartQuantity', 'destroyCart'],
        ],
        Controllers\GoodsReceiptController::class => [
            self::ANYONE => ['index', 'data', 'show', 'create', 'store', 'edit', 'update', 'destroy'], // checked in routes/web.php
        ],

        // Cash
        Controllers\KasController::class => [
            'baca kas' => ['index', 'data', 'income', 'expense'],
            'simpan kas' => ['store'],
            'update kas' => ['edit', 'update'],
            'hapus kas' => ['destroy'],
        ],
        Controllers\KasIncomeItemController::class => [
            'baca item pendapatan kas' => ['index', 'data'],
            'simpan item pendapatan kas' => ['store'],
            'update item pendapatan kas' => ['update'],
            'hapus item pendapatan kas' => ['destroy'],
        ],
        Controllers\KasExpenseItemController::class => [
            'baca item pengeluaran kas' => ['index', 'data'],
            'simpan item pengeluaran kas' => ['store'],
            'update item pengeluaran kas' => ['update'],
            'hapus item pengeluaran kas' => ['destroy'],
        ],
        Controllers\TreasuryMutationController::class => [
            'baca mutasi' => ['index', 'data', 'edit', 'update'], // edit and update always answer 404
            'simpan mutasi' => ['store'],
            'hapus mutasi kas' => ['destroy'],
        ],
        Controllers\SettlementController::class => [
            'baca settlement' => ['index', 'data', 'combinedData', 'serverSide', 'create', 'show', 'edit', 'update'], // create is the settlement list; show, edit and update always answer 404
            'simpan settlement' => ['store', 'actionStore'],
            'hapus settlement' => ['destroy'],
        ],

        // Reports
        Controllers\ReportController::class => [
            'baca laporan' => ['index', 'data', 'liveData', 'summary', 'export'],
            'hapus laporan' => ['destroy'],
        ],
        Controllers\ProductReportController::class => [
            self::PRODUCT_LOOKUP => ['index', 'data'],
        ],
        Controllers\IncomeStatementController::class => [
            'baca laba rugi' => ['index', 'data', 'clearCache'],
        ],
        Controllers\ActivityLogController::class => [
            'baca activity log' => ['index', 'data', 'getLogNames', 'getSubjectTypes', 'show'],
            'hapus activity log' => ['destroy'],
        ],
        Controllers\BackupController::class => [
            'backup database' => ['backupDatabase'],
        ],

        // Employees
        Controllers\AttendanceController::class => [
            self::ANYONE => ['index', 'getTodayStatus'], // own attendance, or the admin page with "kelola absensi"
            'baca absensi' => ['recap', 'data'],
            'kelola absensi' => ['create', 'checkIn', 'checkOut', 'startBreak', 'endBreak'],
            'update absensi' => ['edit', 'update'],
            'hapus absensi' => ['destroy'],
        ],
        Controllers\CashAdvanceController::class => [
            'baca kasbon' => ['index', 'data', 'show'],
            'simpan kasbon' => ['create', 'store'],
            'update kasbon' => ['edit', 'update'],
            'hapus kasbon' => ['destroy'],
            'approve kasbon' => ['approve', 'reject'],
        ],
        Controllers\Api\CashAdvanceController::class => [
            'baca gaji|simpan gaji|update gaji' => ['getAvailableDeductions'],
        ],
        Controllers\SalaryController::class => [
            'baca gaji' => ['index', 'data', 'show'],
            'simpan gaji' => ['create', 'store'],
            'update gaji' => ['edit', 'update'],
            'hapus gaji' => ['destroy'],
            'approve gaji' => ['approve', 'calculate', 'markPaid'],
        ],
        Controllers\SalarySettingController::class => [
            'baca gaji|simpan gaji|update gaji|hapus gaji' => ['index', 'data'],
            'simpan gaji' => ['create', 'store'],
            'update gaji' => ['edit', 'update'],
            'hapus gaji' => ['destroy'],
        ],
        Controllers\PaymentSettingController::class => [
            'baca pengaturan pembayaran' => ['index', 'create'],
            'simpan pengaturan pembayaran' => ['store'],
            'update pengaturan pembayaran' => ['edit', 'update', 'destroy'],
        ],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $permissions = self::permissionsFor($request->route()->getActionName());

        abort_if($permissions === null, 403);
        abort_unless($permissions === self::ANYONE || $request->user()->canAny(explode('|', $permissions)), 403);

        return $next($request);
    }

    /** The permissions for a "Controller@method" action, or null when it is not in the map. */
    public static function permissionsFor(string $action): ?string
    {
        [$controller, $method] = array_pad(explode('@', $action, 2), 2, '');

        foreach (self::MAP[$controller] ?? [] as $permissions => $methods) {
            if (in_array($method, $methods, true)) {
                return $permissions;
            }
        }

        return null;
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sells', function (Blueprint $table) {
            $table->string('keterangan', 100)->nullable()->after('status');
            // Not unique: historical data already contains duplicate order numbers.
            $table->index('order_number');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->unsignedInteger('min_stock')->nullable();
        });

        // With checks on, MySQL copies the whole table for each foreign key. The new columns are all NULL, so nothing needs checking.
        Schema::withoutForeignKeyConstraints(function () {
            Schema::table('cashflows', function (Blueprint $table) {
                $table->foreignId('kas_id')->nullable()->constrained('kas')->nullOnDelete();
                $table->foreignId('settlement_id')->nullable()->constrained('settlements')->nullOnDelete();
            });
        });

        // Kas and settlement cashflows have no payment method. The live table already allows NULL,
        // but a database built from these migrations does not.
        $paymentMethodRequired = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'cashflows')
            ->where('COLUMN_NAME', 'payment_method')
            ->where('IS_NULLABLE', 'NO')
            ->exists();
        if ($paymentMethodRequired) {
            DB::statement('ALTER TABLE cashflows MODIFY payment_method VARCHAR(255) NULL');
        }

        $this->linkByCreationTime(
            'kas',
            'kas_id',
            ['Kas Masuk', 'Kas Keluar'],
            '(c.`in` = p.amount OR c.`out` = p.amount OR c.description = p.description)'
        );
        $this->linkByCreationTime(
            'settlements',
            'settlement_id',
            ['Settlement'],
            'c.`in` = p.total_received'
        );
    }

    public function down(): void
    {
        Schema::table('cashflows', function (Blueprint $table) {
            $table->dropConstrainedForeignId('settlement_id');
            $table->dropConstrainedForeignId('kas_id');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('min_stock');
        });

        Schema::table('sells', function (Blueprint $table) {
            $table->dropIndex(['order_number']);
            $table->dropColumn('keterangan');
        });
    }

    /**
     * Link old rows to the cashflow created within 2 seconds of them, only when
     * neither side has another candidate. Matched in PHP because cashflows has
     * no index on created_at and the equivalent SQL join takes minutes.
     *
     * @param  list<string>  $cashflowFor
     */
    private function linkByCreationTime(string $table, string $column, array $cashflowFor, string $sanityCheck): void
    {
        $parentsBySecond = [];
        foreach (DB::table($table)->whereNotNull('created_at')->pluck('created_at', 'id') as $id => $createdAt) {
            $parentsBySecond[strtotime($createdAt)][] = $id;
        }

        $cashflows = DB::table('cashflows')
            ->whereIn('for', $cashflowFor)
            ->whereNotNull('created_at')
            ->pluck('created_at', 'id');

        $parentOf = [];
        $cashflowCount = [];
        foreach ($cashflows as $cashflowId => $createdAt) {
            $candidates = [];
            $second = strtotime($createdAt);
            for ($s = $second - 2; $s <= $second + 2; $s++) {
                array_push($candidates, ...($parentsBySecond[$s] ?? []));
            }
            foreach ($candidates as $parentId) {
                $cashflowCount[$parentId] = ($cashflowCount[$parentId] ?? 0) + 1;
            }
            if (count($candidates) === 1) {
                $parentOf[$cashflowId] = $candidates[0];
            }
        }

        $links = [];
        foreach ($parentOf as $cashflowId => $parentId) {
            if ($cashflowCount[$parentId] === 1) {
                $links[] = ['cashflow_id' => $cashflowId, 'parent_id' => $parentId];
            }
        }

        DB::statement('CREATE TEMPORARY TABLE tmp_cashflow_links (cashflow_id BIGINT UNSIGNED PRIMARY KEY, parent_id BIGINT UNSIGNED NOT NULL)');
        foreach (array_chunk($links, 5000) as $chunk) {
            DB::table('tmp_cashflow_links')->insert($chunk);
        }
        DB::statement(
            "UPDATE cashflows c
             JOIN tmp_cashflow_links l ON l.cashflow_id = c.id
             JOIN `{$table}` p ON p.id = l.parent_id
             SET c.`{$column}` = p.id
             WHERE {$sanityCheck}"
        );
        DB::statement('DROP TEMPORARY TABLE tmp_cashflow_links');
    }
};

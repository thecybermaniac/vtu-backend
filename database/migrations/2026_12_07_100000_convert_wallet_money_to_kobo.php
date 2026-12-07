<?php

use App\Support\Money;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Moves all wallet money from string/decimal naira columns to integer kobo.
 *
 *   users.balance (string naira)        → users.balance_kobo (bigint)
 *   users.points  (string)              → users.points       (integer)
 *   transactions.amount / balance_*     → *_kobo (bigint)
 *
 * Existing data is converted in place. Malformed legacy values are treated as
 * zero and logged, never silently kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── users ────────────────────────────────────────────────────────
        Schema::table('users', function (Blueprint $table) {
            $table->bigInteger('balance_kobo')->default(0)->after('avatar');
            $table->unsignedInteger('points_new')->default(0);
        });

        DB::table('users')->orderBy('id')->each(function ($user) {
            try {
                $kobo = Money::toKobo((string) ($user->balance ?? '0'));
            } catch (\InvalidArgumentException) {
                Log::warning("[kobo-migration] user {$user->id} had invalid balance '{$user->balance}', set to 0");
                $kobo = 0;
            }

            $points = is_numeric($user->points ?? null) ? max(0, (int) $user->points) : 0;

            DB::table('users')->where('id', $user->id)->update([
                'balance_kobo' => $kobo,
                'points_new'   => $points,
            ]);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['balance', 'points']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->renameColumn('points_new', 'points');
        });

        // ── transactions ─────────────────────────────────────────────────
        Schema::table('transactions', function (Blueprint $table) {
            $table->bigInteger('amount_kobo')->nullable()->after('category');
            $table->bigInteger('balance_before_kobo')->nullable()->after('amount_kobo');
            $table->bigInteger('balance_after_kobo')->nullable()->after('balance_before_kobo');
        });

        $int = match (DB::getDriverName()) {
            'mysql', 'mariadb' => 'SIGNED',
            'pgsql'            => 'BIGINT',
            default            => 'INTEGER',
        };

        DB::statement(
            "UPDATE transactions SET
                amount_kobo         = CAST(ROUND(amount * 100) AS {$int}),
                balance_before_kobo = CAST(ROUND(balance_before * 100) AS {$int}),
                balance_after_kobo  = CAST(ROUND(balance_after * 100) AS {$int})"
        );

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['amount', 'balance_before', 'balance_after']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->bigInteger('amount_kobo')->nullable(false)->change();
            $table->bigInteger('balance_before_kobo')->nullable(false)->change();
            $table->bigInteger('balance_after_kobo')->nullable(false)->change();
        });

        // Last line of defence: the database itself refuses a negative balance.
        // (SQLite cannot ADD CONSTRAINT after creation; the WalletService check
        // still protects it there, which only matters for tests.)
        if (in_array(DB::getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
            DB::statement(
                'ALTER TABLE users ADD CONSTRAINT users_balance_kobo_non_negative CHECK (balance_kobo >= 0)'
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_balance_kobo_non_negative');
        } elseif (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE users DROP CHECK users_balance_kobo_non_negative');
        }

        Schema::table('transactions', function (Blueprint $table) {
            $table->decimal('amount', 10, 2)->nullable();
            $table->decimal('balance_before', 10, 2)->nullable();
            $table->decimal('balance_after', 10, 2)->nullable();
        });

        DB::table('transactions')->orderBy('id')->each(function ($t) {
            DB::table('transactions')->where('id', $t->id)->update([
                'amount'         => Money::toNaira((int) $t->amount_kobo),
                'balance_before' => Money::toNaira((int) $t->balance_before_kobo),
                'balance_after'  => Money::toNaira((int) $t->balance_after_kobo),
            ]);
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['amount_kobo', 'balance_before_kobo', 'balance_after_kobo']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('balance')->default('0');
            $table->string('points_old')->default('0');
        });

        DB::table('users')->orderBy('id')->each(function ($u) {
            DB::table('users')->where('id', $u->id)->update([
                'balance'    => Money::toNaira((int) $u->balance_kobo),
                'points_old' => (string) $u->points,
            ]);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['balance_kobo', 'points']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->renameColumn('points_old', 'points');
        });
    }
};

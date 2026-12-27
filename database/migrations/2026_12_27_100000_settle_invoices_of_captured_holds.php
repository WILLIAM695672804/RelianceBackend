<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Factures réglées par libération du séquestre avant le 27 décembre 2026 : le technicien était payé
 * mais la facture restait « impayée », donc réglable une seconde fois.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("UPDATE invoices SET status = 'paid' WHERE status = 'unpaid' AND EXISTS (
            SELECT 1 FROM holds WHERE holds.reason = 'invoice:' || invoices.id AND holds.status = 'captured')");
    }

    public function down(): void
    {
    }
};

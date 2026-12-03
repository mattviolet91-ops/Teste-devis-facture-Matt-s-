<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Devis préparé depuis un métré : lien vers le métré, et choix d'imprimer ses surfaces
 * en annexe du PDF. Simple ajout de colonnes : les devis existants ne changent pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->foreignId('measurement_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('measurement_annex')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('measurement_id');
            $table->dropColumn('measurement_annex');
        });
    }
};

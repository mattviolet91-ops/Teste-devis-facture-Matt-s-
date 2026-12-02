<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remise d'une ligne en euros (montant HT, en centimes) en plus de la remise en %.
 * Simple ajout de colonne : les lignes existantes gardent 0, rien ne change pour elles.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_lines', function (Blueprint $table) {
            $table->bigInteger('discount_amount')->default(0)->after('discount_percent');
        });
    }

    public function down(): void
    {
        Schema::table('document_lines', function (Blueprint $table) {
            $table->dropColumn('discount_amount');
        });
    }
};

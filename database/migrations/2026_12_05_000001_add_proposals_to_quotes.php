<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plusieurs propositions pour le même travail (méthodes différentes) : les devis d'un même
 * groupe sont envoyés ensemble et le client en choisit un. Simple ajout de colonnes :
 * les devis existants ne changent pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->string('proposal_group', 36)->nullable()->index();
            $table->string('proposal_label', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropIndex(['proposal_group']);
            $table->dropColumn(['proposal_group', 'proposal_label']);
        });
    }
};

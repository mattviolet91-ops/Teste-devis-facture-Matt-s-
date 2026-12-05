<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plusieurs personnes sur un même rendez-vous ou chantier : la personne principale reste
 * interventions.user_id ; les autres personnes présentes sont ici. Les éléments existants
 * gardent leur seule personne.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intervention_user', function (Blueprint $table) {
            $table->foreignId('intervention_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['intervention_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intervention_user');
    }
};

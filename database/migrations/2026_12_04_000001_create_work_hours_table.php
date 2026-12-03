<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Heures passées sur un chantier, par personne, avec le coût horaire de la personne au
 * moment de la saisie (un taux changé plus tard ne réécrit pas les chantiers passés).
 * Nouvelle table : rien d'existant n'est modifié.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->date('worked_on')->index();
            // Personne de Réglages → Main d'œuvre (clé), et son nom au moment de la saisie.
            $table->string('person_key', 40)->nullable();
            $table->string('person_name', 120);
            $table->decimal('hours', 6, 2);
            // Coût d'une heure (centimes, HT), au moment de la saisie ; vide si non renseigné.
            $table->unsignedInteger('hourly_cost')->nullable();
            $table->string('note', 160)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_hours');
    }
};

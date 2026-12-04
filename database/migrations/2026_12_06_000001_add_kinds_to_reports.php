<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rapports : en plus du rapport d'intervention, rapport de vérification, certificat
 * d'entretien / de travaux (numéroté) et procès-verbal de réception signé par le client.
 * Les rapports existants restent des rapports d'intervention.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->string('kind', 20)->default('intervention')->after('id')->index();
            $table->string('number', 40)->nullable()->unique()->after('kind');
            // Points contrôlés, opérations, réserves, signature… selon le type.
            $table->json('details')->nullable()->after('recommendations');
        });

        if (! DB::table('number_sequences')->where('type', 'certificate')->exists()) {
            DB::table('number_sequences')->insert([
                'type' => 'certificate', 'prefix' => 'CERT', 'next_number' => 1, 'padding' => 4,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('number_sequences')->where('type', 'certificate')->delete();
        Schema::table('reports', function (Blueprint $table) {
            $table->dropUnique(['number']);
            $table->dropIndex(['kind']);
            $table->dropColumn(['kind', 'number', 'details']);
        });
    }
};

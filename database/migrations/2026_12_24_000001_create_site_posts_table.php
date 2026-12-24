<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chantiers publiés sur le site internet (rubrique « Réalisations ») : photos, travaux,
 * notes de l'artisan, texte de la page et suivi de l'article WordPress.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worksite_id')->nullable()->constrained()->nullOnDelete();
            $table->string('work_type', 120);
            $table->string('city', 120);
            $table->string('postal_code', 10)->nullable();
            // Premier jour du mois des travaux (« décembre 2026 » dans le titre).
            $table->date('work_month')->nullable();
            $table->text('notes')->nullable();
            $table->string('title', 200)->nullable();
            // [{heading, text}] : intertitres et paragraphes de la page.
            $table->json('sections')->nullable();
            $table->string('excerpt', 300)->nullable();
            // [{photo_id, path, thumb, category, media_id, media_url}] dans l'ordre de la page.
            $table->json('images')->nullable();
            $table->unsignedBigInteger('wp_post_id')->nullable();
            $table->string('wp_link', 500)->nullable();
            // draft (brouillon sur le site) ou publish (en ligne) ; vide tant que rien n'est envoyé.
            $table->string('wp_status', 20)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->unsignedInteger('ai_input_tokens')->default(0);
            $table->unsignedInteger('ai_output_tokens')->default(0);
            // Coût de la rédaction par l'IA, en dollars, cumulé.
            $table->decimal('ai_cost', 8, 4)->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_posts');
    }
};

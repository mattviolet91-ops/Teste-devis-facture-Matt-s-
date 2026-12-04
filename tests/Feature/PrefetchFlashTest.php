<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Pages téléchargées en arrière-plan (mode hors réseau) : le message après un enregistrement n'est pas perdu. */
class PrefetchFlashTest extends TestCase
{
    use RefreshDatabase;

    public function test_background_download_keeps_the_message_for_the_page_shown_next(): void
    {
        $this->actingAs($this->admin());
        $this->post(route('measurements.store'), ['title' => 'Essai', 'margin' => '10'])->assertSessionHas('status', 'Métré enregistré.');

        // Téléchargement en arrière-plan entre l'enregistrement et la page suivante : sans le message.
        $this->get(route('dashboard'), ['X-Prefetch' => '1'])->assertOk()->assertDontSee('Métré enregistré.');
        $this->getJson(route('offline.pages'), ['X-Prefetch' => '1'])->assertOk();

        // La page affichée ensuite montre bien le message, une seule fois.
        $this->get(route('measurements.index'))->assertSee('Métré enregistré.');
        $this->get(route('measurements.index'))->assertDontSee('Métré enregistré.');
    }

    public function test_without_the_header_the_message_is_shown_once_as_before(): void
    {
        $this->actingAs($this->admin());
        $this->post(route('measurements.store'), ['title' => 'Essai', 'margin' => '10']);
        $this->get(route('dashboard'))->assertSee('Métré enregistré.');
        $this->get(route('measurements.index'))->assertDontSee('Métré enregistré.');
    }
}

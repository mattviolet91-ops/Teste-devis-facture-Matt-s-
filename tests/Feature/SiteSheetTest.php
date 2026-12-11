<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Intervention;
use App\Models\Measurement;
use App\Models\Quote;
use App\Models\User;
use App\Models\Worksite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Fiche chantier pour l'équipe : page sur le téléphone et PDF, sans prix. */
class SiteSheetTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_site_sheet_gathers_what_the_team_needs_without_prices(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $client = Client::factory()->create(['phone' => '06 12 34 56 78']);
        $worksite = Worksite::factory()->create(['client_id' => $client->id, 'address' => '3 rue des Tuiles', 'postal_code' => '91300', 'city' => 'Massy',
            'contact_name' => 'Gardien', 'contact_phone' => '01 23 45 67 89', 'accessibility' => 'echafaudage', 'levels' => 2, 'roof_type' => 'fibrociment', 'access_notes' => 'Clé chez la voisine']);
        $measurement = Measurement::query()->create(['client_id' => $client->id, 'worksite_id' => $worksite->id, 'title' => 'Hangar', 'data' => [
            'margin' => '10',
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'slope' => '50', 'count' => '2']],
            'lengths' => [['type' => 'eaves', 'length' => '10', 'count' => '2']],
            'scaffolds' => [['length' => '10', 'height' => '6', 'count' => '1']],
            'removal' => ['kind' => 'fibrociment', 'kg' => ''],
            'materials' => [['key' => 'bac_acier'], ['key' => 'vis_bac'], ['key' => 'gouttiere', 'option' => '1']],
            'difficulty' => ['steep' => '1'],
            'services' => [['catalog_item_id' => '', 'basis' => 'surface:roof', 'hours' => '1']],
        ]]);
        $this->post(route('quotes.store'), [
            'client_id' => $client->id, 'worksite_id' => $worksite->id, 'title' => 'Hangar', 'validity_days' => 30,
            'lines' => [
                ['type' => 'section', 'title' => 'Travaux'],
                ['type' => 'item', 'title' => 'Dépose des plaques', 'quantity' => '155,57', 'unit' => 'm²', 'unit_price' => '25'],
                ['type' => 'item', 'title' => 'Gouttière neuve', 'quantity' => '20', 'unit' => 'ml', 'unit_price' => '45', 'is_optional' => '1'],
                ['type' => 'section', 'title' => 'Fournitures'],
                ['type' => 'item', 'title' => 'Plaques nervurées laquées', 'quantity' => '160', 'unit' => 'm²', 'unit_price' => '18'],
            ],
        ])->assertSessionHasNoErrors();
        $quote = Quote::query()->latest('id')->firstOrFail();
        $quote->forceFill(['measurement_id' => $measurement->id, 'status' => 'accepted'])->save();
        $site = Intervention::query()->create(['kind' => 'chantier', 'client_id' => $client->id, 'worksite_id' => $worksite->id, 'quote_id' => $quote->id,
            'title' => 'Réfection du hangar', 'starts_on' => today()->addDays(3), 'ends_on' => today()->addDays(4), 'status' => 'planned', 'user_id' => $admin->id, 'notes' => 'Bâcher le soir']);

        $this->get(route('planning.show', $site))->assertOk()->assertSee(route('planning.sheet', $site), false);
        $this->get(route('planning.sheet', $site))->assertOk()
            ->assertSee('Fiche chantier · Réfection du hangar')
            ->assertSee('3 rue des Tuiles, 91300 Massy')->assertSee('Gardien')->assertSee('tel:0123456789', false)
            ->assertSee('Accès : échafaudage')->assertSee('Niveaux : 2')->assertSee('Couverture actuelle : fibrociment')->assertSee('Clé chez la voisine')
            ->assertSee('Dépose des plaques')->assertSee('155,57 m²')->assertDontSee('Gouttière neuve')->assertDontSee('Plaques nervurées laquées')
            ->assertSee('Bac acier (plaques sur mesure)')->assertSee('Vis de fixation bac acier')->assertDontSee('Gouttière<', false)
            ->assertSee('Échafaudage</strong> : 60 m²', false)->assertSee('plaques fibrociment (amiante possible)')
            ->assertSee('Autorisation de voirie</strong> : à demander', false)
            ->assertSee('Pente forte : échelle de couvreur et crochets de sécurité.')
            ->assertSee('Fibrociment : amiante possible, ne pas casser ni percer les plaques sans le repérage amiante.')
            ->assertSee('Repérage amiante avant travaux obligatoire')
            ->assertSee('Chantier difficile : pente forte.')
            ->assertSee('Bâcher le soir')
            ->assertDontSee('25,00')->assertDontSee('€');

        $pdf = $this->get(route('planning.sheet.pdf', $site));
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertStringContainsString('Fiche chantier '.$site->starts_on->format('Y-m-d').' - Refection du hangar.pdf', $pdf->headers->get('Content-Disposition'));

        // Un commercial ne voit pas le chantier du gérant.
        $this->actingAs(User::factory()->create(['role' => 'commercial']))->get(route('planning.sheet', $site))->assertForbidden();

        // Pas de fiche pour une absence.
        $this->actingAs($admin);
        $off = Intervention::query()->create(['kind' => 'absence', 'title' => 'Congés', 'starts_on' => today(), 'ends_on' => today(), 'user_id' => $admin->id]);
        $this->get(route('planning.sheet', $off))->assertNotFound();
    }
}

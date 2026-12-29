<?php

namespace Tests\Feature;

use App\Http\Controllers\MeasurementController;
use App\Models\Client;
use App\Models\Measurement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Métré : la maison en 3D (dimensions gardées avec le métré, sans toucher à ses lignes). */
class MeasurementHouseTest extends TestCase
{
    use RefreshDatabase;

    private function form(array $overrides = []): array
    {
        return array_replace([
            'title' => 'Maison Martin',
            'margin' => '10',
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'count' => '2']],
            'lengths' => [],
        ], $overrides);
    }

    public function test_the_house_of_the_roof_model_is_kept_with_the_measurement(): void
    {
        $this->actingAs($this->admin());
        $client = Client::factory()->create();
        $house = ['kind' => 'gable2', 'length' => 11.5, 'width' => '8,5', 'overhang' => 0.4, 'wallHeight' => 5.6, 'slope' => 40, 'slopeUnit' => 'deg',
            'dormers' => ['count' => 2, 'width' => 1.3, 'frontHeight' => 1.2, 'slope' => 45], 'source' => 'modele', 'evil' => '<script>'];
        $this->post(route('measurements.store'), $this->form(['client_id' => $client->id, 'house' => json_encode($house)]))->assertSessionHasNoErrors();
        $m = Measurement::query()->firstOrFail();

        $kept = $m->data['house'];
        $this->assertSame('gable2', $kept['kind']);
        $this->assertSame(11.5, $kept['length']);
        $this->assertEquals(0, $kept['width'], 'Les nombres arrivent du téléphone déjà convertis : une virgule n\'est pas un nombre.');
        $this->assertSame(['type' => 'gable', 'side' => 'front', 'count' => 2], array_intersect_key($kept['dormers'][0], array_flip(['type', 'side', 'count'])));
        $this->assertArrayNotHasKey('evil', $kept);

        // La page du métré : « Voir en 3D », la maison, les scripts, et « Mettre en couleurs » vers la simulation.
        $this->get(route('measurements.show', $m))->assertOk()
            ->assertSee('Voir en 3D')
            ->assertSee('data-house="', false)
            ->assertSeeInOrder(['js/house3d-core.js', 'js/house3d-mesh.js', 'js/house3d.js', 'js/house3d-ui.js'])
            ->assertSee(route('photos.simulator', ['client' => $client->id, 'metre' => $m->id]))
            ->assertSee(route('measurements.house', $m), false);
        $this->get(route('measurements.edit', $m))->assertOk()->assertSee('data-measure-house', false)->assertSee('Voir en 3D')
            ->assertSeeInOrder(['js/house3d-core.js', 'js/house3d-mesh.js', 'js/house3d.js', 'js/house3d-ui.js']);

        // Un formulaire sans le champ (ancienne page hors ligne) ne l'efface pas ; un champ vide, si.
        $this->put(route('measurements.update', $m), $this->form())->assertSessionHasNoErrors();
        $this->assertSame('gable2', $m->fresh()->data['house']['kind']);
        $this->put(route('measurements.update', $m), $this->form(['house' => 'null']))->assertSessionHasNoErrors();
        $this->assertNull($m->fresh()->data['house']);
    }

    public function test_dormer_groups_are_cleaned_and_an_empty_list_is_kept(): void
    {
        $kept = MeasurementController::house(['kind' => 'gable2', 'length' => 12, 'width' => 9, 'slope' => 45, 'dormers' => [
            ['type' => 'reverse', 'side' => 'back', 'count' => 9, 'width' => 1.5, 'frontHeight' => 1.2, 'slope' => 12],
            ['type' => '<b>', 'side' => 'toit', 'count' => 1, 'width' => 99],
            ['type' => 'hip', 'count' => 0],
            ['type' => 'shed', 'count' => 2], ['type' => 'gable', 'count' => 1], ['type' => 'gable', 'count' => 3],
        ]]);
        $this->assertSame(['type' => 'reverse', 'side' => 'back', 'count' => 6, 'width' => 1.5, 'depth' => 0.0, 'frontHeight' => 1.2, 'slope' => 12.0, 'slopeUnit' => 'deg'], $kept['dormers'][0]);
        $this->assertSame(['gable', 'front', 10.0], [$kept['dormers'][1]['type'], $kept['dormers'][1]['side'], $kept['dormers'][1]['width']]);
        $this->assertCount(4, $kept['dormers'], 'Sans les groupes vides, 4 au plus.');
        // Lucarnes retirées dans la 3D : la liste vide est gardée (les lignes d'un ancien métré ne reviennent pas).
        $this->assertSame([], MeasurementController::house(['kind' => 'gable2', 'dormers' => []])['dormers']);
        // Ancien format (un seul groupe).
        $this->assertSame(2, MeasurementController::house(['kind' => 'gable2', 'dormers' => ['count' => 2, 'width' => 1.3]])['dormers'][0]['count']);
    }

    public function test_dimensions_given_in_the_3d_view_are_kept_without_touching_the_lines(): void
    {
        $this->actingAs($this->admin());
        $this->post(route('measurements.store'), $this->form())->assertSessionHasNoErrors();
        $m = Measurement::query()->firstOrFail();
        $surfaces = $m->data['surfaces'];

        $this->putJson(route('measurements.house', $m), ['house' => ['kind' => 'hip4', 'length' => 12, 'width' => 9, 'wallHeight' => 3, 'slope' => 30, 'slopeUnit' => 'deg', 'overhang' => 9]])
            ->assertOk()->assertJson(['house' => ['kind' => 'hip4', 'overhang' => 3.0, 'source' => 'saisie']]);
        $this->assertSame('hip4', $m->fresh()->data['house']['kind']);
        $this->assertSame($surfaces, $m->fresh()->data['surfaces']);

        $this->putJson(route('measurements.house', $m), ['house' => ['kind' => 'hip3', 'length' => 12, 'width' => 8, 'wallHeight' => 3, 'slope' => 35, 'slopeUnit' => 'deg']])
            ->assertOk()->assertJson(['house' => ['kind' => 'hip3']]);
        $this->putJson(route('measurements.house', $m), ['house' => ['kind' => 'dome', 'length' => 12]])->assertStatus(422);
        $this->putJson(route('measurements.house', $m), ['house' => 'n\'importe quoi'])->assertStatus(422);
    }

    public function test_a_commercial_cannot_change_the_house_of_someone_elses_measurement(): void
    {
        $this->actingAs($this->admin())->post(route('measurements.store'), $this->form(['title' => 'Métré du gérant']));
        $theirs = Measurement::query()->firstOrFail();

        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->putJson(route('measurements.house', $theirs), ['house' => ['kind' => 'gable2', 'length' => 10, 'width' => 8, 'slope' => 35]])->assertForbidden();
        $this->assertArrayNotHasKey('house', array_filter($theirs->fresh()->data));
    }
}

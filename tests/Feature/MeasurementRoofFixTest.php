<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Measurement;
use App\Models\Quote;
use App\Models\User;
use App\Services\MeasurementCalculator as Calc;
use App\Support\RoofModelFix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Métrés faits avec les anciens modèles d'appentis, de toit en L et de mansarde (avant le 30 décembre 2026) :
 * retrouvés, montrés avant / après, corrigés seulement quand l'utilisateur le demande.
 * tests/fixtures/anciens-metres.json : maisons inventées, lignes écrites par les vraies anciennes versions du modèle.
 */
class MeasurementRoofFixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-04 10:00:00');
    }

    /** @return list<array{date: string, params: array<string, mixed>, surfaces: list<array<string, string>>, lengths: list<array<string, string>>}> */
    private function old(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/fixtures/anciens-metres.json')), true);
    }

    /** @return array{date: string, params: array<string, mixed>, surfaces: list<array<string, string>>, lengths: list<array<string, string>>} */
    private function sample(string $kind, string $date, bool $walls = true, ?string $unit = null): array
    {
        return collect($this->old())->firstOrFail(fn ($c) => $c['params']['kind'] === $kind && $c['date'] === $date
            && isset($c['params']['wallHeight']) === $walls && ($unit === null || $c['params']['slopeUnit'] === $unit));
    }

    /** Lignes du modèle corrigé (celui du téléphone) pour les mêmes cotes. */
    private function current(array $params): array
    {
        $node = (new ExecutableFinder)->find('node');
        if (! $node) {
            $this->markTestSkipped('Node.js absent : le modèle du téléphone ne peut pas être comparé ici.');
        }
        $process = new Process([$node, base_path('tests/js/measure-cli.js')]);
        $process->setInput(json_encode(['cases' => [], 'config' => new \stdClass, 'templates' => $params]));
        $process->mustRun();

        return json_decode($process->getOutput(), true)['templates'];
    }

    private function house(array $params, string $source = 'modele'): array
    {
        return array_replace(['wallHeight' => 0, 'wingLength' => 0, 'wingWidth' => 0, 'brisisSlope' => 0, 'brisisHeight' => 0], $params, ['source' => $source]);
    }

    /** Métré enregistré à cette date (création et dernière modification). */
    private function measurement(array $data, string $date = '2026-12-12', array $attributes = []): Measurement
    {
        $measurement = new Measurement($attributes + ['title' => 'Maison inventée', 'data' => $data + ['margin' => '10', 'openings' => [], 'materials' => [], 'services' => []]]);
        $measurement->created_by = $attributes['created_by'] ?? auth()->id();
        $measurement->created_at = $measurement->updated_at = $date.' 09:30:00';
        Measurement::withoutTimestamps(fn () => $measurement->save());

        return $measurement->fresh();
    }

    private function lines(array $case): array
    {
        return ['surfaces' => $case['surfaces'], 'lengths' => $case['lengths']];
    }

    /** @return list<list<string>> */
    private function rows(array $surfaces): array
    {
        return array_map(fn ($s) => array_map(fn ($k) => (string) ($s[$k] ?? ''), ['type', 'shape', 'label', 'a', 'b', 'h', 'h2', 'slope', 'slope_unit', 'count']), $surfaces);
    }

    public function test_old_lines_become_those_of_the_corrected_model(): void
    {
        $cases = $this->old();
        $now = $this->current(array_column($cases, 'params'));
        foreach ($cases as $i => $case) {
            $p = $case['params'];
            $name = $case['date'].' '.json_encode($p);
            $walls = ($p['wallHeight'] ?? 0) > 0;
            $wrong = match ($p['kind']) {
                'shed' => $p['overhang'] > 0,
                'lshape' => $walls,
                'mansard' => $walls || $p['slopeUnit'] === 'rise',
                default => false,
            };
            // Avec sa maison 3D (gardée depuis le 21 décembre), et sans elle.
            foreach ([['house' => $this->house($p)], []] as $extra) {
                $ask = ! $extra && ! $walls && (($p['kind'] === 'mansard' && $wrong) || $p['kind'] === 'shed');
                $data = $this->lines($case) + $extra;
                $fix = RoofModelFix::find($data);
                if ($ask) {
                    $this->assertTrue($fix['ask'], $name);
                    $fix = RoofModelFix::find($data, true, (float) $p['overhang']);
                }
                if (! $wrong) {
                    $this->assertNull($fix, $name);

                    continue;
                }
                $this->assertNotNull($fix, $name);
                $this->assertFalse($fix['ask'], $name);
                $this->assertSame($this->rows($now[$i]['surfaces']), $this->rows($fix['data']['surfaces']), $name);
                $verge = fn ($lengths) => collect($lengths)->where('type', 'verge')->map(fn ($l) => Calc::number($l['length']))->sum();
                $this->assertEqualsWithDelta($verge($now[$i]['lengths']), $verge($fix['data']['lengths']), 0.011, $name);
                // Une fois corrigé, plus rien à changer.
                $this->assertNull(RoofModelFix::find($fix['data'], false, $ask ? 0.0 : null), $name);
            }
            // Les mêmes cotes avec le modèle corrigé : jamais signalées.
            $this->assertNull(RoofModelFix::find($this->lines($now[$i]) + ['house' => $this->house($p)], false), $name);
        }
    }

    public function test_right_measurements_are_never_flagged(): void
    {
        $shed = $this->sample('shed', '2026-12-28', false);
        $data = $this->lines($shed);
        // Mesure automatique d'un appentis : le débord du haut n'y était pas compté, et les descentes suivent les rives.
        $auto = $data;
        $auto['lengths'][] = ['type' => 'downpipe', 'label' => 'Descentes', 'length' => '2,6', 'count' => '1'];
        $auto['surfaces'][] = ['type' => 'wall', 'shape' => 'rect', 'label' => 'Façade nord', 'a' => '9', 'h' => '2,6', 'count' => '1'];
        $this->assertNull(RoofModelFix::find($auto));
        $this->assertNull(RoofModelFix::find($auto + ['house' => $this->house($shed['params'], 'auto')]));
        $this->assertNull(RoofModelFix::find($auto + ['house' => $this->house($shed['params'], 'saisie')]));
        // Descentes retirées à la main : la maison gardée dit que c'est une mesure automatique.
        $this->assertNull(RoofModelFix::find($data + ['house' => $this->house($shed['params'], 'auto')]));
        // Profondeur changée à la main, pan saisi à la main.
        $hand = $data + ['house' => $this->house($shed['params'])];
        $hand['surfaces'][0]['h'] = '4,6';
        $this->assertNull(RoofModelFix::find($hand));
        $this->assertNull(RoofModelFix::find(['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'label' => 'Pan sud', 'a' => '9', 'h' => '4', 'slope' => '30', 'slope_unit' => 'deg', 'count' => '1']], 'lengths' => []]));
        // Mansarde dont les pignons ont déjà été ajoutés à la main.
        $mansard = $this->lines($this->sample('mansard', '2026-12-04'));
        $mansard['surfaces'][] = ['type' => 'gable', 'shape' => 'rect', 'label' => 'Côté rue', 'a' => '8', 'h' => '7', 'count' => '2'];
        $this->assertNull(RoofModelFix::find($mansard));
        // Lignes incomplètes ou étranges : rien ne casse.
        $this->assertNull(RoofModelFix::find(['surfaces' => ['x', ['label' => 'Pan de toiture'], ['label' => 'Façades du corps principal', 'type' => 'wall', 'count' => '2'], ['label' => 'Brisis (partie raide)', 'type' => 'roof', 'count' => '2']], 'lengths' => 'x']));
        $this->assertNull(RoofModelFix::find([]));

        // Métré fait depuis avec un modèle corrigé, puis changé à la main (abri libre en haut, pignons mitoyens retirés) :
        // jamais signalé, ses copies non plus.
        $this->actingAs($this->admin());
        $this->assertNotNull(RoofModelFix::for($this->measurement($data + ['house' => $this->house($shed['params'])], '2026-12-29')));
        $new = $this->measurement($data + ['house' => $this->house($shed['params'])], '2026-12-31');
        $this->assertNull(RoofModelFix::for($new));
        $this->post(route('measurements.duplicate', $new));
        $this->assertNull(RoofModelFix::for(Measurement::query()->latest('id')->first()));
    }

    public function test_the_list_and_the_page_show_the_correction_and_nothing_changes_without_a_tap(): void
    {
        $this->actingAs($this->admin());
        $l = $this->sample('lshape', '2026-12-04');
        $wrong = $this->measurement($this->lines($l), '2026-12-05', ['title' => 'Maison en L']);
        $right = $this->measurement($this->lines($this->sample('gable2', '2026-12-12')), '2026-12-13', ['title' => 'Deux pans']);
        $before = $wrong->getAttributes();

        $this->get(route('measurements.index'))->assertOk()->assertSee('Un métré à corriger')->assertSee(route('measurements.show', $wrong))
            ->assertSeeInOrder(['Deux pans', 'Maison en L', 'À corriger']);
        $this->get(route('measurements.show', $wrong))->assertOk()
            ->assertSeeInOrder(['Métré à corriger', 'le mur caché derrière l&#039;aile était compté', 'Murs et façades', '83,2 m²', '67,6 m²', 'Corriger ce métré', 'Laisser tel quel', 'Résultat'], false)
            ->assertDontSee('Devis pas encore signés');
        $this->get(route('measurements.show', $right))->assertOk()->assertDontSee('Métré à corriger');
        $this->assertSame($before, $wrong->fresh()->getAttributes());
    }

    public function test_correcting_keeps_hand_lines_openings_and_quotes(): void
    {
        $this->actingAs($this->admin());
        $client = Client::factory()->create();
        $case = $this->sample('lshape', '2026-12-04');
        $garage = ['type' => 'wall', 'shape' => 'rect', 'label' => 'Garage', 'a' => '5', 'b' => '', 'h' => '2,5', 'h2' => '', 'slope' => '', 'slope_unit' => 'deg', 'count' => '1'];
        $data = $this->lines($case);
        $data['surfaces'][] = $garage;
        // Une fenêtre sur la façade du corps principal (ligne 3), une sur le garage (dernière ligne).
        $data['openings'] = [
            ['kind' => '', 'label' => 'Baie', 'w' => '2', 'h' => '2', 'count' => '1', 'surface' => '3'],
            ['kind' => '', 'label' => 'Porte du garage', 'w' => '2,4', 'h' => '2', 'count' => '1', 'surface' => (string) count($data['surfaces'])],
        ];
        $m = $this->measurement($data, '2026-12-05', ['client_id' => $client->id, 'title' => 'Maison en L']);
        $quote = fn (string $title, array $more) => Quote::query()->forceCreate($more + ['client_id' => $client->id, 'measurement_id' => $m->id, 'title' => $title, 'status' => 'draft', 'total_ttc' => 123456, 'created_at' => '2026-12-06 10:00:00', 'created_by' => auth()->id()]);
        $draft = $quote('Devis brouillon', []);
        $quote('Devis signé', ['status' => 'accepted', 'number' => 'D-1', 'signed_at' => '2026-12-08 10:00:00']);
        $snapshot = Quote::query()->orderBy('id')->get()->map->getAttributes()->all();

        $this->get(route('measurements.show', $m))->assertSeeInOrder(['Devis pas encore signés', 'Devis brouillon', 'Corriger ce métré', 'Devis faits avec ce métré', 'Devis signé']);
        $this->followingRedirects()->post(route('measurements.fix', $m))->assertOk()
            ->assertSeeInOrder(['Métré corrigé.', 'Métré corrigé</h2>', 'le 04/01/2027', 'Devis pas encore signés', 'Devis brouillon', 'Revenir aux anciennes surfaces'], false)
            ->assertDontSee('Corriger ce métré');

        $fixed = $m->fresh();
        $labels = array_column($fixed->data['surfaces'], 'label');
        $this->assertSame(['Façade du corps principal', 'Façade du corps principal, côté aile'], array_slice($labels, 2, 2));
        $this->assertSame($garage, $fixed->data['surfaces'][array_key_last($labels)]);
        $this->assertSame(['Façade du corps principal', 'Garage'], array_map(fn ($o) => $labels[$o['surface'] - 1], $fixed->data['openings']));
        $this->assertSame('2027-01-04', $fixed->updated_at->toDateString());
        // Les devis ne changent pas ; un devis fait après la correction n'est pas à vérifier.
        $this->assertSame($snapshot, Quote::query()->orderBy('id')->get()->map->getAttributes()->all());
        $quote('Devis tout neuf', ['created_at' => '2027-01-05 10:00:00']);
        $this->get(route('measurements.show', $m))->assertSeeInOrder(['Devis pas encore signés', $draft->title, 'Résultat', 'Devis tout neuf']);
        $this->get(route('measurements.index'))->assertDontSee('À corriger');
        $this->assertSame(1, ActivityLog::query()->where('action', 'measurement.updated')->count());
        // Deuxième appui, ou « Laisser tel quel » sur une page restée ouverte : rien de plus, le retour reste possible.
        $this->post(route('measurements.fix', $m))->assertSessionHas('warning');
        $this->post(route('measurements.fix', $m), ['choix' => 'laisser'])->assertSessionHas('warning');
        $this->assertSame($fixed->data, $m->fresh()->data);
    }

    public function test_leaving_as_is_and_going_back(): void
    {
        $this->actingAs($this->admin());
        $m = $this->measurement($this->lines($this->sample('mansard', '2026-12-04')), '2026-12-05');
        $old = $m->data;
        // 2 pignons de 8 m : 8 × 6,42 jusqu'au débord, trapèze de 8 à 6,85 sur 1,58, pointe de 6,85 sur 1,60.
        $this->get(route('measurements.show', $m))->assertSee('les deux pignons manquaient')->assertSeeInOrder(['Pignons', '0 m²', '137,14 m²']);

        // Laissé tel quel : plus de repère, la date ne bouge pas, la correction reste possible (repliée).
        $this->post(route('measurements.fix', $m), ['choix' => 'laisser'])->assertRedirect(route('measurements.show', $m));
        $this->assertSame('2026-12-05 09:30:00', (string) $m->fresh()->updated_at);
        $this->get(route('measurements.index'))->assertDontSee('À corriger');
        $this->get(route('measurements.show', $m))->assertSee('laissé tel quel')->assertSee('Corriger ce métré')->assertDontSee('Laisser tel quel');

        // Corrigé, puis retour aux anciennes surfaces.
        $this->post(route('measurements.fix', $m))->assertSessionHas('status', 'Métré corrigé.');
        $this->assertCount(6, $m->fresh()->data['surfaces']);
        $this->post(route('measurements.fix', $m), ['choix' => 'annuler'])->assertSessionHas('status', 'Anciennes surfaces remises.');
        $back = $m->fresh();
        $this->assertSame('2026-12-05 09:30:00', (string) $back->updated_at);
        $this->assertEquals($old, array_diff_key($back->data, ['roof_fix' => 1]));

        // Modifié depuis la correction : ses changements ne sont pas perdus, le retour n'est plus proposé.
        $this->post(route('measurements.fix', $m));
        $data = $m->fresh()->data;
        $form = ['title' => 'Maison', 'margin' => '10', 'surfaces' => $data['surfaces'], 'openings' => $data['openings'], 'lengths' => $data['lengths']];
        $this->put(route('measurements.update', $m), $form)->assertSessionHasNoErrors();
        $this->get(route('measurements.show', $m))->assertSee('Revenir aux anciennes surfaces');
        $form['surfaces'][0]['a'] = '11';
        $this->put(route('measurements.update', $m), $form)->assertSessionHasNoErrors();
        $this->get(route('measurements.show', $m))->assertSee('Métré corrigé')->assertDontSee('Revenir aux anciennes surfaces');
        $this->post(route('measurements.fix', $m), ['choix' => 'annuler'])->assertSessionHas('warning');
        $this->assertSame('11', $m->fresh()->data['surfaces'][0]['a']);
    }

    public function test_the_overhang_is_asked_when_the_measurement_does_not_keep_it(): void
    {
        $this->actingAs($this->admin());
        // Appentis de 8,40 × 4,15 m, débord de 25 cm, sans hauteur de mur : pan de 8,90 × 4,65 m au lieu de 4,40 m.
        $m = $this->measurement($this->lines($this->sample('shed', '2026-12-02', false)), '2026-12-03');
        $this->get(route('measurements.index'))->assertSee('À vérifier');
        $this->get(route('measurements.show', $m))->assertSee('Métré à vérifier')->assertSee('Voir la correction')->assertDontSee('Corriger ce métré');
        // Pas de correction sans le débord.
        $this->post(route('measurements.fix', $m))->assertSessionHas('warning');
        foreach (['0,25', '0.25', '25'] as $typed) {
            $this->get(route('measurements.show', ['measurement' => $m, 'debord' => $typed]))->assertSee('Avec un débord de 0,25 m')->assertSeeInOrder(['Toiture', '42,84 m²', '40,54 m²', 'Corriger ce métré']);
        }
        $this->get(route('measurements.show', ['measurement' => $m, 'debord' => 'abc']))->assertSee('Tapez le débord en mètres')->assertDontSee('Corriger ce métré');
        $this->get(route('measurements.show', ['measurement' => $m, 'debord' => '0']))->assertSee('rien à corriger')->assertSee('Retirer le repère')->assertDontSee('Corriger ce métré');
        $this->assertSame('4,65', $m->fresh()->data['surfaces'][0]['h']);

        // Modifié sans être corrigé (titre, client…) : toujours à vérifier.
        $form = ['title' => 'Abri', 'margin' => '10'] + $this->lines(['surfaces' => $m->data['surfaces'], 'lengths' => $m->data['lengths']]);
        $this->put(route('measurements.update', $m), $form + ['house' => 'null'])->assertSessionHasNoErrors();
        $this->get(route('measurements.index'))->assertSee('À vérifier');

        $this->post(route('measurements.fix', $m), ['debord' => '0,25'])->assertSessionHas('status', 'Métré corrigé.');
        $this->assertSame('4,4', $m->fresh()->data['surfaces'][0]['h']);
        $this->get(route('measurements.index'))->assertDontSee('À vérifier');

        // La copie d'un métré corrigé est juste elle aussi ; celle d'un métré à corriger porte le repère.
        $this->post(route('measurements.duplicate', $m));
        $copy = Measurement::query()->latest('id')->first();
        $this->assertSame(['state' => 'done'], $copy->data['roof_fix']);
        $this->get(route('measurements.show', $copy))->assertOk()->assertDontSee('Métré à vérifier')->assertDontSee('Métré corrigé');
        $other = $this->measurement($this->lines($this->sample('shed', '2026-12-02')), '2026-12-03');
        $this->post(route('measurements.duplicate', $other));
        $copy = Measurement::query()->latest('id')->first();
        $this->assertSame([$copy->id, $other->id], RoofModelFix::pending(auth()->user())->keys()->all());
    }

    public function test_materials_and_services_that_change_are_listed(): void
    {
        $this->actingAs($this->admin());
        $m = $this->measurement($this->lines($this->sample('shed', '2026-12-02')) + ['materials' => [['key' => 'ecran', 'coats' => '', 'option' => ''], ['key' => 'gouttiere', 'coats' => '', 'option' => '']]], '2026-12-03');
        // Écran sous toiture : change avec le toit ; gouttière : la même.
        $this->get(route('measurements.show', $m))->assertSeeInOrder(['Matériaux, prestations et temps qui changent (1)', 'Écran', 'Corriger ce métré']);
    }

    public function test_a_commercial_only_sees_and_corrects_his_own(): void
    {
        $commercial = User::factory()->create(['role' => 'commercial']);
        $lines = $this->lines($this->sample('lshape', '2026-12-04'));
        $his = $this->measurement($lines, '2026-12-05', ['title' => 'Le sien', 'created_by' => $commercial->id]);
        $other = $this->measurement($lines, '2026-12-05', ['title' => 'Un autre', 'created_by' => $this->admin()->id]);
        $this->actingAs($commercial);
        $this->get(route('measurements.index'))->assertSee('Un métré à corriger')->assertSee('Le sien')->assertDontSee('Un autre');
        $this->post(route('measurements.fix', $other))->assertForbidden();
        $this->post(route('measurements.fix', $his))->assertSessionHas('status', 'Métré corrigé.');
        $this->assertArrayNotHasKey('roof_fix', $other->fresh()->data);
    }
}

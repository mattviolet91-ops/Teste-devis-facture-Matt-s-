<?php

namespace Tests\Feature;

use App\Models\CatalogItem;
use App\Models\Client;
use App\Models\Measurement;
use App\Models\Project;
use App\Models\Quote;
use App\Models\User;
use App\Models\WorkHour;
use App\Services\JobCostService;
use App\Services\Settings;
use App\Support\LaborTeam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Heures passées par personne, coût horaire de chacun, et rentabilité prévue / réelle d'un chantier. */
class WorkHoursTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->admin());
        $this->client = Client::factory()->create(['last_name' => 'Durand']);
    }

    /** @return array{0: string, 1: string} clés du chef et de l'apprenti */
    private function team(): array
    {
        $this->put(route('settings.labor'), ['people' => [
            ['name' => 'Chef', 'rate' => '40'],
            ['name' => 'Apprenti', 'rate' => '20,50'],
            ['name' => '', 'rate' => ''],
        ], 'day_hours' => '8'])->assertSessionHasNoErrors();

        $people = app(LaborTeam::class)->people();

        return [$people[0]['key'], $people[1]['key']];
    }

    /** Devis accepté préparé depuis un métré : 100 m² de traitement à 8 € (0,1 h/m²), démoussant acheté 10 € le bidon. */
    private function acceptedQuoteFromMeasurement(): Quote
    {
        $item = CatalogItem::query()->create(['name' => 'Traitement de toiture', 'unit' => 'm²', 'unit_price' => 800, 'vat_rate' => 1000, 'is_active' => true]);
        app(Settings::class)->set(['metre.materials' => ['demoussant' => ['cost' => 1000]]]);
        $this->post(route('measurements.store'), [
            'title' => 'Toiture Durand', 'client_id' => $this->client->id, 'margin' => '10',
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'count' => '2']],
            'services' => [['catalog_item_id' => (string) $item->id, 'basis' => 'surface:roof', 'hours' => '0,1']],
            'materials' => ['demoussant' => ['key' => 'demoussant', 'on' => '1']],
        ])->assertSessionHasNoErrors();
        $this->post(route('measurements.quote', Measurement::query()->sole()))->assertRedirect();
        $quote = Quote::query()->latest('id')->firstOrFail();
        $this->post(route('quotes.send', $quote));
        $this->post(route('quotes.accept', $quote));

        return $quote->fresh();
    }

    public function test_team_with_a_rate_per_person(): void
    {
        $this->get(route('settings.labor'))->assertOk()->assertSee('Main d\'œuvre')->assertSee('Coût d\'une heure (€ HT)', false);
        [$chef, $apprentice] = $this->team();

        $people = app(LaborTeam::class)->people();
        $this->assertSame(['Chef', 'Apprenti'], array_column($people, 'name'));
        $this->assertSame([4000, 2050], array_column($people, 'rate'));
        $this->assertSame(3025, app(LaborTeam::class)->averageRate());
        $this->assertSame(8.0, app(LaborTeam::class)->dayHours());

        // Les clés restent les mêmes quand on renregistre ; un nom effacé retire la personne.
        $this->put(route('settings.labor'), ['people' => [
            ['key' => $chef, 'name' => 'Chef', 'rate' => '45'],
            ['key' => $apprentice, 'name' => '', 'rate' => '20,50'],
        ]])->assertSessionHasNoErrors();
        $this->assertSame([['key' => $chef, 'name' => 'Chef', 'rate' => 4500]], app(LaborTeam::class)->people());

        $this->put(route('settings.labor'), ['people' => [['name' => 'X', 'rate' => 'beaucoup']]])->assertSessionHasErrors('people.0.rate');
    }

    public function test_hours_are_noted_per_person_and_the_real_margin_is_compared_to_the_measurement(): void
    {
        [$chef, $apprentice] = $this->team();
        $quote = $this->acceptedQuoteFromMeasurement();
        $this->assertSame(80000, $quote->total_ht);
        $jobs = app(JobCostService::class);
        $project = $jobs->projectForQuote($quote);

        $this->get(route('expenses.project', $project))->assertOk()
            ->assertSee('Heures passées')->assertSee('Qui a travaillé ?')->assertSee('Journée (8 h)')->assertSee('Rentabilité')
            ->assertSee('Toiture Durand');

        $this->post(route('expenses.hours.store', $project), [
            'worked_on' => today()->toDateString(), 'hours' => '8', 'people' => [$chef, $apprentice], 'other' => 'Renfort', 'note' => 'Démoussage',
        ])->assertRedirect(route('expenses.project', $project).'#heures');
        $this->post(route('expenses.project.store', $project), ['expense_label' => 'Démoussant', 'expense_amount' => '30']);

        $entries = WorkHour::query()->orderBy('id')->get();
        $this->assertSame(['Chef', 'Apprenti', 'Renfort'], $entries->pluck('person_name')->all());
        $this->assertSame([4000, 2050, null], $entries->pluck('hourly_cost')->all());
        $this->assertSame([32000, 16400, null], $entries->map->cost()->all());

        $job = $jobs->job($project->fresh());
        $profit = $jobs->profitability($job);
        $this->assertSame(80000, $profit['sale']);
        $this->assertSame(['hours' => 10.0, 'materials' => 2000, 'labor' => 30250, 'margin' => 47750], $profit['planned']);
        $this->assertSame(['hours' => 24.0, 'costs' => 3000, 'labor' => 48400, 'margin' => 28600], $profit['real']);
        $this->assertSame(-19150, $profit['gap']);
        $this->assertSame(1, $profit['missing_rates']);

        $this->get(route('expenses.project', $project))->assertOk()
            ->assertSee('Renfort')->assertSee('sans coût horaire')->assertSee('Démoussage')
            ->assertSee('Marge réelle inférieure au prévu de 191,50', false)->assertSee('+14 h par rapport au métré', false);
        $this->get(route('expenses.index'))->assertSee('24 h · marge réelle 286,00', false);
        $this->get(route('quotes.show', $quote))->assertSee('Heures passées et rentabilité du chantier');

        // Un coût horaire changé ensuite ne réécrit pas les heures déjà saisies.
        $this->put(route('settings.labor'), ['people' => [['key' => $chef, 'name' => 'Chef', 'rate' => '60'], ['key' => $apprentice, 'name' => 'Apprenti', 'rate' => '20,50']]]);
        $this->assertSame(4000, $entries->first()->fresh()->hourly_cost);

        // Retirer une ligne.
        $this->delete(route('expenses.hours.destroy', $entries->last()))->assertRedirect(route('expenses.project', $project).'#heures');
        $this->assertSame(2, WorkHour::query()->count());
    }

    public function test_hours_are_checked_and_reserved_to_the_manager(): void
    {
        [$chef] = $this->team();
        $project = app(JobCostService::class)->projectForQuote($this->acceptedQuoteFromMeasurement());
        $store = fn (array $data) => $this->post(route('expenses.hours.store', $project), $data + ['worked_on' => today()->toDateString(), 'hours' => '7', 'people' => [$chef]]);

        $store(['hours' => '0'])->assertSessionHasErrors('hours');
        $store(['hours' => '30'])->assertSessionHasErrors('hours');
        $store(['worked_on' => today()->addDay()->toDateString()])->assertSessionHasErrors('worked_on');
        $store(['people' => ['inconnu']])->assertSessionHasErrors('people');
        $store(['hours' => '3,5'])->assertSessionHasNoErrors();
        $this->assertSame([3.5], WorkHour::query()->pluck('hours')->all());

        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $store([])->assertForbidden();
        $this->delete(route('expenses.hours.destroy', WorkHour::query()->sole()))->assertForbidden();
        $this->get(route('settings.labor'))->assertForbidden();
        $this->assertSame(1, WorkHour::query()->count());
    }

    public function test_hours_follow_a_quote_moved_into_another_job(): void
    {
        [$chef] = $this->team();
        $jobs = app(JobCostService::class);
        $main = $jobs->projectForQuote($this->acceptedQuoteFromMeasurement());

        $this->post(route('quotes.store'), ['client_id' => $this->client->id, 'title' => 'Gouttières', 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Gouttière', 'quantity' => '1', 'unit_price' => '900']]])->assertSessionHasNoErrors();
        $gutters = Quote::query()->latest('id')->firstOrFail();
        $this->post(route('quotes.send', $gutters));
        $this->post(route('quotes.accept', $gutters));
        $old = $jobs->projectForQuote($gutters->fresh());
        $this->post(route('expenses.hours.store', $old), ['worked_on' => today()->toDateString(), 'hours' => '4', 'people' => [$chef]])->assertSessionHasNoErrors();

        // Rangé dans le chantier principal : l'ancien chantier vide disparaît, ses heures suivent.
        $this->post(route('expenses.attach.quote', $gutters), ['project' => (string) $main->id])->assertSessionHasNoErrors();
        $this->assertNull(Project::query()->find($old->id));
        $this->assertSame([$main->id], WorkHour::query()->pluck('project_id')->all());
        $profit = $jobs->profitability($jobs->job($main->fresh()));
        $this->assertSame(170000, $profit['sale']);
        $this->assertSame(4.0, $profit['real']['hours']);
    }

    public function test_job_without_measurement_shows_only_the_real_margin(): void
    {
        [$chef] = $this->team();
        $this->post(route('quotes.store'), ['client_id' => $this->client->id, 'title' => 'Réparation', 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Réparation', 'quantity' => '1', 'unit_price' => '500']]]);
        $quote = Quote::query()->latest('id')->firstOrFail();
        $this->post(route('quotes.send', $quote));
        $this->post(route('quotes.accept', $quote));
        $jobs = app(JobCostService::class);
        $project = $jobs->projectForQuote($quote->fresh());
        $this->post(route('expenses.hours.store', $project), ['worked_on' => today()->toDateString(), 'hours' => '5', 'people' => [$chef]]);

        $profit = $jobs->profitability($jobs->job($project->fresh()));
        $this->assertNull($profit['planned']);
        $this->assertSame(50000 - 20000, $profit['real']['margin']);
        $this->get(route('expenses.project', $project))->assertOk()->assertSee('Pas de prévu')->assertDontSee('>Prévu<', false);
    }
}

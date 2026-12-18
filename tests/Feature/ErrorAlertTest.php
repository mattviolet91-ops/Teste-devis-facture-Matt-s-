<?php

namespace Tests\Feature;

use App\Services\ErrorAlert;
use App\Services\PushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Mockery;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

/** Alerte d'erreur sur le téléphone du gérant : la page en cause, sans détail ni lien secret, sans répétition. */
class ErrorAlertTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{title: string, body: string}> */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 14:32');
        $push = Mockery::mock(PushService::class);
        $push->shouldReceive('send')->andReturnUsing(function ($title, $body) {
            $this->pushes[] = ['title' => $title, 'body' => $body];

            return 1;
        });
        $this->app->instance(PushService::class, $push);

        // Pages d'essai : une erreur (avec des données de client dans son message), une page introuvable.
        Route::get('/essai-erreur/{token}', fn () => throw new RuntimeException('Client Dupont, 06 12 34 56 78'));
        Route::get('/essai-autre', fn () => throw new RuntimeException('Autre erreur'));
        Route::get('/essai-absent', fn () => abort(404));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_an_error_alerts_the_manager_once_an_hour_without_details_or_secret_links(): void
    {
        $this->get('/essai-erreur/gSDke7DcsBuITJlxZ7baRhITiHDEe3RWbQIT6GFPL92uc6jT')->assertStatus(500);
        $this->get('/essai-erreur/gSDke7DcsBuITJlxZ7baRhITiHDEe3RWbQIT6GFPL92uc6jT')->assertStatus(500);

        $this->assertCount(1, $this->pushes, 'La même erreur ne prévient qu\'une fois par heure.');
        $this->assertSame('Erreur sur l\'application', $this->pushes[0]['title']);
        $this->assertStringStartsWith('Page /essai-erreur/… à 14:32 : l\'erreur est notée dans le journal du serveur.', $this->pushes[0]['body']);
        $this->assertStringNotContainsString('gSDke7', $this->pushes[0]['body']);
        $this->assertStringNotContainsString('Dupont', $this->pushes[0]['body']);

        // Une autre erreur prévient aussi ; une page introuvable n'est pas une erreur.
        $this->get('/essai-autre')->assertStatus(500);
        $this->get('/essai-absent')->assertNotFound();
        $this->assertCount(2, $this->pushes);
        $this->assertStringStartsWith('Page /essai-autre à 14:32', $this->pushes[1]['body']);

        // Une heure plus tard, la même erreur prévient de nouveau.
        Carbon::setTestNow('2026-12-18 15:40');
        $this->get('/essai-autre')->assertStatus(500);
        $this->assertCount(3, $this->pushes);
    }

    public function test_at_most_five_alerts_an_hour_and_tasks_are_named(): void
    {
        $alert = app(ErrorAlert::class);
        foreach (range(1, 8) as $n) {
            // Erreurs toutes différentes (venues de lignes différentes).
            $error = new RuntimeException('Erreur '.$n);
            (new ReflectionProperty(\Exception::class, 'line'))->setValue($error, 100 + $n);
            $alert->report($error);
        }
        $this->assertCount(5, $this->pushes);
        $this->assertStringStartsWith('Tâche automatique', $this->pushes[0]['body']);
    }
}

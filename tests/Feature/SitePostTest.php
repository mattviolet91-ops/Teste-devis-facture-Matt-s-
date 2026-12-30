<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Photo;
use App\Models\SitePost;
use App\Models\User;
use App\Models\Worksite;
use App\Services\Publishing\PrivacyFilter;
use App\Services\Publishing\PublishingSettings;
use App\Services\Publishing\SitePostPublisher;
use App\Services\Publishing\SitePostWriter;
use App\Services\Settings;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Publier un chantier sur le site : réglages, écran en 4 étapes, rédaction par l'IA, envoi à WordPress. */
class SitePostTest extends TestCase
{
    use RefreshDatabase;

    private const SITE = 'https://site.example';

    private Worksite $worksite;

    /** @var list<array<string, mixed>> Requêtes reçues par l'IA simulée. */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $client = Client::factory()->create(['type' => 'particulier', 'first_name' => 'Jeanne', 'last_name' => 'Duchemin']);
        $this->worksite = Worksite::factory()->for($client)->create(['address' => '12 rue des Lilas', 'postal_code' => '91300', 'city' => 'Massy']);
    }

    private function connect(bool $claude = true): void
    {
        app(Settings::class)->set(array_filter([
            'publishing.wp_url' => self::SITE,
            'publishing.wp_username' => 'gerant',
            'publishing.wp_app_password' => PublishingSettings::encrypt('abcd efgh ijkl mnop qrst uvwx'),
            'publishing.claude_key' => $claude ? PublishingSettings::encrypt('sk-ant-essai') : null,
        ]));
    }

    /** L'IA simulée : renvoie ces réponses dans l'ordre et garde les requêtes. */
    private function claude(array ...$replies): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler(array_map(fn ($reply) => new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode($reply)), $replies)));
        $stack->push(Middleware::history($history));
        $writer = app(SitePostWriter::class)->withTransporter(new Guzzle(['handler' => $stack]));
        $this->app->instance(SitePostWriter::class, $writer);
        $this->sent = &$history;
    }

    private function reply(string $stop = 'end_turn', ?array $text = null, string $model = 'claude-opus-5-6'): array
    {
        $text ??= [
            'sections' => [
                ['heading' => 'Une toiture envahie par la mousse à Massy', 'text' => 'La toiture était couverte de mousse côté nord.'],
                ['heading' => '## Nos travaux de démoussage', 'text' => "Nettoyage puis **traitement** anti-mousse.\n\nDeux tuiles remplacées."],
                ['heading' => 'Le résultat', 'text' => 'Une toiture propre et protégée.'],
            ],
            'excerpt' => 'Démoussage de toiture à Massy : nettoyage, traitement anti-mousse et remplacement de tuiles par Matt\'s Couverture.',
        ];

        return [
            'id' => 'msg_essai', 'type' => 'message', 'role' => 'assistant', 'model' => $model,
            'content' => [['type' => 'text', 'text' => json_encode($text)]],
            'stop_reason' => $stop, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 1500],
        ];
    }

    private function photo(string $category = 'avant'): Photo
    {
        $this->post(route('photos.store', $this->worksite), ['photos' => [UploadedFile::fake()->image('toit.jpg', 800, 600)], 'category' => $category]);

        return Photo::query()->latest('id')->firstOrFail();
    }

    /** Un JPEG avec des informations cachées (lieu GPS) comme ceux des téléphones. */
    private function phonePhoto(): UploadedFile
    {
        $image = imagecreatetruecolor(1200, 900);
        imagefill($image, 0, 0, imagecolorallocate($image, 120, 90, 60));
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = (string) ob_get_clean();
        $exif = "Exif\0\0".'MM'.str_repeat("\0", 40).'GPSLatitude 48.7262 GPSLongitude 2.2858';
        $withExif = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
        $path = tempnam(sys_get_temp_dir(), 'photo').'.jpg';
        file_put_contents($path, $withExif);

        return new UploadedFile($path, 'IMG_0042.jpg', 'image/jpeg', null, true);
    }

    /** @var array<int, HttpRequest>|null */
    private ?array $wpCalls = null;

    /** @var array<string, mixed> */
    private array $wpOverrides = [];

    private bool $wpFaked = false;

    /** WordPress simulé ; garde chaque requête dans $calls. Les réponses de $overrides passent en premier. */
    private function wordpress(array &$calls, array $overrides = []): void
    {
        $this->wpCalls = &$calls;
        $this->wpOverrides = $overrides;
        if ($this->wpFaked) {
            return;
        }
        $this->wpFaked = true;
        $state = 'draft';
        Http::fake(function (HttpRequest $request) use (&$state) {
            $this->wpCalls[] = $request;
            $count = count($this->wpCalls);
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $key = $request->method().' '.preg_replace('#^/wp-json/wp/v2/#', '', $path);
            if (array_key_exists($key, $this->wpOverrides)) {
                $override = $this->wpOverrides[$key];

                return $override instanceof \Closure ? $override($request) : $override;
            }

            return match (true) {
                $key === 'GET users/me' => Http::response(['name' => 'Gérant', 'capabilities' => ['publish_posts' => true, 'upload_files' => true]]),
                $key === 'GET categories' => Http::response([['id' => 3, 'name' => 'Conseils toiture']]),
                $key === 'POST categories' => Http::response(['id' => 77, 'name' => 'Réalisations'], 201),
                str_starts_with($key, 'GET categories/') => Http::response(['id' => 77]),
                $key === 'POST media' => Http::response(['id' => 500 + $count, 'source_url' => self::SITE.'/wp-content/uploads/photo-'.$count.'.jpg'], 201),
                str_starts_with($key, 'POST media/') => Http::response(['id' => 1]),
                $key === 'POST posts' => Http::response(['id' => 99, 'link' => self::SITE.'/?p=99', 'status' => $state = 'draft'], 201),
                // L'article garde son état tant qu'on ne le change pas.
                str_starts_with($key, 'POST posts/') => Http::response(['id' => 99, 'link' => ($state = $request['status'] ?? $state) === 'publish' ? self::SITE.'/conseils/demoussage-massy/' : self::SITE.'/?p=99', 'status' => $state]),
                default => Http::response(['code' => 'rest_no_route'], 404),
            };
        });
    }

    public function test_only_the_manager_can_publish_chantiers(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->get(route('site-posts.index'))->assertForbidden();
        $this->get(route('site-posts.create'))->assertForbidden();
        $this->get(route('settings.publishing'))->assertForbidden();
        $this->get(route('photos.worksite', $this->worksite))->assertOk()->assertDontSee('Publier sur le site');

        $this->actingAs($this->admin());
        $this->photo();
        $this->get(route('photos.worksite', $this->worksite))->assertSee(route('site-posts.create', ['worksite' => $this->worksite->id]), false);
        $this->get(route('dashboard'))->assertSee(route('site-posts.create'), false);
    }

    public function test_settings_keep_the_secrets_encrypted_and_check_the_site(): void
    {
        $this->actingAs($this->admin());
        $this->get(route('settings.publishing'))->assertOk()->assertSee('Mot de passe d\'application', false)->assertSee('Clé de l\'API Claude', false);

        $this->put(route('settings.publishing'), ['wp_url' => 'http://site.example'])->assertSessionHasErrors('wp_url');
        $this->put(route('settings.publishing'), ['claude_key' => 'ma-cle'])->assertSessionHasErrors('claude_key');
        $this->put(route('settings.publishing'), ['gallery_url' => 'http://site.example/galerie/'])->assertSessionHasErrors('gallery_url');
        $this->put(route('settings.publishing'), [
            'wp_url' => self::SITE.'/', 'wp_username' => 'gerant', 'wp_app_password' => 'abcd efgh ijkl mnop qrst uvwx', 'claude_key' => 'sk-ant-api03-secret',
        ])->assertSessionHasNoErrors();

        $stored = app(Settings::class)->get('publishing');
        $this->assertSame(self::SITE, $stored['wp_url']);
        $this->assertStringNotContainsString('abcd', $stored['wp_app_password']);
        $this->assertStringNotContainsString('secret', $stored['claude_key']);
        $config = app(PublishingSettings::class);
        $this->assertSame('abcd efgh ijkl mnop qrst uvwx', $config->appPassword());
        $this->assertSame('sk-ant-api03-secret', $config->claudeKey());
        $this->assertSame('https://devis.matts-couverture.fr/demande-de-devis', str_replace(rtrim((string) config('entreprise.client_url'), '/'), 'https://devis.matts-couverture.fr', $config->quoteUrl()));

        // Laissés vides : gardés. Cochés « Supprimer » : effacés.
        $this->put(route('settings.publishing'), ['wp_url' => self::SITE, 'wp_username' => 'gerant'])->assertSessionHasNoErrors();
        $this->assertNotNull(app(PublishingSettings::class)->appPassword());
        $page = $this->get(route('settings.publishing'))->assertOk();
        $page->assertDontSee('abcd efgh')->assertDontSee('sk-ant-api03-secret');

        $calls = [];
        $this->wordpress($calls);
        $this->post(route('settings.publishing.wordpress'))->assertSessionHas('status', 'Connexion réussie au site : compte « Gérant », qui peut publier des articles et des photos.');
        $this->assertSame(self::SITE.'/wp-json/wp/v2/users/me?context=edit', $calls[0]->url());
        $this->assertSame('Basic '.base64_encode('gerant:abcd efgh ijkl mnop qrst uvwx'), $calls[0]->header('Authorization')[0]);

        $this->wordpress($calls, ['GET users/me' => Http::response(['code' => 'incorrect_password', 'message' => 'Le mot de passe d&rsquo;application est incorrect.'], 401)]);
        $this->post(route('settings.publishing.wordpress'))->assertSessionHas('error', fn ($m) => str_contains($m, 'WordPress refuse la connexion') && str_contains($m, 'Le mot de passe d’application est incorrect.'));

        $this->put(route('settings.publishing'), ['wp_url' => self::SITE, 'forget_password' => '1', 'forget_key' => '1'])->assertSessionHasNoErrors();
        $this->assertNull(app(PublishingSettings::class)->appPassword());
        $this->assertNull(app(PublishingSettings::class)->claudeKey());
    }

    public function test_the_claude_key_check_is_free_and_explains_a_refused_key(): void
    {
        $this->connect();
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode(['input_tokens' => 8])),
            new PsrResponse(401, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']])),
        ]));
        $stack->push(Middleware::history($history));
        $this->app->instance(SitePostWriter::class, app(SitePostWriter::class)->withTransporter(new Guzzle(['handler' => $stack])));

        $this->actingAs($this->admin());
        $this->post(route('settings.publishing.claude'))->assertSessionHas('status', 'Clé Claude valide (vérification gratuite, rien n\'a été rédigé).');
        $this->assertStringEndsWith('/v1/messages/count_tokens', (string) $history[0]['request']->getUri()->getPath());
        $this->assertSame('Bearer sk-ant-essai', $history[0]['request']->getHeaderLine('Authorization'));

        $this->post(route('settings.publishing.claude'))->assertSessionHas('error', fn ($m) => str_contains($m, 'La clé Claude est refusée'));
    }

    public function test_a_chantier_is_prepared_in_four_steps_and_written_by_claude_without_private_details(): void
    {
        Carbon::setTestNow('2026-12-24 10:00');
        $this->connect();
        $this->claude($this->reply());
        $this->actingAs($this->admin());
        $before = $this->photo('avant');
        $this->photo('simulation');

        $page = $this->get(route('site-posts.create', ['worksite' => $this->worksite->id]))->assertOk()
            ->assertSee('Photos')->assertSee('Travaux')->assertSee('Ce que vous avez fait')->assertSee('Ville')
            ->assertSee('Ma position')->assertSee('Dicter')->assertSee('Démoussage de toiture');
        // La position et le micro sont permis sur cet écran (refusés sur les autres pages).
        $page->assertHeader('Permissions-Policy', 'geolocation=(self), microphone=(self), payment=()');
        $this->get(route('dashboard'))->assertHeader('Permissions-Policy', 'geolocation=(), microphone=(), payment=()');
        // Les simulations de couleur ne sont pas proposées.
        $this->assertSame(1, substr_count($page->getContent(), 'name="photo_ids[]"'));

        $this->post(route('site-posts.store'), [
            'worksite_id' => $this->worksite->id,
            'photo_ids' => [$before->id],
            'photos' => [$this->phonePhoto()],
            'work_type' => 'démoussage de toiture',
            'notes' => 'Chez Mme Duchemin au 12 rue des Lilas, toit plein de mousse. Tél 06 12 34 56 78, jeanne@example.com, voiture AB-123-CD devant.',
            'city' => 'Massy', 'postal_code' => '91300', 'work_month' => '2026-12',
        ])->assertSessionHasNoErrors()->assertSessionHas('status', 'Texte prêt : relisez-le, corrigez si besoin, puis envoyez-le sur le site.');

        $post = SitePost::query()->firstOrFail();
        $this->assertSame('Démoussage de toiture à Massy (91), décembre 2026', $post->title);
        $this->assertSame('Une toiture envahie par la mousse à Massy', $post->sections[0]['heading']);
        // Mise en forme Markdown retirée.
        $this->assertSame('Nos travaux de démoussage', $post->sections[1]['heading']);
        $this->assertSame("Nettoyage puis traitement anti-mousse.\n\nDeux tuiles remplacées.", $post->sections[1]['text']);
        $this->assertSame(1000, $post->ai_input_tokens);
        $this->assertSame(1500, $post->ai_output_tokens);
        $this->assertEqualsWithDelta(0.034, (float) $post->ai_cost, 0.0001);

        // Photo choisie d'abord, puis la photo du téléphone, rangée dans les photos du chantier (« Après ») sans ses informations cachées.
        $images = $post->imageList();
        $this->assertCount(2, $images);
        $this->assertSame($before->id, $images[0]['photo_id']);
        $added = Photo::query()->findOrFail($images[1]['photo_id']);
        $this->assertSame('apres', $added->category);
        $this->assertSame($this->worksite->id, $added->worksite_id);
        $this->assertStringNotContainsString('GPSLatitude', Storage::disk('local')->get($added->path));
        $this->assertStringNotContainsString('Exif', Storage::disk('local')->get($added->path));

        // Ce que l'IA a reçu : bon modèle, effort, format, relais automatique, et ni nom ni adresse.
        $request = $this->sent[0]['request'];
        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame('claude-opus-5-6', $body['model']);
        $this->assertSame('default', $body['fallbacks']);
        $this->assertSame('low', $body['output_config']['effort']);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $this->assertArrayNotHasKey('thinking', $body);
        $this->assertStringContainsString('server-side-fallback-2026-07-01', $request->getHeaderLine('anthropic-beta'));
        $this->assertStringContainsString("Matt's Couverture", is_string($body['system']) ? $body['system'] : json_encode($body['system']));
        $prompt = $body['messages'][0]['content'];
        $this->assertStringContainsString('Ville du chantier : Massy (91)', $prompt);
        $this->assertStringContainsString('Date des travaux : décembre 2026', $prompt);
        $this->assertStringContainsString('Photos sur la page : 2 (1 avant les travaux, 1 après les travaux)', $prompt);
        foreach (['Duchemin', 'Jeanne', 'Lilas', '12 rue', '06 12', 'jeanne@', 'AB-123-CD'] as $private) {
            $this->assertStringNotContainsString($private, $prompt, $private.' ne doit pas partir à l\'IA');
        }
        $this->assertStringContainsString('toit plein de mousse', $prompt);

        $this->get(route('site-posts.edit', $post))->assertOk()->assertSee('Une toiture envahie par la mousse à Massy')
            ->assertSee('Envoyer en brouillon sur le site')->assertSee('0,03 $');
        $this->get(route('site-posts.image', [$post, 1, 'mini']))->assertOk();
        $this->get(route('site-posts.image', [$post, 5, 'mini']))->assertNotFound();
    }

    public function test_without_a_chantier_the_phone_photos_belong_to_the_page_only(): void
    {
        $this->connect(claude: false);
        $this->actingAs($this->admin());
        $this->get(route('site-posts.create'))->assertOk()->assertSee('Partir d\'un chantier de l\'application', false);

        $this->post(route('site-posts.store'), ['work_type' => 'Pose de gouttières', 'city' => 'Palaiseau'])
            ->assertSessionHasErrors('photos');
        $this->post(route('site-posts.store'), ['photos' => [$this->phonePhoto()], 'work_type' => 'Pose de gouttières', 'city' => 'Palaiseau', 'postal_code' => '91120'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn ($m) => str_contains($m, 'Écrivez le texte ci-dessous'));

        $post = SitePost::query()->firstOrFail();
        $this->assertNull($post->worksite_id);
        $image = $post->imageList()[0];
        $this->assertNull($image['photo_id']);
        $this->assertStringStartsWith('site-posts/', $image['path']);
        $this->assertStringNotContainsString('GPSLatitude', Storage::disk('local')->get($image['path']));
        $this->assertSame(0, Photo::query()->count());

        // Sans texte : pas d'envoi.
        $calls = [];
        $this->wordpress($calls);
        $this->put(route('site-posts.update', [$post, 'then' => 'send']), ['work_type' => 'Pose de gouttières', 'city' => 'Palaiseau', 'keep' => [0]])
            ->assertSessionHas('error', 'Écrivez d\'abord le texte de la page (ou faites-le rédiger par l\'IA).');
        $this->assertCount(0, $calls);

        // Supprimé : ses photos aussi.
        $this->delete(route('site-posts.destroy', $post))->assertRedirect(route('site-posts.index'));
        $this->assertFalse(Storage::disk('local')->exists($image['path']));
    }

    public function test_the_page_is_sent_as_a_draft_then_put_online_and_taken_down(): void
    {
        $this->connect();
        $this->actingAs($this->admin());
        $first = $this->photo('avant');
        $second = $this->photo('apres');
        $post = SitePost::query()->create([
            'worksite_id' => $this->worksite->id, 'work_type' => 'Démoussage de toiture', 'city' => 'Massy', 'postal_code' => '91300',
            'work_month' => '2026-12-01', 'title' => 'Démoussage de toiture à Massy (91), décembre 2026',
            'sections' => [['heading' => 'Le chantier', 'text' => "Toit couvert de mousse.\n\nNettoyage & traitement."]],
            'excerpt' => 'Démoussage de toiture à Massy.',
            'images' => [SitePostPublisher::fromPhoto($first), SitePostPublisher::fromPhoto($second)],
        ]);

        $calls = [];
        $this->wordpress($calls);
        $this->put(route('site-posts.update', [$post, 'then' => 'send']), [
            'title' => $post->title, 'work_type' => 'Démoussage de toiture', 'city' => 'Massy', 'postal_code' => '91300', 'work_month' => '2026-12',
            'sections' => [['heading' => 'Le chantier', 'text' => "Toit couvert de mousse.\n\nNettoyage & traitement."]],
            'excerpt' => 'Démoussage de toiture à Massy.', 'keep' => [0, 1], 'main' => 1,
        ])->assertSessionHas('status', 'Envoyé en brouillon sur votre site : vérifiez-le, puis touchez « Mettre en ligne ».');

        $post->refresh();
        $this->assertSame(99, $post->wp_post_id);
        $this->assertSame('draft', $post->wp_status);
        $this->assertSame('Brouillon sur le site', $post->statusLabel());
        // « Photo principale » : la seconde passe en tête.
        $this->assertSame($second->id, $post->imageList()[0]['photo_id']);
        $this->assertSame(77, app(PublishingSettings::class)->categoryId());

        $keys = array_map(fn ($r) => $r->method().' '.str_replace(self::SITE.'/wp-json/wp/v2/', '', strtok($r->url(), '?')), $calls);
        $this->assertSame(['GET categories', 'POST categories', 'POST media', 'POST media/503', 'POST media', 'POST media/505', 'POST posts'], $keys);
        $this->assertSame('attachment; filename="demoussage-de-toiture-massy-1.jpg"', $calls[2]->header('Content-Disposition')[0]);
        $this->assertSame('Démoussage de toiture à Massy : après les travaux', $calls[3]['alt_text']);
        $this->assertSame('Démoussage de toiture à Massy : avant les travaux', $calls[5]['alt_text']);

        $created = $calls[6];
        $this->assertSame('draft', $created['status']);
        $this->assertSame([77], $created['categories']);
        $this->assertSame(503, $created['featured_media']);
        $this->assertSame('Démoussage de toiture à Massy (91), décembre 2026', $created['title']);
        // Au style du site : fiche du chantier, photo principale, parties étiquetées, photos en grille, bande bleue.
        $content = $created['content'];
        $this->assertStringStartsWith('<!-- wp:html -->', $content);
        $this->assertStringNotContainsString('wp:button', $content);
        foreach (['>Lieu</p>', '>Massy (91)</p>', '>Date</p>', '>décembre 2026</p>', '>Travaux</p>', '>Démoussage de toiture</p>', '>2 photos du chantier</p>'] as $fact) {
            $this->assertStringContainsString($fact, $content);
        }
        $this->assertLessThan(strpos($content, '>Le chantier</h2>'), strpos($content, 'class="wp-image-503"'), 'photo principale avant le texte');
        $this->assertStringContainsString('aspect-ratio:3/2;object-fit:cover', $content);
        $this->assertLessThan(strpos($content, '>Le chantier</h2>'), strpos($content, '>Le besoin</p>'), 'étiquette bleue au-dessus du titre');
        $this->assertStringContainsString('>Toit couvert de mousse.</p>', $content);
        $this->assertStringContainsString('>Nettoyage &amp; traitement.</p>', $content);
        $this->assertLessThan(strpos($content, 'class="wp-image-505"'), strpos($content, '>Le chantier en photos</h2>'), 'autres photos en grille');
        $this->assertStringContainsString('>Avant</span>', $content);
        $this->assertStringContainsString('background:#2babe2', $content);
        $this->assertStringContainsString('>Un projet de toiture à Massy ?</h2>', $content);
        $this->assertStringContainsString('href="'.e(app(PublishingSettings::class)->quoteUrl()).'"', $content);
        $this->assertStringContainsString('>Demander un devis gratuit</a>', $content);
        $this->assertStringContainsString('href="tel:+33767926836"', $content);
        $this->assertStringContainsString('>Appeler : 07 67 92 68 36</a>', $content);
        $link = strpos($content, 'href="'.self::SITE.'/galerie/"');
        $this->assertNotFalse($link, 'lien vers « Nos réalisations »');
        $this->assertStringContainsString('>Voir toutes nos réalisations</a>', $content);
        $this->assertLessThan($link, strpos($content, 'class="wp-image-505"'));
        $this->assertLessThan(strpos($content, '>Un projet de toiture à Massy ?</h2>'), $link);
        $this->assertSame(6, substr_count($content, '<!-- wp:html -->'), 'fiche, photo, 1 partie, grille, lien et bande bleue : 6 blocs HTML');
        foreach (['Duchemin', 'Jeanne', 'Lilas'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($created->data()));
        }

        $this->get(route('site-posts.edit', $post))->assertSee(self::SITE.'/wp-admin/post.php?post=99&amp;action=edit', false)->assertSee('Mettre en ligne');

        // En ligne.
        $calls = [];
        $this->post(route('site-posts.publish', $post))->assertSessionHas('status', 'La page est en ligne sur votre site.');
        $post->refresh();
        $this->assertTrue($post->isOnline());
        $this->assertSame(self::SITE.'/conseils/demoussage-massy/', $post->wp_link);
        $this->assertNotNull($post->published_at);
        $this->get(route('site-posts.index'))->assertSee('En ligne sur le site')->assertSee(self::SITE.'/conseils/demoussage-massy/', false);
        $this->delete(route('site-posts.destroy', $post))->assertSessionHas('error', 'Retirez d\'abord la page du site.');

        // Modifications : l'article est mis à jour, les photos déjà sur le site ne repartent pas, il reste en ligne.
        $calls = [];
        $this->put(route('site-posts.update', [$post, 'then' => 'send']), [
            'title' => 'Démoussage à Massy', 'work_type' => 'Démoussage de toiture', 'city' => 'Massy', 'postal_code' => '91300', 'work_month' => '2026-12',
            'sections' => [['heading' => 'Le chantier', 'text' => 'Texte corrigé.']], 'excerpt' => 'x', 'keep' => [0, 1],
        ])->assertSessionHas('status', 'Modifications envoyées : la page en ligne est à jour.');
        $keys = array_map(fn ($r) => $r->method().' '.str_replace(self::SITE.'/wp-json/wp/v2/', '', strtok($r->url(), '?')), $calls);
        $this->assertSame(['GET categories/77', 'POST posts/99'], $keys);
        $this->assertArrayNotHasKey('status', $calls[1]->data());
        $this->assertSame('Démoussage à Massy', $calls[1]['title']);

        // Retirée : redevient un brouillon.
        $this->post(route('site-posts.unpublish', $post))->assertSessionHas('status', 'La page est retirée du site : elle reste en brouillon dans WordPress.');
        $this->assertSame('draft', $post->refresh()->wp_status);

        // Supprimée dans WordPress : on le dit et on pourra renvoyer.
        $this->wordpress($calls, ['POST posts/99' => Http::response(['code' => 'rest_post_invalid_id', 'message' => 'Identifiant d’article non valide.'], 404)]);
        $this->post(route('site-posts.publish', $post))->assertSessionHas('error', 'Cet article n\'existe plus sur le site (supprimé dans WordPress) : envoyez-le de nouveau.');
        $this->assertNull($post->refresh()->wp_post_id);
    }

    public function test_saving_alone_says_that_the_site_page_has_not_changed(): void
    {
        $this->connect();
        $this->actingAs($this->admin());
        $calls = [];
        $this->wordpress($calls);
        $post = SitePost::query()->create([
            'worksite_id' => $this->worksite->id, 'work_type' => 'Démoussage de toiture', 'city' => 'Massy', 'postal_code' => '91300',
            'title' => 'Démoussage à Massy', 'sections' => [['heading' => 'Le chantier', 'text' => 'Texte.']],
            'images' => [SitePostPublisher::fromPhoto($this->photo('apres'))],
        ]);
        $form = ['title' => 'Démoussage à Massy', 'work_type' => 'Démoussage de toiture', 'city' => 'Massy', 'postal_code' => '91300',
            'sections' => [['heading' => 'Le chantier', 'text' => 'Texte corrigé.']], 'excerpt' => 'x', 'keep' => [0]];

        // Jamais envoyé : simplement enregistré.
        $this->put(route('site-posts.update', $post), $form)
            ->assertSessionHas('status', 'Modifications enregistrées.')->assertSessionMissing('warning');

        // Déjà sur le site (en ligne ou en brouillon) : la correction est gardée ici, la page du site n'a pas bougé.
        foreach (['publish', 'draft'] as $status) {
            $post->forceFill(['wp_post_id' => 99, 'wp_status' => $status, 'wp_link' => self::SITE.'/conseils/demoussage-massy/'])->save();
            $page = $this->followingRedirects()->put(route('site-posts.update', $post), $form)
                ->assertOk()
                ->assertSee('<div class="alert alert-warning" role="status">Enregistré dans l&#039;application, mais la page du site n&#039;a pas encore changé. Pour la mettre à jour, touchez « Envoyer les modifications », plus bas.</div>', false)
                ->assertDontSee('alert-success', false)
                ->getContent();
            $this->assertMatchesRegularExpression('#</svg>\s*Envoyer les modifications\s*</button>#', $page, 'le bouton cité est bien à l\'écran');
        }
        $this->assertSame('Texte corrigé.', $post->refresh()->sections[0]['text']);
        $this->assertSame([], $calls, 'aucune demande au site');

        // Site plus relié : ce bouton n'existe pas, le message dit quoi faire.
        app(Settings::class)->set(['publishing.wp_username' => '']);
        $page = $this->followingRedirects()->put(route('site-posts.update', $post), $form)
            ->assertOk()->assertSee('Pour la mettre à jour, reliez d&#039;abord votre site : Réglages → Publication sur le site.</div>', false)->getContent();
        $this->assertDoesNotMatchRegularExpression('#Envoyer les modifications\s*</button>#', $page);
    }

    public function test_claude_refusals_and_bad_formats_are_handled(): void
    {
        $this->connect();
        $this->actingAs($this->admin());
        $photo = $this->photo();
        $data = ['worksite_id' => $this->worksite->id, 'photo_ids' => [$photo->id], 'work_type' => 'Réparation de toiture', 'city' => 'Massy'];

        // Format non respecté puis bon texte : un second essai, les deux comptés.
        $this->claude($this->reply('schema_enforcement_failed'), $this->reply());
        $this->post(route('site-posts.store'), $data)->assertSessionHas('status');
        $post = SitePost::query()->latest('id')->firstOrFail();
        $this->assertTrue($post->hasText());
        $this->assertSame(2000, $post->ai_input_tokens);
        $this->assertCount(2, $this->sent);

        // Refus : message clair, rien de rédigé, coût gardé.
        $this->claude($this->reply('refusal'));
        $this->post(route('site-posts.store'), $data)->assertSessionHas('error', 'L\'IA a refusé de rédiger ce texte. Reformulez vos notes, ou écrivez le texte vous-même.');
        $refused = SitePost::query()->latest('id')->firstOrFail();
        $this->assertFalse($refused->hasText());
        $this->assertSame(1000, $refused->ai_input_tokens);

        // Relais par un autre modèle : coût estimé à son prix.
        $this->claude($this->reply(model: 'claude-opus-4-8'));
        $this->put(route('site-posts.update', [$refused, 'then' => 'write']), ['work_type' => 'Réparation de toiture', 'city' => 'Massy', 'keep' => [0]])
            ->assertSessionHas('status', 'Nouveau texte prêt : relisez-le avant de l\'envoyer.');
        $this->assertEqualsWithDelta(0.034 + 0.0425, (float) $refused->refresh()->ai_cost, 0.0001);

        // Crédit épuisé.
        $stack = HandlerStack::create(new MockHandler([new PsrResponse(400, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'Your credit balance is too low to access the Anthropic API.']]))]));
        $this->app->instance(SitePostWriter::class, app(SitePostWriter::class)->withTransporter(new Guzzle(['handler' => $stack])));
        $this->put(route('site-posts.update', [$refused, 'then' => 'write']), ['work_type' => 'Réparation de toiture', 'city' => 'Massy', 'keep' => [0]])
            ->assertSessionHas('error', fn ($m) => str_starts_with($m, 'Crédit Claude épuisé'));
    }

    public function test_the_site_is_linked_in_one_touch_through_the_wordpress_approval_page(): void
    {
        app(Settings::class)->set(['publishing.wp_url' => self::SITE]);
        $this->actingAs($this->admin());
        $this->get(route('settings.publishing'))->assertOk()->assertSee('Relier mon site WordPress')->assertSee(route('settings.publishing.connect'), false);

        // Le bouton ouvre la page officielle de WordPress, avec le retour vers l'application et un jeton à usage unique.
        $response = $this->get(route('settings.publishing.connect'));
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith(self::SITE.'/wp-admin/authorize-application.php?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('Application Matt\'s Couverture', $query['app_name']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $query['app_id']);
        $state = session('publishing.link_state');
        $this->assertSame(40, strlen($state));
        $this->assertSame(route('settings.publishing.linked', ['etat' => $state]), $query['success_url']);
        $this->assertSame(route('settings.publishing.linked', ['etat' => $state, 'refus' => 1]), $query['reject_url']);

        // Retour d'un autre lien (jeton faux) : rien n'est enregistré.
        $this->get(route('settings.publishing.linked', ['etat' => 'faux', 'user_login' => 'pirate', 'password' => 'abcdABCD1234abcdABCD1234']))
            ->assertRedirect(route('settings.publishing'))->assertSessionHas('error', 'Ce retour de WordPress a expiré : touchez de nouveau « Relier mon site WordPress ».');
        $this->assertNull(app(PublishingSettings::class)->appPassword());

        // Accès refusé dans WordPress.
        $this->get(route('settings.publishing.connect'));
        $this->get(route('settings.publishing.linked', ['etat' => session('publishing.link_state'), 'refus' => 1, 'success' => 'false']))
            ->assertSessionHas('error', 'Accès refusé dans WordPress : rien n\'a été enregistré.');
        $this->assertNull(app(PublishingSettings::class)->appPassword());

        // Réponse incomplète.
        $this->get(route('settings.publishing.connect'));
        $this->get(route('settings.publishing.linked', ['etat' => session('publishing.link_state'), 'user_login' => 'gerant', 'password' => 'court']))
            ->assertSessionHas('error', fn ($m) => str_starts_with($m, 'WordPress n\'a pas renvoyé'));

        // Accord donné : identifiant et mot de passe d'application enregistrés (chiffré), retour aux réglages.
        $this->get(route('settings.publishing.connect'));
        $state = session('publishing.link_state');
        $this->get(route('settings.publishing.linked', ['etat' => $state, 'site_url' => self::SITE, 'user_login' => 'gerant', 'password' => 'Ab12Cd34Ef56Gh78Ij90Kl12']))
            ->assertRedirect(route('settings.publishing'))
            ->assertSessionHas('status', 'Site relié : identifiant « gerant » et mot de passe d\'application enregistrés. Touchez « Tester la connexion au site » pour vérifier.');
        $config = app(PublishingSettings::class);
        $this->assertSame('gerant', $config->username());
        $this->assertSame('Ab12Cd34Ef56Gh78Ij90Kl12', $config->appPassword());
        $this->assertStringNotContainsString('Ab12Cd34', (string) app(Settings::class)->get('publishing.wp_app_password'));
        $this->assertTrue($config->wordpressReady());
        $this->get(route('settings.publishing'))->assertSee('Site relié avec l\'identifiant « gerant »', false)->assertDontSee('Ab12Cd34');

        // Le même retour ne sert qu'une fois.
        $this->get(route('settings.publishing.linked', ['etat' => $state, 'user_login' => 'autre', 'password' => 'Zz12Cd34Ef56Gh78Ij90Kl12']))->assertSessionHas('error');
        $this->assertSame('gerant', app(PublishingSettings::class)->username());

        // Adresse du site sans https : on le dit, WordPress n'est pas ouvert.
        app(Settings::class)->set(['publishing.wp_url' => '', 'company.website' => 'http://site.example']);
        $this->get(route('settings.publishing.connect'))->assertRedirect(route('settings.publishing'))
            ->assertSessionHas('error', fn ($m) => str_starts_with($m, 'L\'adresse du site doit commencer par https://'));

        // Réservé au gérant.
        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->get(route('settings.publishing.connect'))->assertForbidden();
        $this->get(route('settings.publishing.linked', ['etat' => 'x']))->assertForbidden();
    }

    public function test_the_page_follows_the_site_style_whatever_the_chantier(): void
    {
        app(Settings::class)->set(['company.phone' => '']);
        $post = new SitePost([
            'work_type' => 'Ravalement de façade', 'city' => 'Palaiseau', 'postal_code' => '91120',
            'sections' => [['heading' => '', 'text' => "Façade nettoyée.\nPuis peinte."], ['heading' => 'Résultat', 'text' => 'Comme neuve.']],
            'images' => [['photo_id' => null, 'path' => 'site-posts/a.jpg', 'thumb' => 'site-posts/a-mini.jpg', 'category' => null, 'media_id' => 7, 'media_url' => 'https://site.example/a.jpg']],
        ]);

        $content = app(SitePostPublisher::class)->content($post);
        // Sans mois : pas de carte « Date » ; une seule photo : pas de grille ; façade : la bande le dit ; sans téléphone : pas de bouton d'appel.
        $this->assertStringNotContainsString('>Date</p>', $content);
        $this->assertStringContainsString('>1 photo du chantier</p>', $content);
        $this->assertStringNotContainsString('Le chantier en photos', $content);
        $this->assertStringContainsString('>Un projet de façade à Palaiseau ?</h2>', $content);
        $this->assertStringNotContainsString('tel:', $content);
        $this->assertStringContainsString(">Façade nettoyée.<br>\nPuis peinte.</p>", $content);
        $this->assertStringContainsString('>Les travaux</p><h2', $content);
        $this->assertStringContainsString('alt="Ravalement de façade à Palaiseau : photo du chantier"', $content);
        $this->assertStringContainsString('>Voir toutes nos réalisations</a>', $content);

        app(Settings::class)->set(['publishing.gallery_url' => 'https://site.example/nos-chantiers/']);
        $this->assertStringContainsString('href="https://site.example/nos-chantiers/"', app(SitePostPublisher::class)->content($post));
    }

    public function test_an_unusual_answer_from_the_site_or_the_ai_gives_a_clear_message_never_an_error_page(): void
    {
        $this->connect();
        $this->actingAs($this->admin());
        $calls = [];

        // Site momentanément indisponible, renvoyé par un intermédiaire (la réponse arrive comme un incident).
        $this->wordpress($calls, ['GET users/me' => fn () => throw new RequestException(new Response(new PsrResponse(502, ['Content-Type' => 'text/html'], '<html>Bad gateway</html>')))]);
        $this->post(route('settings.publishing.wordpress'))->assertRedirect()
            ->assertSessionHas('error', 'Le site est momentanément indisponible (erreur 502) : réessayez dans quelques minutes.');

        // Bloqué par un filtre de sécurité (page HTML, pas WordPress).
        $this->wordpress($calls, ['GET users/me' => Http::response('<html>Accès refusé</html>', 403, ['Content-Type' => 'text/html'])]);
        $this->post(route('settings.publishing.wordpress'))
            ->assertSessionHas('error', fn ($m) => str_starts_with($m, 'Le site a bloqué la demande de l\'application'));

        // Problème inattendu : un message, jamais une page d'erreur.
        $this->wordpress($calls, ['GET users/me' => fn () => throw new \RuntimeException('incident imprévu')]);
        $this->post(route('settings.publishing.wordpress'))->assertRedirect()
            ->assertSessionHas('error', fn ($m) => str_starts_with($m, 'Le site a répondu de façon inhabituelle'));

        // Pendant un envoi aussi.
        $photo = $this->photo();
        $post = SitePost::query()->create([
            'worksite_id' => $this->worksite->id, 'work_type' => 'Démoussage de toiture', 'city' => 'Massy',
            'sections' => [['heading' => 'Le chantier', 'text' => 'Toit nettoyé.']], 'images' => [SitePostPublisher::fromPhoto($photo)],
        ]);
        $this->wordpress($calls, ['GET categories' => fn () => throw new \RuntimeException('incident imprévu')]);
        $this->put(route('site-posts.update', [$post, 'then' => 'send']), ['work_type' => 'Démoussage de toiture', 'city' => 'Massy', 'sections' => [['heading' => 'Le chantier', 'text' => 'Toit nettoyé.']], 'keep' => [0]])
            ->assertRedirect(route('site-posts.edit', $post))
            ->assertSessionHas('error', fn ($m) => str_starts_with($m, 'Le site a répondu de façon inhabituelle'));

        // L'IA : incident imprévu pendant la vérification de la clé.
        $stack = HandlerStack::create(new MockHandler([new \RuntimeException('incident imprévu')]));
        $this->app->instance(SitePostWriter::class, app(SitePostWriter::class)->withTransporter(new Guzzle(['handler' => $stack])));
        $this->post(route('settings.publishing.claude'))->assertRedirect()->assertSessionHas('error');
    }

    public function test_the_guide_explains_publishing_to_the_manager_only(): void
    {
        $this->actingAs($this->admin());
        $this->get(route('guide'))->assertOk()->assertSee('Chantiers sur le site')->assertSee('Mettre en ligne')->assertSee('Relier mon site WordPress');
        $this->get(route('site-posts.index'))->assertOk()->assertSee('href="'.route('guide').'#site"', false);
        $this->get(route('settings.publishing'))->assertSee('href="'.route('guide').'#site"', false);

        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->get(route('guide'))->assertOk()->assertDontSee('Chantiers sur le site');
    }

    public function test_private_details_are_removed_from_the_notes(): void
    {
        $worksite = $this->worksite->load('client');
        $clean = PrivacyFilter::clean(
            'Chez Monsieur Duchemin, 12 rue des Lilas (Jeanne était là). Voisin au 3 bis avenue Victor Hugo, rue des Lilas encore. '
            .'Mise en place Velux, 2 cours de tuiles refaits. Appeler le 01.69.12.34.56 ou +33 6 12 34 56 78, mail j.d@exemple.fr. Camion GH-456-JK.',
            $worksite,
        );

        foreach (['Duchemin', 'Jeanne', 'Lilas', 'Victor Hugo', '01.69', '+33', 'j.d@', 'GH-456-JK'] as $private) {
            $this->assertStringNotContainsString($private, $clean, $private);
        }
        // Le vocabulaire du métier reste.
        $this->assertStringContainsString('Mise en place Velux', $clean);
        $this->assertStringContainsString('2 cours de tuiles refaits', $clean);
        $this->assertSame('91', SitePost::department('91300'));
        $this->assertSame('2A', SitePost::department('20000'));
        $this->assertSame('2B', SitePost::department('20200'));
        $this->assertSame('974', SitePost::department('97400'));
        $this->assertNull(SitePost::department('913'));
    }
}

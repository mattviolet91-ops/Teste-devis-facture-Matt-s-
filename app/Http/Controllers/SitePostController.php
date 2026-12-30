<?php

namespace App\Http\Controllers;

use App\Models\CatalogCategory;
use App\Models\Photo;
use App\Models\Quote;
use App\Models\SitePost;
use App\Models\Worksite;
use App\Services\ActivityLogger;
use App\Services\PhotoService;
use App\Services\Publishing\PublishingSettings;
use App\Services\Publishing\SitePostPublisher;
use App\Services\Publishing\SitePostWriter;
use App\Services\Publishing\WordpressException;
use App\Services\Publishing\WriterException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Publier un chantier sur le site (rubrique « Réalisations ») : photos, travaux, notes dictées
 * et ville ; texte rédigé par l'IA puis relu ; envoi en brouillon, mise en ligne, retrait.
 */
class SitePostController extends Controller
{
    private const COMMON_WORKS = [
        'Démoussage de toiture', 'Nettoyage de toiture', 'Traitement hydrofuge de toiture', 'Réfection de toiture',
        'Rénovation de toiture', 'Réparation de toiture', 'Remplacement de tuiles', 'Recherche de fuite',
        'Réfection de faîtage', 'Pose de gouttières', 'Remplacement de gouttières', 'Zinguerie',
        'Étanchéité de toit terrasse', 'Pose de fenêtre de toit', 'Couverture en ardoise', 'Couverture en bac acier',
        'Isolation de toiture', 'Réparation de cheminée', 'Ravalement de façade', 'Peinture de façade', 'Nettoyage de façade',
    ];

    public function index(PublishingSettings $config): View
    {
        return view('site-posts.index', [
            'posts' => SitePost::query()->latest('id')->paginate(30),
            'ready' => $config->wordpressReady(),
        ]);
    }

    public function create(Request $request, PublishingSettings $config): Response
    {
        $worksite = $request->filled('worksite') ? Worksite::query()->with('client')->find((int) $request->query('worksite')) : null;

        return $this->withDevices(response()->view('site-posts.create', [
            'worksite' => $worksite,
            'photos' => $worksite ? $worksite->photos()->where('category', '!=', 'simulation')->get() : collect(),
            'worksites' => $worksite ? collect() : Worksite::query()->with('client')->latest('updated_at')->limit(50)->get(),
            'workTypes' => $this->workTypes($worksite),
            'wordpressReady' => $config->wordpressReady(),
            'claudeReady' => $config->claudeReady(),
        ]));
    }

    public function store(Request $request, PhotoService $photos, SitePostWriter $writer, PublishingSettings $config): RedirectResponse
    {
        $data = $request->validate($this->rules() + [
            'worksite_id' => ['nullable', 'integer', 'exists:worksites,id'],
            'photo_ids' => ['nullable', 'array', 'max:12'],
            'photo_ids.*' => ['integer'],
        ], $this->messages());

        $worksite = ! empty($data['worksite_id']) ? Worksite::query()->with('client')->find($data['worksite_id']) : null;
        $chosen = $worksite
            ? $worksite->photos()->whereIn('id', (array) ($data['photo_ids'] ?? []))->where('category', '!=', 'simulation')->get()
            : collect();
        if ($chosen->isEmpty() && ! $request->hasFile('photos')) {
            return back()->withInput()->withErrors(['photos' => 'Choisissez au moins une photo du chantier.']);
        }

        $images = $chosen->sortBy(fn (Photo $p) => array_search($p->id, $data['photo_ids'] ?? [], false))
            ->map(fn (Photo $p) => SitePostPublisher::fromPhoto($p))->values()->all();
        try {
            $images = array_merge($images, $this->upload($request, $photos, $worksite));
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['photos' => $e->getMessage()]);
        }

        $post = new SitePost($this->fields($data) + ['images' => array_slice($images, 0, 12)]);
        $post->worksite()->associate($worksite);
        $post->title = $post->defaultTitle();
        $post->created_by = $request->user()->id;
        $post->save();
        ActivityLogger::log('site_post.created', 'Chantier préparé pour le site : '.$post->title, $post);

        if (! $config->claudeReady()) {
            return redirect()->route('site-posts.edit', $post)
                ->with('status', 'Chantier enregistré. Écrivez le texte ci-dessous (ou ajoutez votre clé Claude dans Réglages → Publication sur le site pour le faire rédiger).');
        }

        $error = $this->writeText($post, $writer);

        return redirect()->route('site-posts.edit', $post)->with($error ? 'error' : 'status', $error ?? 'Texte prêt : relisez-le, corrigez si besoin, puis envoyez-le sur le site.');
    }

    public function edit(SitePost $sitePost, PublishingSettings $config): Response
    {
        $sections = $sitePost->filledSections();

        return $this->withDevices(response()->view('site-posts.edit', [
            'post' => $sitePost->load('worksite.client'),
            'sections' => array_pad($sections, max(SitePost::SECTIONS, count($sections)), ['heading' => '', 'text' => '']),
            'workTypes' => $this->workTypes($sitePost->worksite),
            'siteUrl' => $config->siteUrl(),
            'wordpressReady' => $config->wordpressReady(),
            'claudeReady' => $config->claudeReady(),
        ]));
    }

    /** « Ma position » et « Dicter » : la position et le micro sont permis sur ces deux écrans (refusés ailleurs). */
    private function withDevices(Response $response): Response
    {
        $response->headers->set('Permissions-Policy', 'geolocation=(self), microphone=(self), payment=()');

        return $response;
    }

    /** Enregistre la relecture ; puis, selon le bouton : rédiger à nouveau ou envoyer sur le site. */
    public function update(Request $request, SitePost $sitePost, PhotoService $photos, SitePostWriter $writer, SitePostPublisher $publisher, PublishingSettings $config): RedirectResponse
    {
        $data = $request->validate($this->rules() + [
            'title' => ['nullable', 'string', 'max:200'],
            'sections' => ['nullable', 'array', 'max:'.SitePost::SECTIONS],
            'sections.*.heading' => ['nullable', 'string', 'max:200'],
            'sections.*.text' => ['nullable', 'string', 'max:4000'],
            'excerpt' => ['nullable', 'string', 'max:300'],
            'keep' => ['nullable', 'array'],
            'keep.*' => ['integer'],
            'main' => ['nullable', 'integer'],
        ], $this->messages());

        // Photos cochées « Garder », la photo principale en premier, puis les nouvelles.
        $images = $sitePost->imageList();
        $keep = array_map('intval', (array) ($data['keep'] ?? []));
        $kept = array_filter($images, fn ($index) => in_array($index, $keep, true), ARRAY_FILTER_USE_KEY);
        $main = (int) ($data['main'] ?? -1);
        if (isset($kept[$main])) {
            $kept = [$main => $kept[$main]] + $kept;
        }
        try {
            $added = $this->upload($request, $photos, $sitePost->worksite);
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['photos' => $e->getMessage()]);
        }
        $this->forget(array_diff_key($images, $kept));
        $kept = array_slice(array_merge(array_values($kept), $added), 0, 12);

        $oldTitle = $sitePost->defaultTitle();
        $sitePost->fill($this->fields($data) + [
            'images' => $kept,
            'sections' => array_map(fn ($s) => ['heading' => trim((string) ($s['heading'] ?? '')), 'text' => trim((string) ($s['text'] ?? ''))], array_values((array) ($data['sections'] ?? []))),
            'excerpt' => trim((string) ($data['excerpt'] ?? '')),
        ]);
        $title = trim((string) ($data['title'] ?? ''));
        // Titre laissé tel que proposé : il suit les travaux, la ville et le mois.
        $sitePost->title = $title === '' || $title === $oldTitle ? $sitePost->defaultTitle() : $title;
        $sitePost->save();

        $then = (string) $request->query('then');
        if ($then === 'write') {
            $error = $this->writeText($sitePost, $writer);

            return redirect()->route('site-posts.edit', $sitePost)->with($error ? 'error' : 'status', $error ?? 'Nouveau texte prêt : relisez-le avant de l\'envoyer.');
        }
        if ($then === 'send') {
            return $this->sendToSite($sitePost, $publisher);
        }

        // Déjà sur le site : « Enregistrer » ne met pas la page à jour, on le dit (en orange, pas en vert).
        if ($sitePost->isOnSite()) {
            return redirect()->route('site-posts.edit', $sitePost)->with('warning', 'Enregistré dans l\'application, mais la page du site n\'a pas encore changé. '.($config->wordpressReady()
                ? 'Pour la mettre à jour, touchez « Envoyer les modifications », plus bas.'
                : 'Pour la mettre à jour, reliez d\'abord votre site : Réglages → Publication sur le site.'));
        }

        return redirect()->route('site-posts.edit', $sitePost)->with('status', 'Modifications enregistrées.');
    }

    public function publish(SitePost $sitePost, SitePostPublisher $publisher): RedirectResponse
    {
        try {
            $publisher->publish($sitePost);
        } catch (WordpressException $e) {
            return back()->with('error', $e->getMessage());
        }
        ActivityLogger::log('site_post.published', 'Chantier mis en ligne sur le site : '.$sitePost->title, $sitePost);

        return back()->with('status', $sitePost->isOnline() ? 'La page est en ligne sur votre site.' : 'WordPress a gardé l\'article : '.mb_strtolower($sitePost->statusLabel()).'.');
    }

    public function unpublish(SitePost $sitePost, SitePostPublisher $publisher): RedirectResponse
    {
        try {
            $publisher->unpublish($sitePost);
        } catch (WordpressException $e) {
            return back()->with('error', $e->getMessage());
        }
        ActivityLogger::log('site_post.unpublished', 'Chantier retiré du site : '.$sitePost->title, $sitePost);

        return back()->with('status', 'La page est retirée du site : elle reste en brouillon dans WordPress.');
    }

    public function destroy(SitePost $sitePost): RedirectResponse
    {
        if ($sitePost->isOnline()) {
            return back()->with('error', 'Retirez d\'abord la page du site.');
        }
        $this->forget($sitePost->imageList());
        $sitePost->delete();
        ActivityLogger::log('site_post.deleted', 'Chantier à publier supprimé : '.$sitePost->title);

        return redirect()->route('site-posts.index')->with('status', 'Supprimé de l\'application.'.($sitePost->wp_post_id ? ' Le brouillon reste dans WordPress : vous pouvez l\'y mettre à la corbeille.' : ''));
    }

    public function image(SitePost $sitePost, int $index, string $variant): Response
    {
        $image = $sitePost->imageList()[$index] ?? abort(404);
        $path = (string) ($variant === 'mini' ? ($image['thumb'] ?? $image['path']) : $image['path']);
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, max-age=604800']);
    }

    private function sendToSite(SitePost $post, SitePostPublisher $publisher): RedirectResponse
    {
        $first = ! $post->wp_post_id;
        if (! $post->hasText()) {
            return redirect()->route('site-posts.edit', $post)->with('error', 'Écrivez d\'abord le texte de la page (ou faites-le rédiger par l\'IA).');
        }

        @set_time_limit(180);
        try {
            $publisher->send($post);
        } catch (WordpressException $e) {
            return redirect()->route('site-posts.edit', $post)->with('error', $e->getMessage());
        }
        ActivityLogger::log('site_post.sent', 'Chantier envoyé sur le site : '.$post->title, $post);

        return redirect()->route('site-posts.edit', $post)->with('status', $first || ! $post->isOnline()
            ? 'Envoyé en brouillon sur votre site : vérifiez-le, puis touchez « Mettre en ligne ».'
            : 'Modifications envoyées : la page en ligne est à jour.');
    }

    /** Rédaction par l'IA ; renvoie le message d'erreur s'il y en a un. */
    private function writeText(SitePost $post, SitePostWriter $writer): ?string
    {
        @set_time_limit(180);
        try {
            $result = $writer->write($post);
        } catch (WriterException $e) {
            $this->addUsage($post, $e->usage);
            $post->save();

            return $e->getMessage();
        }

        $post->sections = $result['sections'];
        $post->excerpt = $result['excerpt'];
        $this->addUsage($post, $result);
        $post->save();

        return null;
    }

    private function addUsage(SitePost $post, array $usage): void
    {
        $post->ai_input_tokens += (int) ($usage['input_tokens'] ?? 0);
        $post->ai_output_tokens += (int) ($usage['output_tokens'] ?? 0);
        $post->ai_cost = round((float) $post->ai_cost + (float) ($usage['cost'] ?? 0), 4);
    }

    /** Photos ajoutées depuis le téléphone : dans les photos du chantier (« Après ») s'il y en a un. */
    private function upload(Request $request, PhotoService $photos, ?Worksite $worksite): array
    {
        $added = [];
        foreach ((array) $request->file('photos', []) as $file) {
            if ($worksite && $worksite->client) {
                $added[] = SitePostPublisher::fromPhoto($photos->store($file, $worksite->client, $worksite, 'apres'));
            } else {
                $stored = $photos->storeLoose($file, 'site-posts/'.now()->format('Y-m'));
                $added[] = ['photo_id' => null, 'path' => $stored['path'], 'thumb' => $stored['thumb'], 'category' => null, 'media_id' => null, 'media_url' => null];
            }
        }
        if ($added && $worksite) {
            ActivityLogger::log('photo.added', count($added).' photo(s) ajoutée(s) : '.$worksite->fullAddress(), $worksite);
        }

        return $added;
    }

    /** Photos retirées : celles du chantier restent dans ses photos ; les autres sont effacées. */
    private function forget(array $images): void
    {
        foreach ($images as $image) {
            if (empty($image['photo_id']) && str_starts_with((string) ($image['path'] ?? ''), 'site-posts/')) {
                Storage::disk('local')->delete(array_filter([$image['path'], $image['thumb'] ?? null]));
            }
        }
    }

    private function rules(): array
    {
        return [
            'photos' => ['nullable', 'array', 'max:12'],
            'photos.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:20480'],
            'work_type' => ['required', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'city' => ['required', 'string', 'max:120'],
            'postal_code' => ['nullable', 'string', 'regex:/^\d{5}$/'],
            'work_month' => ['nullable', 'date_format:Y-m'],
        ];
    }

    private function messages(): array
    {
        return [
            'photos.*.mimes' => 'Format non pris en charge : prenez la photo en JPEG (réglage « Le plus compatible » sur iPhone).',
            'photos.*.max' => 'Photo trop lourde (20 Mo maximum).',
            'photos.max' => '12 photos au plus.',
            'work_type.required' => 'Indiquez les travaux réalisés.',
            'city.required' => 'Indiquez la ville du chantier.',
            'postal_code.regex' => 'Code postal à 5 chiffres.',
        ];
    }

    private function fields(array $data): array
    {
        return [
            'work_type' => Str::ucfirst(trim($data['work_type'])),
            'city' => trim($data['city']),
            'postal_code' => $data['postal_code'] ?? null,
            'work_month' => ! empty($data['work_month']) ? Carbon::createFromFormat('Y-m-d', $data['work_month'].'-01')->startOfDay() : null,
            'notes' => trim((string) ($data['notes'] ?? '')),
        ];
    }

    /** @return list<string> */
    private function workTypes(?Worksite $worksite): array
    {
        $quotes = $worksite ? Quote::query()->where('worksite_id', $worksite->id)->whereNotNull('title')->latest('id')->limit(5)->pluck('title')->all() : [];
        $categories = CatalogCategory::query()->ordered()->pluck('name')->all();

        return array_values(array_unique(array_filter(array_map(fn ($t) => trim((string) $t), array_merge($quotes, self::COMMON_WORKS, $categories)))));
    }
}

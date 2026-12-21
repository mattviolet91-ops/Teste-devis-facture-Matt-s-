<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Measurement;
use App\Models\Photo;
use App\Models\Quote;
use App\Models\Report;
use App\Models\Worksite;
use App\Services\ActivityLogger;
use App\Services\PdfService;
use App\Services\PhotoService;
use App\Services\Settings;
use App\Support\ColorPalette;
use App\Support\MaterialLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** Photos de chantier : galerie, envoi, classement, annotation et annexe PDF. */
class PhotoController extends Controller
{
    public function __construct(private readonly PhotoService $photos) {}

    public function index(Request $request): View
    {
        $category = $request->query('categorie');
        $photos = Photo::query()
            ->whereHas('client')
            ->with(['client', 'worksite'])
            ->when(array_key_exists((string) $category, Photo::CATEGORIES), fn ($q) => $q->where('category', $category))
            ->latest('id')
            ->paginate(48)
            ->withQueryString();

        $worksites = Worksite::query()->whereHas('client')->with('client')->latest('updated_at')->limit(100)->get();

        return view('photos.index', compact('photos', 'worksites', 'category'));
    }

    public function worksite(Worksite $worksite): View
    {
        abort_unless($worksite->client()->exists(), 404);

        return view('photos.worksite', [
            'worksite' => $worksite->load('client'),
            'photos' => $worksite->photos()->get(),
        ]);
    }

    public function store(Request $request, Worksite $worksite): JsonResponse|RedirectResponse
    {
        abort_unless($worksite->client()->exists(), 404);

        $data = $request->validate([
            'photos' => ['required', 'array', 'max:20'],
            'photos.*' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:20480'],
            'category' => ['required', Rule::in(array_keys(Photo::CATEGORIES))],
            'caption' => ['nullable', 'string', 'max:255'],
        ], [
            'photos.*.mimes' => 'Format non pris en charge : prenez la photo en JPEG (réglage « Le plus compatible » sur iPhone).',
            'photos.*.max' => 'Photo trop lourde (20 Mo maximum).',
        ]);

        $saved = [];
        foreach ($data['photos'] as $file) {
            try {
                $saved[] = $this->photos->store($file, $worksite->client, $worksite, $data['category'], $data['caption'] ?? null);
            } catch (RuntimeException $e) {
                return $this->fail($request, $e->getMessage());
            }
        }

        ActivityLogger::log('photo.added', count($saved).' photo(s) ajoutée(s) : '.$worksite->fullAddress(), $worksite);

        if ($request->expectsJson()) {
            return response()->json(['count' => count($saved), 'ids' => array_map(fn ($p) => $p->id, $saved)], 201);
        }

        return redirect()->route('photos.worksite', $worksite)->with('status', count($saved).' photo(s) ajoutée(s).');
    }

    public function update(Request $request, Photo $photo): RedirectResponse
    {
        $photo->update($request->validate([
            'category' => ['required', Rule::in(array_keys(Photo::CATEGORIES))],
            'caption' => ['nullable', 'string', 'max:255'],
        ]));

        return back()->with('status', 'Photo enregistrée.');
    }

    public function annotate(Request $request, Photo $photo): JsonResponse|RedirectResponse
    {
        if ($request->boolean('remove')) {
            $this->photos->removeAnnotation($photo);

            return back()->with('status', 'Annotation retirée : photo d\'origine rétablie.');
        }

        $request->validate(['image' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:20480']]);
        $this->photos->annotate($photo, $request->file('image'));

        return response()->json(['ok' => true]);
    }

    /** Simulation de couleur sur une photo du client : toiture, façade… recolorées dans le navigateur. */
    public function simulate(Request $request, Photo $photo, Settings $settings): View
    {
        abort_unless($photo->client, 404);
        // Ouverte depuis un devis : la simulation rejoint son PDF.
        $quote = $this->quoteFrom($request, $request->query('devis'), $photo->client);

        return view('photos.simulate', $this->simulatorView($settings) + [
            'photo' => $photo, 'client' => $photo->client, 'worksite' => $photo->worksite, 'quote' => $quote, 'clients' => collect(),
        ]);
    }

    /**
     * Simulation directe : la photo est prise ou choisie sur la page, sans la ranger avant.
     * Depuis une fiche client (?client=) ou un devis (?devis=), le client est déjà connu.
     */
    public function simulator(Request $request, Settings $settings): View
    {
        $quote = $request->filled('devis') ? Quote::query()->with(['client', 'worksite'])->findOrFail($request->integer('devis')) : null;
        abort_if($quote && (! $quote->client || ! $request->user()->canSee($quote)), 403);
        // Depuis un métré (« Mettre en couleurs ») : sa maison en 3D, chez son client.
        $measurement = $request->filled('metre') ? Measurement::query()->visibleTo($request->user())->find($request->integer('metre')) : null;
        $client = $quote?->client ?? ($request->filled('client') ? Client::query()->findOrFail($request->integer('client')) : $measurement?->client);
        $client?->load('worksites');
        // Chantier proposé : celui du devis (ou du métré), sinon le seul chantier du client.
        $worksite = $quote?->worksite ?? $measurement?->worksite ?? ($client && $client->worksites->count() === 1 ? $client->worksites->first() : null);

        return view('photos.simulate', $this->simulatorView($settings) + [
            'photo' => null, 'client' => $client, 'worksite' => $worksite, 'quote' => $quote,
            'clients' => $client ? collect() : Client::query()->alphabetical()->with('worksites')->get(),
            'houses' => $client ? $this->houses($request, $client) : [],
            'house' => $measurement && ! empty($measurement->data['house']['kind']) ? $measurement->id : null,
            'mode' => $measurement || $request->query('mode') === '3d' ? '3d' : 'photo',
        ]);
    }

    /**
     * Maisons des métrés du client (visibles par la personne connectée) : forme, dimensions,
     * portes et fenêtres, pour la simulation en 3D.
     *
     * @return list<array<string, mixed>>
     */
    private function houses(Request $request, Client $client): array
    {
        $library = app(MaterialLibrary::class);
        $coverings = $library->coverings3d();

        return Measurement::query()->where('client_id', $client->id)->visibleTo($request->user())->latest('id')->limit(20)->get()
            ->filter(fn (Measurement $m) => ! empty($m->data['house']['kind']))
            ->map(fn (Measurement $m) => [
                'id' => $m->id, 'title' => $m->title, 'house' => $m->data['house'],
                'openings' => array_values(array_filter((array) ($m->data['openings'] ?? []), 'is_array')),
                'surfaces' => $m->surfacesFor3d(),
                'covering' => $library->coveringOf((array) $m->data, $coverings),
            ])->values()->all();
    }

    /** Enregistre l'image simulée comme nouvelle photo du client (l'originale ne change pas). */
    public function storeSimulation(Request $request, Photo $photo): JsonResponse|RedirectResponse
    {
        abort_unless($photo->client, 404);
        $data = $request->validate([
            'image' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:20480'],
            'caption' => ['nullable', 'string', 'max:255'],
            'quote_id' => ['nullable', 'integer'],
        ]);
        $quote = $this->quoteFrom($request, $data['quote_id'] ?? null, $photo->client);
        try {
            $copy = $this->photos->store($data['image'], $photo->client, $photo->worksite, 'simulation', $data['caption'] ?? 'Simulation de couleur');
        } catch (RuntimeException $e) {
            return $this->fail($request, $e->getMessage());
        }
        ActivityLogger::log('photo.simulation', 'Simulation de couleur enregistrée'.($copy->caption ? ' : '.$copy->caption : ''), $photo->worksite ?? $photo->client);

        return $this->simulationSaved($request, $copy, $photo, $quote, false);
    }

    /**
     * Simulation directe enregistrée : la photo d'origine (« Avant ») et la simulation chez le
     * client choisi — ou créé sur place (nom, téléphone) —, et dans le PDF du devis s'il y en a un.
     */
    public function storeSimulator(Request $request): JsonResponse|RedirectResponse
    {
        $new = $request->boolean('new_client');
        // Maison 3D en couleurs : pas de photo d'origine, et l'image ne va pas dans le PDF d'un devis.
        $is3d = $request->input('mode') === '3d';
        $data = $request->validate([
            'image' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:20480'],
            'original' => [$is3d ? 'nullable' : 'required', 'file', 'mimes:jpg,jpeg,png', 'max:20480'],
            'caption' => ['nullable', 'string', 'max:255'],
            'client_id' => [$new ? 'nullable' : 'required', 'integer', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'civility' => ['nullable', Rule::in(Client::CIVILITIES)],
            'last_name' => [$new ? 'required' : 'nullable', 'string', 'max:80'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[\d\s.+()\-]+$/'],
            'worksite_id' => ['nullable', 'integer'],
            'quote_id' => ['nullable', 'integer'],
        ], [
            'client_id.required' => 'Choisissez le client, ou cochez « Nouveau client ».',
            'client_id.exists' => 'Ce client n\'existe plus : choisissez-en un autre.',
            'last_name.required' => 'Le nom du nouveau client est obligatoire.',
            'phone.regex' => 'Le numéro de téléphone ne doit contenir que des chiffres.',
        ], ['last_name' => 'nom', 'phone' => 'téléphone']);

        if ($new) {
            // Déjà dans l'application avec ce numéro : on ne crée pas de doublon.
            $twin = Client::findDuplicates($data['phone'] ?? null, null)->first();
            if ($twin) {
                throw ValidationException::withMessages(['phone' => 'Ce numéro est déjà celui de '.$twin->displayName().' : décochez « Nouveau client » et choisissez-le dans la liste.']);
            }
            $client = null;
        } else {
            $client = Client::query()->findOrFail($data['client_id']);
        }
        $worksite = null;
        if (! empty($data['worksite_id'])) {
            $worksite = $client?->worksites()->find($data['worksite_id']);
            if (! $worksite) {
                throw ValidationException::withMessages(['worksite_id' => 'Ce chantier n\'est pas celui du client choisi.']);
            }
        }
        $quote = $client && ! $is3d ? $this->quoteFrom($request, $data['quote_id'] ?? null, $client) : null;

        try {
            [$original, $copy] = DB::transaction(function () use ($data, &$client, $worksite, $is3d) {
                if (! $client) {
                    $client = Client::query()->create(['type' => 'particulier', 'status' => 'prospect', 'civility' => $data['civility'] ?? null,
                        'last_name' => trim($data['last_name']), 'phone' => $data['phone'] ?? null]);
                    ActivityLogger::log('client.created', "Client créé : {$client->displayName()}", $client);
                }

                return [
                    $is3d ? null : $this->photos->store($data['original'], $client, $worksite, 'avant', 'Photo d\'origine de la simulation'),
                    $this->photos->store($data['image'], $client, $worksite, 'simulation', $data['caption'] ?? ($is3d ? 'Maison 3D en couleurs' : 'Simulation de couleur')),
                ];
            });
        } catch (RuntimeException $e) {
            return $this->fail($request, $e->getMessage());
        }
        ActivityLogger::log('photo.simulation', ($is3d ? 'Maison 3D en couleurs enregistrée' : 'Simulation de couleur enregistrée').($copy->caption ? ' : '.$copy->caption : ''), $worksite ?? $client);
        if ($original === null) {
            $url = $copy->worksite_id ? route('photos.worksite', $copy->worksite_id).'#photo-'.$copy->id : route('photos.index', ['categorie' => 'simulation']);
            $request->session()->flash('status', 'Maison 3D en couleurs enregistrée dans les photos de '.$copy->client->displayName().'.');

            return $request->expectsJson() ? response()->json(['id' => $copy->id, 'url' => $url], 201) : redirect()->to($url);
        }

        return $this->simulationSaved($request, $copy, $original, $quote, true);
    }

    /** Devis indiqué pour la simulation : celui du même client, visible par la personne connectée. */
    private function quoteFrom(Request $request, mixed $id, Client $client): ?Quote
    {
        if (! $id) {
            return null;
        }
        $quote = Quote::query()->find((int) $id);
        if (! $quote || (int) $quote->client_id !== (int) $client->id) {
            throw ValidationException::withMessages(['quote_id' => 'Ce devis n\'est pas celui du client.']);
        }
        abort_unless($request->user()->canSee($quote), 403);

        return $quote;
    }

    /** Réponse après l'enregistrement : la simulation rejoint le PDF du devis (à côté de l'originale) s'il le permet. */
    private function simulationSaved(Request $request, Photo $copy, Photo $original, ?Quote $quote, bool $newOriginal): JsonResponse|RedirectResponse
    {
        $status = $newOriginal
            ? 'Simulation et photo d\'origine enregistrées dans les photos de '.$copy->client->displayName().'.'
            : 'Simulation enregistrée dans les photos de '.$copy->client->displayName().' (la photo d\'origine ne change pas).';
        if ($quote && $quote->photosEditable()) {
            $this->addToQuote($quote, $original, $copy);
            $url = route('quotes.show', $quote).'#photos';
            $status = 'Simulation ajoutée au PDF du devis, à côté de la photo d\'origine.';
        } elseif ($quote) {
            $url = route('quotes.show', $quote).'#photos';
            $status = 'Le devis est signé : son PDF ne change plus. La simulation est rangée dans les photos du client.';
        } else {
            $url = $copy->worksite_id ? route('photos.worksite', $copy->worksite_id).'#photo-'.$copy->id : route('photos.index', ['categorie' => 'simulation']);
        }
        $request->session()->flash('status', $status);

        return $request->expectsJson() ? response()->json(['id' => $copy->id, 'url' => $url], 201) : redirect()->to($url);
    }

    /** Ajoute la simulation au PDF du devis juste après sa photo d'origine : présentées côte à côte. */
    private function addToQuote(Quote $quote, Photo $original, Photo $copy): void
    {
        $position = $quote->photos()->where('photos.id', $original->id)->first()?->pivot->position;
        if ($position !== null) {
            DB::table('document_photo')->where('document_type', $quote->getMorphClass())->where('document_id', $quote->id)
                ->where('position', '>', $position)->increment('position');
            $quote->photos()->attach($copy->id, ['position' => (int) $position + 1]);
        } else {
            $max = (int) $quote->photos()->max('position');
            $quote->photos()->attach([$original->id => ['position' => $max + 1], $copy->id => ['position' => $max + 2]]);
        }
        $this->refreeze($quote);
        ActivityLogger::log('photo.added', 'Simulation de couleur ajoutée au PDF', $quote);
    }

    /** @return array<string, mixed> */
    private function simulatorView(Settings $settings): array
    {
        $mine = array_values((array) $settings->get('simulation.colors', []));
        $groups = ColorPalette::groups($mine);

        return ['groups' => $groups, 'zoneGroups' => ColorPalette::zoneGroups($groups), 'myColors' => $mine];
    }

    /** « Mes couleurs » : ajout d'une couleur au nuancier de l'équipe. */
    public function storeColor(Request $request, Settings $settings): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40'],
            'ref' => ['nullable', 'string', 'max:40'],
            'hex' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'card' => ['nullable', Rule::in(array_keys(ColorPalette::CARDS))],
        ], ['hex.regex' => 'Couleur attendue au format #RRGGBB.'], ['name' => 'nom', 'ref' => 'référence', 'hex' => 'couleur', 'card' => 'carte']);
        $color = ['name' => trim($data['name']), 'ref' => trim((string) ($data['ref'] ?? '')) ?: null, 'hex' => strtoupper($data['hex'])];
        // Rangée dans une carte Unikalo (Façade K'220, Unik'Colors…) : elle y apparaît aussi.
        if (! empty($data['card'])) {
            $color['card'] = $data['card'];
        }
        $colors = collect((array) $settings->get('simulation.colors', []))
            ->reject(fn ($c) => strcasecmp((string) ($c['name'] ?? ''), $color['name']) === 0)
            ->push($color)
            ->take(-ColorPalette::TEAM_MAX)->values()->all();
        $settings->set(['simulation.colors' => $colors]);

        return $request->expectsJson() ? response()->json(['colors' => $colors], 201) : back()->with('status', 'Couleur ajoutée à « Mes couleurs ».');
    }

    public function destroyColor(Request $request, Settings $settings, int $index): JsonResponse|RedirectResponse
    {
        $colors = array_values((array) $settings->get('simulation.colors', []));
        // Le nom envoyé doit correspondre : la liste a pu changer entre-temps (autre personne de l'équipe).
        $name = (string) $request->query('nom', '');
        abort_unless(isset($colors[$index]) && ($name === '' || strcasecmp((string) ($colors[$index]['name'] ?? ''), $name) === 0), 404);
        array_splice($colors, $index, 1);
        $settings->set(['simulation.colors' => $colors]);

        return $request->expectsJson() ? response()->json(['colors' => $colors]) : back()->with('status', 'Couleur retirée.');
    }

    public function destroy(Photo $photo): RedirectResponse
    {
        $subject = $photo->worksite ?? $photo->client;
        $this->photos->delete($photo);
        ActivityLogger::log('photo.deleted', 'Photo supprimée', $subject);

        return back()->with('status', 'Photo supprimée.');
    }

    /** Fichier image : « mini », « photo » (annotée si elle existe) ou « original ». */
    public function file(Photo $photo, string $variant): Response
    {
        $path = match ($variant) {
            'mini' => $photo->thumb_path,
            'original' => $photo->path,
            default => $photo->displayPath(),
        };
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, max-age=604800']);
    }

    /** Choix des photos imprimées en annexe du PDF. */
    public function attachToQuote(Request $request, Quote $quote): RedirectResponse
    {
        return $this->attach($request, $quote);
    }

    public function attachToInvoice(Request $request, Invoice $invoice): RedirectResponse
    {
        return $this->attach($request, $invoice);
    }

    /** Nouvelles photos prises depuis un devis ou une facture : ajoutées directement au PDF. */
    public function uploadToQuote(Request $request, Quote $quote): JsonResponse|RedirectResponse
    {
        return $this->upload($request, $quote);
    }

    public function uploadToInvoice(Request $request, Invoice $invoice): JsonResponse|RedirectResponse
    {
        return $this->upload($request, $invoice);
    }

    /** Photos du toit prises depuis un métré (pour y dessiner les cotes). */
    public function uploadToMeasurement(Request $request, Measurement $measurement): JsonResponse|RedirectResponse
    {
        if (! $measurement->client) {
            return $this->fail($request, 'Choisissez d\'abord le client du métré (bouton « Modifier ») : les photos sont rangées sur sa fiche.');
        }

        return $this->upload($request, $measurement);
    }

    public function attachToReport(Request $request, Report $report): RedirectResponse
    {
        abort_if($report->isManagerOnly() && ! $request->user()->isAdmin(), 403);

        return $this->attach($request, $report);
    }

    public function uploadToReport(Request $request, Report $report): JsonResponse|RedirectResponse
    {
        abort_if($report->isManagerOnly() && ! $request->user()->isAdmin(), 403);

        return $this->upload($request, $report);
    }

    private function attach(Request $request, Quote|Invoice|Report $document): RedirectResponse
    {
        abort_unless($document->photosEditable(), 403, 'Le document est envoyé : son PDF ne change plus.');

        $ids = collect($request->input('photos', []))->map(fn ($id) => (int) $id)->filter()->unique()->values();
        $allowed = Photo::query()->whereIn('id', $ids)->where('client_id', $document->client_id)->pluck('id');

        $document->photos()->sync($ids->intersect($allowed)->values()->mapWithKeys(fn ($id, $i) => [$id => ['position' => $i + 1]])->all());
        $this->refreeze($document);

        return back()->with('status', $allowed->isEmpty() ? 'Aucune photo dans le PDF.' : $allowed->count().' photo(s) en annexe du PDF.');
    }

    private function upload(Request $request, Quote|Invoice|Report|Measurement $document): JsonResponse|RedirectResponse
    {
        abort_unless($document->photosEditable(), 403, 'Le document est envoyé : son PDF ne change plus.');

        $data = $request->validate([
            'photos' => ['required', 'array', 'max:20'],
            'photos.*' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:20480'],
            'category' => ['required', Rule::in(array_keys(Photo::CATEGORIES))],
            'caption' => ['nullable', 'string', 'max:255'],
        ], [
            'photos.*.mimes' => 'Format non pris en charge : prenez la photo en JPEG (réglage « Le plus compatible » sur iPhone).',
            'photos.*.max' => 'Photo trop lourde (20 Mo maximum).',
        ]);

        $position = (int) $document->photos()->max('position');
        $saved = [];
        foreach ($data['photos'] as $file) {
            try {
                $photo = $this->photos->store($file, $document->client, $document->worksite, $data['category'], $data['caption'] ?? null);
            } catch (RuntimeException $e) {
                return $this->fail($request, $e->getMessage());
            }
            $document->photos()->attach($photo->id, ['position' => ++$position]);
            $saved[] = $photo;
        }
        $this->refreeze($document);
        $where = $document instanceof Measurement ? 'au métré' : 'au PDF';
        ActivityLogger::log('photo.added', count($saved).' photo(s) ajoutée(s) '.$where, $document);

        if ($request->expectsJson()) {
            return response()->json(['count' => count($saved)], 201);
        }

        return back()->with('status', count($saved).' photo(s) ajoutée(s) '.$where.'.');
    }

    /** Devis envoyé mais pas encore accepté : son PDF est refait avec les photos. */
    private function refreeze(Quote|Invoice|Report|Measurement $document): void
    {
        if ($document instanceof Invoice) {
            // Facture envoyée : nouvelle version du PDF, la précédente reste archivée.
            app(PdfService::class)->regenerate($document);
        } elseif ($document instanceof Quote && ! $document->isDraft()) {
            app(PdfService::class)->freeze($document->fresh());
        }
    }

    private function fail(Request $request, string $message): JsonResponse|RedirectResponse
    {
        return $request->expectsJson()
            ? response()->json(['message' => $message], 422)
            : back()->withErrors(['photos' => $message]);
    }
}

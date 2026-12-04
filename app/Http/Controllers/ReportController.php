<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Intervention;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\Report;
use App\Services\ActivityLogger;
use App\Services\EmailComposer;
use App\Services\EmailService;
use App\Services\MailSettings;
use App\Services\PdfService;
use App\Services\ReportService;
use App\Services\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Rapports remis au client (PDF, lien, email) : rapport d'intervention, rapport de vérification,
 * certificat d'entretien / de travaux et procès-verbal de réception signé par le client.
 */
class ReportController extends Controller
{
    public function __construct(private ReportService $reports) {}

    public function create(Request $request): View|RedirectResponse
    {
        $kind = array_key_exists((string) $request->query('type'), Report::KINDS) ? (string) $request->query('type') : 'intervention';
        $this->allowKind($request, $kind);

        $intervention = $request->integer('intervention') ? Intervention::query()->with('client')->find($request->integer('intervention')) : null;
        $quote = $request->integer('devis') ? Quote::query()->with('client')->find($request->integer('devis')) : null;
        if ($quote && ! $request->user()->canSee($quote)) {
            $quote = null;
        }
        $client = $intervention?->client ?? $quote?->client ?? ($request->integer('client') ? Client::query()->find($request->integer('client')) : null);
        if (! $client) {
            return redirect()->route('clients.index')->with('status', 'Ouvrez la fiche du client pour faire son rapport ou son certificat.');
        }

        $report = new Report([
            'kind' => $kind,
            'client_id' => $client->id,
            'worksite_id' => $intervention?->worksite_id ?? $quote?->worksite_id ?? $client->worksites()->value('id'),
            'intervention_id' => $intervention?->id,
            'title' => match ($kind) {
                'verification' => 'Vérification de la toiture',
                'certificate' => $quote?->title ?: 'Entretien de la toiture',
                'reception' => $quote?->title ?: 'Travaux de toiture',
                default => $intervention?->title ?: 'Intervention',
            },
            'visit_date' => $intervention ? min($intervention->ends_on, today()) : today(),
            'work_done' => in_array($kind, ['certificate', 'reception'], true) ? $quote?->title : null,
            'details' => match ($kind) {
                // Depuis un devis accepté : certificat de travaux ; sinon d'entretien.
                'certificate' => ['maintenance' => ! $quote, 'works' => (bool) $quote, 'quote_id' => $quote?->id, 'issued_on' => today()->toDateString(), 'next_maintenance' => $quote ? 0 : 24],
                'reception' => ['quote_id' => $quote?->id, 'reserves' => false],
                default => null,
            },
        ]);

        return view('reports.form', $this->formData($report, $client));
    }

    public function store(Request $request): RedirectResponse
    {
        $kind = array_key_exists((string) $request->input('kind'), Report::KINDS) ? (string) $request->input('kind') : 'intervention';
        $this->allowKind($request, $kind);

        $report = new Report(['kind' => $kind]);
        $report->fill($this->validated($request, $report))->save();
        $this->reports->assignNumber($report);
        $this->reports->syncMaintenanceReminder($report);
        ActivityLogger::log('report.created', $report->documentTitle().($report->number ? ' '.$report->number : '').' : '.$report->title, $report->client);

        $status = match ($kind) {
            'reception' => 'Procès-verbal enregistré. Faites-le signer par le client : sur place, ou en lui envoyant le lien.',
            'certificate' => 'Certificat '.$report->number.' enregistré.'.($report->detail('reminder_id') ? ' Le prochain entretien est noté dans « Entretiens à proposer ».' : '').' Ajoutez des photos si besoin, puis envoyez-le au client.',
            default => 'Rapport enregistré. Ajoutez les photos, puis envoyez-le au client.',
        };

        return redirect()->to(route('reports.show', $report).($kind === 'reception' ? '#signature' : '#photos'))->with('status', $status);
    }

    public function show(Request $request, Report $report, Settings $settings): View
    {
        abort_unless($report->client, 404);
        $this->allowKind($request, $report->kind());
        $report->load(['client', 'worksite', 'photos', 'intervention']);

        return view('reports.show', [
            'report' => $report,
            'message' => $this->message($report, $settings),
            'mailConfigured' => app(MailSettings::class)->isConfigured(),
            'repairQuote' => ($id = $report->detail('repair_quote_id')) ? Quote::query()->find($id) : null,
            'refQuote' => ($id = $report->detail('quote_id')) ? Quote::query()->find($id) : null,
            'refInvoice' => ($id = $report->detail('invoice_id')) ? Invoice::query()->find($id) : null,
        ]);
    }

    public function edit(Request $request, Report $report): View
    {
        $this->allowKind($request, $report->kind());
        abort_if($report->isSigned(), 403, 'Procès-verbal signé : il ne se modifie plus.');

        return view('reports.form', $this->formData($report, $report->client));
    }

    public function update(Request $request, Report $report): RedirectResponse
    {
        $this->allowKind($request, $report->kind());
        abort_if($report->isSigned(), 403, 'Procès-verbal signé : il ne se modifie plus.');
        $report->fill($this->validated($request, $report))->save();
        $this->reports->syncMaintenanceReminder($report);

        return redirect()->route('reports.show', $report)->with('status', 'Enregistré.');
    }

    public function destroy(Request $request, Report $report): RedirectResponse
    {
        $this->allowKind($request, $report->kind());
        abort_if($report->isSigned(), 403, 'Procès-verbal signé : il ne se supprime pas.');
        $client = $report->client;
        $report->photos()->detach();
        $report->delete();

        return redirect()->route('clients.show', $client)->with('status', 'Supprimé (les photos restent sur la fiche du client).');
    }

    public function pdf(Request $request, Report $report, PdfService $pdf): Response
    {
        $this->allowKind($request, $report->kind());

        return response($pdf->renderReport($report), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$pdf->reportFilename($report).'"',
        ]);
    }

    /** Envoi par email avec le PDF en pièce jointe et le lien. */
    public function email(Request $request, Report $report, EmailService $emails, PdfService $pdf): RedirectResponse
    {
        $this->allowKind($request, $report->kind());
        $data = $request->validate([
            'to' => ['required', 'email', 'max:160'],
            'message' => ['required', 'string', 'max:5000'],
        ], [], ['to' => 'adresse email', 'message' => 'message']);

        $url = $report->publicUrl();
        $toSign = $report->kind() === 'reception' && ! $report->isSigned();
        $log = $emails->send($report->client, null, [$data['to']], [],
            $report->documentTitle().($report->number ? ' '.$report->number : '').' – '.app(Settings::class)->get('company.trade_name'),
            str_replace('{lien}', $url, $data['message']), false, false, $url,
            match (true) {
                $toSign => 'Lire et signer le procès-verbal',
                $report->kind() === 'certificate' => 'Voir le certificat',
                $report->kind() === 'reception' => 'Voir le procès-verbal',
                default => 'Voir le rapport',
            },
            ['content' => $pdf->renderReport($report), 'name' => $pdf->reportFilename($report)]);

        if (! $log->isSent()) {
            return back()->withInput()->withErrors(['to' => 'L\'envoi a échoué : '.$log->error]);
        }
        $report->forceFill(['sent_at' => now()])->save();

        return back()->with('status', 'Envoyé à '.$data['to'].'.');
    }

    /** Partage par SMS / WhatsApp : le lien est créé et l'envoi noté. */
    public function shared(Request $request, Report $report): RedirectResponse
    {
        $this->allowKind($request, $report->kind());
        $report->publicUrl();
        $report->forceFill(['sent_at' => now()])->save();

        return back();
    }

    /** Rapport de vérification : devis brouillon des réparations (une ligne par point à réparer). */
    public function repairQuote(Request $request, Report $report): RedirectResponse
    {
        $this->allowKind($request, $report->kind());
        abort_unless($report->kind() === 'verification', 404);
        $existing = ($id = $report->detail('repair_quote_id')) ? Quote::query()->find($id) : null;
        if ($existing) {
            return redirect()->route('quotes.show', $existing);
        }
        $quote = $this->reports->repairQuote($report);
        if (! $quote) {
            return back()->withErrors(['report' => 'Aucun point « À réparer » ou « Urgent » dans ce rapport : rien à chiffrer.']);
        }

        return redirect()->route('quotes.edit', $quote)->with('status', 'Devis des réparations préparé : une ligne par point à réparer. Indiquez les prix, puis enregistrez.');
    }

    /** Procès-verbal : écran tendu au client pour qu'il signe sur le téléphone. */
    public function onSite(Request $request, Report $report): View
    {
        $this->allowKind($request, $report->kind());
        abort_unless($report->kind() === 'reception' && ! $report->isSigned(), 403, 'Ce procès-verbal est déjà signé.');

        return view('reports.on-site', ['report' => $report->load(['client', 'worksite'])]);
    }

    public function signOnSite(Request $request, Report $report): RedirectResponse
    {
        $this->allowKind($request, $report->kind());
        abort_unless($report->kind() === 'reception' && ! $report->isSigned(), 403, 'Ce procès-verbal est déjà signé.');
        $data = $this->signatureData($request);
        try {
            $this->reports->sign($report, trim($data['name']), $data['signature'], $request->ip(), onSite: true);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['signature' => 'La signature n\'a pas pu être lue. Effacez et signez de nouveau.']);
        }

        return redirect()->route('reports.show', $report)->with('status', 'Procès-verbal signé sur place. Envoyez-le au client ci-dessous.');
    }

    /** @return array{name: string, signature: string} */
    public static function signatureData(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'signature' => ['required', 'string', 'max:800000'],
            'agree' => ['accepted'],
        ], [
            'name.required' => 'Indiquez le nom et prénom du client.',
            'signature.required' => 'Signez dans le cadre avec le doigt.',
            'agree.accepted' => 'Cochez la case pour confirmer la réception des travaux.',
        ]);
    }

    /** Certificats et procès-verbaux engagent l'entreprise : réservés au gérant. */
    private function allowKind(Request $request, string $kind): void
    {
        abort_if(in_array($kind, Report::MANAGER_ONLY, true) && ! $request->user()?->isAdmin(), 403, 'Les certificats et procès-verbaux sont réservés au gérant.');
    }

    /** @return array<string, mixed> */
    private function formData(Report $report, Client $client): array
    {
        return [
            'report' => $report,
            'client' => $client,
            'items' => $report->kind() === 'verification' ? $this->reports->formItems($report) : [],
            'operations' => $report->kind() === 'certificate'
                ? collect($this->reports->maintenanceOperations())->merge($report->detail('operations', []))->unique()->values()->all() : [],
            'documents' => in_array($report->kind(), ['certificate', 'reception'], true) ? $this->reports->documentsFor($report) : ['quotes' => collect(), 'invoices' => collect()],
        ];
    }

    private function message(Report $report, Settings $settings): string
    {
        $intro = match ($report->kind()) {
            'verification' => 'Voici le rapport de vérification de votre toiture du '.$report->visit_date->format('d/m/Y').', avec les photos :',
            'certificate' => 'Voici votre '.mb_strtolower($report->documentTitle()).' n° '.$report->number.', à conserver (assurance, location, vente) :',
            'reception' => $report->isSigned()
                ? 'Voici le procès-verbal de réception des travaux, signé :'
                : 'Voici le procès-verbal de réception des travaux. Merci de le relire, puis de le signer en ligne :',
            default => 'Voici le rapport de notre intervention du '.$report->visit_date->format('d/m/Y').', avec les photos. Vous pouvez le transmettre à votre assurance si besoin :',
        };

        return app(EmailComposer::class)->salutation($report->client)."\n".$intro."\n{lien}\nBien cordialement,\n"
            .$settings->get('company.trade_name').' – '.$settings->get('company.phone');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Report $report): array
    {
        $kind = $report->kind();
        $names = [
            'title' => 'objet', 'visit_date' => 'date', 'work_done' => 'travaux',
            'findings' => match ($kind) {
                'verification' => 'conclusion', 'certificate', 'reception' => 'observations', default => 'constat',
            },
            'recommendations' => $kind === 'reception' ? 'réserves' : 'préconisations',
        ];
        $rules = [
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'worksite_id' => ['nullable', 'integer'],
            'intervention_id' => ['nullable', 'integer', Rule::exists('interventions', 'id')],
            'title' => ['required', 'string', 'max:160'],
            'visit_date' => ['required', 'date'],
            'findings' => [$kind === 'intervention' ? 'required' : 'nullable', 'string', 'max:10000'],
            'work_done' => [$kind === 'reception' ? 'required' : 'nullable', 'string', 'max:10000'],
            'recommendations' => [$kind === 'reception' && $request->input('reserves_mode') === 'with' ? 'required' : 'nullable', 'string', 'max:10000'],
        ];
        $rules += match ($kind) {
            'verification' => [
                'items' => ['nullable', 'array', 'max:60'],
                'items.*.label' => ['nullable', 'string', 'max:120'],
                'items.*.state' => ['nullable', Rule::in(array_keys(Report::STATES))],
                'items.*.comment' => ['nullable', 'string', 'max:1000'],
                'overall' => ['nullable', Rule::in(array_keys(Report::OVERALL))],
            ],
            'certificate' => [
                'operations' => ['nullable', 'array', 'max:40'],
                'operations.*' => ['string', 'max:120'],
                'operations_other' => ['nullable', 'string', 'max:2000'],
                'works_start' => ['nullable', 'date', 'before_or_equal:visit_date'],
                'next_maintenance' => ['nullable', 'integer', Rule::in(array_keys(Report::NEXT_MAINTENANCE))],
                'issued_on' => ['required', 'date'],
                'quote_ref' => ['nullable', 'integer'],
                'invoice_ref' => ['nullable', 'integer'],
            ],
            'reception' => [
                'quote_ref' => ['nullable', 'integer'],
                'works_end' => ['nullable', 'date', 'before_or_equal:visit_date'],
                'reserves_mode' => ['required', Rule::in(['none', 'with'])],
                'reserves_deadline' => ['nullable', 'date', 'after_or_equal:visit_date'],
            ],
            default => [],
        };
        $data = $request->validate($rules, [
            'works_start.before_or_equal' => 'Le début des travaux doit être avant leur fin.',
            'works_end.before_or_equal' => 'La fin des travaux doit être avant la réception (ou le même jour).',
            'reserves_deadline.after_or_equal' => 'La date de levée des réserves doit être après la réception.',
            'recommendations.required' => 'Indiquez les réserves.',
            'work_done.required' => 'Décrivez les travaux réceptionnés.',
        ], $names);

        // Le chantier doit appartenir au client.
        $client = Client::query()->findOrFail($report->exists ? $report->client_id : $data['client_id']);
        $data['worksite_id'] ??= null;
        $data['intervention_id'] ??= null;
        if ($data['worksite_id'] && ! $client->worksites()->whereKey($data['worksite_id'])->exists()) {
            $data['worksite_id'] = null;
        }
        $data['findings'] = trim((string) ($data['findings'] ?? ''));
        if ($report->exists) {
            unset($data['client_id']);
        }

        $details = $report->details ?? [];
        if ($kind === 'verification') {
            $details['items'] = collect($request->input('items', []))
                ->filter(fn ($i) => is_array($i) && trim((string) ($i['label'] ?? '')) !== '')
                ->map(fn ($i) => [
                    'label' => trim((string) $i['label']),
                    'state' => isset(Report::STATES[$i['state'] ?? '']) ? $i['state'] : null,
                    'comment' => trim((string) ($i['comment'] ?? '')) ?: null,
                    'custom' => (bool) ($i['custom'] ?? false),
                ])->values()->all();
            $details['overall'] = $data['overall'] ?? null;
        } elseif ($kind === 'certificate') {
            $maintenance = $request->boolean('maintenance');
            $works = $request->boolean('works');
            $operations = collect($data['operations'] ?? [])->map(fn ($o) => trim((string) $o))->filter()->unique()->values()->all();
            $errors = [];
            if (! $maintenance && ! $works) {
                $errors['maintenance'] = 'Cochez « Entretien », « Travaux », ou les deux.';
            }
            if ($maintenance && ! $operations && trim((string) ($data['operations_other'] ?? '')) === '') {
                $errors['operations'] = 'Cochez au moins une opération d\'entretien, ou décrivez-la.';
            }
            if ($works && trim((string) ($data['work_done'] ?? '')) === '') {
                $errors['work_done'] = 'Décrivez les travaux réalisés.';
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
            $details = array_merge($details, [
                'maintenance' => $maintenance,
                'works' => $works,
                'operations' => $maintenance ? $operations : [],
                'operations_other' => $maintenance ? (trim((string) ($data['operations_other'] ?? '')) ?: null) : null,
                'works_start' => $works ? ($data['works_start'] ?? null) : null,
                'next_maintenance' => $maintenance ? (int) ($data['next_maintenance'] ?? 0) : 0,
                'issued_on' => $data['issued_on'],
                'quote_id' => $this->ownQuote($request, $client, $data['quote_ref'] ?? null),
                'invoice_id' => $this->ownInvoice($request, $client, $data['invoice_ref'] ?? null),
            ]);
        } elseif ($kind === 'reception') {
            $details = array_merge($details, [
                'quote_id' => $this->ownQuote($request, $client, $data['quote_ref'] ?? null),
                'works_end' => $data['works_end'] ?? null,
                'reserves' => $data['reserves_mode'] === 'with',
                'reserves_deadline' => $data['reserves_mode'] === 'with' ? ($data['reserves_deadline'] ?? null) : null,
            ]);
            if ($data['reserves_mode'] !== 'with') {
                $data['recommendations'] = null;
            }
        }

        return array_merge(
            collect($data)->only(['client_id', 'worksite_id', 'intervention_id', 'title', 'visit_date', 'findings', 'work_done', 'recommendations'])->all(),
            ['details' => $kind === 'intervention' ? $report->details : $details],
        );
    }

    /** Devis du client, visible par ce compte (sinon refusé). */
    private function ownQuote(Request $request, Client $client, mixed $id): ?int
    {
        if (! $id) {
            return null;
        }
        $quote = Quote::query()->visibleTo($request->user())->where('client_id', $client->id)->find((int) $id);
        if (! $quote) {
            throw ValidationException::withMessages(['quote_ref' => 'Ce devis n\'appartient pas à ce client.']);
        }

        return $quote->id;
    }

    private function ownInvoice(Request $request, Client $client, mixed $id): ?int
    {
        if (! $id) {
            return null;
        }
        $invoice = Invoice::query()->visibleTo($request->user())->where('client_id', $client->id)->find((int) $id);
        if (! $invoice) {
            throw ValidationException::withMessages(['invoice_ref' => 'Cette facture n\'appartient pas à ce client.']);
        }

        return $invoice->id;
    }
}

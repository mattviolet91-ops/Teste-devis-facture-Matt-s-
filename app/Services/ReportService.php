<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\MaintenanceReminder;
use App\Models\Quote;
use App\Models\Report;
use App\Models\VatRate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Rapports de vérification, certificats d'entretien / de travaux et procès-verbaux de réception :
 * listes des réglages, numérotation, rappel d'entretien, devis des réparations et signature.
 */
class ReportService
{
    public function __construct(private Settings $settings, private NumberGenerator $numbers) {}

    /** @return list<string> Points contrôlés proposés (Réglages → Documents). */
    public function verificationPoints(): array
    {
        return self::lines((string) $this->settings->get('pdf.verification_points', ''));
    }

    /** @return list<string> Opérations d'entretien proposées (Réglages → Documents). */
    public function maintenanceOperations(): array
    {
        return self::lines((string) $this->settings->get('pdf.maintenance_operations', ''));
    }

    /** @return list<string> Une ligne non vide par élément, sans doublon (40 au plus). */
    public static function lines(string $text): array
    {
        return collect(preg_split('/\R/', $text) ?: [])
            ->map(fn ($line) => Str::limit(trim((string) $line), 120, ''))
            ->filter(fn ($line) => $line !== '')
            ->unique()->take(40)->values()->all();
    }

    /**
     * Points à afficher dans le formulaire : ceux déjà saisis, puis ceux des réglages pas encore présents.
     *
     * @return list<array{label: string, state: ?string, comment: ?string, custom: bool}>
     */
    public function formItems(Report $report): array
    {
        $saved = collect($report->detail('items', []))->filter(fn ($i) => is_array($i) && ($i['label'] ?? '') !== '')
            ->map(fn ($i) => ['label' => (string) $i['label'], 'state' => $i['state'] ?? null, 'comment' => $i['comment'] ?? null, 'custom' => (bool) ($i['custom'] ?? false)]);
        $labels = $saved->pluck('label')->map(fn ($l) => mb_strtolower($l))->all();
        $preset = collect($this->verificationPoints())->reject(fn ($l) => in_array(mb_strtolower($l), $labels, true))
            ->map(fn ($l) => ['label' => $l, 'state' => null, 'comment' => null, 'custom' => false]);

        return $saved->merge($preset)->values()->all();
    }

    /** Numéro du certificat (CERT-2026-0001), attribué à la création. */
    public function assignNumber(Report $report): void
    {
        if ($report->kind() === 'certificate' && ! $report->number) {
            $report->forceFill(['number' => $this->numbers->next('certificate')])->save();
        }
    }

    /**
     * Certificat d'entretien : le « prochain entretien conseillé » devient un rappel
     * dans « Entretiens à proposer » (mis à jour si le certificat change, retiré si plus de rappel).
     */
    public function syncMaintenanceReminder(Report $report): void
    {
        $months = (int) $report->detail('next_maintenance', 0);
        $reminder = ($id = $report->detail('reminder_id')) ? MaintenanceReminder::query()->find($id) : null;
        $wanted = $report->kind() === 'certificate' && $report->detail('maintenance') && $months > 0;

        if (! $wanted) {
            if ($reminder && $reminder->status === 'pending') {
                $reminder->delete();
            }
            $this->setDetail($report, 'reminder_id', null);

            return;
        }

        $reminder ??= new MaintenanceReminder(['status' => 'pending']);
        $reminder->fill([
            'client_id' => $report->client_id,
            'worksite_id' => $report->worksite_id,
            'invoice_id' => $report->detail('invoice_id'),
            'label' => Str::limit('Entretien de la toiture (certificat '.$report->number.')', 200, ''),
            'done_on' => $report->visit_date,
            'due_on' => $report->visit_date->copy()->addMonths($months),
        ])->save();
        $this->setDetail($report, 'reminder_id', $reminder->id);
    }

    /**
     * Rapport de vérification : devis brouillon avec une ligne par point « À réparer » ou « Urgent »,
     * à chiffrer. Le devis est relié au rapport.
     */
    public function repairQuote(Report $report): ?Quote
    {
        $items = collect($report->checkedItems())->filter(fn ($i) => in_array($i['state'], ['urgent', 'repair'], true))
            ->sortBy(fn ($i) => $i['state'] === 'urgent' ? 0 : 1)->values();
        if ($items->isEmpty()) {
            return null;
        }
        $vat = (int) (VatRate::query()->where('is_active', true)->where('is_default', true)->value('rate') ?? 0);
        $lines = $items->map(fn ($i) => [
            'type' => 'item',
            'title' => Str::limit($i['label'].($i['state'] === 'urgent' ? ' (urgent)' : ''), 255, ''),
            'description' => $i['comment'] ? Str::limit((string) $i['comment'], 2000, '') : null,
            'quantity' => 1000,
            'unit' => 'forfait',
            'unit_price' => 0,
            'vat_rate' => $vat,
            'discount_percent' => 0,
            'is_optional' => false,
            'is_offered' => false,
            'catalog_item_id' => null,
        ])->all();

        return DB::transaction(function () use ($report, $lines) {
            $quote = app(QuoteService::class)->saveDraft(new Quote(['status' => 'draft']), [
                'client_id' => $report->client_id,
                'worksite_id' => $report->worksite_id,
                'title' => 'Réparations suite à la vérification du '.$report->visit_date->format('d/m/Y'),
                'validity_days' => (int) $this->settings->get('documents.quote_validity_days', 30),
                'discount_type' => null,
                'discount_value' => 0,
                'internal_notes' => 'Préparé depuis le rapport de vérification du '.$report->visit_date->format('d/m/Y').' : indiquez le prix de chaque ligne.',
            ], $lines);
            $this->setDetail($report, 'repair_quote_id', $quote->id);
            ActivityLogger::log('quote.created', 'Devis des réparations préparé depuis le rapport de vérification du '.$report->visit_date->format('d/m/Y'), $quote);

            return $quote;
        });
    }

    /** Signature du procès-verbal par le client (sur place ou en ligne). */
    public function sign(Report $report, string $name, string $signatureDataUrl, ?string $ip, bool $onSite): Report
    {
        $png = app(ClientLinkService::class)->decodeSignature($signatureDataUrl);

        return DB::transaction(function () use ($report, $name, $png, $ip, $onSite) {
            $path = 'signatures/pv-'.$report->id.'-'.Str::random(8).'.png';
            Storage::disk('local')->put($path, $png);
            $this->setDetail($report, 'signature', [
                'name' => $name, 'path' => $path, 'at' => now()->toIso8601String(), 'ip' => $ip, 'on_site' => $onSite,
            ]);
            ActivityLogger::log('report.signed', 'Procès-verbal de réception signé '.($onSite ? 'sur place' : 'en ligne')." par $name", $report->client, ['ip' => $ip]);

            if (! $onSite) {
                app(ClientLinkService::class)->notifyText(
                    'Procès-verbal de réception signé',
                    "{$report->client?->displayName()} a signé en ligne le procès-verbal de réception des travaux"
                    .($report->detail('reserves') ? ' (avec réserves)' : ' (sans réserve)').' le '.now()->format('d/m/Y à H:i').'.',
                    ClientLinkService::adminUrl('reports.show', $report),
                );
            }

            return $report;
        });
    }

    /** Date de signature du procès-verbal. */
    public static function signedAt(Report $report): ?Carbon
    {
        $at = $report->detail('signature.at');

        return $at ? Carbon::parse($at)->setTimezone(config('app.timezone')) : null;
    }

    /** Devis et factures du client à citer sur un certificat ou un procès-verbal. */
    public function documentsFor(Report $report): array
    {
        $user = auth()->user();

        return [
            'quotes' => Quote::query()->visibleTo($user)->where('client_id', $report->client_id)->whereIn('status', ['accepted'])->latest('id')->get(),
            'invoices' => Invoice::query()->visibleTo($user)->where('client_id', $report->client_id)->whereIn('status', Invoice::ISSUED)->where('kind', '!=', 'credit')->latest('id')->get(),
        ];
    }

    private function setDetail(Report $report, string $key, mixed $value): void
    {
        $details = $report->details ?? [];
        data_set($details, $key, $value);
        $report->forceFill(['details' => $details])->save();
    }
}

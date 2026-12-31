<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\InsuranceCertificate;
use App\Services\ActivityLogger;
use App\Services\InsuranceService;
use App\Services\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** Réglages → Assurance : données imprimées sur les documents, attestation et historique. */
class InsuranceController extends Controller
{
    /** Pages de l'attestation envoyées en images par le téléphone. */
    private const PAGES = ['pages' => ['nullable', 'array', 'max:4'], 'pages.*' => ['file', 'mimes:jpg,jpeg', 'max:10240']];

    public function edit(Settings $settings, InsuranceService $insurance): View
    {
        $current = $insurance->currentCertificate();

        return view('settings.insurance', [
            'insurance' => $settings->group('insurance'),
            'certificates' => InsuranceCertificate::query()->latest('id')->get(),
            'current' => $current,
            'joined' => $current && $insurance->embeddablePath($current) !== null,
            // Taille acceptée par l'hébergement (octets) : le téléphone allège le fichier pour la respecter.
            'maxFile' => min(10 * 1024 * 1024, ini_parse_quantity((string) ini_get('upload_max_filesize'))),
            'maxTotal' => ini_parse_quantity((string) ini_get('post_max_size')) ?: 64 * 1024 * 1024,
            'daysLeft' => $insurance->daysLeft(),
            'level' => $insurance->level(),
            'message' => $insurance->message(),
        ]);
    }

    public function update(Request $request, Settings $settings, InsuranceService $insurance): RedirectResponse
    {
        $data = $request->validate([
            'insurance.insurer' => ['required', 'string', 'max:160'],
            'insurance.insurer_address' => ['nullable', 'string', 'max:200'],
            'insurance.broker' => ['nullable', 'string', 'max:120'],
            'insurance.policy_number' => ['required', 'string', 'max:60'],
            'insurance.valid_from' => ['required', 'date'],
            'insurance.valid_until' => ['required', 'date', 'after:insurance.valid_from'],
            'insurance.activities' => ['required', 'string', 'max:1000'],
            'insurance.coverage_area' => ['required', 'string', 'max:160'],
        ], [
            'insurance.valid_until.after' => 'La fin de validité doit être après le début.',
        ], [
            'insurance.insurer' => 'assureur', 'insurance.policy_number' => 'numéro de contrat',
            'insurance.valid_from' => 'début de validité', 'insurance.valid_until' => 'fin de validité',
            'insurance.activities' => 'activités couvertes', 'insurance.coverage_area' => 'couverture géographique',
        ]);

        $values = collect($data['insurance'])->mapWithKeys(fn ($v, $k) => ["insurance.$k" => $v ?? ''])->all();
        $changedPeriod = $settings->get('insurance.valid_until') !== $values['insurance.valid_until']
            || $settings->get('insurance.policy_number') !== $values['insurance.policy_number'];
        $settings->set($values);

        // Fichier vérifié à part : s'il ne convient pas, ce qui a été tapé est enregistré quand même.
        $upload = Validator::make($request->all(), [
            'certificate' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'certificate_name' => ['nullable', 'string', 'max:255'],
        ] + self::PAGES, [
            'certificate.mimes' => 'L\'attestation doit être un PDF ou une photo.',
            'certificate.max' => 'Ce fichier est trop lourd. Envoyez plutôt une photo de l\'attestation.',
            'certificate.uploaded' => 'Ce fichier est trop lourd. Envoyez plutôt une photo de l\'attestation.',
        ]);
        $file = $upload->fails() ? null : $request->file('certificate');
        $pages = $upload->fails() ? [] : ($request->file('pages') ?? []);

        // Nouvelle attestation (fichier envoyé ou nouvelle période) : ajoutée à l'historique.
        $certificate = $file || $pages || $changedPeriod
            ? $insurance->addCertificate($data['insurance'], $file, $pages, $request->string('certificate_name')->value())
            : null;

        ActivityLogger::log('settings.insurance', 'Assurance décennale mise à jour (validité jusqu\'au '.$values['insurance.valid_until'].')');

        $problem = match (true) {
            $upload->fails() => $upload->errors()->first(),
            $certificate?->path && ! $insurance->embeddablePath($certificate) => 'Le fichier est gardé, mais il ne peut pas être ajouté à la fin de vos devis et factures. Envoyez plutôt une photo nette de l\'attestation.',
            default => null,
        };
        if ($problem) {
            return back()->with('status', 'Dates et contrat enregistrés.')->withErrors(['certificate' => $problem]);
        }

        return back()->with('status', 'Assurance enregistrée. Elle s\'applique aux prochains documents envoyés'.($file || $pages ? ', avec l\'attestation en dernière page.' : '.'));
    }

    /** « Corriger » : pages de l'attestation déjà envoyée, lues par le téléphone, pour l'ajouter aux devis et factures. */
    public function pages(Request $request, InsuranceCertificate $certificate, InsuranceService $insurance): RedirectResponse
    {
        abort_unless((bool) $certificate->path, 404);
        $request->validate(['pages' => ['required', 'array', 'max:4']] + self::PAGES);
        $insurance->addPages($certificate, $request->file('pages'));

        return back()->with('status', 'C\'est corrigé : l\'attestation est ajoutée à la fin de vos prochains devis et factures.');
    }

    public function download(InsuranceCertificate $certificate): Response
    {
        abort_unless($certificate->path && Storage::disk('local')->exists($certificate->path), 404);

        return Storage::disk('local')->response($certificate->path, $certificate->original_name ?? 'attestation-decennale.pdf', [
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}

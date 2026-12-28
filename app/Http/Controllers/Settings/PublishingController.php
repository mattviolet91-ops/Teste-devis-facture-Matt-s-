<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\ActivityLogger;
use App\Services\Publishing\PublishingSettings;
use App\Services\Publishing\SitePostWriter;
use App\Services\Publishing\WordpressClient;
use App\Services\Publishing\WordpressException;
use App\Services\Publishing\WriterException;
use App\Services\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Réglages → Publication sur le site : site WordPress (mot de passe d'application) et clé Claude. */
class PublishingController extends Controller
{
    public function edit(Settings $settings, PublishingSettings $config): View
    {
        return view('settings.publishing', [
            'values' => $settings->group('publishing'),
            'siteUrl' => $config->siteUrl(),
            'category' => $config->category(),
            'quoteUrl' => $config->quoteUrl(),
            'defaultQuoteUrl' => PublishingSettings::defaultQuoteUrl(),
            'defaultGalleryUrl' => $config->defaultGalleryUrl(),
            'hasPassword' => $config->appPassword() !== null,
            'hasKey' => $config->claudeReady(),
            'model' => SitePostWriter::MODEL,
        ]);
    }

    public function update(Request $request, Settings $settings, PublishingSettings $config): RedirectResponse
    {
        $data = $request->validate([
            'wp_url' => ['nullable', 'url', 'starts_with:https://', 'max:200'],
            'wp_username' => ['nullable', 'string', 'max:120'],
            'wp_app_password' => ['nullable', 'string', 'max:100'],
            'wp_category' => ['nullable', 'string', 'max:80'],
            'quote_url' => ['nullable', 'url', 'starts_with:https://', 'max:300'],
            'gallery_url' => ['nullable', 'url', 'starts_with:https://', 'max:300'],
            'claude_key' => ['nullable', 'string', 'max:300', 'starts_with:sk-ant-'],
        ], [
            'wp_url.starts_with' => 'L\'adresse du site doit commencer par https:// (connexion sécurisée).',
            'quote_url.starts_with' => 'Le lien doit commencer par https://.',
            'gallery_url.starts_with' => 'Le lien doit commencer par https://.',
            'claude_key.starts_with' => 'Une clé Claude commence par « sk-ant- » : copiez-la de nouveau depuis platform.claude.com.',
        ], [
            'wp_url' => 'adresse du site', 'wp_username' => 'identifiant WordPress', 'wp_app_password' => 'mot de passe d\'application',
            'wp_category' => 'rubrique', 'quote_url' => 'lien du bouton', 'gallery_url' => 'lien vers vos réalisations', 'claude_key' => 'clé Claude',
        ]);

        $category = trim((string) ($data['wp_category'] ?? ''));
        $values = [
            'publishing.wp_url' => rtrim(trim((string) ($data['wp_url'] ?? '')), '/'),
            'publishing.wp_username' => trim((string) ($data['wp_username'] ?? '')),
            'publishing.wp_category' => $category,
            'publishing.quote_url' => trim((string) ($data['quote_url'] ?? '')),
            'publishing.gallery_url' => trim((string) ($data['gallery_url'] ?? '')),
        ];
        // Autre rubrique ou autre site : la rubrique est cherchée de nouveau au prochain envoi.
        if (($category !== '' ? $category : PublishingSettings::DEFAULT_CATEGORY) !== $config->category()
            || ($values['publishing.wp_url'] !== '' ? $values['publishing.wp_url'] : rtrim((string) $settings->get('company.website'), '/')) !== $config->siteUrl()) {
            $values['publishing.wp_category_id'] = null;
        }
        if ($request->boolean('forget_password')) {
            $values['publishing.wp_app_password'] = '';
        } elseif (trim((string) ($data['wp_app_password'] ?? '')) !== '') {
            $values['publishing.wp_app_password'] = PublishingSettings::encrypt($data['wp_app_password']);
        }
        if ($request->boolean('forget_key')) {
            $values['publishing.claude_key'] = '';
        } elseif (trim((string) ($data['claude_key'] ?? '')) !== '') {
            $values['publishing.claude_key'] = PublishingSettings::encrypt($data['claude_key']);
        }

        $settings->set($values);
        ActivityLogger::log('settings.publishing', 'Réglages de publication sur le site modifiés');

        return back()->with('status', 'Réglages enregistrés. Touchez « Tester la connexion » pour vérifier.');
    }

    /** Même identifiant à chaque fois : WordPress range l'accès sous « Application Matt's Couverture ». */
    private const WORDPRESS_APP_ID = '6f0b7c3e-2d4a-4c8e-9a51-3b7d2e9f8c14';

    /**
     * « Relier mon site WordPress » : la page officielle de WordPress demande l'accord du gérant,
     * puis renvoie ici l'identifiant et un mot de passe d'application créé pour l'application.
     */
    public function connect(Request $request, PublishingSettings $config): RedirectResponse
    {
        $site = $config->siteUrl();
        if (! str_starts_with($site, 'https://')) {
            return redirect()->route('settings.publishing')->with('error', 'L\'adresse du site doit commencer par https:// : corrigez-la ci-dessous, enregistrez, puis touchez de nouveau « Relier mon site WordPress ».');
        }

        // Jeton à usage unique : seul ce retour de WordPress, demandé depuis cette session, est accepté.
        $state = Str::random(40);
        $request->session()->put('publishing.link_state', $state);

        return redirect()->away($site.'/wp-admin/authorize-application.php?'.http_build_query([
            'app_name' => 'Application Matt\'s Couverture',
            'app_id' => self::WORDPRESS_APP_ID,
            'success_url' => route('settings.publishing.linked', ['etat' => $state]),
            'reject_url' => route('settings.publishing.linked', ['etat' => $state, 'refus' => 1]),
        ], '', '&', PHP_QUERY_RFC3986));
    }

    /** Retour de WordPress : identifiant et mot de passe d'application enregistrés (chiffré), puis retour aux réglages. */
    public function linked(Request $request, Settings $settings): RedirectResponse
    {
        $expected = (string) $request->session()->pull('publishing.link_state', '');
        if ($expected === '' || ! hash_equals($expected, (string) $request->query('etat'))) {
            return redirect()->route('settings.publishing')->with('error', 'Ce retour de WordPress a expiré : touchez de nouveau « Relier mon site WordPress ».');
        }
        if ($request->boolean('refus') || $request->query('success') === 'false') {
            return redirect()->route('settings.publishing')->with('error', 'Accès refusé dans WordPress : rien n\'a été enregistré.');
        }

        $login = trim((string) $request->query('user_login'));
        $password = trim((string) $request->query('password'));
        if ($login === '' || mb_strlen($login) > 120 || ! preg_match('/^[A-Za-z0-9 ]{24,40}$/', $password)) {
            return redirect()->route('settings.publishing')->with('error', 'WordPress n\'a pas renvoyé l\'identifiant et le mot de passe : touchez de nouveau « Relier mon site WordPress », ou remplissez-les à la main.');
        }

        $settings->set([
            'publishing.wp_username' => $login,
            'publishing.wp_app_password' => PublishingSettings::encrypt($password),
        ]);
        ActivityLogger::log('settings.publishing', 'Site WordPress relié (accès approuvé dans WordPress)');

        return redirect()->route('settings.publishing')
            ->with('status', 'Site relié : identifiant « '.$login.' » et mot de passe d\'application enregistrés. Touchez « Tester la connexion au site » pour vérifier.');
    }

    public function testWordpress(WordpressClient $wordpress): RedirectResponse
    {
        try {
            $account = $wordpress->account();
        } catch (WordpressException $e) {
            return back()->with('error', $e->getMessage());
        }

        if (! $account['can_publish'] || ! $account['can_upload']) {
            return back()->with('error', 'Connexion réussie, mais le compte « '.$account['name'].' » ne peut pas publier d\'articles ou ajouter des photos : choisissez un compte Administrateur ou Éditeur.');
        }

        return back()->with('status', 'Connexion réussie au site : compte « '.$account['name'].' », qui peut publier des articles et des photos.');
    }

    public function testClaude(SitePostWriter $writer): RedirectResponse
    {
        try {
            $writer->check();
        } catch (WriterException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Clé Claude valide (vérification gratuite, rien n\'a été rédigé).');
    }
}

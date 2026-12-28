<?php

namespace App\Services\Publishing;

use App\Services\Settings;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Réglages → Publication sur le site : adresse du site WordPress, compte et mot de passe
 * d'application (chiffré), rubrique « Réalisations », lien du bouton « Demander un devis »
 * et clé de l'API Claude (chiffrée).
 */
class PublishingSettings
{
    public const DEFAULT_CATEGORY = 'Réalisations';

    public function __construct(private readonly Settings $settings) {}

    public function siteUrl(): string
    {
        $url = trim((string) $this->settings->get('publishing.wp_url'));

        return rtrim($url !== '' ? $url : (string) $this->settings->get('company.website'), '/');
    }

    public function username(): string
    {
        return trim((string) $this->settings->get('publishing.wp_username'));
    }

    public function appPassword(): ?string
    {
        return $this->secret('publishing.wp_app_password');
    }

    public function category(): string
    {
        $name = trim((string) $this->settings->get('publishing.wp_category'));

        return $name !== '' ? $name : self::DEFAULT_CATEGORY;
    }

    public function categoryId(): ?int
    {
        $id = (int) $this->settings->get('publishing.wp_category_id');

        return $id > 0 ? $id : null;
    }

    public function rememberCategory(?int $id): void
    {
        $this->settings->set(['publishing.wp_category_id' => $id]);
    }

    /** Lien du bouton « Demander un devis » : par défaut, le formulaire de demande de l'espace client. */
    public function quoteUrl(): string
    {
        $url = trim((string) $this->settings->get('publishing.quote_url'));

        return $url !== '' ? $url : self::defaultQuoteUrl();
    }

    public static function defaultQuoteUrl(): string
    {
        return rtrim((string) config('entreprise.client_url'), '/').route('portal.request', [], false);
    }

    /** Page « Nos réalisations » du site, où mène le bouton « Voir toutes nos réalisations ». */
    public function galleryUrl(): string
    {
        $url = trim((string) $this->settings->get('publishing.gallery_url'));

        return $url !== '' ? $url : $this->defaultGalleryUrl();
    }

    public function defaultGalleryUrl(): string
    {
        return $this->siteUrl().'/galerie/';
    }

    public function claudeKey(): ?string
    {
        return $this->secret('publishing.claude_key');
    }

    public function wordpressReady(): bool
    {
        return str_starts_with($this->siteUrl(), 'https://') && $this->username() !== '' && $this->appPassword() !== null;
    }

    public function claudeReady(): bool
    {
        return $this->claudeKey() !== null;
    }

    public static function encrypt(string $secret): string
    {
        return Crypt::encryptString(trim($secret));
    }

    private function secret(string $key): ?string
    {
        $stored = (string) $this->settings->get($key);
        if ($stored === '') {
            return null;
        }

        try {
            $value = Crypt::decryptString($stored);
        } catch (Throwable) {
            return null;
        }

        return $value !== '' ? $value : null;
    }
}

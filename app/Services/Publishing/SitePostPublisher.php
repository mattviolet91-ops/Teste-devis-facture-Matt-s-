<?php

namespace App\Services\Publishing;

use App\Models\Photo;
use App\Models\SitePost;
use App\Services\Settings;
use App\Support\Phone;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Envoi d'un chantier sur le site : photos (texte alternatif « Travaux à Ville »), article
 * en brouillon dans la rubrique « Réalisations », puis mise en ligne ou retrait (retour en brouillon).
 */
class SitePostPublisher
{
    /** Couleurs et formes du site, relevées sur ses pages : bleu, bleu nuit, texte, bord des cartes. */
    private const ACCENT = '#2babe2';

    private const NAVY = '#101820';

    private const TEXT = '#2c3e50';

    private const BORDER = '#e4eaf0';

    private const KICKER = 'font-family:Montserrat,sans-serif;font-weight:700;letter-spacing:2.2px;text-transform:uppercase;color:'.self::ACCENT.';margin:0 0 6px;';

    private const H2 = 'font-family:Montserrat,sans-serif;font-size:clamp(22px,3.2vw,30px);font-weight:700;line-height:1.25;color:'.self::NAVY.';margin:0 0 14px;';

    /** Petite étiquette bleue au-dessus de chaque partie, dans l'ordre du texte rédigé. */
    private const KICKERS = ['Le besoin', 'Les travaux', 'Le résultat', 'Nos conseils'];

    private const MOMENTS = ['avant' => 'Avant', 'pendant' => 'Pendant', 'apres' => 'Après'];

    public function __construct(
        private readonly WordpressClient $wordpress,
        private readonly PublishingSettings $config,
        private readonly Settings $settings,
    ) {}

    public function send(SitePost $post): void
    {
        $category = $this->wordpress->categoryId();

        $images = $post->imageList();
        $count = count($images);
        foreach ($images as $index => $image) {
            if (! empty($image['media_id'])) {
                continue;
            }
            $uploaded = $this->wordpress->uploadImage(
                Storage::disk('local')->path((string) $image['path']),
                $this->filename($post, $index),
                $this->alt($post, $image, $index, $count),
            );
            $images[$index]['media_id'] = $uploaded['id'];
            $images[$index]['media_url'] = $uploaded['url'];
            // Enregistré photo par photo : une coupure ne renvoie pas les photos déjà sur le site.
            $post->forceFill(['images' => $images])->save();
        }

        $saved = $this->wordpress->savePost($post->wp_post_id, [
            'title' => $post->title ?: $post->defaultTitle(),
            'content' => $this->content($post),
            'excerpt' => (string) $post->excerpt,
            'categories' => [$category],
            'featured_media' => (int) ($images[0]['media_id'] ?? 0),
        ]);

        $post->forceFill([
            'wp_post_id' => $saved['id'],
            'wp_link' => $saved['link'],
            'wp_status' => $saved['status'],
            'sent_at' => now(),
        ])->save();
    }

    public function publish(SitePost $post): void
    {
        $this->status($post, 'publish');
        $post->forceFill(['published_at' => $post->published_at ?? now()])->save();
    }

    /** Retire la page du site : l'article redevient un brouillon (rien n'est supprimé). */
    public function unpublish(SitePost $post): void
    {
        $this->status($post, 'draft');
    }

    private function status(SitePost $post, string $status): void
    {
        if (! $post->wp_post_id) {
            throw new WordpressException('Envoyez d\'abord le chantier sur le site.');
        }

        try {
            $saved = $this->wordpress->setStatus($post->wp_post_id, $status);
        } catch (WordpressException $e) {
            if ($e->status === 404 || $e->wpCode === 'rest_post_invalid_id') {
                $post->forceFill(['wp_post_id' => null, 'wp_link' => null, 'wp_status' => null])->save();

                throw new WordpressException('Cet article n\'existe plus sur le site (supprimé dans WordPress) : envoyez-le de nouveau.', 404);
            }
            throw $e;
        }

        $post->forceFill(['wp_status' => $saved['status'], 'wp_link' => $saved['link']])->save();
    }

    /**
     * Contenu de l'article au style du site : fiche du chantier (lieu, date, travaux, photos), photo principale,
     * parties avec leur étiquette bleue, autres photos en grille, bande bleue « Demander un devis gratuit » et
     * « Appeler ». En HTML avec ses styles (blocs « HTML personnalisé ») : le site ne charge pas les styles des
     * blocs WordPress. Les grilles s'adaptent seules à la largeur (3 photos par ligne au plus, 2 sur téléphone).
     */
    public function content(SitePost $post): string
    {
        $all = $post->imageList();
        $images = array_values(array_filter($all, fn ($image) => ! empty($image['media_id'])));
        $count = count($all);

        $parts = [$this->facts($post, $count)];
        if (isset($images[0])) {
            $parts[] = $this->photo($images[0], $this->alt($post, $images[0], 0, $count), 14, '0 0 36px');
        }
        foreach ($post->filledSections() as $index => $section) {
            $parts[] = $this->section(self::KICKERS[$index] ?? '', $section['heading'], $section['text']);
        }
        if (count($images) > 1) {
            $parts[] = $this->gallery($post, array_slice($images, 1), $count);
        }
        $parts[] = $this->galleryLink();
        $parts[] = $this->callToAction($post);

        return implode("\n\n", array_map(fn (string $html) => "<!-- wp:html -->\n".$html."\n<!-- /wp:html -->", $parts));
    }

    /** Cartes blanches : Lieu, Date, Travaux, Photos (4 par ligne au plus, 2 sur téléphone). */
    private function facts(SitePost $post, int $count): string
    {
        $department = SitePost::department($post->postal_code);
        $facts = array_filter([
            'Lieu' => trim($post->city).($department ? ' ('.$department.')' : ''),
            'Date' => SitePost::monthLabel($post->work_month),
            'Travaux' => trim($post->work_type),
            'Photos' => $count > 0 ? $count.($count > 1 ? ' photos' : ' photo').' du chantier' : '',
        ], fn (string $value) => $value !== '');

        $cards = '';
        foreach ($facts as $label => $value) {
            $cards .= '<div style="background:#fff;border:1px solid '.self::BORDER.';border-radius:14px;padding:16px 18px;">'
                .'<p style="'.self::KICKER.'font-size:12px;">'.e($label).'</p>'
                .'<p style="font-family:Montserrat,sans-serif;font-size:16px;font-weight:700;line-height:1.3;color:'.self::NAVY.';margin:0;">'.e($value).'</p></div>';
        }

        return '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(max(140px,calc((100% - 36px) / 4)),1fr));gap:12px;margin:8px 0 28px;">'.$cards.'</div>';
    }

    private function section(string $kicker, string $heading, string $text): string
    {
        $html = '<div style="margin:0 0 30px;">';
        if ($kicker !== '') {
            $html .= '<p style="'.self::KICKER.'font-size:13px;">'.e($kicker).'</p>';
        }
        if ($heading !== '') {
            $html .= '<h2 style="'.self::H2.'">'.e($heading).'</h2>';
        }
        foreach (preg_split('/\R\s*\R/u', $text) ?: [] as $paragraph) {
            if (trim($paragraph) !== '') {
                $html .= '<p style="font-family:Figtree,sans-serif;font-size:17px;line-height:1.65;color:'.self::TEXT.';margin:0 0 14px;">'.nl2br(e(trim($paragraph)), false).'</p>';
            }
        }

        return $html.'</div>';
    }

    /** Autres photos en grille, avec « Avant », « Pendant » ou « Après » quand on le sait. */
    private function gallery(SitePost $post, array $images, int $count): string
    {
        $items = '';
        foreach ($images as $offset => $image) {
            $moment = self::MOMENTS[$image['category'] ?? ''] ?? null;
            $items .= '<div style="position:relative;">'.$this->photo($image, $this->alt($post, $image, $offset + 1, $count), 10, '0')
                .($moment ? '<span style="position:absolute;left:10px;top:10px;background:rgba(16,24,32,.78);color:#fff;font-family:Figtree,sans-serif;font-size:12px;font-weight:600;line-height:1;padding:6px 10px;border-radius:999px;">'.e($moment).'</span>' : '')
                .'</div>';
        }

        return '<div style="margin:0 0 20px;"><p style="'.self::KICKER.'font-size:13px;">En images</p>'
            .'<h2 style="'.self::H2.'">Le chantier en photos</h2>'
            .'<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(max(160px,calc((100% - 24px) / 3)),1fr));gap:12px;">'.$items.'</div></div>';
    }

    /** Bouton bleu « Voir toutes nos réalisations », comme sous les grilles de photos du site. */
    private function galleryLink(): string
    {
        return '<p style="text-align:center;margin:0 0 36px;"><a href="'.e($this->config->galleryUrl()).'" style="display:inline-block;background:'.self::ACCENT.';color:#fff;'
            .'border-radius:8px;padding:13px 24px;font-family:Figtree,sans-serif;font-size:16px;font-weight:600;line-height:1.2;text-decoration:none;">Voir toutes nos réalisations</a></p>';
    }

    /** Bande bleue des pages du site : « Un projet de toiture à Massy ? », devis gratuit et appel. */
    private function callToAction(SitePost $post): string
    {
        $about = preg_match('/fa[çc]ade|ravalement/iu', $post->work_type) ? 'de façade' : 'de toiture';
        $phone = trim((string) $this->settings->get('company.phone'));
        $call = Phone::href($phone);
        $button = 'display:inline-block;border-radius:8px;font-family:Figtree,sans-serif;font-size:16px;font-weight:600;line-height:1.2;text-decoration:none;';
        $buttons = '<a href="'.e($this->config->quoteUrl()).'" style="'.$button.'background:#fff;color:'.self::NAVY.';padding:15px 26px;">Demander un devis gratuit</a>';
        if ($call !== null) {
            $buttons .= '<a href="'.e($call).'" style="'.$button.'border:2px solid rgba(255,255,255,.7);color:#fff;padding:13px 24px;">Appeler : '.e($phone).'</a>';
        }

        return '<div style="background:'.self::ACCENT.';border-radius:14px;padding:40px 24px;text-align:center;margin:0 0 16px;">'
            .'<h2 style="font-family:Montserrat,sans-serif;font-size:clamp(24px,3.6vw,34px);font-weight:700;line-height:1.2;color:#fff;margin:0 0 10px;">Un projet '.$about.' à '.e(trim($post->city)).' ?</h2>'
            .'<p style="font-family:Figtree,sans-serif;font-size:17px;line-height:1.6;color:#fff;margin:0 0 22px;">Diagnostic sur place, devis détaillé et gratuit, sans engagement.</p>'
            .'<div style="display:flex;flex-wrap:wrap;gap:12px;justify-content:center;">'.$buttons.'</div></div>';
    }

    private function photo(array $image, string $alt, int $radius, string $margin): string
    {
        $id = (int) $image['media_id'];

        return '<img src="'.e((string) ($image['media_url'] ?? '')).'" alt="'.e($alt).'" class="wp-image-'.$id.'"'
            .' style="display:block;width:100%;height:auto;aspect-ratio:3/2;object-fit:cover;border-radius:'.$radius.'px;margin:'.$margin.';">';
    }

    /** « Démoussage de toiture à Massy : après les travaux ». */
    public function alt(SitePost $post, array $image, int $index, int $count): string
    {
        $base = trim($post->work_type).' à '.trim($post->city);
        $moment = match ($image['category'] ?? null) {
            'avant' => 'avant les travaux',
            'pendant' => 'pendant les travaux',
            'apres' => 'après les travaux',
            default => null,
        };

        return mb_substr($base.' : '.($moment ?? ($count > 1 ? 'photo '.($index + 1).' sur '.$count : 'photo du chantier')), 0, 250);
    }

    private function filename(SitePost $post, int $index): string
    {
        $slug = Str::limit(Str::slug($post->work_type.' '.$post->city), 70, '');

        return ($slug !== '' ? $slug : 'chantier').'-'.($index + 1).'.jpg';
    }

    /** Fiche photo d'un chantier → photo de la page. @return array<string, mixed> */
    public static function fromPhoto(Photo $photo): array
    {
        return ['photo_id' => $photo->id, 'path' => $photo->path, 'thumb' => $photo->thumb_path, 'category' => $photo->category, 'media_id' => null, 'media_url' => null];
    }
}

<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * Contenu de la page « Guide » : chaque fonctionnalité expliquée pas à pas.
 * Une rubrique n'est montrée que si le compte peut ouvrir la page dont elle parle.
 */
final class Guide
{
    /**
     * @return list<array{id: string, title: string, icon: string, route: ?string, link: ?string, intro: string, steps: list<string>, tips: list<string>, image?: string, caption?: string}>
     */
    public static function sections(User $user): array
    {
        return array_values(array_filter(self::all(), fn (array $s) => ! $s['route'] || $user->canOpen($s['route'])));
    }

    /** Page de l'application → rubrique du guide (bouton « ? »). Le plus précis d'abord. */
    private const PAGES = [
        'quotes.express*' => 'devis-express',
        'settings.api*' => 'claude',
        'settings.publishing*' => 'site',
        'settings.account*' => 'compte',
        'settings.*' => 'reglages',
        'dashboard' => 'premiers-pas',
        'search' => 'premiers-pas',
        'clients.*' => 'clients',
        'worksites.*' => 'clients',
        'requests.*' => 'demandes',
        'quotes.*' => 'devis',
        'documents' => 'devis',
        'invoices.*' => 'factures',
        'expenses.*' => 'factures',
        'payments.*' => 'paiements',
        'reminders.*' => 'relances',
        'planning.*' => 'planning',
        'reports.*' => 'rapports',
        'photos.*' => 'photos',
        'site-posts.*' => 'site',
        'measurements.*' => 'metres',
        'maintenance.*' => 'entretiens',
        'reviews.*' => 'avis',
        'catalog.*' => 'prestations',
        'emails.*' => 'emails',
        'statistics' => 'statistiques',
        'site-stats.*' => 'statistiques',
        'trash.*' => 'corbeille',
        'archives.*' => 'corbeille',
    ];

    /** Captures d'écran du guide (aussi gardées sur le téléphone pour le mode hors connexion). */
    public static function images(User $user): array
    {
        return array_values(array_filter(array_map(fn (array $s) => isset($s['image']) ? asset('images/guide/'.$s['image']) : null, self::sections($user))));
    }

    /** Lien du bouton « ? » : la rubrique de la page ouverte, sinon le début du guide. */
    public static function urlFor(?string $routeName): string
    {
        foreach (self::PAGES as $pattern => $id) {
            if ($routeName && Str::is($pattern, $routeName)) {
                return route('guide').'#'.$id;
            }
        }

        return route('guide');
    }

    /**
     * Astuce du jour : une des astuces du guide, différente chaque jour.
     *
     * @return array{text: string, section: string, title: string}|null
     */
    public static function tipOfTheDay(User $user, ?\DateTimeInterface $day = null): ?array
    {
        $tips = [];
        foreach (self::sections($user) as $section) {
            foreach ($section['tips'] as $tip) {
                $tips[] = ['text' => $tip, 'section' => $section['id'], 'title' => $section['title']];
            }
        }
        if ($tips === []) {
            return null;
        }
        $day ??= now();

        return $tips[((int) $day->format('Y') * 366 + (int) $day->format('z')) % count($tips)];
    }

    /** @return list<array<string, mixed>> */
    private static function all(): array
    {
        return [
            [
                'id' => 'premiers-pas', 'image' => 'accueil.jpg', 'caption' => 'L\'accueil : la journée, les appels à passer et les demandes reçues.', 'title' => 'Premiers pas', 'icon' => 'home', 'route' => 'dashboard', 'link' => 'Ouvrir l\'accueil',
                'intro' => 'L\'accueil résume votre journée : rendez-vous du jour, demandes reçues, factures à encaisser et ce qu\'il reste à faire.',
                'steps' => [
                    'Barre du bas : vos pages principales. Le bouton rond « + Nouveau » crée un devis, une facture, un client, une photo, un paiement ou un rendez-vous.',
                    '« Plus » (en bas à droite) ouvre toutes les autres pages, les Réglages et la déconnexion.',
                    'La loupe recherche partout à la fois : nom, téléphone, ville, numéro de devis ou de facture.',
                    'Sur une fiche, « Retour » en haut à gauche ramène à la liste.',
                    'Dans les listes, glissez une ligne vers la gauche pour l\'action rapide (relancer, encaisser…).',
                ],
                'tips' => [
                    'Ajoutez l\'application à l\'écran d\'accueil du téléphone (Safari : Partager → « Sur l\'écran d\'accueil » ; Chrome : ⋮ → « Ajouter à l\'écran d\'accueil ») : elle s\'ouvre comme une vraie application.',
                    'Menu « Plus » → « Grands boutons » : tout est plus gros, pratique avec des gants.',
                    'Itinéraire : choisissez Apple Plans, Waze ou Google Maps. Cochez « Toujours utiliser » pour ne plus avoir la question ; le choix se change dans le menu « Plus » → GPS.',
                    'Réglages → Mon affichage : choisissez les pages de la barre du bas et les blocs de l\'accueil.',
                ],
            ],
            [
                'id' => 'clients', 'image' => 'client.jpg', 'caption' => 'Une fiche client : appeler, SMS, email, devis ou rendez-vous en un geste.', 'title' => 'Clients et chantiers', 'icon' => 'users', 'route' => 'clients.index', 'link' => 'Ouvrir les clients',
                'intro' => 'La fiche client regroupe tout : coordonnées, chantiers, devis, factures, photos, rapports, entretiens et historique.',
                'steps' => [
                    '« + Nouveau » → Client : particulier ou professionnel, nom, téléphone, email, adresse.',
                    'Ajoutez un ou plusieurs chantiers (adresses de travaux) : utile quand le chantier n\'est pas à l\'adresse du client.',
                    'Depuis la fiche : Appeler, SMS, Email, Itinéraire (GPS), Nouveau devis, Rendez-vous, Rapport.',
                    'Notez « Comment nous a-t-il connus ? » (bouche-à-oreille, Google, site…) : il alimente les statistiques. Il se modifie aussi après le rendez-vous.',
                ],
                'tips' => [
                    'Importer des contacts (page Clients) : depuis Wix (Contacts → Plus d\'actions → Exporter) ou un tableau CSV ; un aperçu montre les nouveaux clients avant d\'importer.',
                    'Un client supprimé va dans la corbeille : vous pouvez le restaurer.',
                ],
            ],
            [
                'id' => 'demandes', 'title' => 'Demandes de devis du site', 'icon' => 'inbox', 'route' => 'requests.index', 'link' => 'Ouvrir les demandes',
                'intro' => 'Les demandes envoyées par le formulaire de votre site arrivent ici, avec les photos du client.',
                'steps' => [
                    'Onglet « À traiter » : chaque nouvelle demande, avec le message et les photos.',
                    'Appeler ou SMS en un geste, puis « Rendez-vous » pour fixer la visite ou « Faire le devis » directement : le client est déjà rempli.',
                    'Une fois traitée, la demande passe dans « Traitées ».',
                ],
                'tips' => [
                    '« Lien du formulaire » : le lien à mettre sur votre site, vos réseaux ou une carte de visite (QR code).',
                    'Réglages → Formulaire du site : l\'application lit dans Gmail les emails envoyés par le formulaire de votre site et les range ici automatiquement.',
                ],
            ],
            [
                'id' => 'devis', 'image' => 'devis.jpg', 'caption' => 'L\'éditeur de devis : chaque prestation avec sa quantité, son unité et son prix.', 'title' => 'Faire un devis', 'icon' => 'quote', 'route' => 'quotes.index', 'link' => 'Ouvrir les devis',
                'intro' => 'Un devis reste un brouillon modifiable tant qu\'il n\'est pas envoyé. À l\'envoi, il reçoit son numéro.',
                'steps' => [
                    'Devis → « Nouveau devis » : choisissez le client et le chantier, puis l\'objet.',
                    'Ajoutez les lignes : « Bibliothèque » reprend une prestation toute prête (libellé, description, prix, TVA) ; « Ligne libre » pour le reste ; « Section » et « Texte » pour organiser.',
                    'En tapant la désignation d\'une ligne libre, les prestations ressemblantes de la bibliothèque s\'affichent dessous (dès 3 lettres) : touchez-en une pour remplir la ligne (unité, prix, TVA, et la description si elle est vide). La quantité tapée est gardée.',
                    'Une ligne libre à réutiliser : cochez « Garder dans ma bibliothèque » sur la ligne. À l\'enregistrement, elle est ajoutée à la bibliothèque (désignation, description, unité, prix HT, TVA ; catégorie devinée) ; si la bibliothèque l\'a déjà sous le même nom ou un nom proche, elle n\'est pas ajoutée deux fois. Aussi sur les factures.',
                    '« Surface de toiture » : entrez les pans (longueur × largeur, pente) ; l\'application calcule les m², puis « Utiliser cette quantité ».',
                    'Ajoutez des photos du chantier à faire apparaître dans le PDF.',
                    'Vérifiez avec « PDF », puis « Envoyer par email » (le PDF et un lien sont joints) ou envoyez le lien par SMS / WhatsApp.',
                    'Liste des devis : triez par date, montant, client ou fin de validité ; touchez de nouveau la pastille pour inverser l\'ordre. Le tri choisi est gardé.',
                ],
                'tips' => [
                    'Le client ouvre le lien, lit le devis et peut l\'accepter en signant sur l\'écran, demander une modification ou le refuser. Vous êtes prévenu.',
                    '« Faire signer sur place » : le client signe directement sur votre téléphone.',
                    'Devis déjà envoyé à changer ? « Modifier » prépare une version modifiable ; à l\'envoi, elle garde le numéro avec « -V2 » et remplace l\'ancienne (l\'historique est gardé). Même un devis accepté : le client accepte alors la nouvelle version (signature, ou « Accepté » s\'il vous donne son accord), et les rendez-vous de chantier suivent. Un devis déjà facturé ne se modifie plus.',
                    '« Dupliquer » reprend un devis pour un autre client ; « Relancer » envoie un rappel au client qui n\'a pas répondu.',
                    'Même travail, plusieurs méthodes (tuiles ou bac acier, réparation ou réfection…) ? « Autre proposition » copie le devis en proposition B, à adapter. Elles partent ensemble, avec le même numéro et une lettre (-A, -B) ; le client compare et en accepte une, les autres passent en « Non retenu » (ce n\'est pas un refus).',
                    'Le client change d\'avis après avoir signé ? Ouvrez la proposition « Non retenu » qu\'il préfère : « Le client préfère cette proposition ». Elle lui est reproposée ; dès qu\'il l\'accepte (signature ou « Accepté »), elle remplace la première, et le chantier suit. Impossible si la première est déjà facturée.',
                    'Les notes internes ne sont jamais montrées au client.',
                    'Devis fait depuis un métré (gérant) : « Prix au m² de toiture » compare votre prix aux devis acceptés du même genre (réfection, traitement…). En dessous de la fourchette : vérifiez qu\'il ne manque rien avant d\'envoyer.',
                    '« Urbanisme » : nouvelle couverture, fenêtre de toit ajoutée ou couleur changée demandent une déclaration préalable en mairie (1 mois, 2 mois en secteur protégé). « Vérifier le secteur protégé » interroge le service public de l\'IGN : abords de monument historique, site classé ou patrimonial remarquable (l\'Architecte des Bâtiments de France donne alors son avis).',
                ],
            ],
            [
                'id' => 'devis-express', 'image' => 'devis-express.jpg', 'caption' => 'L\'aperçu du Devis express : client, lignes et total à vérifier.', 'title' => 'Devis express (en une phrase)', 'icon' => 'lightning', 'route' => 'quotes.express', 'link' => 'Ouvrir Devis express',
                'intro' => 'Écrivez ou dictez le devis en une phrase : l\'application prépare le brouillon. Rien n\'est envoyé au client.',
                'steps' => [
                    'Devis → « Devis express » (ou le lien « Plus rapide » sur Nouveau devis).',
                    'Commencez par le client, puis chaque prestation avec sa quantité et son prix. Exemple : « Mme Martin, démoussage 120 m² à 12 €, 3 faîtières à 150 €, évacuation forfait 150 € ».',
                    'Séparez les prestations par une virgule, un point, « et », un tiret ou un retour à la ligne.',
                    '« Voir l\'aperçu » : vérifiez le client, chaque ligne et le total. Les lignes en rouge sont à corriger.',
                    '« Créer le brouillon » : le devis s\'ouvre, vous pouvez le compléter puis l\'envoyer.',
                ],
                'tips' => [
                    'Le micro du clavier permet de dicter la phrase.',
                    'Écrivez le nom exact d\'une prestation de votre bibliothèque pour reprendre sa description et sa TVA ; sans prix, son prix est repris.',
                    'L\'application ne devine jamais : client introuvable, plusieurs clients possibles ou prix manquant sont signalés.',
                    'Écrivez les prix HT ; « TTC » est signalé.',
                ],
            ],
            [
                'id' => 'factures', 'image' => 'facture.jpg', 'caption' => 'Une facture : envoyer, PDF, relancer, et « Encaisser » en bas.', 'title' => 'Factures', 'icon' => 'receipt', 'route' => 'invoices.index', 'link' => 'Ouvrir les factures',
                'intro' => 'Facturez un devis accepté en un clic, ou créez une facture libre. Le numéro est attribué à l\'envoi.',
                'steps' => [
                    'Sur un devis accepté : « Facturer » → facture complète, d\'acompte (un pourcentage), de situation ou de solde. Les acomptes déjà facturés sont déduits.',
                    'Facture sans devis : choisissez son « Chantier » — par défaut le dernier chantier du client à la même adresse, ou « Nouveau chantier ». Plusieurs factures peuvent appartenir au même chantier : leurs montants et leurs frais sont additionnés.',
                    'Vérifiez avec « PDF », puis « Envoyer par email » ou « Marquer comme envoyée » si vous la remettez en main propre.',
                    'Le client reçoit un lien pour voir et télécharger sa facture, et la payer par carte si le paiement en ligne est activé.',
                    '« Encaisser » enregistre un règlement (virement, chèque, espèces, carte, myPOS) ; la facture passe en « Payée » une fois soldée.',
                    'Liste des factures : triez par échéance, reste à payer, montant, date ou client ; touchez de nouveau la pastille pour inverser l\'ordre. Le tri choisi est gardé.',
                    'Documents : sur chaque devis et facture, « Scanner un document » (une photo par page, réunies en un PDF) ou « Ajouter un fichier ». Ils sont aussi rangés sur la fiche du client.',
                    'Sur un devis accepté, « Facturation et règlements » montre ce que le client a déjà réglé et ce qu\'il lui reste à payer, toutes factures du devis comprises. Le client le voit aussi sur la page de son devis, avec le lien pour régler.',
                    'Particulier : vous pouvez facturer dès la signature. Devis signé chez le client (« Faire signer sur place ») : la loi interdit d\'être payé avant 7 jours, la facture est donc payable à partir du 8e jour (échéance et paiement par carte réglés tout seuls). Pas d\'attente pour un devis signé en ligne, ni pour une réparation urgente demandée par le client : case à cocher sur le devis avant la signature, ou après la signature « Intervention urgente ? » sur le devis — le client confirme en signant sur votre téléphone ou depuis un lien.',
                ],
                'tips' => [
                    'Une facture envoyée ne se modifie plus (obligation légale) : « Modifier » émet un avoir qui l\'annule et prépare une copie corrigée avec un nouveau numéro.',
                    'Frais : notez les dépenses du chantier (matériaux, location, déchetterie…) avec la photo du ticket, à tout moment : « + Nouveau » → Frais, sur le devis accepté, sur la facture ou dans menu Plus → « Frais ». Un chantier apparaît dès que son devis est accepté ; les dépenses sans chantier vont dans « Frais généraux ». Plusieurs devis pour le même chantier : sur le devis, « Frais du chantier » → « Ranger ce devis dans un autre chantier » ; leurs factures et leurs frais sont alors additionnés. Ils sont classés par chantier : acompte, situation et solde d\'un même devis comptent ensemble, et l\'application calcule ce qu\'il vous reste. Le client ne les voit jamais.',
                    'Heures passées : sur la page du chantier (menu Plus → Frais → le chantier), notez qui a travaillé et combien d\'heures. Avec le coût d\'une heure de chacun (Réglages → Main d\'œuvre), « Rentabilité » compare la marge réelle à celle prévue par le métré.',
                    'Chaque paiement est ajouté au PDF de la facture (date, moyen de paiement, montant) et « Facture acquittée » apparaît une fois soldée. « Mettre à jour le PDF » refait la dernière version ; le PDF d\'origine, tel qu\'envoyé, reste disponible.',
                    'Après paiement : « Envoyer un remerciement » et « Demander un avis Google ».',
                ],
            ],
            [
                'id' => 'paiements', 'title' => 'Paiements', 'icon' => 'wallet', 'route' => 'payments.index', 'link' => 'Ouvrir les paiements',
                'intro' => 'Tout ce qui a été encaissé sur la période, par moyen de paiement, et les factures restant à encaisser.',
                'steps' => [
                    '« Encaisser un paiement » : choisissez la facture, le montant, la date et le moyen de paiement.',
                    'Un paiement partiel laisse la facture « partiellement payée » avec le reste dû.',
                    'Les paiements par carte en ligne (myPOS) sont enregistrés automatiquement.',
                ],
                'tips' => ['Réglages → Paiement en ligne : activez le paiement par carte sur les factures en ligne.'],
            ],
            [
                'id' => 'relances', 'image' => 'relances.jpg', 'caption' => 'Les factures à relancer, avec le retard.', 'title' => 'Relances de factures', 'icon' => 'bell', 'route' => 'reminders.index', 'link' => 'Ouvrir les relances',
                'intro' => 'Les factures en retard, ou qui arrivent à échéance dans les 3 jours.',
                'steps' => [
                    'Ouvrez une facture de la liste : le message est déjà rédigé (rappel avant échéance ou relance).',
                    'Envoyez-le par email (avec la facture), SMS ou WhatsApp, ou copiez-le.',
                    'La relance est notée dans l\'historique de la facture.',
                ],
                'tips' => ['Réglages → Textes types : modifiez le texte des messages.'],
            ],
            [
                'id' => 'planning', 'image' => 'planning.jpg', 'caption' => 'Le planning de la semaine.', 'title' => 'Planning et rendez-vous', 'icon' => 'calendar', 'route' => 'planning.index', 'link' => 'Ouvrir le planning',
                'intro' => 'Rendez-vous et chantiers à la semaine ou au mois, avec la météo.',
                'steps' => [
                    '« Ajouter un rendez-vous » (visite, métré) ou un chantier, avec le client, l\'adresse, la date et l\'heure.',
                    '« Devis acceptés à planifier » : les chantiers signés qui n\'ont pas encore de date.',
                    '« Prévenir le client » : message prêt à envoyer par SMS ou WhatsApp pour confirmer la date.',
                    '« Ajouter à mon agenda » : le rendez-vous va dans l\'agenda du téléphone.',
                    'Une fois terminé : « Fait », puis « Faire le devis » (après une visite) ou « Faire le rapport d\'intervention » (après des travaux).',
                ],
                'tips' => [
                    'La météo des prochains jours s\'affiche pour décider d\'aller sur le toit ou non.',
                    '« Fiche chantier » : pour l\'équipe, la veille, sur le téléphone ou en PDF : adresse et itinéraire, contact sur place, accès, travaux à faire (sans prix), matériel à charger, échafaudage et benne, consignes de sécurité, météo, photos du métré.',
                    'Chantier avec benne ou échafaudage (d\'après le métré du devis) : trois semaines avant, l\'accueil rappelle de demander l\'autorisation de voirie à la mairie ; « Demandée » ou « Pas besoin » sur le chantier retire le rappel.',
                    'Agenda des commerciaux (gérant) : « Pour qui » place le rendez-vous dans son agenda. Il est prévenu tout de suite sur son téléphone quand vous ajoutez, déplacez, donnez à quelqu\'un d\'autre ou supprimez un rendez-vous ; vous êtes prévenu quand il change le sien.',
                    'Vue « Équipe » (gérant) : pour un jour, l\'agenda de chaque personne côte à côte. Touchez une heure libre pour y ajouter un rendez-vous.',
                    'Plusieurs personnes sur un rendez-vous (gérant) : « Pour qui » pour la personne principale, puis cochez les autres dans « Avec ». Chacune l\'a dans son agenda et ses rappels ; un commercial ajouté le voit sans pouvoir le modifier.',
                    '« Absence » : congés, formation, maladie… La personne apparaît absente, et l\'application prévient si un rendez-vous tombe pendant son absence ou en même temps qu\'un autre (« Enregistrer quand même » pour confirmer).',
                    'Mon compte → « Agenda sur votre téléphone » : activez votre lien personnel ; vos rendez-vous apparaissent dans l\'agenda de l\'iPhone ou Google Agenda et se mettent à jour tout seuls (le gérant y voit toute l\'équipe). Le gérant peut couper le lien d\'une personne dans Réglages → Comptes.',
                ],
            ],
            [
                'id' => 'rapports', 'title' => 'Rapports et certificats', 'icon' => 'note', 'route' => 'reports.create', 'link' => null,
                'intro' => 'Des documents professionnels en PDF, avec photos, à remettre au client : rapport d\'intervention, rapport de vérification, certificat d\'entretien ou de travaux.',
                'steps' => [
                    'Fiche client → « Rapports et certificats » → « Nouveau », puis choisissez le document (ou depuis le planning).',
                    'Rapport d\'intervention : constat, travaux réalisés et préconisations. Rapport de vérification : l\'état de chaque point de la toiture (Bon état, À surveiller, À réparer, Urgent).',
                    'Ajoutez les photos avant / après, « Voir le PDF » pour vérifier, puis envoyez-le par email (PDF joint), SMS ou WhatsApp (lien).',
                ],
                'tips' => [
                    'Rapport de vérification : « Faire le devis des réparations » prépare un devis avec une ligne par point à réparer, à chiffrer.',
                    'Certificat d\'entretien ou de travaux (gérant, aussi depuis un devis accepté : « Certificat de travaux ») : numéroté CERT-2026-0001, au nom de l\'entreprise, avec votre cachet. Le « prochain entretien conseillé » s\'ajoute aux « Entretiens à proposer ».',
                    'Réglages → Documents : les points contrôlés et les opérations d\'entretien proposés. Réglages → Apparence : le cachet de l\'entreprise imprimé sur les certificats.',
                    'Le document reste sur la fiche du client : utile pour un dossier d\'assurance, une vente ou un prochain devis.',
                ],
            ],
            [
                'id' => 'photos', 'title' => 'Photos', 'icon' => 'camera', 'route' => 'photos.index', 'link' => 'Ouvrir les photos',
                'intro' => 'Les photos sont rangées par chantier.',
                'steps' => [
                    '« + Nouveau » → Photo, ou « Prendre ou choisir des photos » sur un chantier.',
                    'Touchez une photo puis « Annoter la photo » pour entourer ou fléchir un défaut.',
                    'Les photos peuvent être ajoutées dans le PDF du devis ou du rapport.',
                    '« Simulation couleur » (« + Nouveau », Accueil, Photos, fiche client ou devis) : prenez ou choisissez la photo de la maison sur place et colorez-la tout de suite, devant le client. Sur une photo déjà enregistrée : bouton « Couleur ».',
                    'Ou « Maison 3D » en haut de la simulation : la maison d\'un métré du client (ou ses dimensions, ou une maison type), à mettre en couleurs sans photo.',
                    'À la fin : « Enregistrer » chez le client (choisi dans la liste, ou nouveau client avec son nom et son téléphone) ; « Partager » par WhatsApp, SMS ou email depuis le téléphone ; « Télécharger » sur ordinateur.',
                    'Depuis un devis : la photo d\'origine et la simulation vont directement dans son PDF, côte à côte.',
                ],
                'tips' => [
                    'Simulation : choisissez la zone, sa teinte dans le nuancier Unikalo (cherchez « 7016 » ou « anthracite ») ou dans « Mes couleurs », puis touchez la zone sur la photo. La baguette prend toute la surface de même teinte, sans déborder sur une zone déjà faite ; « Tolérance » règle jusqu\'où elle va. Affinez au pinceau ; la gomme retire d\'un toucher une partie en trop (ou frottez), zoomez pour les détails.',
                    '« Relief / ombres » garde les tuiles, les joints et les ombres de la photo. « Voir l\'avant » pour comparer.',
                    'Nuancier : les teintes RAL fabriquées par Unikalo. Une teinte d\'une autre carte Unikalo (K\'220, Unik\'Colors, toiture…) : ajoutez-la dans « Mes couleurs » avec sa carte et sa référence ; « Prendre sur une photo » relève la couleur sur une photo de la carte (touchez d\'abord le blanc de la carte, puis la teinte). Les couleurs à l\'écran sont approchées : validez sur le nuancier papier.',
                    'Maison 3D : touchez la partie (toiture, façade, soubassement, menuiseries / volets, zinguerie) puis la teinte : toute la partie change d\'un coup, lucarnes comprises. La liste sous la maison change la couverture montrée (tuiles, ardoises, bac acier, zinc…), celle du métré au départ. Tournez la maison d\'un doigt : au soleil, la façade a exactement la teinte choisie, à l\'ombre elle est plus foncée, comme en vrai. L\'image enregistrée va dans les photos du client, jamais dans un devis.',
                    'L\'image enregistrée devient une nouvelle photo du client (catégorie « Simulation »), avec les couleurs choisies et la mention « Simulation non contractuelle ». La photo d\'origine ne change pas.',
                ],
            ],
            [
                'id' => 'site', 'title' => 'Chantiers sur le site', 'icon' => 'globe', 'route' => 'site-posts.index', 'link' => 'Ouvrir les chantiers publiés',
                'intro' => 'Publiez un chantier terminé sur votre site internet, dans la rubrique « Réalisations » : une page par chantier au style de votre site, avec les photos en grille, un texte écrit pour Google, un bouton « Demander un devis gratuit » et un lien « Voir toutes nos réalisations ». Les gens qui cherchent un couvreur dans leur ville vous trouvent plus facilement.',
                'steps' => [
                    'Une seule fois : Réglages → Publication sur le site → « Relier mon site WordPress ». WordPress s\'ouvre : connectez-vous si besoin, puis touchez « Oui, j\'approuve cette connexion » ; l\'identifiant et le mot de passe d\'application reviennent tout seuls. (Ou à la main : identifiant et « mot de passe d\'application » créé dans WordPress, Comptes → Profil → Mots de passe d\'application.)',
                    'Puis la clé de l\'API Claude (platform.claude.com) pour la rédaction : collez-la, touchez « Enregistrer », puis « Tester la clé Claude ». « Tester la connexion au site » et « Tester la clé Claude » vérifient ce qui est enregistré, sans rien publier ni rédiger.',
                    '« + Nouveau » → Chantier pour le site, ou « Publier sur le site » sur un chantier (fiche client ou photos du chantier).',
                    '1. Photos : touchez celles du chantier, ou ajoutez-en depuis la galerie ou l\'appareil photo (12 au plus). 2. Travaux : choisissez dans la liste ou tapez. 3. Ce que vous avez fait : écrivez, ou touchez « Dicter ». 4. Ville : celle du chantier, « Ma position », ou tapez-la ; et le mois des travaux.',
                    '« Préparer le texte » : l\'IA écrit trois parties avec intertitres et une description pour Google, d\'après vos notes seulement (environ 3 à 5 centimes, affichés sur la page). Relisez et corrigez tout : titre, intertitres, paragraphes, photos (« Garder », « Photo principale », « Ajouter des photos »). « Rédiger à nouveau » refait le texte.',
                    '« Envoyer en brouillon sur le site » : les photos et la page arrivent dans WordPress en brouillon, invisibles des visiteurs. « Voir le brouillon dans WordPress » pour vérifier, puis « Mettre en ligne ». Après une correction, « Envoyer les modifications » met à jour la même page (« Enregistrer » garde la correction dans l\'application, sans toucher au site).',
                    '« Retirer du site » remet la page en brouillon : rien n\'est supprimé. « Chantiers sur le site » (Menu → Autres) liste vos pages et leur état.',
                ],
                'tips' => [
                    'Confidentialité : seule la ville apparaît. Le nom du client, son adresse, les téléphones, emails et plaques d\'immatriculation sont retirés de vos notes avant la rédaction, et l\'IA a pour consigne de n\'en écrire aucun. Les informations cachées des photos (lieu GPS, appareil) sont retirées. Vérifiez qu\'aucun visage, plaque ou numéro de maison ne se voit sur les photos.',
                    'La rubrique « Réalisations » est créée sur le site au premier envoi. Pour l\'afficher dans le menu du site : dans WordPress, Apparence → Menus (ou l\'éditeur Elementor), ajoutez la catégorie « Réalisations ».',
                    'Des notes précises donnent un meilleur texte : état du toit, travaux, matériaux, durée. L\'IA n\'invente rien sur le chantier.',
                ],
            ],
            [
                'id' => 'metres', 'title' => 'Métrés et matériaux', 'icon' => 'ruler', 'route' => 'measurements.index', 'link' => 'Ouvrir les métrés',
                'intro' => 'Les surfaces de toiture, pignons et façades, les longueurs et les quantités de matériaux, calculées dans le téléphone (même sans réseau).',
                'steps' => [
                    '« + Nouveau » → Métré, ou « + Métré » sur la fiche du client.',
                    '« Mesure automatique » : la maison du chantier est trouvée sur la photo aérienne (sinon, touchez-la) et mesurée avec le relevé laser de l\'IGN : forme du toit (1, 2, 3 ou 4 pans, toit plat ou découpé), pente, débord (à une dizaine de centimètres près), hauteur des murs, façades et pignons (murs mitoyens non comptés). Les croupes sont cherchées même sur les toits peu pentus en tuiles ; si les bouts du toit ne vont pas avec la forme trouvée (un pignon monte, une croupe non), un message « Forme à vérifier » propose la forme probable : regardez la photo et changez « Forme du toit » si besoin. Toit découpé (en L…) : un pan par ligne, et les faîtages, arêtiers et noues trouvés sont tracés sur la photo (rouge, jaune, bleu) avec leur longueur. Un mur de la maison qui dépasse au-dessus d\'un toit plus bas (appentis, garage, étage en retrait) est compté en façade, avec son solin (tracé en violet). Une tour ronde au toit en cône est reconnue (forme « Tour ronde ») ; une tourelle accolée à la maison est mesurée à part, avec le modèle de la tour (toit en cône, mur rond à sa hauteur, égout cintré, raccords contre la maison, épi), et la maison sans elle (ses dimensions, ses façades, ses pignons en partie cachés). Corrigez si besoin, puis « Ajouter au métré » ; ajoutez portes et fenêtres d\'un geste dans « Ouvertures ». Estimation pour un premier chiffrage : vérifiez sur place.',
                    'Mesure automatique, pan par pan : les pans du toit sont numérotés et colorés sur la photo, avec leur surface dans « Pans à mesurer ». « Toute la toiture » les prend tous ; pour refaire un pan, deux pans…, touchez sur la photo ceux à laisser (ou décochez-les) : chaque pan choisi a sa ligne, avec son faîtage, ses rives, ses arêtiers et noues, et sa gouttière.',
                    'Lucarnes et chiens-assis : ceux du relevé laser sont trouvés et marqués L1, L2… en bleu-vert sur la photo, avec leur sorte (à 2 pans, à croupe, rampante, chien-assis) et leurs cotes estimées. Ils sont ajoutés au métré comme avec le modèle de lucarne (toit, jouées, façade, noues, solins), le toit sous eux est retiré de leur pan, et ils apparaissent dans la 3D. Un pan laissé laisse ses lucarnes ; chacune peut aussi être laissée seule. Elles sont aussi trouvées dans l\'alignement du mur, petites (dès 90 cm de large environ), serrées les unes contre les autres (séparées), sur les toits à 3 et 4 pans et sur leurs croupes (celles des croupes vont au métré mais ne sont pas dessinées en 3D). Le relevé a un point tous les 50 cm : une lucarne cachée par un arbre, très petite ou presque plate peut manquer (ajoutez-la avec le modèle « Lucarne ou chien-assis ») ; un chien-assis presque plat est parfois vu comme une rampante : vérifiez sorte et cotes sur place. Une fausse lucarne (rare) se laisse d\'un toucher.',
                    '« Modèle de toiture » : 2 pans, 3 pans (une croupe d\'un côté, un pignon de l\'autre), 4 pans, toit en L, mansarde, appentis ou auvent, lucarne, tour ronde (toit en cône : entière, aux ¾ dans un angle ou à moitié contre la façade ; « Ajouter » la met avec la maison déjà mesurée) ; donnez les dimensions et la pente, les pans et les longueurs sont créés (descentes comprises : une par égout, à la hauteur des murs).',
                    'Lucarnes : « Lucarne ou chien-assis », puis sa sorte (à 2 pans, à croupe, rampante, chien-assis en pente inversée), sa largeur, sa profondeur au sol, la hauteur de sa façade et la pente de son toit. Un dessin montre quoi mesurer pour la sorte choisie. Toit, jouées, façade, noues (noulets), solins des jouées et raccords sont ajoutés au métré, et le toit principal sous la lucarne en est retiré (ouverture « Sous les lucarnes » sur le premier pan de toit). Le pan (avant ou arrière) sert à la 3D. Un modèle par sorte de lucarne.',
                    '« Voir en 3D » : la maison du métré en 3D, avec ses cotes (longueur, largeur, murs, faîtage, pente) et la surface de toiture. Tournez-la d\'un doigt, zoomez à deux doigts, touchez deux fois pour revenir à la vue de départ ; dès qu\'elle ne bouge plus, l\'image s\'affine ; « Image » la télécharge, « Mettre en couleurs » l\'ouvre dans la simulation couleur. Le toit montre la couverture cochée dans les matériaux (tuiles, tuiles plates ou canal, ardoises, bac acier, zinc, bardeaux) ; les fenêtres de toit, sorties de toit et cheminées des « Ouvertures » sont posées sur le toit. Les portes et fenêtres sont placées à des endroits types ; « Dimensions de la maison » pour corriger, et ajouter, régler ou retirer des lucarnes (les lignes du métré ne changent pas). Un ancien métré : donnez une fois les dimensions de la maison, ses lucarnes sont retrouvées. Sur un toit à croupes, les lucarnes sont placées entre les arêtiers : trop nombreuses pour la place, elles sont dessinées un peu plus étroites, ou moins nombreuses (un message le dit, le métré ne change pas). Les tours rondes ne sont pas dessinées en 3D.',
                    'La pente : « Mesurer avec le téléphone » sous la case, puis posez le téléphone à plat sur la couverture, un chevron ou un liteau ; « Utiliser cette pente » la reporte.',
                    '« Vue aérienne » : la photo aérienne de l\'IGN s\'ouvre sur l\'adresse du chantier. « Surface » : touchez les coins du toit, indiquez la pente, la surface est créée ; « Longueur » : gouttière, faîtage, rive… Plusieurs tracés à la suite, puis « Terminer » : l\'image des tracés est gardée avec le métré et imprimée avec le devis. À vérifier sur place.',
                    'Ou saisissez chaque surface : le schéma montre quelle cote mesurer (A, B, H). Un petit calcul est accepté (4,20+3,15 ou 12×2). « Copier » reprend une ligne semblable.',
                    'Matériaux : un ensemble d\'un geste (« Tuiles mécaniques », « Ardoises », « Bac acier », « Gouttières et descentes »…), puis décochez ce qui ne sert pas. Tuiles comptées rang par rang ; liteaux (un par rang), tuiles de rive et crochets d\'ardoise d\'après la tuile cochée ; bac acier en plaques sur mesure (sur un toit à 3 ou 4 pans, elles raccourcissent le long des arêtiers). Ajoutez l\'échafaudage, la dépose, et vos prestations avec leur temps.',
                    'Un matériau coché sans mesure (ex. tuyau de descente sans longueur « Descente ») est signalé sous le résultat, et les oublis aussi : faîtage, noue, rive ou solin mesurés sans rien de prévu, fenêtre de toit sans raccord, gouttière sans descente. « Résultat » en bas de l\'écran y mène directement.',
                    'Petites pièces comptées toutes seules d\'après la forme du toit : abouts de faîtage, rencontres et abouts d\'arêtier, bande d\'égout, peigne, crapaudines ; tuiles de rive séparées en gauches et droites. « Pièces comptées » pour corriger.',
                    'Ouvertures : choisissez la façade dans « Ajouter d\'un geste », puis touchez « Fenêtre », « Porte », « Porte-fenêtre », « Porte de garage » ou « Fenêtre de toit » (tailles courantes, une de plus à chaque touche, déduites de la surface ; corrigez les dimensions dans la ligne si besoin).',
                    'Ouvertures : choisissez « Fenêtre de toit », « Cheminée » ou « Sortie de toit » pour compter leurs raccords (raccord d\'étanchéité, abergement et solin autour de la cheminée, tuile à douille).',
                    'Fixation des tuiles : sous « Crochets ou clous de fixation », choisissez la règle (rives, égout et faîtage seulement, 1 tuile sur 3, 1 sur 2 ou toutes) selon la pente, la zone de vent et la notice du fabricant.',
                    'Chantier difficile : cochez « Pente forte », « R+2 et plus » ou « Accès difficile ». Le temps est majoré (pourcentages dans Réglages → Matériaux), et « Créer un devis » propose la ligne de plus-value.',
                    '« Créer un devis » : prestations et fournitures (options comprises), durée des travaux, déchets et surfaces en annexe du PDF. « Liste de commande » : à copier ou à envoyer au fournisseur.',
                    'Après le chantier : « Prévu et réel » sur la page du métré, puis « Ajuster » pour que les prochains métrés tombent juste.',
                    'Repère « À corriger » dans la liste : un appentis, un toit en L ou une mansarde fait avec « Modèle de toiture » avant le 30 décembre 2026, quand ces modèles comptaient faux. Ouvrez-le : les surfaces avant et après, les devis pas encore signés à vérifier, puis « Corriger ce métré ». Rien ne change sans vous, et vous pouvez revenir aux anciennes surfaces.',
                    'Deux solutions (tuiles ou bac acier…) : « Dupliquer » le métré, modifiez la copie, puis « Comparer » : prix, matériaux et temps côte à côte, puis un devis avec l\'une ou l\'autre, ou « Faire les propositions au client » : deux devis complets envoyés ensemble, le client choisit.',
                ],
                'tips' => [
                    '« Dicter » : touchez une case, puis dites la mesure (« quatre mètres vingt », « trois fois quatre »).',
                    'Photos cotées : sur la page du métré, prenez le toit en photo puis « Annoter » → « Cote » pour écrire les mesures dessus.',
                    'Dans un devis, le bouton « m² » d\'une ligne reprend la surface ou la longueur d\'un métré enregistré.',
                    'Réglages → Matériaux : quantités au m², pureau et largeur utile des tuiles, rendements, conditionnements, prix d\'achat, poids de dépose et fournisseurs. Indiquez aussi la pente minimale de vos tuiles et ardoises (notice du fabricant) : un pan en dessous est signalé.',
                    'Quantité qui ne vous convient pas : sous le matériau coché, case « Quantité ». Vide, c\'est le calcul (affiché en gris dans la case) ; remplie, c\'est votre quantité. Le résultat montre les deux, le devis et la liste de commande suivent la vôtre.',
                    'Matériau qui n\'est pas dans la liste : « Ajouter un matériau » (nom, quantité, unité, prix d\'achat et de vente). Il va dans le devis et la liste de commande. « Garder dans mes matériaux » (gérant) : il sera proposé dans les prochains métrés.',
                    'Réglages → Matériaux → « Mes matériaux » : vos propres matériaux, proposés dans le métré avec les autres : votre tuile ou ardoise (rang par rang, les liteaux, rives et fixations suivent), un produit au rendement, une pièce par m², par ml ou par pièce, ou une quantité fixe par chantier ; avec conditionnement, prix d\'achat et de vente.',
                    'Tuiles et ardoises à la palette (Réglages → Matériaux) : tuiles par palette, prix de la palette et prix à l\'unité (palette entamée). Le métré compte « 6 × palette de 240 + 131 u au détail », ou une palette de plus quand elle revient moins cher que le détail.',
                    'Diamètre des descentes : conseillé sous les longueurs (1 cm² de section par m² de toit vu du dessus).',
                    'Dépose de plaques fibrociment : avant juillet 1997, elles peuvent contenir de l\'amiante. L\'application le rappelle : repérage amiante avant travaux, retrait par une entreprise certifiée, déchets en filière spéciale.',
                    'Télémètre laser Bluetooth (Leica DISTO, Bosch GLM ou PLR) sur un téléphone Android avec Chrome : « Télémètre » en bas de l\'écran, choisissez l\'appareil, touchez une case puis mesurez ; la case suivante est choisie ensuite. L\'iPhone ne permet pas le Bluetooth dans le navigateur.',
                ],
            ],
            [
                'id' => 'entretiens', 'title' => 'Entretiens à proposer', 'icon' => 'tool', 'route' => 'maintenance.index', 'link' => 'Ouvrir les entretiens',
                'intro' => 'Les clients à recontacter pour un nouvel entretien (démoussage, nettoyage de gouttières…), calculés d\'après les prestations déjà facturées.',
                'steps' => [
                    'Onglet « À relancer » : les clients dont l\'entretien arrive.',
                    'Le message est prêt : Appeler, SMS, WhatsApp, Email ou Copier.',
                    '« Faire un devis » pour proposer l\'entretien.',
                ],
                'tips' => ['Dans la bibliothèque, choisissez pour chaque prestation la « Relance d\'entretien » (ex. démoussage : après 3 ans).'],
            ],
            [
                'id' => 'avis', 'title' => 'Avis Google', 'icon' => 'star', 'route' => 'reviews.index', 'link' => 'Ouvrir les avis',
                'intro' => 'Après chaque chantier payé, un email demande un avis Google au client.',
                'steps' => [
                    '« À demander » : les clients sans email, à qui demander par SMS ou WhatsApp.',
                    '« Demandes envoyées » : le suivi de ce qui a été demandé.',
                ],
                'tips' => ['Réglages → Emails : le lien vers votre fiche Google et le texte de la demande.'],
            ],
            [
                'id' => 'prestations', 'title' => 'Bibliothèque de prestations', 'icon' => 'book', 'route' => 'catalog.index', 'link' => 'Ouvrir la bibliothèque',
                'intro' => 'Vos prestations toutes prêtes (libellé, description, unité, prix, TVA), reprises dans les devis en un clic.',
                'steps' => [
                    '« Nouvelle prestation » : nom clair (ex. « Démoussage de toiture »), description pour le client, unité (m², ml, u, h, forfait), prix HT et TVA. Ou, depuis un devis ou une facture : « Garder dans ma bibliothèque » sur une ligne libre.',
                    'Rangez-les par catégorie pour les retrouver vite.',
                    '« Ajouter depuis mes devis » : les prestations de vos devis (ceux de l\'application et les anciens devis Wix archivés, lus dans leur PDF) qui ne sont pas encore dans la bibliothèque, de la plus fréquente à la moins fréquente, avec le prix que vous mettez le plus souvent (et l\'écart de prix), l\'unité, la description la plus récente et une catégorie proposée. Une prestation écrite de plusieurs façons (« Pose de gouttières », « Pose des gouttieres ») n\'apparaît qu\'une fois, et celles déjà dans la bibliothèque sous un nom proche ne sont pas proposées. Les PDF Wix se lisent un peu à la fois : « Lire la suite des devis Wix » continue.',
                    'Cochez celles à garder : leur nom, leur description, leur catégorie et leur TVA s\'ouvrent pour être changés avant l\'enregistrement (le prix et l\'unité se changent ensuite dans la bibliothèque). Puis « Ajouter les prestations cochées ».',
                    '« Retirer de la liste » : la prestation n\'est plus jamais proposée. « Voir les prestations retirées », en bas de la page, permet de la remettre dans la liste.',
                    '« Doublons » (s\'il y en a) : les prestations enregistrées deux fois ou plus sous le même nom ou presque. Cochez celle à garder dans chaque groupe (la plus utilisée est cochée d\'avance), ou « Ce ne sont pas des doublons », puis confirmez : les autres sont supprimées et ce qui les utilisait passe à celle gardée.',
                ],
                'tips' => ['Modifier une prestation ne change pas les devis déjà faits.', '« Ajouter depuis mes devis » ne modifie ni vos devis ni les prestations déjà enregistrées.', 'Supprimer un doublon ne change pas le texte de vos devis et factures.'],
            ],
            [
                'id' => 'emails', 'title' => 'Emails', 'icon' => 'mail', 'route' => 'emails.index', 'link' => 'Voir les emails envoyés',
                'intro' => 'Tous les emails envoyés depuis l\'application, avec leurs pièces jointes.',
                'steps' => [
                    'Pour écrire, ouvrez un devis, une facture ou une fiche client puis « Envoyer par email » : le message est prérempli.',
                    '« Ouvrir dans ma messagerie » si vous préférez envoyer depuis votre propre boîte mail.',
                ],
                'tips' => ['Réglages → Emails : l\'adresse d\'envoi et les textes des emails.'],
            ],
            [
                'id' => 'statistiques', 'image' => 'statistiques.jpg', 'caption' => 'D\'où viennent vos clients.', 'title' => 'Statistiques', 'icon' => 'chart', 'route' => 'statistics', 'link' => 'Ouvrir les statistiques',
                'intro' => 'Chiffre d\'affaires, devis acceptés, et d\'où viennent vos clients (et ce qu\'ils vous rapportent).',
                'steps' => [
                    'Choisissez la période en haut de la page.',
                    '« Comment vos clients vous ont trouvés » : le graphe de la provenance de vos clients.',
                    '« Site internet » : visites de votre site, pages les plus vues, provenance des visiteurs et clics sur Appeler, Email, WhatsApp ou Demander un devis.',
                ],
                'tips' => ['Le compteur du site n\'utilise pas de cookie et n\'enregistre pas d\'adresse IP.'],
            ],
            [
                'id' => 'hors-ligne', 'title' => 'Sans réseau (hors connexion)', 'icon' => 'globe', 'route' => null, 'link' => null,
                'intro' => 'Sur un toit sans réseau, les pages déjà ouvertes restent consultables et les formulaires remplis sont gardés sur le téléphone.',
                'steps' => [
                    'Une barre en haut indique quand vous êtes hors connexion.',
                    'Les fiches, devis et factures ouverts récemment s\'affichent quand même.',
                    'Ce que vous enregistrez sans réseau est mis « en attente » ; « Voir » montre la liste.',
                    'Dès que le réseau revient, les envois en attente partent tout seuls.',
                ],
                'tips' => ['Un envoi refusé (champ manquant…) est signalé « à corriger » dans cette liste.'],
            ],
            [
                'id' => 'corbeille', 'title' => 'Corbeille et archives Wix', 'icon' => 'trash', 'route' => 'trash.index', 'link' => 'Ouvrir la corbeille',
                'intro' => 'Ce qui est supprimé (clients, chantiers, devis, brouillons de factures) va d\'abord à la corbeille.',
                'steps' => [
                    'Corbeille : « Restaurer » remet l\'élément à sa place. Il est supprimé définitivement après le délai indiqué.',
                    'Archives Wix : vos anciens devis et factures Wix, gardés avec leur numéro d\'origine. Ils ne comptent ni dans la numérotation ni dans le chiffre d\'affaires.',
                ],
                'tips' => ['Une facture envoyée ne se supprime jamais : elle s\'annule par un avoir.'],
            ],
            [
                'id' => 'reglages', 'title' => 'Réglages', 'icon' => 'settings', 'route' => 'settings.company', 'link' => 'Ouvrir les réglages',
                'intro' => 'Tout ce qui apparaît sur vos documents et le fonctionnement de l\'application.',
                'steps' => [
                    'Entreprise : nom, adresse, SIRET, téléphone, coordonnées bancaires.',
                    'Apparence : logo et couleurs. Mon affichage : barre du bas et blocs de l\'accueil.',
                    'TVA & unités, Numérotation, Documents PDF (validité des devis, mentions, conditions générales).',
                    'Assurance : chaque année, changez les dates, choisissez la nouvelle attestation (le PDF de l\'assureur ou une photo), puis « Enregistrer ». Elle s\'ajoute à la fin des prochains devis et factures.',
                    'Emails et Textes types : la messagerie d\'envoi et les messages envoyés aux clients (devis, factures, relances, avis).',
                    'Paiement en ligne (myPOS) et Formulaire du site (demandes reçues par Gmail).',
                    'Comptes : ajoutez un commercial ; il ne voit ni les factures, ni les paiements, ni les réglages.',
                    'Sauvegardes : une sauvegarde est faite chaque nuit ; téléchargez-en régulièrement une copie chez vous.',
                    'Journal : qui a fait quoi et quand.',
                ],
                'tips' => [],
            ],
            [
                'id' => 'claude', 'title' => 'Faire des devis avec Claude', 'icon' => 'sparkle', 'route' => 'settings.api', 'link' => 'Ouvrir Accès Claude',
                'intro' => 'Avec une clé d\'accès, Claude peut préparer des devis brouillons dans l\'application quand vous lui écrivez « devis pour Mme Martin : démoussage 120 m² à 12 €… ».',
                'steps' => [
                    'Réglages → Accès Claude → créez une clé. Elle ne s\'affiche qu\'une fois : enregistrez-la directement dans les réglages de Claude, jamais dans une conversation.',
                    'Demandez ensuite à Claude un devis en une phrase : il vous montre l\'aperçu puis crée le brouillon.',
                    'Ouvrez le brouillon dans l\'application, vérifiez-le et envoyez-le vous-même.',
                    'Widget iPhone « Mon activité » : « Créer la clé du widget iPhone », puis collez-la dans le formulaire sécurisé que Claude vous ouvre. Chaque matin, le widget montre ce qui reste à encaisser, les factures en retard, les devis en attente et l\'agenda du jour. Sa clé ne permet que cette lecture.',
                ],
                'tips' => ['Claude ne peut que préparer des brouillons : il n\'envoie rien au client. Une clé se révoque en un clic.'],
            ],
            [
                'id' => 'compte', 'title' => 'Mon compte et sécurité', 'icon' => 'user', 'route' => 'settings.account', 'link' => 'Ouvrir mon compte',
                'intro' => 'Votre mot de passe et vos notifications.',
                'steps' => [
                    'Mon compte : changez votre mot de passe et activez les notifications sur ce téléphone (nouvelle demande, devis accepté…).',
                    'Alerte d\'erreur : si l\'application rencontre une erreur, le téléphone du gérant le signale, avec la page en cause et l\'heure (la même erreur au plus une fois par heure, sans détail de vos clients). Si elle revient, signalez-la à votre développeur.',
                    '« Mot de passe oublié » sur la page de connexion pour en recevoir un nouveau par email.',
                    'Déconnectez-vous si vous prêtez votre téléphone.',
                ],
                'tips' => [],
            ],
        ];
    }
}

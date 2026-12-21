<?php

namespace App\Support;

/**
 * Nuancier de la simulation de couleur : les teintes Unikalo, rangées comme ses cartes. Unikalo ne publie
 * pas les valeurs de ses teintes : la carte « RAL & complémentaires » est remplie avec les valeurs d'écran
 * des teintes RAL (Unikalo les fabrique, sauf les fluo et les nacrées) ; les autres cartes reçoivent les
 * teintes que l'équipe y range depuis « Mes couleurs ». Les couleurs à l'écran sont approchées (d'où la
 * mention « Simulation non contractuelle »).
 */
final class ColorPalette
{
    /** Zones que l'on peut recolorer, dans l'ordre affiché (aussi les parties de la maison en 3D). */
    public const ZONES = [
        'toiture' => 'Toiture',
        'facade' => 'Façade',
        'soubassement' => 'Soubassement',
        'menuiseries' => 'Menuiseries / volets',
        'zinguerie' => 'Zinguerie',
        'autre' => 'Autre',
    ];

    /** Cartes du nuancier Unikalo, dans l'ordre affiché. */
    public const CARDS = [
        'toiture' => 'Toiture',
        'facade' => 'Façade [K\']220',
        'unikcolors' => 'Unik\'Colors',
        'ral' => 'RAL',
        'uniwood' => 'Uniwood (bois)',
    ];

    /** Carte proposée en premier pour chaque zone (si elle a des teintes ; sinon le RAL). */
    public const ZONE_GROUP = [
        'toiture' => 'toiture',
        'facade' => 'facade',
        'soubassement' => 'facade',
        'menuiseries' => 'ral',
        'zinguerie' => 'ral',
        'autre' => 'ral',
    ];

    /** Plus de teintes que cela dans « Mes couleurs » : les plus anciennes partent. */
    public const TEAM_MAX = 400;

    /** Familles de la carte RAL, d'après le premier chiffre de la référence. */
    private const FAMILIES = [
        '1' => 'Jaunes et beiges', '2' => 'Orangés', '3' => 'Rouges', '4' => 'Violets', '5' => 'Bleus',
        '6' => 'Verts', '7' => 'Gris', '8' => 'Bruns', '9' => 'Blancs et noirs',
    ];

    /** Teintes RAL fabriquées par Unikalo : référence, nom officiel, valeur d'écran approchée. */
    private const RAL = [
        ['RAL 1000', 'Beige vert', '#CDBA88'],
        ['RAL 1001', 'Beige', '#D0B084'],
        ['RAL 1002', 'Jaune sable', '#D2AA6D'],
        ['RAL 1003', 'Jaune de sécurité', '#F9A800'],
        ['RAL 1004', 'Jaune or', '#E49E00'],
        ['RAL 1005', 'Jaune miel', '#CB8E00'],
        ['RAL 1006', 'Jaune maïs', '#E29000'],
        ['RAL 1007', 'Jaune narcisse', '#E88C00'],
        ['RAL 1011', 'Beige brun', '#AF804F'],
        ['RAL 1012', 'Jaune citron', '#DDAF27'],
        ['RAL 1013', 'Blanc perlé', '#E3D9C6'],
        ['RAL 1014', 'Ivoire', '#DDC49A'],
        ['RAL 1015', 'Ivoire clair', '#E6D2B5'],
        ['RAL 1016', 'Jaune soufre', '#F1DD38'],
        ['RAL 1017', 'Jaune safran', '#F6A950'],
        ['RAL 1018', 'Jaune zinc', '#FACA30'],
        ['RAL 1019', 'Beige gris', '#A48F7A'],
        ['RAL 1020', 'Jaune olive', '#A08F65'],
        ['RAL 1021', 'Jaune colza', '#F6B600'],
        ['RAL 1023', 'Jaune signalisation', '#F7B500'],
        ['RAL 1024', 'Jaune ocre', '#BA8F4C'],
        ['RAL 1027', 'Jaune curry', '#A77F0E'],
        ['RAL 1028', 'Jaune melon', '#FF9B00'],
        ['RAL 1032', 'Jaune genêt', '#E2A300'],
        ['RAL 1033', 'Jaune dahlia', '#F99A1C'],
        ['RAL 1034', 'Jaune pastel', '#EB9C52'],
        ['RAL 1037', 'Jaune soleil', '#F09200'],
        ['RAL 2000', 'Orangé jaune', '#DD7907'],
        ['RAL 2001', 'Orangé rouge', '#BE4E20'],
        ['RAL 2002', 'Orangé sang', '#C63927'],
        ['RAL 2003', 'Orangé pastel', '#FA842B'],
        ['RAL 2004', 'Orangé pur', '#E75B12'],
        ['RAL 2008', 'Orangé rouge clair', '#F3752C'],
        ['RAL 2009', 'Orangé signalisation', '#E15501'],
        ['RAL 2010', 'Orangé de sécurité', '#D4652F'],
        ['RAL 2011', 'Orangé foncé', '#EC7C25'],
        ['RAL 2012', 'Orangé saumon', '#DB6A50'],
        ['RAL 2017', 'Orange RAL', '#FA4402'],
        ['RAL 3000', 'Rouge feu', '#AB2524'],
        ['RAL 3001', 'Rouge de sécurité', '#A02128'],
        ['RAL 3002', 'Rouge carmin', '#A1232B'],
        ['RAL 3003', 'Rouge rubis', '#8D1D2C'],
        ['RAL 3004', 'Rouge pourpre', '#701F29'],
        ['RAL 3005', 'Rouge vin', '#5E2028'],
        ['RAL 3007', 'Rouge noir', '#402225'],
        ['RAL 3009', 'Rouge oxyde', '#703731'],
        ['RAL 3011', 'Rouge brun', '#7E292C'],
        ['RAL 3012', 'Rouge beige', '#CB8D73'],
        ['RAL 3013', 'Rouge tomate', '#9C322E'],
        ['RAL 3014', 'Vieux rose', '#D47479'],
        ['RAL 3015', 'Rose clair', '#E1A6AD'],
        ['RAL 3016', 'Rouge corail', '#AC4034'],
        ['RAL 3017', 'Rosé', '#D3545F'],
        ['RAL 3018', 'Rouge fraise', '#D14152'],
        ['RAL 3020', 'Rouge signalisation', '#C1121C'],
        ['RAL 3022', 'Rouge saumon', '#D56D56'],
        ['RAL 3027', 'Rouge framboise', '#B42041'],
        ['RAL 3028', 'Rouge pur', '#E72512'],
        ['RAL 3031', 'Rouge oriental', '#AC323B'],
        ['RAL 4001', 'Lilas rouge', '#8A5A83'],
        ['RAL 4002', 'Violet rouge', '#933D50'],
        ['RAL 4003', 'Violet bruyère', '#D15B8F'],
        ['RAL 4004', 'Violet bordeaux', '#691639'],
        ['RAL 4005', 'Lilas bleu', '#83639D'],
        ['RAL 4006', 'Pourpre signalisation', '#992572'],
        ['RAL 4007', 'Violet pourpre', '#4A203B'],
        ['RAL 4008', 'Violet de sécurité', '#904684'],
        ['RAL 4009', 'Violet pastel', '#A38995'],
        ['RAL 4010', 'Telemagenta', '#C63678'],
        ['RAL 5000', 'Bleu violet', '#384C70'],
        ['RAL 5001', 'Bleu vert', '#1F4764'],
        ['RAL 5002', 'Bleu outremer', '#2B2C7C'],
        ['RAL 5003', 'Bleu saphir', '#2A3756'],
        ['RAL 5004', 'Bleu noir', '#1D1F2A'],
        ['RAL 5005', 'Bleu de sécurité', '#154889'],
        ['RAL 5007', 'Bleu brillant', '#41678D'],
        ['RAL 5008', 'Bleu gris', '#313C48'],
        ['RAL 5009', 'Bleu azur', '#2E5978'],
        ['RAL 5010', 'Bleu gentiane', '#13447C'],
        ['RAL 5011', 'Bleu acier', '#232C3F'],
        ['RAL 5012', 'Bleu clair', '#3481B8'],
        ['RAL 5013', 'Bleu cobalt', '#232D53'],
        ['RAL 5014', 'Bleu pigeon', '#6C7C98'],
        ['RAL 5015', 'Bleu ciel', '#2874B2'],
        ['RAL 5017', 'Bleu signalisation', '#0E518D'],
        ['RAL 5018', 'Bleu turquoise', '#21888F'],
        ['RAL 5019', 'Bleu capri', '#1A5784'],
        ['RAL 5020', 'Bleu océan', '#0B4151'],
        ['RAL 5021', 'Bleu d\'eau', '#07737A'],
        ['RAL 5022', 'Bleu nocturne', '#2F2A5A'],
        ['RAL 5023', 'Bleu distant', '#4D668E'],
        ['RAL 5024', 'Bleu pastel', '#6A93B0'],
        ['RAL 6000', 'Vert patine', '#327662'],
        ['RAL 6001', 'Vert émeraude', '#28713E'],
        ['RAL 6002', 'Vert feuillage', '#276235'],
        ['RAL 6003', 'Vert olive', '#4B573E'],
        ['RAL 6004', 'Vert bleu', '#0E4243'],
        ['RAL 6005', 'Vert mousse', '#0F4336'],
        ['RAL 6006', 'Olive gris', '#40433B'],
        ['RAL 6007', 'Vert bouteille', '#283424'],
        ['RAL 6008', 'Vert brun', '#35382E'],
        ['RAL 6009', 'Vert sapin', '#26392F'],
        ['RAL 6010', 'Vert herbe', '#3E753B'],
        ['RAL 6011', 'Vert réséda', '#68825B'],
        ['RAL 6012', 'Vert noir', '#31403D'],
        ['RAL 6013', 'Vert jonc', '#797C5A'],
        ['RAL 6014', 'Olive jaune', '#444337'],
        ['RAL 6015', 'Olive noir', '#3D403A'],
        ['RAL 6016', 'Vert turquoise', '#026A52'],
        ['RAL 6017', 'Vert mai', '#468641'],
        ['RAL 6018', 'Vert jaune', '#48A43F'],
        ['RAL 6019', 'Vert blanc', '#B7D9B1'],
        ['RAL 6020', 'Vert oxyde chromique', '#354733'],
        ['RAL 6021', 'Vert pâle', '#86A47C'],
        ['RAL 6022', 'Olive brun', '#3E3C32'],
        ['RAL 6024', 'Vert signalisation', '#008754'],
        ['RAL 6025', 'Vert fougère', '#53753C'],
        ['RAL 6026', 'Vert opale', '#005D52'],
        ['RAL 6027', 'Vert clair', '#81C0BB'],
        ['RAL 6028', 'Vert pin', '#2D5546'],
        ['RAL 6029', 'Vert menthe', '#007243'],
        ['RAL 6032', 'Vert de sécurité', '#0F8558'],
        ['RAL 6033', 'Turquoise menthe', '#478A84'],
        ['RAL 6034', 'Turquoise pastel', '#7FB0B2'],
        ['RAL 6037', 'Vert pur', '#25E712'],
        ['RAL 6039', 'Vert fibre', '#B3C43E'],
        ['RAL 7000', 'Gris petit-gris', '#7E8B92'],
        ['RAL 7001', 'Gris argent', '#8F999F'],
        ['RAL 7002', 'Gris olive', '#817F68'],
        ['RAL 7003', 'Gris mousse', '#7A7B6D'],
        ['RAL 7004', 'Gris de sécurité', '#9EA0A1'],
        ['RAL 7005', 'Gris souris', '#6B716F'],
        ['RAL 7006', 'Gris beige', '#756F61'],
        ['RAL 7008', 'Gris kaki', '#746643'],
        ['RAL 7009', 'Gris vert', '#5B6259'],
        ['RAL 7010', 'Gris tente', '#575D57'],
        ['RAL 7011', 'Gris fer', '#555D61'],
        ['RAL 7012', 'Gris basalte', '#596163'],
        ['RAL 7013', 'Gris brun', '#555548'],
        ['RAL 7015', 'Gris ardoise', '#51565C'],
        ['RAL 7016', 'Gris anthracite', '#373F43'],
        ['RAL 7021', 'Gris noir', '#2E3234'],
        ['RAL 7022', 'Gris terre d\'ombre', '#4B4D46'],
        ['RAL 7023', 'Gris béton', '#818479'],
        ['RAL 7024', 'Gris graphite', '#474A50'],
        ['RAL 7026', 'Gris granit', '#374447'],
        ['RAL 7030', 'Gris pierre', '#939388'],
        ['RAL 7031', 'Gris bleu', '#5D6970'],
        ['RAL 7032', 'Gris silex', '#B9B9A8'],
        ['RAL 7033', 'Gris ciment', '#818979'],
        ['RAL 7034', 'Gris jaune', '#939176'],
        ['RAL 7035', 'Gris clair', '#CBD0CC'],
        ['RAL 7036', 'Gris platine', '#9A9697'],
        ['RAL 7037', 'Gris poussière', '#7C7F7E'],
        ['RAL 7038', 'Gris agate', '#B4B8B0'],
        ['RAL 7039', 'Gris quartz', '#6B695F'],
        ['RAL 7040', 'Gris fenêtre', '#9DA3A6'],
        ['RAL 7042', 'Gris signalisation A', '#8F9695'],
        ['RAL 7043', 'Gris signalisation B', '#4E5451'],
        ['RAL 7044', 'Gris soie', '#BDBDB2'],
        ['RAL 7045', 'Telegris 1', '#91969A'],
        ['RAL 7046', 'Telegris 2', '#82898E'],
        ['RAL 7047', 'Telegris 4', '#CFD0CF'],
        ['RAL 8000', 'Brun vert', '#887142'],
        ['RAL 8001', 'Brun terre de Sienne', '#9C6B30'],
        ['RAL 8002', 'Brun de sécurité', '#7B5141'],
        ['RAL 8003', 'Brun argile', '#80542F'],
        ['RAL 8004', 'Brun cuivré', '#8F4E35'],
        ['RAL 8007', 'Brun fauve', '#6F4A2F'],
        ['RAL 8008', 'Brun olive', '#6F4F28'],
        ['RAL 8011', 'Brun noisette', '#5A3A29'],
        ['RAL 8012', 'Brun rouge', '#673831'],
        ['RAL 8014', 'Brun sépia', '#49392D'],
        ['RAL 8015', 'Marron', '#633A34'],
        ['RAL 8016', 'Brun acajou', '#4C2F26'],
        ['RAL 8017', 'Brun chocolat', '#44322D'],
        ['RAL 8019', 'Brun gris', '#3F3A3A'],
        ['RAL 8022', 'Brun noir', '#211F20'],
        ['RAL 8023', 'Brun orangé', '#A65E2F'],
        ['RAL 8024', 'Brun beige', '#79553C'],
        ['RAL 8025', 'Brun pâle', '#755C49'],
        ['RAL 8028', 'Brun terre', '#4E3B2B'],
        ['RAL 9001', 'Blanc crème', '#EFEBDC'],
        ['RAL 9002', 'Blanc gris', '#DDDED4'],
        ['RAL 9003', 'Blanc de sécurité', '#F4F8F4'],
        ['RAL 9004', 'Noir de sécurité', '#2E3032'],
        ['RAL 9005', 'Noir foncé', '#0A0A0D'],
        ['RAL 9006', 'Aluminium blanc', '#A5A8A6'],
        ['RAL 9007', 'Aluminium gris', '#8F8F8C'],
        ['RAL 9010', 'Blanc pur', '#F7F9EF'],
        ['RAL 9011', 'Noir graphite', '#292C2F'],
        ['RAL 9012', 'Blanc salle blanche', '#FFFDE6'],
        ['RAL 9016', 'Blanc signalisation', '#F7FBF5'],
        ['RAL 9017', 'Noir signalisation', '#2A2D2F'],
        ['RAL 9018', 'Blanc papyrus', '#CFD3CD'],
    ];

    /**
     * Cartes qui ont des teintes : RAL, puis celles que l'équipe a rangées dans une carte (« Mes couleurs »).
     *
     * @param  list<array<string, mixed>>  $team
     * @return array<string, array{label: string, colors: list<array{name: string, ref: ?string, hex: string, family: ?string}>}>
     */
    public static function groups(array $team = []): array
    {
        $groups = [];
        foreach (self::CARDS as $key => $label) {
            $colors = [];
            if ($key === 'ral') {
                foreach (self::RAL as [$ref, $name, $hex]) {
                    $colors[] = ['name' => $name, 'ref' => $ref, 'hex' => $hex, 'family' => self::FAMILIES[substr($ref, 4, 1)] ?? null];
                }
            }
            foreach ($team as $color) {
                if (is_array($color) && ($color['card'] ?? null) === $key && isset($color['name'], $color['hex'])) {
                    $colors[] = ['name' => (string) $color['name'], 'ref' => isset($color['ref']) ? (string) $color['ref'] : null, 'hex' => (string) $color['hex'], 'family' => $key === 'ral' ? 'Ajoutées par l\'équipe' : null];
                }
            }
            if ($colors !== []) {
                $groups[$key] = ['label' => $label, 'colors' => $colors];
            }
        }

        return $groups;
    }

    /**
     * Carte de départ de chaque zone parmi les cartes qui ont des teintes.
     *
     * @param  array<string, mixed>  $groups
     * @return array<string, string>
     */
    public static function zoneGroups(array $groups): array
    {
        $first = array_key_first($groups) ?? 'ral';

        return array_map(fn (string $card) => isset($groups[$card]) ? $card : (isset($groups['ral']) ? 'ral' : $first), self::ZONE_GROUP);
    }
}

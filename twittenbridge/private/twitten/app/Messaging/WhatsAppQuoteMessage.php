<?php
declare(strict_types=1);
namespace Twitten\Messaging;

/**
 * Construit le message WhatsApp d'envoi d'un devis (court, lisible sur mobile)
 * et le lien wa.me correspondant.
 *
 * Les emojis sont écrits avec des échappements \u{...} : le fichier reste en ASCII
 * pour ces caractères, donc aucun risque de « � » à cause de l'encodage du fichier.
 * Si le texte passe par MySQL, la colonne doit être en utf8mb4 (pas utf8).
 */
final class WhatsAppQuoteMessage
{
    /**
     * @param array{
     *   ref: string,             // ex. DV-2026-0065
     *   client_civility?: string,// ex. Monsieur / Madame
     *   client_lastname?: string,// ex. Demir
     *   subject?: string,        // ex. fourniture carrelage + parquet
     *   project?: string,        // ex. MIÈGE 24 — Villa Nord A + Villa Sud B
     *   total_ttc: float,
     *   currency?: string,       // CHF par défaut
     *   valid_until: string,     // date Y-m-d
     *   signature_url: string,
     *   sender_name: string,     // ex. Mirnes
     *   sender_phone?: string,
     *   company?: string         // MV-3 PRO par défaut
     * } $d
     */
    public static function build(array $d): string
    {
        $greeting = 'Bonjour';
        if (!empty($d['client_lastname'])) {
            $greeting .= ' ' . trim(($d['client_civility'] ?? '') . ' ' . $d['client_lastname']);
        }

        $lines = [];
        $lines[] = $greeting . ',';
        $lines[] = '';
        $intro = 'Voici notre devis *' . $d['ref'] . '*';
        if (!empty($d['subject'])) $intro .= ' pour la ' . $d['subject'];
        $lines[] = $intro . '.';
        $lines[] = '';
        if (!empty($d['project'])) $lines[] = "\u{1F3D7} " . $d['project'];
        $lines[] = "\u{1F4B0} *" . self::chf($d['total_ttc']) . ' ' . ($d['currency'] ?? 'CHF') . ' TTC*';
        $lines[] = "\u{1F4C5} Valable jusqu'au " . self::dateFr($d['valid_until']);
        $lines[] = '';
        $lines[] = "\u{1F449} Consulter et signer en ligne (2 min, sans compte) :";
        $lines[] = $d['signature_url'];
        $lines[] = '';
        $contact = 'Lien personnel. Une question ? Je reste à votre disposition';
        $contact .= !empty($d['sender_phone']) ? ' au ' . $d['sender_phone'] . '.' : '.';
        $lines[] = $contact;
        $lines[] = '';
        $lines[] = 'Belles salutations,';
        $lines[] = $d['sender_name'] . ' – ' . ($d['company'] ?? 'MV-3 PRO');

        return implode("\n", $lines);
    }

    /** Relance si le devis n'est pas signé après quelques jours. */
    public static function reminder(array $d): string
    {
        $greeting = 'Bonjour' . (!empty($d['client_lastname'])
            ? ' ' . trim(($d['client_civility'] ?? '') . ' ' . $d['client_lastname']) : '');
        return $greeting . ",\n\n"
            . 'Avez-vous pu consulter notre devis *' . $d['ref'] . '* ? '
            . 'Je peux volontiers passer en revue les points avec vous.' . "\n\n"
            . "\u{1F449} " . $d['signature_url'] . "\n\n"
            . 'Belles salutations,' . "\n"
            . $d['sender_name'] . ' – ' . ($d['company'] ?? 'MV-3 PRO');
    }

    /** Confirmation après signature. */
    public static function signedConfirmation(array $d): string
    {
        return 'Merci, devis *' . $d['ref'] . "* signé bien reçu \u{2705}\n"
            . 'Nous revenons vers vous pour planifier la livraison.' . "\n\n"
            . $d['sender_name'] . ' – ' . ($d['company'] ?? 'MV-3 PRO');
    }

    /**
     * Lien wa.me prêt à ouvrir. rawurlencode() encode tout le texte UTF-8 d'un bloc,
     * y compris les emojis sur 4 octets : c'est ce qui évite les « � ».
     */
    public static function waLink(string $phone, string $message): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($digits, '00')) $digits = substr($digits, 2);
        elseif (str_starts_with($digits, '0')) $digits = '41' . substr($digits, 1); // numéro suisse local
        return 'https://wa.me/' . $digits . '?text=' . rawurlencode($message);
    }

    /** 14170.05 -> 14'170.05 (format suisse) */
    private static function chf(float $amount): string
    {
        return number_format($amount, 2, '.', "'");
    }

    /** 2027-01-06 -> 6 janvier 2027 */
    private static function dateFr(string $ymd): string
    {
        $mois = ['janvier','février','mars','avril','mai','juin','juillet',
                 'août','septembre','octobre','novembre','décembre'];
        $t = strtotime($ymd);
        if ($t === false) return $ymd;
        return (int)date('j', $t) . ' ' . $mois[(int)date('n', $t) - 1] . ' ' . date('Y', $t);
    }
}

<?php
require_once(__DIR__ . '/../fpdf/fpdf.php');

class PDFGenerator extends FPDF
{
    /**
     * Texte stocké (UTF-8, parfois échappé HTML : &#039;) → ISO-8859-1 pour FPDF.
     * Ne renvoie jamais une chaîne vide à cause d'un caractère non convertible.
     */
    public static function enc($txt): string
    {
        $txt = html_entity_decode((string) $txt, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $txt = strtr($txt, ['’' => "'", '‘' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-', '…' => '...', 'œ' => 'oe', 'Œ' => 'OE', "\u{00A0}" => ' ']);
        $out = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $txt);
        if ($out === false || ($out === '' && $txt !== '')) {
            $out = mb_convert_encoding($txt, 'ISO-8859-1', 'UTF-8');
        }
        return (string) $out;
    }

    function Header()
    {
        $logoPath = __DIR__ . '/../assets/logo_cfbr_100_ans.png';
        if (file_exists($logoPath)) {
            $this->Image($logoPath, 10, 8, 38);
        }

        $this->SetY(10);
        $this->SetFont('Arial', 'B', 16);
        $this->SetTextColor(10, 34, 64); // #0A2240
        $this->Cell(0, 8, self::enc('CONCOURS PHOTO CFBR 2026'), 0, 1, 'R');

        $this->SetFont('Arial', '', 10);
        $this->SetTextColor(100, 100, 100);
        $this->Cell(0, 5, self::enc('Accord de Participation & Cessions'), 0, 1, 'R');

        $this->SetDrawColor(255, 153, 0); // #FF9900
        $this->SetLineWidth(0.8);
        $this->Line(10, 29, 200, 29);
        $this->SetLineWidth(0.2);
        $this->SetDrawColor(0);
        $this->SetTextColor(0);

        $this->SetY(34);
    }

    function Footer()
    {
        $this->SetY(-15);
        $this->SetFont('Arial', 'I', 8);
        $this->Cell(0, 10, 'Page ' . $this->PageNo() . '/{nb}', 0, 0, 'C');
    }

    function SectionTitle($label)
    {
        $this->SetFont('Arial', 'B', 12);
        $this->SetFillColor(255, 153, 0);
        $this->SetTextColor(255);
        $this->Cell(0, 8, self::enc("  $label"), 0, 1, 'L', true);
        $this->SetTextColor(0);
        $this->Ln(4);
    }

    function SectionBody($txt)
    {
        $this->SetFont('Times', '', 10);
        $this->MultiCell(0, 5, self::enc($txt));
        $this->Ln();
    }

    function InfoPair($label, $value)
    {
        $this->SetFont('Arial', 'B', 10);
        $this->Cell(50, 6, self::enc($label), 0, 0);
        $this->SetFont('Arial', '', 10);
        $this->MultiCell(0, 6, self::enc($value), 0, 'L');
    }

    /** Nombre de lignes qu'occupera $txt (déjà encodé) dans une MultiCell de largeur $w. */
    function NbLines($w, $txt)
    {
        $cw = &$this->CurrentFont['cw'];
        if ($w == 0) {
            $w = $this->w - $this->rMargin - $this->x;
        }
        $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
        $s = str_replace("\r", '', $txt);
        $nb = strlen($s);
        if ($nb > 0 && $s[$nb - 1] == "\n") {
            $nb--;
        }
        $sep = -1;
        $i = 0;
        $j = 0;
        $l = 0;
        $nl = 1;
        while ($i < $nb) {
            $c = $s[$i];
            if ($c == "\n") {
                $i++;
                $sep = -1;
                $j = $i;
                $l = 0;
                $nl++;
                continue;
            }
            if ($c == ' ') {
                $sep = $i;
            }
            $l += $cw[$c] ?? 500;
            if ($l > $wmax) {
                if ($sep == -1) {
                    if ($i == $j) {
                        $i++;
                    }
                } else {
                    $i = $sep + 1;
                }
                $sep = -1;
                $j = $i;
                $l = 0;
                $nl++;
            } else {
                $i++;
            }
        }
        return $nl;
    }

    /** Ligne de tableau dont les cellules passent à la ligne au lieu d'être coupées. */
    function TableRow(array $widths, array $cells, array $aligns = [], bool $fill = false)
    {
        $lineH = 5;
        $nb = 1;
        foreach ($cells as $i => $c) {
            $nb = max($nb, $this->NbLines($widths[$i], $c));
        }
        $h = $lineH * $nb + 1;
        if ($this->GetY() + $h > $this->PageBreakTrigger) {
            $this->AddPage();
        }
        foreach ($cells as $i => $c) {
            $x = $this->GetX();
            $y = $this->GetY();
            $this->Rect($x, $y, $widths[$i], $h, $fill ? 'DF' : 'D');
            $this->MultiCell($widths[$i], $lineH, $c, 0, $aligns[$i] ?? 'L');
            $this->SetXY($x + $widths[$i], $y);
        }
        $this->Ln($h);
    }

    /**
     * Découpe le règlement : texte du règlement seul, et texte de l'annexe A
     * (sans les formulaires papier à remplir à la main). Retourne null si le
     * fichier n'a pas la structure attendue.
     */
    private static function splitReglement(string $text): ?array
    {
        $text = str_replace("\r\n", "\n", $text);
        $posSign = mb_strpos($text, "\nFait à");
        $posA = mb_strpos($text, "\nAnnexe A");
        $posB = mb_strpos($text, "\nAnnexe B");
        if ($posSign === false || $posA === false || $posB === false || !($posSign < $posA && $posA < $posB)) {
            return null;
        }
        $reglement = rtrim(mb_substr($text, 0, $posSign));
        $annexA = mb_substr($text, $posA + 1, $posB - $posA - 1);

        // Annexe A : en-tête (jusqu'à la liste des fichiers) + articles 2 à 4 (jusqu'au bloc de signature)
        $posFiles = mb_strpos($annexA, "Nom du fichier 1");
        $posArt2 = mb_strpos($annexA, "Article 2");
        $posSignA = mb_strpos($annexA, "\nFait à");
        if ($posFiles === false || $posArt2 === false || $posSignA === false) {
            return null;
        }
        $lines = explode("\n", mb_substr($annexA, 0, $posFiles));
        array_shift($lines); // titre « Annexe A : … » (repris dans le titre de section)
        return [
            'reglement' => $reglement,
            'annexA_head' => rtrim(implode("\n", $lines)),
            'annexA_body' => rtrim(mb_substr($annexA, $posArt2, $posSignA - $posArt2)),
        ];
    }

    /** Date de signature d'origine, lue dans signature_log (« SIGNED at Y-m-d H:i:s | … »). */
    private static function signatureDate(array $participant): ?int
    {
        if (preg_match('/SIGNED at (\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/', (string) ($participant['signature_log'] ?? ''), $m)) {
            $t = strtotime($m[1]);
            return $t ?: null;
        }
        $t = strtotime((string) ($participant['created_at'] ?? ''));
        return $t ?: null;
    }

    // MAIN GENERATION FUNCTION
    public static function generateForParticipant($participant, $photos, $outputMode = 'S', $outputPath = '')
    {
        $pdf = new PDFGenerator();
        $pdf->AliasNbPages();
        $pdf->SetAutoPageBreak(true, 20);
        $pdf->AddPage();

        $firstname = html_entity_decode((string) $participant['firstname'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lastname = html_entity_decode((string) $participant['lastname'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $displayName = trim($firstname . ' ' . $lastname);
        $signName = trim(mb_strtoupper($lastname, 'UTF-8') . ' ' . $firstname);
        if ($firstname === 'Corporate' || ($firstname !== '' && stripos($lastname, $firstname) === 0)) {
            $displayName = $lastname;
            $signName = mb_strtoupper($lastname, 'UTF-8');
        }

        $signTs = self::signatureDate($participant);
        $signDate = $signTs ? date('d/m/Y', $signTs) : '';
        $signDateTime = $signTs ? date('d/m/Y à H:i:s', $signTs) : 'date inconnue';

        // 1. EN-TÊTE DU DOSSIER
        $pdf->SetFont('Arial', 'B', 14);
        $pdf->Cell(0, 10, self::enc('Dossier de Participation #' . $participant['id']), 0, 1, 'L');
        $pdf->Ln(2);

        $pdf->InfoPair("Candidat :", $displayName);
        $pdf->InfoPair("Organisme :", $participant['company'] ?: 'N/A');
        $pdf->InfoPair("Adresse :", $participant['address']);
        $pdf->InfoPair("Email :", $participant['email']);
        $pdf->InfoPair("Date de soumission :", $participant['created_at']);
        $pdf->Ln(5);
        $pdf->Line(10, $pdf->GetY(), 200, $pdf->GetY());
        $pdf->Ln(5);

        // 2. DÉCLARATION
        $pdf->SectionTitle("1. Déclaration d'Acceptation");
        $declaration = "Je soussigné(e) " . $signName . ", agissant en mon nom personnel ou en qualité de représentant habilité de l'organisme mentionné ci-dessus :\n\n";
        $declaration .= "1. Confirme ma participation au concours photo \"Barrages : Entre nature et architecture\".\n";
        $declaration .= "2. Reconnais avoir pris connaissance dans son intégralité du règlement 2026-2027 ci-après et l'accepter sans réserve.\n";
        $declaration .= "3. Certifie l'exactitude des informations transmises.";
        $pdf->SectionBody($declaration);

        // 3. RÈGLEMENT (sans les formulaires papier, remplacés par les annexes pré-remplies ci-après)
        $pdf->SectionTitle("2. Règlement du Concours Photo ouvert au public 2026-2027 - CFBR");
        $reglementPath = __DIR__ . '/../assets/reglement_2026.txt';
        $reglementText = file_exists($reglementPath) ? file_get_contents($reglementPath) : "Erreur : Règlement introuvable.";
        $parts = self::splitReglement($reglementText);

        if ($parts) {
            $pdf->SectionBody($parts['reglement'] . "\n\nRèglement accepté électroniquement par " . $displayName . " le " . $signDateTime
                . ". Les autorisations prévues aux annexes A et B du règlement figurent ci-après, complétées avec les informations du dossier.");
        } else {
            $pdf->SectionBody($reglementText); // structure inattendue : texte intégral
        }

        // 4. ANNEXE A (pré-remplie)
        $pdf->Ln(2);
        $pdf->SectionTitle("3. Annexe A : Autorisation gratuite d'exploitation non exclusive des photographies");

        if ($parts) {
            $head = $parts['annexA_head'];
            $fills = [
                '/^(Nom et prénom du ou de la photographe\s*:)\s*_+.*$/mu' => $displayName,
                '/^(Adresse postale\s*:)\s*_+.*$/mu' => (string) $participant['address'],
                '/^(Adresse e-mail\s*:)\s*_+.*$/mu' => (string) $participant['email'],
            ];
            foreach ($fills as $pattern => $value) {
                $head = preg_replace_callback($pattern, function ($m) use ($value) {
                    return $m[1] . ' ' . $value;
                }, $head);
            }
            $pdf->SectionBody($head);
        } else {
            $pdf->SectionBody("Entre les soussignés :\nL'Auteur : " . $displayName . "\nEt le bénéficiaire de l'autorisation : le Comité Français des Barrages et Réservoirs (CFBR).");
        }

        // Liste des photographies (cellules sur plusieurs lignes, jamais tronquées)
        $categoryMap = [
            'cat1' => "Intégration Environnementale",
            'cat2' => "Femmes & Hommes de l'Art",
            'corporate' => "Entreprise / Association",
        ];
        $widths = [10, 75, 50, 55];
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetFillColor(240, 240, 240);
        $pdf->TableRow($widths, ['#', self::enc("Titre de l'oeuvre"), self::enc('Catégorie'), self::enc('Nom du fichier')], ['C'], true);
        $pdf->SetFont('Arial', '', 9);
        foreach (array_values($photos) as $i => $p) {
            $catLabel = $categoryMap[$p['category']] ?? $p['category'];
            $pdf->TableRow($widths, [
                (string) ($i + 1),
                self::enc($p['title'] ?: 'Sans titre'),
                self::enc($catLabel),
                self::enc($p['filename_original']),
            ], ['C']);
        }
        $pdf->Ln(3);

        // Miniatures : 5 par ligne, hauteur réelle (portrait / paysage)
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->Cell(0, 6, self::enc("MINIATURES DES IMAGES DÉPOSÉES :"), 0, 1, 'L');
        $pdf->Ln(2);
        $thumbWidth = 34;
        $gap = 3;
        $perRow = 5;
        $rows = array_chunk(array_values($photos), $perRow);
        foreach ($rows as $row) {
            $rowH = 0;
            $sizes = [];
            foreach ($row as $k => $photo) {
                $thumbFile = __DIR__ . '/../photos/thumbs/' . basename((string) $photo['filename_thumb']);
                $info = is_file($thumbFile) ? @getimagesize($thumbFile) : false;
                if ($info && $info[0] > 0) {
                    $h = $thumbWidth * $info[1] / $info[0];
                    $sizes[$k] = [$thumbFile, $h];
                    $rowH = max($rowH, $h);
                }
            }
            if ($pdf->GetY() + $rowH > $pdf->PageBreakTrigger) {
                $pdf->AddPage();
            }
            $y = $pdf->GetY();
            foreach ($sizes as $k => [$file, $h]) {
                $pdf->Image($file, 10 + $k * ($thumbWidth + $gap), $y, $thumbWidth, $h);
            }
            $pdf->SetY($y + $rowH + $gap);
        }
        $pdf->Ln(3);

        if ($parts) {
            $pdf->SectionBody($parts['annexA_body']);
        } else {
            $pdf->SectionBody("L'Auteur autorise le CFBR à exercer les droits d'exploitation (reproduction, représentation, adaptation technique) des photographies listées ci-dessus, pour le monde entier et pour une durée de dix (10) ans, à titre gratuit et non exclusif, à des fins non commerciales de promotion des activités du CFBR.");
        }

        $pdf->SetFont('Times', '', 10);
        $pdf->MultiCell(0, 5, self::enc("Fait à : signature électronique sur la plateforme du concours\nLe : " . $signDate . "\nSignature de l'Auteur : " . $displayName . ", « Lu et approuvé » (acceptation cochée lors du dépôt)"));
        $statusAnnexA = ($participant['agree_annex_a']) ? "[ X ] BON POUR ACCORD ET SIGNATURE" : "[   ] NON SIGNÉ";
        $pdf->SetFont('Arial', 'B', 11);
        $pdf->Cell(0, 10, self::enc($statusAnnexA), 0, 1, 'R');

        // 5. ANNEXE B
        $pdf->AddPage();
        $pdf->SectionTitle("4. Annexe B : Droit à l'image");
        $annexBText = "TITRE : Autorisation d'exploitation de l'image d'une personne.\n";
        $annexBText .= "Si des personnes sont identifiables sur les photos, l'Auteur garantit avoir obtenu leur autorisation écrite explicite. "
            . "Conformément au règlement, une autorisation distincte (modèle de l'annexe B du règlement) doit être signée par chaque personne identifiable, ou par son représentant légal si elle est mineure.\n\n";

        if (!empty($participant['identifiable_persons'])) {
            $annexBText .= "PERSONNES IDENTIFIABLES DÉCLARÉES PAR L'AUTEUR :\n" . $participant['identifiable_persons'] . "\n";
        } else {
            $annexBText .= "Aucune personne identifiable n'a été déclarée par l'auteur.\n";
        }
        $pdf->SectionBody($annexBText);

        $statusAnnexB = ($participant['agree_annex_b']) ? "[ X ] JE CERTIFIE SUR L'HONNEUR" : "[   ] NON CERTIFIÉ";
        $pdf->SetFont('Arial', 'B', 11);
        $pdf->Cell(0, 10, self::enc($statusAnnexB), 0, 1, 'R');

        // 6. PIED DE SIGNATURE
        $pdf->Ln(15);
        $pdf->SetDrawColor(200, 200, 200);
        $pdf->Line(10, $pdf->GetY(), 200, $pdf->GetY());
        $pdf->Ln(5);

        $pdf->SetFont('Courier', '', 9);
        $pdf->SetTextColor(100, 100, 100);
        $signatureText = "Signature électronique du dossier le " . $signDateTime . ".\n";
        $signatureText .= "Signature numérique validée par l'acceptation des CGU et le dépôt du dossier.\n";
        $signatureText .= "IP au moment de la signature : " . ($participant['ip'] ?? 'N/A') . "\n";
        $signatureText .= "Document généré par la plateforme CFBR le " . date('d/m/Y à H:i:s') . ".";

        $pdf->MultiCell(0, 4, self::enc($signatureText), 0, 'R');

        return $pdf->Output($outputMode, $outputPath);
    }
}

<?php
declare(strict_types=1);

if (!defined('APP_BOOTSTRAPPED')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

/**
 * Normalizes UTF-8 text to safe WinAnsi/ASCII characters for standard PDF Type1 fonts.
 */
function pdf_normalize_text(?string $text): string
{
    $str = trim(str_replace(["\r\n", "\r"], "\n", (string) $text));
    if ($str === '') {
        return '';
    }

    $replacements = [
        "\u{20B9}" => 'INR ',
        "\u{2014}" => '-',
        "\u{2013}" => '-',
        "\u{2018}" => "'",
        "\u{2019}" => "'",
        "\u{201C}" => '"',
        "\u{201D}" => '"',
        "\u{2022}" => '*',
        "\u{211E}" => 'Rx',
        "\u{00B0}" => ' deg',
    ];
    $str = strtr($str, $replacements);

    if (function_exists('iconv')) {
        $conv = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $str);
        if ($conv !== false) {
            $str = $conv;
        }
    }

    return preg_replace('/[^\x0A\x20-\x7E]/', '?', $str) ?? $str;
}

/**
 * Escapes text for PDF literal string (...) syntax.
 */
function pdf_escape_string(string $text): string
{
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
}

/**
 * Wraps text into lines fitting within maxChars using word boundaries.
 *
 * @return array<int, string>
 */
function pdf_wrap_lines(string $text, int $maxChars): array
{
    $normalized = pdf_normalize_text($text);
    if ($normalized === '') {
        return [];
    }

    $lines = [];
    foreach (explode("\n", $normalized) as $paragraph) {
        $paragraph = trim($paragraph);
        if ($paragraph === '') {
            $lines[] = '';
            continue;
        }
        $wrapped = wordwrap($paragraph, max(8, $maxChars), "\n", true);
        foreach (explode("\n", $wrapped) as $wl) {
            $lines[] = $wl;
        }
    }

    return $lines;
}

/**
 * Builds a valid multi-page A4 PDF 1.4 binary for an electronic prescription.
 *
 * @param array<string, mixed> $rx
 * @param array<int, array<string, mixed>> $items
 */
function build_prescription_pdf(array $rx, array $items): string
{
    $pageW   = 595.28;
    $pageH   = 841.89;
    $marginL = 40.0;
    $marginR = 40.0;
    $contentW = $pageW - $marginL - $marginR; // 515.28 pt

    $pages   = [];
    $stream  = '';
    $y       = $pageH - 42.0;

    $addCmd = static function (string $cmd) use (&$stream): void {
        $stream .= $cmd . "\n";
    };

    $drawText = static function (float $x, float $yPos, string $text, string $font = 'F1', float $size = 10.0, string $rgb = '0.06 0.09 0.16') use ($addCmd): void {
        $safe = pdf_escape_string(pdf_normalize_text($text));
        $addCmd(sprintf('BT /%s %.2f Tf %s rg 1 0 0 1 %.2f %.2f Tm (%s) Tj ET', $font, $size, $rgb, $x, $yPos, $safe));
    };

    $drawRect = static function (float $x, float $yBottom, float $w, float $h, string $fillRgb, ?string $strokeRgb = null) use ($addCmd): void {
        $addCmd(sprintf('%s rg', $fillRgb));
        if ($strokeRgb !== null) {
            $addCmd(sprintf('%s RG 0.6 w %.2f %.2f %.2f %.2f re B', $strokeRgb, $x, $yBottom, $w, $h));
        } else {
            $addCmd(sprintf('%.2f %.2f %.2f %.2f re f', $x, $yBottom, $w, $h));
        }
    };

    $drawLine = static function (float $x1, float $y1, float $x2, float $y2, string $rgb = '0.82 0.88 0.94', float $w = 0.7) use ($addCmd): void {
        $addCmd(sprintf('%.2f w %s RG %.2f %.2f m %.2f %.2f l S', $w, $rgb, $x1, $y1, $x2, $y2));
    };

    $startPage = static function (bool $isFirst) use (&$pages, &$stream, &$y, $pageW, $pageH, $marginL, $contentW, $drawRect, $drawText, $drawLine, $rx): void {
        if ($stream !== '') {
            $pages[] = $stream;
            $stream  = '';
        }

        if ($isFirst) {
            // Top Brand Header Bar
            $drawRect($marginL, $pageH - 102.0, $contentW, 64.0, '0.06 0.30 0.51');
            $drawText($marginL + 16.0, $pageH - 60.0, APP_NAME, 'F2', 17.0, '1 1 1');
            $drawText($marginL + 16.0, $pageH - 76.0, APP_SUBTITLE . ' - Electronic Prescription', 'F1', 9.5, '0.78 0.90 0.99');
            $drawText($marginL + 16.0, $pageH - 90.0, 'Rx #: ' . ($rx['prescription_number'] ?? ''), 'F2', 9.5, '1 1 1');

            // Doctor Header on right side of banner
            $docName = (string) ($rx['doctor_name'] ?? 'Attending Physician');
            $docQual = trim((string) ($rx['qualification'] ?? ''));
            $docSpec = trim((string) ($rx['specialization'] ?? ''));
            $docLic  = trim((string) ($rx['license_number'] ?? ''));
            $drawText($marginL + 300.0, $pageH - 58.0, $docName, 'F2', 11.5, '1 1 1');
            $drawText($marginL + 300.0, $pageH - 72.0, trim($docSpec . ($docQual !== '' ? ' | ' . $docQual : '')), 'F1', 8.5, '0.85 0.93 1');
            $drawText($marginL + 300.0, $pageH - 85.0, 'Reg/Lic: ' . ($docLic !== '' ? $docLic : '-') . (!empty($rx['room_number']) ? ' | ' . $rx['room_number'] : ''), 'F1', 8.5, '0.85 0.93 1');

            $y = $pageH - 118.0;
        } else {
            $drawText($marginL, $pageH - 42.0, APP_NAME . ' - Prescription Continuation (' . ($rx['prescription_number'] ?? '') . ')', 'F2', 10.0, '0.06 0.30 0.51');
            $drawLine($marginL, $pageH - 48.0, $marginL + $contentW, $pageH - 48.0);
            $y = $pageH - 66.0;
        }
    };

    $ensureSpace = static function (float $needed) use (&$y, $startPage): void {
        if ($y - $needed < 72.0) {
            $startPage(false);
        }
    };

    $startPage(true);

    // Patient & Visit Info Box
    $ageVal = calculate_age($rx['date_of_birth'] ?? null);
    $ageTxt = $ageVal !== null ? ($ageVal . ' yrs') : '-';
    $patName = trim(($rx['first_name'] ?? '') . ' ' . ($rx['last_name'] ?? ''));
    $issuedTxt = !empty($rx['issued_at']) ? date('M j, Y h:i A', strtotime((string) $rx['issued_at'])) : date('M j, Y');

    $boxH = !empty($rx['allergies']) ? 76.0 : 62.0;
    $drawRect($marginL, $y - $boxH, $contentW, $boxH, '0.96 0.98 1.00', '0.82 0.88 0.94');
    $drawText($marginL + 12.0, $y - 16.0, 'Patient: ' . $patName . ' (' . ($rx['patient_code'] ?? '') . ')', 'F2', 10.0);
    $drawText($marginL + 315.0, $y - 16.0, 'Issued: ' . $issuedTxt, 'F1', 9.0, '0.28 0.35 0.45');
    $drawText(
        $marginL + 12.0,
        $y - 31.0,
        'Age/Gender: ' . $ageTxt . ' / ' . ucfirst((string) ($rx['gender'] ?? '-')) . '   |   Blood: ' . (!empty($rx['blood_group']) ? $rx['blood_group'] : '-') . '   |   Phone: ' . ($rx['patient_phone'] ?? '-'),
        'F1',
        9.0,
        '0.28 0.35 0.45'
    );
    $conRef = !empty($rx['consultation_number']) ? $rx['consultation_number'] : 'Direct Prescription';
    $diag   = trim((string) ($rx['diagnosis_summary'] ?? ''));
    $drawText($marginL + 12.0, $y - 46.0, 'Consultation: ' . $conRef . ($diag !== '' ? '   |   Diagnosis: ' . mb_substr($diag, 0, 58) : ''), 'F1', 9.0);

    if (!empty($rx['allergies'])) {
        $drawText($marginL + 12.0, $y - 62.0, 'ALLERGIES ALERT: ' . mb_substr((string) $rx['allergies'], 0, 85), 'F2', 8.8, '0.75 0.12 0.18');
    }

    $y -= ($boxH + 18.0);

    // Rx Heading
    $drawText($marginL, $y, 'Rx  PRESCRIBED MEDICATIONS', 'F2', 12.0, '0.01 0.52 0.78');
    $y -= 10.0;

    // Table Header
    $colX = [
        'num'  => $marginL,
        'med'  => $marginL + 22.0,
        'dose' => $marginL + 178.0,
        'freq' => $marginL + 245.0,
        'dur'  => $marginL + 332.0,
        'qty'  => $marginL + 392.0,
        'food' => $marginL + 436.0,
    ];

    $drawTableHeader = static function () use (&$y, $marginL, $contentW, $colX, $drawRect, $drawText): void {
        $drawRect($marginL, $y - 20.0, $contentW, 20.0, '0.90 0.95 0.99', '0.78 0.86 0.93');
        $drawText($colX['num'] + 4, $y - 13.5, '#', 'F2', 8.5, '0.06 0.30 0.51');
        $drawText($colX['med'] + 2, $y - 13.5, 'MEDICINE', 'F2', 8.5, '0.06 0.30 0.51');
        $drawText($colX['dose'] + 2, $y - 13.5, 'DOSAGE', 'F2', 8.5, '0.06 0.30 0.51');
        $drawText($colX['freq'] + 2, $y - 13.5, 'FREQUENCY', 'F2', 8.5, '0.06 0.30 0.51');
        $drawText($colX['dur'] + 2, $y - 13.5, 'DURATION', 'F2', 8.5, '0.06 0.30 0.51');
        $drawText($colX['qty'] + 2, $y - 13.5, 'QTY', 'F2', 8.5, '0.06 0.30 0.51');
        $drawText($colX['food'] + 2, $y - 13.5, 'FOOD TIMING', 'F2', 8.5, '0.06 0.30 0.51');
        $y -= 20.0;
    };

    $drawTableHeader();

    foreach ($items as $i => $item) {
        $medDisplay = trim((string) ($item['medication_name'] ?? '') . (!empty($item['strength']) ? ' (' . $item['strength'] . ')' : ''));
        $medLines   = pdf_wrap_lines($medDisplay, 28);
        $doseLines = pdf_wrap_lines((string) ($item['dosage'] ?? ''), 12);
        $freqLines = pdf_wrap_lines((string) ($item['frequency'] ?? ''), 16);
        $durLines  = pdf_wrap_lines((string) ($item['duration'] ?? ''), 11);
        $qtyText   = trim((string) ($item['quantity'] ?? '-')) ?: '-';
        $foodText  = food_instruction_label($item['food_instruction'] ?? 'after_food');
        $noteLines = !empty($item['instructions']) ? pdf_wrap_lines('Note: ' . $item['instructions'], 78) : [];

        $maxMainLines = max(1, count($medLines), count($doseLines), count($freqLines), count($durLines));
        $rowH         = ($maxMainLines * 12.0) + (count($noteLines) * 11.0) + 10.0;

        if ($y - $rowH < 72.0) {
            $startPage(false);
            $drawTableHeader();
        }

        $rowBg = ($i % 2 === 1) ? '0.98 0.99 1.00' : '1.00 1.00 1.00';
        $drawRect($marginL, $y - $rowH, $contentW, $rowH, $rowBg, '0.88 0.92 0.96');

        $drawText($colX['num'] + 4, $y - 13.0, (string) ($i + 1), 'F2', 8.8);
        foreach ($medLines as $li => $line) {
            $drawText($colX['med'] + 2, $y - 13.0 - ($li * 12.0), $line, 'F2', 9.0);
        }
        foreach ($doseLines as $li => $line) {
            $drawText($colX['dose'] + 2, $y - 13.0 - ($li * 12.0), $line, 'F1', 8.8);
        }
        foreach ($freqLines as $li => $line) {
            $drawText($colX['freq'] + 2, $y - 13.0 - ($li * 12.0), $line, 'F1', 8.8);
        }
        foreach ($durLines as $li => $line) {
            $drawText($colX['dur'] + 2, $y - 13.0 - ($li * 12.0), $line, 'F1', 8.8);
        }
        $drawText($colX['qty'] + 2, $y - 13.0, mb_substr($qtyText, 0, 10), 'F1', 8.8);
        $drawText($colX['food'] + 2, $y - 13.0, mb_substr($foodText, 0, 15), 'F1', 8.5, '0.06 0.30 0.51');

        if (!empty($noteLines)) {
            $noteStartY = $y - 13.0 - ($maxMainLines * 12.0);
            foreach ($noteLines as $ni => $nLine) {
                $drawText($colX['med'] + 2, $noteStartY - ($ni * 11.0), $nLine, 'F3', 8.2, '0.32 0.38 0.48');
            }
        }

        $y -= $rowH;
    }

    $y -= 16.0;

    // Additional Advice & Follow-up
    $adviceLines = !empty($rx['notes']) ? pdf_wrap_lines((string) $rx['notes'], 92) : [];
    $hasFollowUp = !empty($rx['follow_up_date']);

    if (!empty($adviceLines) || $hasFollowUp) {
        $advH = 22.0 + (count($adviceLines) * 12.0) + ($hasFollowUp ? 16.0 : 0.0);
        $ensureSpace($advH + 90.0);
        $drawRect($marginL, $y - $advH, $contentW, $advH, '0.97 0.99 1.00', '0.82 0.88 0.94');
        $drawText($marginL + 10.0, $y - 15.0, 'ADDITIONAL ADVICE & FOLLOW-UP', 'F2', 9.0, '0.06 0.30 0.51');
        $curY = $y - 30.0;
        foreach ($adviceLines as $al) {
            $drawText($marginL + 10.0, $curY, $al, 'F1', 9.0);
            $curY -= 12.0;
        }
        if ($hasFollowUp) {
            $drawText($marginL + 10.0, $curY - 2.0, 'Follow-up Date: ' . date('l, M j, Y', strtotime((string) $rx['follow_up_date'])), 'F2', 9.2, '0.01 0.52 0.78');
        }
        $y -= ($advH + 18.0);
    }

    // Doctor Signature Block
    $ensureSpace(85.0);
    $sigY = max(92.0, $y - 10.0);
    $sigName = trim((string) (!empty($rx['doctor_signature']) ? $rx['doctor_signature'] : ($rx['doctor_name'] ?? '')));
    $drawLine($marginL + 310.0, $sigY - 26.0, $marginL + $contentW, $sigY - 26.0, '0.45 0.55 0.65', 0.8);
    $drawText($marginL + 310.0, $sigY - 18.0, $sigName, 'F3', 11.5, '0.06 0.30 0.51');
    $drawText($marginL + 310.0, $sigY - 38.0, (string) ($rx['doctor_name'] ?? ''), 'F2', 9.0);
    $drawText($marginL + 310.0, $sigY - 50.0, trim(($rx['specialization'] ?? '') . (!empty($rx['license_number']) ? ' | Reg: ' . $rx['license_number'] : '')), 'F1', 8.2, '0.35 0.42 0.52');

    // Finalize pages with footer
    $pages[] = $stream;
    $totalPages = count($pages);
    foreach ($pages as $idx => $pStream) {
        $pNum = $idx + 1;
        $footerLine = sprintf(
            "0.7 w 0.82 0.88 0.94 RG %.2f 42.00 m %.2f 42.00 l S\n",
            $marginL,
            $marginL + $contentW
        );
        $footerTxt = sprintf(
            "BT /F1 8.00 Tf 0.42 0.48 0.56 rg 1 0 0 1 %.2f 28.00 Tm (%s) Tj ET\n",
            $marginL,
            pdf_escape_string(pdf_normalize_text(APP_NAME . ' Electronic Prescription | ' . ($rx['prescription_number'] ?? '') . ' | Page ' . $pNum . ' of ' . $totalPages))
        );
        $pages[$idx] = $pStream . $footerLine . $footerTxt;
    }

    // Assemble PDF objects
    $objects = [];
    // 1: Catalog, 2: Pages, 3: F1 Helvetica, 4: F2 Helvetica-Bold, 5: F3 Helvetica-Oblique
    $objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
    $objects[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
    $objects[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";
    $objects[5] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>";

    $pageObjIds = [];
    $nextObjId  = 6;

    foreach ($pages as $pContent) {
        $contentObjId = $nextObjId++;
        $pageObjId    = $nextObjId++;
        $pageObjIds[] = $pageObjId . ' 0 R';

        $objects[$contentObjId] = "<< /Length " . strlen($pContent) . " >>\nstream\n" . $pContent . "endstream";
        $objects[$pageObjId]    = sprintf(
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >> >> /Contents %d 0 R >>",
            $pageW,
            $pageH,
            $contentObjId
        );
    }

    $objects[2] = sprintf("<< /Type /Pages /Kids [%s] /Count %d >>", implode(' ', $pageObjIds), count($pageObjIds));
    ksort($objects);

    $pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [0 => 0];

    foreach ($objects as $id => $body) {
        $offsets[$id] = strlen($pdf);
        $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
    }

    $xrefOffset = strlen($pdf);
    $maxId      = max(array_keys($objects));
    $pdf .= "xref\n0 " . ($maxId + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($id = 1; $id <= $maxId; $id++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
    }

    $pdf .= "trailer\n<< /Size " . ($maxId + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefOffset . "\n%%EOF";

    return $pdf;
}

/**
 * Streams a prescription PDF to the browser for download and exits.
 */
function stream_prescription_pdf(array $rx, array $items): never
{
    $binary   = build_prescription_pdf($rx, $items);
    $safeName = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) ($rx['prescription_number'] ?? 'prescription')) . '.pdf';

    if (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $safeName . '"');
    header('Content-Length: ' . strlen($binary));
    header('Cache-Control: private, max-age=0, must-revalidate');

    echo $binary;
    exit;
}

<?php
/**
 * Generates the blank collection-officer workbook and streams a fresh copy as
 * a download. The output replicates docs/template.xlsx (sheet "sample", its
 * exact header row, styles, column widths, frozen/filtered view) but is built
 * in memory from embedded definition — no source file and no ZipArchive
 * extension are needed. The stale 12 MB external-link caches of the original
 * are intentionally omitted.
 */

declare(strict_types=1);

// gzcompressed copies of the source workbook's styles.xml and <cols> block.
const IHC_TEMPLATE_STYLES_B64 = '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';
const IHC_TEMPLATE_COLS_B64   = 'eNqlVltuwjAQvArKAdLsejcPCXqNfleABBKUD6ja3r4JeOJtBbYTvjCSZ+ydmV1nuT4dFsf9x6qgYnF8/77+fu03l92q6IrF+vN8OR3fbv+peHldjvvZ7+ewv2w0CnEe4kYIURQgHiAjoC3jR6hHqDmidIl71R7UWBBxHNR6UBdAvRTny89h2x8fr4sqiJ2rNkFuCnqTJMQgCE5BDm7KOlEZQY9hEQRJwhrAgo5cxSEQcVjkpQ4x5aCclm3CYB7DyrnnQDp2FgF742UxcstqmuOqXyYBHGDjACcdYDjATX5IGB5w8IA0BeoAsvEvNbcBHBpgWCArdPPRM0hfw26/2WxvsylGhky4MCfIlbOoMD+cPqDqsqngoQsetkEfl80DU13zdHWw2nX3qVRyqQQGSvXsrQT2SWhpqmZmQdDpYh6Zag7R+PaIbQvbxANZjAFZErUMTT4BEiR/pgBNuAKyI60dCBMI0OfSPSKIz1FFTrSadwNFOpTtYzSBAJNcnb3BBBUVUVCxDG2+kzp+ltQzi4CRaoZA4ksIza7tvxEdA8FvNX7Xd0G/jEj+wA==';

function ihc_xl_escape(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function ihc_xl_col(int $n): string {
    $s = '';
    while ($n > 0) {
        $n--;
        $s = chr(65 + $n % 26) . $s;
        $n = intdiv($n, 26);
    }
    return $s;
}

/** Minimal ZIP (stored entries, UTF-8 names) — no external PHP extensions. */
function ihc_xl_zip(array $files): string {
    $time = ((int)date('H') << 11) | ((int)date('i') << 5) | intdiv((int)date('s'), 2);
    $date = (((int)date('Y') - 1980) << 9) | ((int)date('n') << 5) | (int)date('j');
    $out = '';
    $central = '';
    $count = 0;

    foreach ($files as $name => $data) {
        $len = strlen($data);
        $crc = unpack('N', hash('crc32b', $data, true))[1];
        $nameLen = strlen($name);
        $offset = strlen($out);

        $out .= pack(
            'VvvvvvVVVvv',
            0x04034b50, 20, 0x0800, 0, $time, $date, $crc, $len, $len, $nameLen, 0
        ) . $name . $data;

        $central .= pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50, 20, 20, 0x0800, 0, $time, $date, $crc, $len, $len,
            $nameLen, 0, 0, 0, 0, 0, $offset
        ) . $name;

        $count++;
    }

    $cdOffset = strlen($out);
    $out .= $central;
    $out .= pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), $cdOffset, 0);
    return $out;
}

/** Exact row-4 cells of the source template: [cellRef, styleIndex, value, kind]
 *  where kind is empty|numeric|string. */
function ihc_template_cells(): array {
    return [
        ['A4', 37, '', 'empty'],
        ['B4', 37, "buyers code", 'string'],
        ['C4', 37, "Count", 'string'],
        ['D4', 37, "LOAN DIFF", 'string'],
        ['E4', 37, "Branch", 'string'],
        ['F4', 37, "Company", 'string'],
        ['G4', 37, "Collection Officer", 'string'],
        ['H4', 38, "RS Date", 'string'],
        ['I4', 38, "Welcome Letter", 'string'],
        ['J4', 37, "RS Year", 'string'],
        ['K4', 37, "Year", 'string'],
        ['L4', 37, "Receivable status", 'string'],
        ['M4', 37, "Buyer's Name\r\n(LAST NAME, FIRST NAME)", 'string'],
        ['N4', 37, "Buyer's Email", 'string'],
        ['O4', 37, "Buyer's Cellphone", 'string'],
        ['P4', 37, "Financing", 'string'],
        ['Q4', 37, "Project", 'string'],
        ['R4', 37, "PHASE", 'string'],
        ['S4', 37, "Blk", 'string'],
        ['T4', 37, "Lot", 'string'],
        ['U4', 39, "Due Date", 'string'],
        ['V4', 39, "Week Target", 'string'],
        ['W4', 61, "PDC", 'string'],
        ['X4', 61, "Sales Officer", 'string'],
        ['Y4', 39, "Past Due Concerns", 'string'],
        ['Z4', 39, "Status", 'string'],
        ['AA4', 39, "Remarks", 'string'],
        ['AB4', 39, "For Collection", 'string'],
        ['AC4', 40, "Last Due Date Paid", 'string'],
        ['AD4', 41, "AR Balance as of October 2026", 'string'],
        ['AE4', 41, "Actual due October", 'string'],
        ['AF4', 41, "ARREARS", 'string'],
        ['AG4', 41, "Total Due October", 'string'],
        ['AH4', 41, "Amount Collected", 'string'],
        ['AI4', 42, "Date of Payment", 'string'],
        ['AJ4', 43, "Invoice No.", 'string'],
        ['AK4', 41, "Week Reported", 'string'],
        ['AL4', 44, "CURRENT", 'string'],
        ['AM4', 44, "ADVANCE", 'string'],
        ['AN4', 41, "PER BUYER", 'string'],
        ['AO4', 41, "W/ PAYMENT", 'string'],
        ['AP4', 41, "OCT AGING", 'string'],
        ['AQ4', 41, "WEEK NOV", 'string'],
        ['AR4', 45, "AR Balance as of November 2026", 'string'],
        ['AS4', 45, "Actual due November", 'string'],
        ['AT4', 45, "ARREARS", 'string'],
        ['AU4', 45, "Total Due November", 'string'],
        ['AV4', 45, "Amount Collected", 'string'],
        ['AW4', 46, "Date of Payment", 'string'],
        ['AX4', 45, "Invoice No.", 'string'],
        ['AY4', 45, "Week Reported", 'string'],
        ['AZ4', 45, "PER BUYER", 'string'],
        ['BA4', 45, "CURRENT", 'string'],
        ['BB4', 45, "ADVANCE", 'string'],
        ['BC4', 45, "W/ PAYMENT", 'string'],
        ['BD4', 45, "NOV AGING", 'string'],
        ['BE4', 60, "NOV PROJECTION", 'string'],
        ['BF4', 68, "CONT PAYT", 'string'],
        ['BG4', 68, "REMARKS", 'string'],
    ];
}

/** Summary cells in rows 2-3 of the source template:
 *  [cellRef, styleIndex, kind, value, cachedResult]
 *  kind = empty|string|formula|error. The error formulas are kept as-is
 *  (they are broken external-link references in the original workbook). */
function ihc_template_summary_cells(): array {
    return [
        ['C2', 14, 'formula', 'C3+D3', '0'],
        ['D2', 15, 'string',  'TOTAL CNC BASKET', ''],
        ['E2', 16, 'empty',   '', ''],
        ['G2', 18, 'error',   'F2/C2', '#DIV/0!'],
        ['B3', 31, 'formula', 'C3+D3', '0'],
        ['C3', 31, 'formula', 'SUBTOTAL(9,C5:C1392)', '0'],
        ['D3', 31, 'formula', 'SUBTOTAL(9,D5:D1392)', '0'],
        ['AR3', 31, 'formula', 'SUBTOTAL(9,AT5:AT1392)', '0'],
        ['AS3', 31, 'error',   'SUBTOTAL(9,#REF!)', '#REF!'],
        ['AT3', 31, 'error',   'SUBTOTAL(9,#REF!)', '#REF!'],
        ['AZ3', 36, 'error',   'AVERAGE(AZ5:AZ1392)', '#DIV/0!'],
        ['BE3', 13, 'formula', 'SUBTOTAL(9,BE5:BE546)', '0'],
    ];
}

function ihc_generate_template(): string {
    // Optional ?month=1..12&year=YYYY selects the cutoff (last AR block); the
    // preceding block becomes the month before it. Defaults to today's month.
    $m = isset($_GET['month']) ? (int)$_GET['month'] : (int)date('n');
    $y = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
    if ($m < 1 || $m > 12) $m = (int)date('n');
    if ($y < 2000 || $y > 2100) $y = (int)date('Y');

    $cm = date('F', mktime(0, 0, 0, $m, 1, $y));
    $cy = $y;
    $cs = strtoupper(substr($cm, 0, 3));
    $prev = strtotime(sprintf('%04d-%02d-01 -1 month', $y, $m));
    $pm = date('F', $prev);
    $py = date('Y', $prev);
    $ps = strtoupper(substr($pm, 0, 3));

    // The embedded header cells are the original October/November 2026 ones;
    // relabel the month-dependent ones to the selected cutoff.
    $labels = [
        'AR Balance as of October 2026'  => "AR Balance as of $pm $py",
        'AR Balance as of November 2026' => "AR Balance as of $cm $cy",
        'Actual due October'             => "Actual due $pm",
        'Actual due November'            => "Actual due $cm",
        'Total Due October'              => "Total Due $pm",
        'Total Due November'             => "Total Due $cm",
        'OCT AGING'                      => "$ps AGING",
        'NOV AGING'                      => "$cs AGING",
        'WEEK NOV'                       => "WEEK $cs",
        'NOV PROJECTION'                 => "$cs PROJECTION",
    ];

    $cells = '';
    foreach (ihc_template_cells() as [$ref, $style, $value, $kind]) {
        if ($kind === 'string') $value = strtr($value, $labels);
        if ($kind === 'empty') {
            $cells .= '<c r="' . $ref . '" s="' . $style . '"/>';
        } elseif ($kind === 'numeric') {
            $cells .= '<c r="' . $ref . '" s="' . $style . '"><v>' . $value . '</v></c>';
        } else {
            $text = str_replace("\n", '&#10;', ihc_xl_escape($value));
            $cells .= '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">'
                   . $text . '</t></is></c>';
        }
    }

    $summary = ['2' => '', '3' => ''];
    foreach (ihc_template_summary_cells() as [$ref, $style, $kind, $value, $cached]) {
        $row = substr($ref, -1);
        $attr = ' r="' . $ref . '" s="' . $style . '"';
        if ($kind === 'empty') {
            $summary[$row] .= '<c' . $attr . '/>';
        } elseif ($kind === 'string') {
            $summary[$row] .= '<c' . $attr . ' t="inlineStr"><is><t>' . ihc_xl_escape($value) . '</t></is></c>';
        } elseif ($kind === 'error') {
            $summary[$row] .= '<c' . $attr . ' t="e"><f>' . ihc_xl_escape($value) . '</f><v>' . $cached . '</v></c>';
        } else {
            $summary[$row] .= '<c' . $attr . '><f>' . ihc_xl_escape($value) . '</f><v>' . $cached . '</v></c>';
        }
    }

    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<dimension ref="A1:BG4"/>'
        . '<sheetViews><sheetView tabSelected="1" topLeftCell="AS1" zoomScale="70" zoomScaleNormal="70" workbookViewId="0">'
        . '<pane ySplit="4" topLeftCell="A18" activePane="bottomLeft" state="frozen"/>'
        . '<selection pane="bottomLeft" activeCell="BC93" sqref="BC93"/>'
        . '</sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="13.8"/>'
        . '<cols>' . gzuncompress(base64_decode(IHC_TEMPLATE_COLS_B64)) . '</cols>'
        . '<sheetData>'
        . '<row r="1"/>'
        . '<row r="2">' . $summary['2'] . '</row>'
        . '<row r="3">' . $summary['3'] . '</row>'
        . '<row r="4" spans="1:59">' . $cells . '</row>'
        . '</sheetData>'
        . '<autoFilter ref="A4:BG1392"/>'
        . '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
        . '</worksheet>';

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>';

    $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
        . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="sample" sheetId="1" r:id="rId1"/></sheets>'
        . '<calcPr calcId="0" fullCalcOnLoad="1"/>'
        . '</workbook>';

    $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';

    return ihc_xl_zip([
        '[Content_Types].xml'        => $contentTypes,
        '_rels/.rels'                => $rootRels,
        'xl/workbook.xml'            => $workbook,
        'xl/_rels/workbook.xml.rels' => $workbookRels,
        'xl/styles.xml'              => gzuncompress(base64_decode(IHC_TEMPLATE_STYLES_B64)),
        'xl/worksheets/sheet1.xml'   => $sheet,
    ]);
}

$bytes = ihc_generate_template();

while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="template.xlsx"');
header('Content-Transfer-Encoding: binary');
header('Content-Length: ' . strlen($bytes));
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'HEAD') {
    exit;
}

echo $bytes;
exit;

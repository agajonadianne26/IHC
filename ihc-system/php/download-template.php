<?php
/**
 * Generates the blank collection-officer workbook and streams a fresh copy as
 * a download. The output replicates docs/monthly_template_updated.xlsx (sheet
 * "sample", its header row — A..AC plus the single AR block in AD..AP, the
 * previous-month block removed, and full-year JAN..DEC PROJECTION columns in
 * AQ..BB — styles, column widths, frozen/filtered view) but is built in
 * memory from embedded definition — no source file and no ZipArchive
 * extension are needed. Stale external-link caches are intentionally omitted.
 */

declare(strict_types=1);

// gzcompressed copies of the source workbook's styles.xml and <cols> block.
const IHC_TEMPLATE_STYLES_B64 = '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';
const IHC_TEMPLATE_COLS_B64   = 'eNqdlVFuwyAQRK9icQDiXcBgKek1+l2llRopbj7squ3ta7uM2Uot4PzYWGIWeDNrjufbdXw4zs9muLydFKlmePpc3x+X5+n1pHrVnN/H6TY8/nyTOoj5HOdzmq+9y0pMlJhNQpQV2CiwmyDo/BIuKpxYQpvCvroo8lJEnBeFKOqTaEYxTl/XlxlKm9VSC9i1tAm4KfEmW4BBAE4JB3vdFU5G4LEMEpCizEOWOJY4AOIyqEsdYsqJnNOhYDBvYeXadYCOjVREe6kgRm7ZieZY+VUWgAMsHOCiAwwH2NeHhOEBJw/IlUQ9RDL+2tU2gEEDLIO06C9EPl8BQTAkK/j6AsiEYXkE2rGF7X9mJe4dBfC3Mu6/AiFfADkx3Z07QGJMkK2+owCCYHq5gx0ULaJgW1kh1DtpEQXL9x3CwkgrbqY/G+CwXprflVAejg==';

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
 *  where kind is empty|numeric|string. Mirrors docs/monthly_template_updated.xlsx
 *  (54 columns A..BB: no CONT PAYT / REMARKS and no previous-month AR block;
 *  the single cutoff AR block sits in AD..AP and the full-year projection
 *  columns JAN..DEC PROJECTION sit in AQ..BB). */
function ihc_template_cells(): array {
    return [
        ['A4', 7, '', 'empty'],
        ['B4', 7, "buyers code", 'string'],
        ['C4', 7, "Count", 'string'],
        ['D4', 7, "LOAN DIFF", 'string'],
        ['E4', 7, "Branch", 'string'],
        ['F4', 7, "Company", 'string'],
        ['G4', 7, "Collection Officer", 'string'],
        ['H4', 8, "RS Date", 'string'],
        ['I4', 8, "Welcome Letter", 'string'],
        ['J4', 7, "RS Year", 'string'],
        ['K4', 7, "Year", 'string'],
        ['L4', 7, "Receivable status", 'string'],
        ['M4', 7, "Buyer's Name\n\n(LAST NAME, FIRST NAME)", 'string'],
        ['N4', 7, "Buyer's Email", 'string'],
        ['O4', 7, "Buyer's Cellphone", 'string'],
        ['P4', 7, "Financing", 'string'],
        ['Q4', 7, "Project", 'string'],
        ['R4', 7, "PHASE", 'string'],
        ['S4', 7, "Blk", 'string'],
        ['T4', 7, "Lot", 'string'],
        ['U4', 9, "Due Date", 'string'],
        ['V4', 9, "Week Target", 'string'],
        ['W4', 24, "PDC", 'string'],
        ['X4', 24, "Sales Officer", 'string'],
        ['Y4', 9, "Past Due Concerns", 'string'],
        ['Z4', 9, "Status", 'string'],
        ['AA4', 9, "Remarks", 'string'],
        ['AB4', 9, "For Collection", 'string'],
        ['AC4', 10, "Last Due Date Paid", 'string'],
        ['AD4', 15, "AR Balance as of December 2026", 'string'],
        ['AE4', 15, "Actual due December", 'string'],
        ['AF4', 15, "ARREARS", 'string'],
        ['AG4', 15, "Total Due December", 'string'],
        ['AH4', 15, "Amount Collected", 'string'],
        ['AI4', 16, "Date of Payment", 'string'],
        ['AJ4', 15, "Invoice No.", 'string'],
        ['AK4', 15, "Week Reported", 'string'],
        ['AL4', 15, "PER BUYER", 'string'],
        ['AM4', 15, "CURRENT", 'string'],
        ['AN4', 15, "ADVANCE", 'string'],
        ['AO4', 15, "W/ PAYMENT", 'string'],
        ['AP4', 15, "DEC AGING", 'string'],
        ['AQ4', 23, "JAN PROJECTION", 'string'],
        ['AR4', 23, "FEB PROJECTION", 'string'],
        ['AS4', 23, "MAR PROJECTION", 'string'],
        ['AT4', 23, "APR PROJECTION", 'string'],
        ['AU4', 23, "MAY PROJECTION", 'string'],
        ['AV4', 23, "JUN PROJECTION", 'string'],
        ['AW4', 23, "JUL PROJECTION", 'string'],
        ['AX4', 23, "AUG PROJECTION", 'string'],
        ['AY4', 23, "SEP PROJECTION", 'string'],
        ['AZ4', 23, "OCT PROJECTION", 'string'],
        ['BA4', 23, "NOV PROJECTION", 'string'],
        ['BB4', 23, "DEC PROJECTION", 'string'],
    ];
}

/** Summary cells in rows 2-3 of the source template:
 *  [cellRef, styleIndex, kind, value, cachedResult]
 *  kind = empty|string|formula|error. Values are the updated monthly template's
 *  own summary cells; fullCalcOnLoad makes Excel refresh them. */
function ihc_template_summary_cells(): array {
    return [
        ['C2', 2, 'formula', 'C3+D3', '0'],
        ['D2', 3, 'string',  'TOTAL CNC BASKET', ''],
        ['E2', 4, 'empty',   '', ''],
        ['G2', 5, 'error',   'F2/C2', '#DIV/0!'],
        ['B3', 6, 'empty',   '', ''],
        ['C3', 6, 'formula', 'SUBTOTAL(9,C5:C1048576)', '0'],
        ['D3', 6, 'formula', 'SUBTOTAL(9,D5:D1048576)', '0'],
        ['AD3', 6, 'formula', 'SUBTOTAL(9,AD5:AD1048576)', '0'],
        ['AE3', 6, 'formula', 'SUBTOTAL(9,AE5:AE1048576)', '0'],
        ['AF3', 6, 'formula', 'SUBTOTAL(9,AF5:AF1048576)', '0'],
        ['AL3', 25, 'error', 'AVERAGE(AL5:AL1048576)', '#DIV/0!'],
        ['AQ3', 1, 'formula', 'SUBTOTAL(9,AQ5:AQ1048576)', '0'],
        ['AR3', 1, 'formula', 'SUBTOTAL(9,AR5:AR1048576)', '0'],
        ['AS3', 1, 'formula', 'SUBTOTAL(9,AS5:AS1048576)', '0'],
        ['AT3', 1, 'formula', 'SUBTOTAL(9,AT5:AT1048576)', '0'],
        ['AU3', 1, 'formula', 'SUBTOTAL(9,AU5:AU1048576)', '0'],
        ['AV3', 1, 'formula', 'SUBTOTAL(9,AV5:AV1048576)', '0'],
        ['AW3', 1, 'formula', 'SUBTOTAL(9,AW5:AW1048576)', '0'],
        ['AX3', 1, 'formula', 'SUBTOTAL(9,AX5:AX1048576)', '0'],
        ['AY3', 1, 'formula', 'SUBTOTAL(9,AY5:AY1048576)', '0'],
        ['AZ3', 1, 'formula', 'SUBTOTAL(9,AZ5:AZ1048576)', '0'],
        ['BA3', 1, 'formula', 'SUBTOTAL(9,BA5:BA1048576)', '0'],
        ['BB3', 1, 'formula', 'SUBTOTAL(9,BB5:BB1048576)', '0'],
    ];
}

function ihc_generate_template(): string {
    // Optional ?month=1..12&year=YYYY selects the cutoff (the AR block in
    // AD..AP). Defaults to today's month. The JAN..DEC PROJECTION columns
    // (AQ..BB) are fixed full-year columns, never relabelled.
    $m = isset($_GET['month']) ? (int)$_GET['month'] : (int)date('n');
    $y = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
    if ($m < 1 || $m > 12) $m = (int)date('n');
    if ($y < 2000 || $y > 2100) $y = (int)date('Y');

    $cm = date('F', mktime(0, 0, 0, $m, 1, $y));
    $cy = $y;
    $cs = strtoupper(substr($cm, 0, 3));

    // The embedded header cells are the December 2026 ones from
    // monthly_template_updated.xlsx (the previous-month block has been
    // removed); relabel the month-dependent cells so the AR block is the
    // selected cutoff (defaults to today).
    $labels = [
        'AR Balance as of December 2026'  => "AR Balance as of $cm $cy",
        'Actual due December'             => "Actual due $cm",
        'Total Due December'              => "Total Due $cm",
        'DEC AGING'                       => "$cs AGING",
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
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
        . ' xmlns:xr="http://schemas.openxmlformats.org/spreadsheetml/2016/revision">'
        . '<dimension ref="A2:BB4"/>'
        . '<sheetViews><sheetView tabSelected="1" zoomScale="70" zoomScaleNormal="70" workbookViewId="0">'
        . '<pane ySplit="4" topLeftCell="A7" activePane="bottomLeft" state="frozen"/>'
        . '<selection pane="bottomLeft" activeCell="AF20" sqref="AF20"/>'
        . '</sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="13.8"/>'
        . str_replace('</cols>', '<col min="44" max="54" width="15" customWidth="1"/></cols>',
                      gzuncompress(base64_decode(IHC_TEMPLATE_COLS_B64)))
        . '<sheetData>'
        . '<row r="2">' . $summary['2'] . '</row>'
        . '<row r="3">' . $summary['3'] . '</row>'
        . '<row r="4" spans="1:54" ht="41.4">' . $cells . '</row>'
        . '</sheetData>'
        . '<autoFilter ref="A4:BB1392" xr:uid="{00000000-0009-0000-0000-000000000000}"/>'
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

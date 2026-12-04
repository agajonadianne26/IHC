<?php
/**
 * Yearly projection compilation for imported accounts.
 *
 * GET ?year=YYYY[&officerId=<id>] → an .xlsx attachment that replicates
 * docs/yearly_template.xlsx exactly (sheet name, embedded styles, column
 * widths, frozen/filtered view, row 1 totals, row 2 title, row 3 spacer,
 * JAN..DEC headers in row 4, data from row 5) but filled from
 * contracts.legacy_projection — one row per imported account.
 *
 * Uses the same pure-PHP store-only ZIP writer as download-template.php —
 * XAMPP has no php_zip extension.
 */

declare(strict_types=1);
require_once __DIR__ . '/db-config.php';
require_once __DIR__ . '/legacy-import.php';

// gzipped copies of yearly_template.xlsx's styles.xml and <cols> block.
const PC_STYLES_B64 = 'eNrNWVuPmzgUfl9p/wOi0qpdrQfbGAJpkikkQarUHVWaWWkfKo0IcTJWuWSNM01a9b+vDUkgM7k3aUc8gO1zvvOdi40NretZEmuPlOcsS9s6uoK6RtMoG7J03Nb/uQuAo2u5CNNhGGcpbetzmuvXnd9/a+ViHtPbB0qFJiHSvK0/CDFpGkYePdAkzK+yCU3lyCjjSShkk4+NfMJpOMyVUhIbGELbSEKW6iVCM4kOAUlC/nk6AVGWTELBBixmYl5g6VoSNd+P04yHg1hSnSESRtoM2RxrM740UvQ+s5OwiGd5NhJXEtfIRiMW0ed0XcM1wqhCksinISHLgHjN9xk/EYkYnD4ylT6900qnSZCIXIuyaSraurnq0srb+2FbJ6aulfHsZkMZpnvwp/bqr1ev4BWE9+Dtp/WmGv3jv2km3oLydn1d9L67B7qxAR3Z5CzwW8CtJ+Cva2hv3qrmp9fLjk9lx1N41fvu/o0yYCzi1WmNsrQKmyuToqqk+TnNvqSBGpK29VKq08q/ao9hLHugwoiyOOOakCmjSkjRDhNaSnichbF2E3KefVEjozBh8bwcwwWBEvEJLtqH2w1jNuBsI2RRPQu5hMnJsN3OpfjDy/IfGJfzYQ2bXBAbnrtSWDqkMyoniXN4rHek7wm1XerFTc0hFserOWTpZUenJVdpQXkayIa2eL6bT2QwU/lCKWEKuT3SYx7OEbYOV8izmA0Vi3G3CBAfD9p6EEDow6BwcbBtwKhh/qA1BQvXrK3yZJMz23ru2SG2ipvM3iDjQ7kNWObP0ZddnVZMR0KqczZ+UHeRTZSNTAj5Wuq0hiwcZ2kYKwNLjbqmVuwU2rp4YOoVFa1TXobHUKJrNg7Uk5JHkDF+nokDwQvZy7E5NfqrDB8IUAofm4BLWzk6B5cidHwafkL5nMHHxYNcPyIax7cK79/RahGxJepsVNvAQbV9S1ePcuVZPJYwZcPYrmQerFTuckstvFVLCyeTeK52eLWWFK1afiFdtb2YjdOE1hU+8kzQSBQHqN1E0Esh0viZRDqtcCmiTpqCRWoHEckmLTd3s9ETqot9/q8JmlGv5LKuayWN8Uk1rc1G++uU7FPHay6j506htWA/ZJx9laL7wl3nYFUccJ0D2s2hDDt6Eva9DA8rh0P44RfOz3zh/MgL52e9cH72C+FHtvBrXITfhhXmOWftCw8nd3QmFufn3Q7AYxdB45xgm6Jx1vUV/xgjY9eb0tmHbR2V+12Bdc4R2O2mNr9TzS3v1N0hqmHZFRbZjXVKORw2WY/bLuzLPjmispYO3EyTAeVB8Rm15uRB9XbGybUL2jwz9Akx3xKlA8jjX7XoGIu9au0wtnYUW/Vq6uteW+9mSRJq9Z3TjDenTD5+s2ADdvuOA0y/QQCBvgUcFPQAbqhvTLDbtU30vfj4uBlTXlZx4dplrrVwZdmqWXa9RtdzGh4Igp4FCEIu8InVA30Ecd/ze7ZtOTstkxowqQH7nolM34cA9WwfENxAwDMVcMNxcLff9Uy3twOY2IUHdunF0oBZMwCR4yMZGWC6dkPGzHaAHxAMHOx7Tt9rBDhwNxq4UUUW1wpwMGWxYOnqxLBZQSOwIoJqRLyejV0inYQQ29JTzwde3wuA7za6uO8Ekmfwff2oI2tmOKtOOYVVoX6jrVeR5Dako3Aai7vVYFuvnv+mQzZN8ErqI3vMxEKqev6gvlkgW9mQu4IPuSju2pQzSb7vN9xeP5Bhg74DiEkt4Fp+D1ik6/d6gQsx7H6v/cz7gV95xf83OZERaeaxlOILZxfkb6u+tl5rlPSL+Enade4utqFnIQgCEyJA7NABjm1aILAQ7tnE71uBVeNunfjLDxoIVeStpmAJjVlK1+nf1XtlkmRzhxPGMhNG9WO38z/Tv58j';
const PC_COLS_B64 = 'eNqV0k0KgzAQBeCrhBwgOvnRCLbX6LrYRYWmLrTU41dkUt+iZOgmCYGPPOalH6bHfO63VaXxedKkVbqu+/4eb8t9O3nTBq2G17xM6cJ3ugJj2djDkCFbRo6RO5AzZeKZeMwWhXCBUYBwRdAwaDGY9EpkFDGaE1DHqMO5lQnVuZ/6nyHQt1boSCC5IIKGrBQvV0TQUfMbVfvP+wBeAbxZ';

const PC_MONTHS = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];

function pc_xl_escape(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function pc_xl_col(int $n): string {
    $s = '';
    while ($n > 0) {
        $n--;
        $s = chr(65 + $n % 26) . $s;
        $n = intdiv($n, 26);
    }
    return $s;
}

/** Minimal ZIP (stored entries, UTF-8 names) — no external PHP extensions. */
function pc_xl_zip(array $files): string {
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
        $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $time, $date, $crc, $len, $len, $nameLen, 0)
             . $name . $data;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $time, $date, $crc, $len, $len,
            $nameLen, 0, 0, 0, 0, 0, $offset) . $name;
        $count++;
    }
    $cdOffset = strlen($out);
    $out .= $central;
    $out .= pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), $cdOffset, 0);
    return $out;
}

function pc_str_cell(string $ref, int $style, string $value): string {
    return '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">'
        . pc_xl_escape($value) . '</t></is></c>';
}

function pc_num_cell(string $ref, int $style, float $value): string {
    return '<c r="' . $ref . '" s="' . $style . '"><v>' . number_format($value, 2, '.', '') . '</v></c>';
}

function pc_sum_cell(string $ref, float $value, int $lastRow): string {
    return '<c r="' . $ref . '" s="1"><f>SUBTOTAL(9,' . $ref[0] . '5:' . $ref[0] . $lastRow . ')</f><v>'
        . number_format($value, 2, '.', '') . '</v></c>';
}

function pc_empty_cell(string $ref, int $style): string {
    return '<c r="' . $ref . '" s="' . $style . '"/>';
}

function pc_generate(int $year, string $officerId): array {
    $pdo = ihc_pdo();
    ihc_ensure_legacy_contract_columns($pdo);
    $sql = 'SELECT id, legacy_code, client_name, legacy_projection, account_remarks
            FROM contracts WHERE is_legacy = 1';
    $params = [];
    if ($officerId !== '') {
        $sql .= ' AND officer_id = ?';
        $params[] = $officerId;
    }
    $sql .= ' ORDER BY legacy_code, client_name';
    $st = $pdo->prepare($sql);
    $st->execute($params);

    $rows = [];
    $totals = array_fill(0, 12, 0.0);
    foreach ($st->fetchAll() as $c) {
        $proj = json_decode((string)$c['legacy_projection'], true);
        if (!is_array($proj)) $proj = [];
        $vals = [];
        for ($i = 0; $i < 12; $i++) {
            $raw = $proj[sprintf('%04d-%02d', $year, $i + 1)] ?? null;
            $v = is_numeric($raw) ? (float)$raw : 0.0;
            $vals[$i] = $v;
            $totals[$i] += $v;
        }
        $rows[] = ['values' => $vals, 'remarks' => (string)($c['account_remarks'] ?? '')];
    }

    $lastRow = 4 + count($rows);
    // Row 1 = the template's totals row (SUBTOTAL formulas with cached sums).
    $r1 = '';
    foreach ($totals as $i => $t) $r1 .= pc_sum_cell(pc_xl_col($i + 1) . '1', $t, $lastRow);
    // Row 2 = title, row 3 = spacer, row 4 = headers — exact source styles.
    $r2 = pc_str_cell('A2', 2, 'YEAR ' . $year . ' PROJECTION');
    $r3 = pc_empty_cell('A3', 5);
    $r4 = '';
    foreach (PC_MONTHS as $i => $m) {
        $ref = pc_xl_col($i + 1);
        if ($i > 0) {
            $r2 .= pc_empty_cell($ref . '2', $i === 11 ? 4 : 3);
            $r3 .= pc_empty_cell($ref . '3', $i === 11 ? 7 : 6);
        }
        $r4 .= pc_str_cell($ref . '4', 8, $m);
    }
    $r4 .= pc_str_cell('M4', 15, 'CONT PAYT') . pc_str_cell('N4', 15, 'REMARKS');

    $body = '';
    foreach ($rows as $n => $r) {
        $rowNo = 5 + $n;
        $line = '';
        foreach ($r['values'] as $i => $v) $line .= pc_num_cell(pc_xl_col($i + 1) . $rowNo, 11, $v);
        $line .= pc_empty_cell('M' . $rowNo, 16);
        $line .= pc_str_cell('N' . $rowNo, 16, $r['remarks']);
        $body .= '<row r="' . $rowNo . '" spans="1:14" x14ac:dyDescent="0.3">' . $line . '</row>';
    }

    $x14ac = 'http://schemas.microsoft.com/office/spreadsheetml/2009/9/ac';
    $xr = 'http://schemas.microsoft.com/office/spreadsheetml/2015/revision3';
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
        . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
        . ' xmlns:x14ac="' . $x14ac . '" xmlns:xr="' . $xr . '">'
        . '<dimension ref="A1:N' . $lastRow . '"/>'
        . '<sheetViews><sheetView tabSelected="1" zoomScale="70" zoomScaleNormal="70" workbookViewId="0">'
        . '<pane ySplit="4" topLeftCell="A5" activePane="bottomLeft" state="frozen"/>'
        . '<selection pane="bottomLeft" activeCell="A5" sqref="A5"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="13.8" x14ac:dyDescent="0.3"/>'
        . gzuncompress(base64_decode(PC_COLS_B64))
        . '<sheetData>'
        . '<row r="1" spans="1:14" x14ac:dyDescent="0.3">' . $r1 . '</row>'
        . '<row r="2" spans="1:14" ht="18" x14ac:dyDescent="0.3">' . $r2 . '</row>'
        . '<row r="3" spans="1:14" ht="41.4" customHeight="1" x14ac:dyDescent="0.3">' . $r3 . '</row>'
        . '<row r="4" spans="1:14" x14ac:dyDescent="0.3">' . $r4 . '</row>'
        . $body . '</sheetData>'
        . '<autoFilter ref="A4:N1392" xr:uid="{BD5A1F9C-ECCF-4EEE-9207-8BB216554EEB}"/>'
        . '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
        . '<pageSetup paperSize="9" orientation="portrait" horizontalDpi="0" verticalDpi="0"/>'
        . '</worksheet>';

    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    return [
        'rows' => count($rows),
        'bytes' => pc_xl_zip([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<workbook xmlns="' . $ns . '" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="november week 1" sheetId="1" r:id="rId1"/></sheets>'
                . '<calcPr calcId="0" fullCalcOnLoad="1"/></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => gzuncompress(base64_decode(PC_STYLES_B64)),
            'xl/worksheets/sheet1.xml' => $sheet,
        ]),
    ];
}

try {
    $year = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
    if ($year < 2000 || $year > 2100) $year = (int)date('Y');
    $officerId = trim((string)($_GET['officerId'] ?? ''));
    $result = pc_generate($year, $officerId);
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Could not build the projection compilation: ' . $e->getMessage()]);
    exit;
}

while (ob_get_level() > 0) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="projection-' . $year . '.xlsx"');
header('Content-Transfer-Encoding: binary');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'HEAD') { exit; }
header('Content-Length: ' . strlen($result['bytes']));
echo $result['bytes'];

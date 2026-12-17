<?php
/**
 * Yearly projection compilation for imported accounts.
 *
 * GET ?year=YYYY[&officerId=<id>] → an .xlsx attachment that replicates
 * docs/yearly_template_updated.xlsx (sheet name, embedded styles, column
 * widths, frozen/filtered view, row 1 totals, row 2 title, row 3 spacer,
 * "buyers code" + JAN..DEC headers in row 4, data from row 5) but filled from
 * contracts.legacy_projection — one row per imported account. Buyer code is
 * in column A, JAN..DEC in B..M (no CONT PAYT / REMARKS columns).
 *
 * Uses the same pure-PHP store-only ZIP writer as download-template.php —
 * XAMPP has no php_zip extension.
 */

declare(strict_types=1);
require_once __DIR__ . '/db-config.php';
require_once __DIR__ . '/legacy-import.php';

// gzipped copies of yearly_template_updated.xlsx's styles.xml and <cols> block.
const PC_STYLES_B64 = 'eJzlWVuPmzgUfl9p/wOi0qpdrQcbDCFpkikkQarUrSp1VtqHSiNCnIxVLlnjzCRd9b+vDUkwmdw7mY604gFsH3/nOxebY2hfz5NYuycsp1na0dEV1DWSRtmIppOO/tdNAFxdy3mYjsI4S0lHX5Bcv+7++ks754uYfL4jhGsCIs07+h3n05Zh5NEdScL8KpuSVIyMM5aEXDTZxMinjISjXE5KYsOE0DGSkKZ6idBKomNAkpB9nU1BlCXTkNMhjSlfFFi6lkSt95M0Y+EwFlTnCIeRNkcOM7U5Wykpeh/pSWjEsjwb8yuBa2TjMY3IY7pNo2mEUYUkkM9DQrYBzZrtc3YmEjYYuacyfHq3nc6SIOG5FmWzlHd0a92llbf3o46OLV0r/dnLRsJNt+B37dUfr17BKwhvwdsv9aYc/e2fWcbfgvJ2fV30vrsFurEFHTn4SeB3gNsb4K8VtDdvZfPL61XHl7JjE172vrt9IxUYS3912+MsrdzWFEGRWdL6mmYPaSCHhG69lOq282/afRiLHigxoizOmMZFyIgUkrTDhJQSHqNhrH0MGcse5Mg4TGi8KMfMgkCJuIGLDuH2wpgOGd0KWWTPUi6hYjHs1nMp/gdxf4z/0LicDTVsfPn40nRE5kSktnu8h/Y4fYPaifY+9uU20CPsLW5yVdE4Xq8qWy87um2xb3PC0kA0tOXzzWIq1KXiFVPCFHIHpCcsXCDTPn5CnsV0JFlMeoWRbDLs6EEAoQ+DwtLhrgFDwfxBbRIW1rStc8DBT6zLtbEH8RbLqoGt2oqbiN8wYyNRGlT74qqr247JmIvpjE7u5J1nU6kl41y8qrrtEQ0nWRrGUsFqhjpTK6qHjs7vqHxtRXWvrxxkSNGajiPnCckTyBjPp+JI8EL2cmzO9f46wkcClMKnBuDSWk6OwaUInR6GZ0if/4ONO5bI8kHsexGJ488S9e/xevNzBPZ8rBSjUJai6fpR7JjLxxKmbBi7J1lHTyor9nKWuXOWFk6n8UJWq0pLiFYtv5Cu2l5MJ2lC1AmfWMZJxIvD4H4i6KUQcZ6TSLcdrkTkqZnTSNY+kWiSslCdjzeoLs8sP8dphprJZV4rKW2aZ+W0Nh8fzlN8aLpZMxk9NgrVnH2XMfpNiB5yt8rBrjiYKge0n0PpdrTh9oMMj0uHY/iZL5yf9cL54RfOz37h/JwXwg/v4Ne4CL8tO8xjztoDC6c3ZM6X3wL2G3BwD900YN+OejLYNm886f66pxY5htGmsbU3ZeMQtn1S7Pc59qCq09JsT8mnhNDa8U495CJ8gvtX3D7OkiFhQfHdVOF/+ZzbB727/D0P+qTKZbtfzqy7n3H11eJ/sMQ6Lv5PRE1Jc7cihlVi7iaxn7xvG8t6WDnw1Y57615NfgLt6L0sSUJNrc7mrDWj4vFfGzZgb+C6wPIbGGDo28BFQR+YDfkJEfZ6joW+F59Xt2OKyy4uU7msWsusNNuK5qbX6HluwwNB0LcBRqgJfGz3wQBBc+D5fcex3b2asQKMFWDfs5Dl+xCgvuMDbDYQ8CwJ3HBdszfoeVazvwcYO4UFTmnFSoGlKIDI9ZHwDLCaTkP4zHGBH2ATuKbvuQOvEZhBc6uCjzKTY2U1D2c05jRdn0q2T9AwrIgghYjXd8wmFkZCaDrCUs8H3sALgN9s9MyBGwiewff6cUrkzGhenaQKrVz+dqxnkeA2IuNwFvOb9WBHr57/JCM6S8y11Cd6n/GlVPX8QX7rQI7UITL4Q86LuzZjVJAf+I1mfxAIt0HfBdgiNmjafh/YuOf3+0ETmrD3Xfn5+QO/Pov/lWLZI9zKYyHFlsYuyX+u+jq60ijpF/4TtFXuTdOBno0gCCyIAHZCF7iOZYPARmbfwf7ADmyFu33mL1JoIFSRt1ucJiSmKanTv1F7RZBEc48RxioSRvUjvPsfw8cEDg==';
const PC_COLS_B64 = 'eJyV0k0KgzAQBeCrhDlAdPKjBrTX6LrYhUJTF1rq8RU76ixKBjcJBD7ymDd1O7zGW72eKvbvBhBUfMzb/e2fU9dA0KUH1X7GaYj33xNCxoghYg6CTjKWjD0NajRp5Ai5E1mdJp6I59kqIVxBqGDhkqAkUPFg0i+BUODRrIAw3/vJ+eQEdJSKV8aAe7HIWvpLsm2JFjEfrO0=';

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

function pc_sum_cell(string $col, float $value): string {
    return '<c r="' . $col . '1" s="1"><f>SUBTOTAL(9,' . $col . '5:' . $col . '1048576)</f><v>'
        . number_format($value, 2, '.', '') . '</v></c>';
}

function pc_empty_cell(string $ref, int $style): string {
    return '<c r="' . $ref . '" s="' . $style . '"/>';
}

function pc_generate(int $year, string $officerId): array {
    $pdo = ihc_pdo();
    ihc_ensure_legacy_contract_columns($pdo);
    $sql = 'SELECT id, legacy_code, client_name, legacy_projection
            FROM contracts WHERE is_legacy = 1 AND removed_by_batch IS NULL';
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
        $code = trim((string)($c['legacy_code'] ?? ''));
        if ($code === '') $code = (string)($c['client_name'] ?? '');
        $rows[] = ['code' => $code, 'values' => $vals];
    }

    $lastRow = 4 + count($rows);
    // Row 1 = the template's totals row, now in B..M (SUBTOTAL over each month).
    $r1 = '';
    foreach ($totals as $i => $t) $r1 .= pc_sum_cell(pc_xl_col($i + 2), $t);
    // Row 2 = title in B2, row 3 = spacer, row 4 = "buyers code" + JAN..DEC
    // headers — exact styles of the updated template.
    $r2 = pc_str_cell('B2', 2, 'YEAR ' . $year . ' PROJECTION');
    $r3 = pc_empty_cell('A3', 20);
    $r4 = pc_str_cell('A4', 21, 'buyers code');
    foreach (PC_MONTHS as $i => $m) {
        $col = pc_xl_col($i + 2);
        if ($i > 0) $r2 .= pc_empty_cell($col . '2', $i === 11 ? 4 : 3);
        $r3 .= pc_empty_cell($col . '3', $i === 0 ? 5 : ($i === 11 ? 7 : 6));
        $r4 .= pc_str_cell($col . '4', 8, $m);
    }

    $body = '';
    foreach ($rows as $n => $r) {
        $rowNo = 5 + $n;
        $line = pc_str_cell('A' . $rowNo, 11, $r['code']);
        foreach ($r['values'] as $i => $v) $line .= pc_num_cell(pc_xl_col($i + 2) . $rowNo, 11, $v);
        $body .= '<row r="' . $rowNo . '" spans="1:13" x14ac:dyDescent="0.3">' . $line . '</row>';
    }

    $x14ac = 'http://schemas.microsoft.com/office/spreadsheetml/2009/9/ac';
    $xr = 'http://schemas.microsoft.com/office/spreadsheetml/2015/revision3';
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
        . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
        . ' xmlns:x14ac="' . $x14ac . '" xmlns:xr="' . $xr . '">'
        . '<dimension ref="A1:M' . $lastRow . '"/>'
        . '<sheetViews><sheetView tabSelected="1" zoomScale="70" zoomScaleNormal="70" workbookViewId="0">'
        . '<pane ySplit="4" topLeftCell="A5" activePane="bottomLeft" state="frozen"/>'
        . '<selection pane="bottomLeft" activeCell="A5" sqref="A5"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="13.8" x14ac:dyDescent="0.3"/>'
        . gzuncompress(base64_decode(PC_COLS_B64))
        . '<sheetData>'
        . '<row r="1" spans="1:13" x14ac:dyDescent="0.3">' . $r1 . '</row>'
        . '<row r="2" spans="1:13" ht="18" x14ac:dyDescent="0.3">' . $r2 . '</row>'
        . '<row r="3" spans="1:13" ht="41.4" customHeight="1" x14ac:dyDescent="0.3">' . $r3 . '</row>'
        . '<row r="4" spans="1:13" ht="27.6" x14ac:dyDescent="0.3">' . $r4 . '</row>'
        . $body . '</sheetData>'
        . '<autoFilter ref="B4:M1392" xr:uid="{BD5A1F9C-ECCF-4EEE-9207-8BB216554EEB}"/>'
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

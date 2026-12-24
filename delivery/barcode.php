<?php
// Code 128 (subset B) barcodes as inline SVG, for printing client address
// barcodes that a handheld scanner can read back into delivery/label/. SVG keeps the bars sharp at any print
// resolution and needs no image library or outside service.

// Bar/space widths, in modules, of each Code 128 symbol value 0–105, then the
// stop pattern (106), which carries a final 2-module bar.
const CODE128_PATTERNS = [
    '212222','222122','222221','121223','121322','131222','122213','122312','132212','221213',
    '221312','231212','112232','122132','122231','113222','123122','123221','223211','221132',
    '221231','213212','223112','312131','311222','321122','321221','312212','322112','322211',
    '212123','212321','232121','111323','131123','131321','112313','132113','132311','211313',
    '231113','231311','112133','112331','132131','113123','113321','133121','313121','211331',
    '231131','213113','213311','213131','311123','311321','331121','312113','312311','332111',
    '314111','221411','431111','111224','111422','121124','121421','141122','141221','112214',
    '112412','122114','122411','142112','142211','241211','221114','413111','241112','134111',
    '111242','121142','121241','114212','124112','124211','411212','421112','421211','212141',
    '214121','412121','111143','111341','131141','114113','114311','411113','411311','113141',
    '114131','311141','411131','211412','211214','211232','2331112',
];

// The bar runs of $text as [x, width] pairs in modules, plus the total width
// including the 10-module quiet zone either side. Characters outside printable
// ASCII (subset B) are dropped.
function code128Bars(string $text): array {
    $values = [];
    foreach (str_split($text) as $ch) {
        $o = ord($ch);
        if ($o >= 32 && $o <= 126) $values[] = $o - 32;
    }
    $check = 104; // Start B
    foreach ($values as $i => $v) $check += ($i + 1) * $v;
    $symbols = array_merge([104], $values, [$check % 103, 106]);

    $quiet = 10;
    $x = $quiet;
    $bars = [];
    foreach ($symbols as $s) {
        foreach (str_split(CODE128_PATTERNS[$s]) as $i => $w) {
            if ($i % 2 === 0) $bars[] = [$x, (int)$w]; // even runs are bars
            $x += (int)$w;
        }
    }
    return ['bars' => $bars, 'width' => $x + $quiet];
}

// An <svg> of $text as a Code 128 barcode, $widthIn inches wide (quiet zones
// included) and $heightIn tall. The bars stretch with the width, so keep a
// module (width / modules) at about 0.012in or more for scanners to read it.
// A client's address barcode: "C" and the client id (C12), which the label
// station (delivery/label/) looks up to print that client's address label
// straight from the client list. Printed on the Delivery Order Form, the
// Packing & Delivery List and the OrderAhead barcode sheet, each with the
// "CLIENT #12" caption under it. The caption is also what the AI upload
// (process_upload.php) reads to tell whose order form a page is.
function deliveryClientBarcodeText(int $clientId): string {
    return 'C' . $clientId;
}

function deliveryClientBarcodeHtml(int $clientId, float $widthIn = 1.6, float $heightIn = 0.45): string {
    return '<div class="client-barcode">'
         . code128Svg(deliveryClientBarcodeText($clientId), $widthIn, $heightIn)
         . '<div class="client-barcode-cap">CLIENT #' . $clientId . '</div>'
         . '</div>';
}

// Styles for deliveryClientBarcodeHtml(), for a page's <style> block.
const DELIVERY_CLIENT_BARCODE_CSS = '
  .client-barcode { flex: 0 0 auto; display: flex; flex-direction: column; align-items: center; }
  .client-barcode-cap {
    margin-top: 3px; font-family: "Courier New", monospace; font-size: 11pt;
    font-weight: 800; letter-spacing: 1px; white-space: nowrap;
  }
  /* The client\'s delivery group, large and bold in a rounded box. */
  .group-box {
    flex: 0 0 auto; border: 3px solid #000; border-radius: 8px;
    padding: 0.04in 0.16in; font-size: 30pt; font-weight: 800; line-height: 1.05;
    white-space: nowrap;
  }
';

function code128Svg(string $text, float $widthIn = 1.8, float $heightIn = 0.45): string {
    $b = code128Bars($text);
    $rects = '';
    foreach ($b['bars'] as [$x, $w]) {
        $rects .= '<rect x="' . $x . '" y="0" width="' . $w . '" height="1"/>';
    }
    return '<svg class="barcode" xmlns="http://www.w3.org/2000/svg"'
         . ' viewBox="0 0 ' . $b['width'] . ' 1" preserveAspectRatio="none"'
         . ' shape-rendering="crispEdges"'
         . ' style="width:' . $widthIn . 'in; height:' . $heightIn . 'in; display:block;"'
         . ' role="img" aria-label="Barcode ' . htmlspecialchars($text) . '">'
         . '<g fill="#000">' . $rects . '</g></svg>';
}

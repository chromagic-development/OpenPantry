<?php
// Linear trend lines for report charts, shared by the Client Traffic and
// Impact reports.
//
// rptLinearFit() fits an ordinary least squares line y = m·x + b through a
// series and reports R² and the total change the line shows from its first
// point to its last. rptTrendChangeHtml() turns that change into the one-line
// "Trend: +4.1% total change in …" headline drawn above a chart; pages style it
// with the .trend-change rules (up = green, down = red).

// Round to about four significant figures for a formula: 0.052, 52.98, 123.4,
// 5679. Keeps small slopes readable without printing pound totals to the
// thousandth.
function rptFormulaNum(float $v): string {
    $a = abs($v);
    $dec = $a > 0 ? (int)min(3, max(0, 3 - floor(log10($a)))) : 3;
    return number_format($a, $dec, '.', '');
}

// $pts: [['x' => number, 'y' => number, ...], ...] sorted by x. Returns null
// with fewer than $minPoints points (two points always fit perfectly, R² = 1,
// which says nothing) or when every x is the same.
function rptLinearFit(array $pts, int $minPoints = 3): ?array {
    $n = count($pts);
    if ($n < max(2, $minPoints)) return null;
    $sx = $sy = $sxx = $sxy = 0.0;
    foreach ($pts as $p) {
        $sx += $p['x']; $sy += $p['y'];
        $sxx += $p['x'] * $p['x']; $sxy += $p['x'] * $p['y'];
    }
    $den = $n * $sxx - $sx * $sx;
    if ($den == 0) return null;
    $m = ($n * $sxy - $sx * $sy) / $den;
    $b = ($sy - $m * $sx) / $n;
    $meanY = $sy / $n;
    $ssTot = $ssRes = 0.0;
    foreach ($pts as $p) {
        $ssTot += ($p['y'] - $meanY) ** 2;
        $ssRes += ($p['y'] - ($m * $p['x'] + $b)) ** 2;
    }
    // The trend's value at the first and last point, and the total change
    // between them as a percentage of where it started.
    $x0 = $pts[0]['x'];
    $x1 = $pts[$n - 1]['x'];
    $yStart = $m * $x0 + $b;
    $yEnd   = $m * $x1 + $b;
    return [
        'm'       => $m,
        'b'       => $b,
        'r2'      => $ssTot > 0 ? 1 - $ssRes / $ssTot : 1.0,
        'x0'      => $x0,
        'x1'      => $x1,
        'yStart'  => $yStart,
        'yEnd'    => $yEnd,
        'pct'     => $yStart > 0 ? ($yEnd - $yStart) / $yStart * 100 : null,
        'formula' => 'y = ' . ($m < 0 ? '−' : '') . rptFormulaNum($m) . 'x '
                   . ($b < 0 ? '−' : '+') . ' ' . rptFormulaNum($b),
    ];
}

// One line of HTML for above a chart, e.g.
//   Trend: +10.9% total change in typical daily traffic
//          (53.0 → 58.8 adjusted clients a day, Apr 17 – Aug 7)
// $what: what changed; $unit: the units of y, after the numbers;
// $from / $to: labels for the first and last point; $dec: decimals for y.
function rptTrendChangeHtml(array $t, string $what, string $unit, string $from, string $to, int $dec = 1): string {
    if ($t['pct'] === null) return '';
    $pct = $t['pct'];
    $cls = abs($pct) < 0.05 ? 'flat' : ($pct > 0 ? 'up' : 'down');
    return '<div class="trend-change ' . $cls . '">Trend: <strong>'
         . ($pct >= 0 ? '+' : '−') . number_format(abs($pct), 1) . '%</strong> total change in '
         . htmlspecialchars($what)
         . ' <span>(' . number_format($t['yStart'], $dec) . ' → ' . number_format($t['yEnd'], $dec) . ' '
         . htmlspecialchars($unit) . ', ' . htmlspecialchars($from) . ' – ' . htmlspecialchars($to) . ')</span></div>';
}

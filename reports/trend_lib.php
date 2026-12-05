<?php
// Linear trend lines for report charts, shared by the Client Traffic and
// Impact reports.
//
// rptLinearFit() fits an ordinary least squares line y = m·x + b through a
// series and reports R², the total change the line shows from its first point
// to its last, and whether that slope is distinguishable from flat (a two-sided
// t-test on the slope, p < 0.05) with a 95% range on the total change.
// rptTrendChangeHtml() turns that into the "Trend: +4.1% total change in …"
// headline drawn above a chart, tagged "likely real" or "not distinguishable
// from flat"; pages style it with the .trend-change and .trend-sig rules.
//
// Why a significance test and not R²: R² is the share of the day-to-day
// scatter the line explains, and a slow, real trend under normal week-to-week
// swings always explains little of it. Whether the slope itself could be noise
// is a separate question, and the one the headline is answering.

define('RPT_SIG_LEVEL', 0.05);

// ln Γ(x) for x > 0 by the Lanczos approximation (g = 7, 9 terms; about 15
// significant digits). PHP has no lgamma() of its own.
function rptLogGamma(float $x): float {
    static $c = [0.99999999999980993, 676.5203681218851, -1259.1392167224028,
                 771.32342877765313, -176.61502916214059, 12.507343278686905,
                 -0.13857109526572012, 9.9843695780195716e-6, 1.5056327351493116e-7];
    if ($x < 0.5) return log(M_PI / abs(sin(M_PI * $x))) - rptLogGamma(1 - $x);  // reflection
    $x -= 1;
    $a = $c[0];
    $t = $x + 7.5;
    for ($i = 1; $i < 9; $i++) $a += $c[$i] / ($x + $i);
    return 0.5 * log(2 * M_PI) + ($x + 0.5) * log($t) - $t + log($a);
}

// Regularized incomplete beta I_x(a, b) by its continued fraction (Numerical
// Recipes' betacf), for the Student t distribution below.
function rptBetaCf(float $a, float $b, float $x): float {
    $qab = $a + $b; $qap = $a + 1; $qam = $a - 1;
    $c = 1.0; $d = 1 - $qab * $x / $qap;
    if (abs($d) < 1e-30) $d = 1e-30;
    $d = 1 / $d; $h = $d;
    for ($m = 1; $m <= 300; $m++) {
        $m2 = 2 * $m;
        $aa = $m * ($b - $m) * $x / (($qam + $m2) * ($a + $m2));
        $d = 1 + $aa * $d; if (abs($d) < 1e-30) $d = 1e-30;
        $c = 1 + $aa / $c; if (abs($c) < 1e-30) $c = 1e-30;
        $d = 1 / $d; $h *= $d * $c;
        $aa = -($a + $m) * ($qab + $m) * $x / (($a + $m2) * ($qap + $m2));
        $d = 1 + $aa * $d; if (abs($d) < 1e-30) $d = 1e-30;
        $c = 1 + $aa / $c; if (abs($c) < 1e-30) $c = 1e-30;
        $d = 1 / $d; $del = $d * $c; $h *= $del;
        if (abs($del - 1) < 1e-12) break;
    }
    return $h;
}
function rptIncBeta(float $a, float $b, float $x): float {
    if ($x <= 0) return 0.0;
    if ($x >= 1) return 1.0;
    $bt = exp(rptLogGamma($a + $b) - rptLogGamma($a) - rptLogGamma($b) + $a * log($x) + $b * log(1 - $x));
    return $x < ($a + 1) / ($a + $b + 2)
        ? $bt * rptBetaCf($a, $b, $x) / $a
        : 1 - $bt * rptBetaCf($b, $a, 1 - $x) / $b;
}

// Two-sided p-value of a t statistic with $df degrees of freedom.
function rptTwoSidedP(float $t, float $df): float {
    return rptIncBeta($df / 2, 0.5, $df / ($df + $t * $t));
}

// The t value with two-sided p = $p (1.96-ish for large df, 12.7 at df = 1),
// by bisection: rptTwoSidedP falls steadily as t grows.
function rptTCritical(float $df, float $p = RPT_SIG_LEVEL): float {
    $lo = 0.0; $hi = 1000.0;
    for ($i = 0; $i < 100; $i++) {
        $mid = ($lo + $hi) / 2;
        if (rptTwoSidedP($mid, $df) > $p) $lo = $mid; else $hi = $mid;
    }
    return ($lo + $hi) / 2;
}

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
// $extraParams: values estimated from the same data before the fit (the
// weekday averages behind a weekday-adjusted series), each costing one degree
// of freedom in the significance test.
function rptLinearFit(array $pts, int $minPoints = 3, int $extraParams = 0): ?array {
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

    // Slope significance: t = m / SE(m), SE(m)² = (residual variance) / Σ(x − x̄)².
    // The 95% range on the total change is the slope's 95% interval carried
    // across the same span, as a percentage of the line's starting value.
    $df  = $n - 2 - $extraParams;
    $sxxC = $sxx - $sx * $sx / $n;
    $p = $se = $pctLo = $pctHi = null;
    if ($df >= 1 && $sxxC > 0) {
        $se = sqrt($ssRes / $df / $sxxC);
        if ($se > 0) {
            $p = rptTwoSidedP(abs($m / $se), $df);
            if ($yStart > 0) {
                $half  = rptTCritical($df) * $se * ($x1 - $x0);
                $delta = $m * ($x1 - $x0);
                $pctLo = ($delta - $half) / $yStart * 100;
                $pctHi = ($delta + $half) / $yStart * 100;
            }
        } else {
            $p = $m != 0 ? 0.0 : 1.0;   // a perfect fit: no scatter at all
        }
    }
    return [
        'm'       => $m,
        'b'       => $b,
        'r2'      => $ssTot > 0 ? 1 - $ssRes / $ssTot : 1.0,
        'x0'      => $x0,
        'x1'      => $x1,
        'yStart'  => $yStart,
        'yEnd'    => $yEnd,
        'pct'     => $yStart > 0 ? ($yEnd - $yStart) / $yStart * 100 : null,
        'se'      => $se,
        'df'      => $df,
        'p'       => $p,
        'sig'     => $p !== null && $p < RPT_SIG_LEVEL,
        'pctLo'   => $pctLo,
        'pctHi'   => $pctHi,
        'formula' => 'y = ' . ($m < 0 ? '−' : '') . rptFormulaNum($m) . 'x '
                   . ($b < 0 ? '−' : '+') . ' ' . rptFormulaNum($b),
    ];
}

// "p = 0.024", or "p < 0.001" for the tiny ones; '' when untestable.
function rptPText(array $t): string {
    if ($t['p'] === null) return '';
    return $t['p'] < 0.001 ? 'p < 0.001' : 'p = ' . number_format($t['p'], 3);
}

function rptSignedPct(float $v): string {
    return ($v < 0 ? '−' : '+') . number_format(abs($v), 1) . '%';
}

// The headline above a chart, e.g.
//   Trend: +18.2% total change in typical daily traffic  [likely real]
//     95% range +3.1% to +33.4% · 41.3 → 48.8 clients a day, Apr 3 – Dec 4
// A trend that could be noise gets a grey percentage and "not
// distinguishable from flat" instead, so a +14% that may be nothing doesn't
// read with the same confidence as one that isn't.
// $what: what changed; $unit: the units of y, after the numbers;
// $from / $to: labels for the first and last point; $dec: decimals for y.
function rptTrendChangeHtml(array $t, string $what, string $unit, string $from, string $to, int $dec = 1): string {
    if ($t['pct'] === null) return '';
    $pct = $t['pct'];
    $cls = !$t['sig'] || abs($pct) < 0.05 ? 'flat' : ($pct > 0 ? 'up' : 'down');
    $tag = $t['p'] === null ? ''
         : ($t['sig']
            ? ' <span class="trend-sig yes" title="A slope this steep would turn up by chance less than 1 time in 20 if the real trend were flat (' . rptPText($t) . ').">likely real</span>'
            : ' <span class="trend-sig no" title="A slope this size could easily be chance variation around a flat trend (' . rptPText($t) . ').">not distinguishable from flat</span>');
    $range = $t['pctLo'] !== null
           ? '95% range ' . rptSignedPct($t['pctLo']) . ' to ' . rptSignedPct($t['pctHi']) . ' · '
           : '';
    return '<div class="trend-change ' . $cls . '">Trend: <strong>' . rptSignedPct($pct) . '</strong> total change in '
         . htmlspecialchars($what) . $tag
         . '<span class="trend-detail">' . $range
         . number_format($t['yStart'], $dec) . ' → ' . number_format($t['yEnd'], $dec) . ' '
         . htmlspecialchars($unit) . ', ' . htmlspecialchars($from) . ' – ' . htmlspecialchars($to) . '</span></div>';
}

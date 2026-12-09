<?php
/** @var array $r resultado de euro_analyze() */
$n = fn(int|float $v, int $d = 0) => number_format((float) $v, $d, '.', ',');
$pv = fn(float $p) => $p < 0.001 ? '&lt;0.001' : number_format($p, 3);
$date = fn(string $d) => date('j M Y', strtotime($d));
$ball = fn(int $v, bool $star = false) => '<span class="ball' . ($star ? ' star' : '') . '">' . $v . '</span>';
$mc = $r['montecarlo'];
$sig = $r['bias']['significant_tests'];

/**
 * Gráfico de barras em SVG. $bars: rótulo => valor; $ref: linha de referência (esperado); $band: ± à volta dela.
 * $marks: rótulos a destacar; $signed: barras a partir do zero (autocorrelação).
 */
$barChart = function (array $bars, ?float $ref = null, float $band = 0, array $marks = [], bool $signed = false, ?float $bound = null, string $label = ''): string {
    $W = 720; $H = 200; $pad = 24; $count = count($bars);
    $vals = array_values($bars);
    $max = max(array_merge(array_map('abs', $vals), [$ref + $band, $bound ?? 0])) * 1.08 ?: 1;
    $min = $signed ? -$max : 0;
    $y = fn(float $v) => $pad + ($H - 2 * $pad) * (1 - ($v - $min) / ($max - $min));
    $bw = ($W - 8) / $count;
    $svg = '<svg class="chart" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . e($label) . '">';
    if ($ref !== null && $band > 0) {
        $svg .= '<rect class="band" x="0" width="' . $W . '" y="' . round($y($ref + $band), 1) . '" height="' . round($y($ref - $band) - $y($ref + $band), 1) . '"/>';
    }
    if ($bound !== null) {
        $svg .= '<rect class="band" x="0" width="' . $W . '" y="' . round($y($bound), 1) . '" height="' . round($y(-$bound) - $y($bound), 1) . '"/>';
    }
    $i = 0;
    foreach ($bars as $k => $v) {
        $x = 4 + $i * $bw;
        $top = $signed ? min($y($v), $y(0)) : $y($v);
        $h = $signed ? abs($y($v) - $y(0)) : $y(0) - $y($v);
        $cls = in_array($k, $marks, true) ? 'bar mark' : 'bar';
        $svg .= '<rect class="' . $cls . '" x="' . round($x + $bw * 0.12, 1) . '" y="' . round($top, 1) . '" width="' . round($bw * 0.76, 1)
            . '" height="' . round(max($h, 0.5), 1) . '"><title>' . e((string) $k) . ': ' . e((string) $v) . '</title></rect>';
        if ($count <= 20 || $i % 5 === 0 || $k === array_key_last($bars)) {
            $svg .= '<text x="' . round($x + $bw / 2, 1) . '" y="' . ($H - 6) . '" text-anchor="middle">' . e((string) $k) . '</text>';
        }
        $i++;
    }
    if ($ref !== null) {
        $svg .= '<line class="ref" x1="0" x2="' . $W . '" y1="' . round($y($ref), 1) . '" y2="' . round($y($ref), 1) . '"/>';
    }
    if ($signed) {
        $svg .= '<line class="axis" x1="0" x2="' . $W . '" y1="' . round($y(0), 1) . '" y2="' . round($y(0), 1) . '"/>';
    }
    return $svg . '</svg>';
};

/** Histograma Monte Carlo com o valor real assinalado. */
$mcChart = function (array $s, string $label): string {
    $h = $s['hist'];
    $W = 320; $H = 110; $max = max($h['bins']) ?: 1; $bw = $W / count($h['bins']);
    $svg = '<svg class="chart mini" viewBox="0 0 ' . $W . ' ' . ($H + 16) . '" role="img" aria-label="' . e($label) . '">';
    foreach ($h['bins'] as $i => $c) {
        $bh = $c / $max * ($H - 6);
        $svg .= '<rect class="bar' . ($i === $h['obs_bin'] ? ' mark' : '') . '" x="' . round($i * $bw + 1, 1) . '" y="' . round($H - $bh, 1)
            . '" width="' . round($bw - 2, 1) . '" height="' . round(max($bh, 0.5), 1) . '"/>';
    }
    $fmt = fn($v) => is_float($v) && floor($v) != $v ? number_format($v, 2) : (string) $v;
    $svg .= '<text x="0" y="' . ($H + 13) . '">' . $fmt($h['lo']) . '</text><text x="' . $W . '" y="' . ($H + 13) . '" text-anchor="end">' . $fmt($h['hi']) . '</text>';
    return $svg . '</svg>';
};

$nums = array_map(fn($f) => $f['count'], $r['freq']['nums']);
$stars = array_map(fn($f) => $f['count'], $r['freq']['stars']);
arsort($nums);
$hot = array_slice(array_keys($nums), 0, 5);
$cold = array_slice(array_keys($nums), -5);
ksort($nums);
?>
<article class="euro">
    <header class="wrap-wide page-head">
        <p class="crumbs"><a href="/">Home</a> / Euromilhões</p>
        <h1>Euromilhões statistics</h1>
        <p class="lead muted">Every draw since <?= $date($r['first_date']) ?> — <?= $n($r['draws']) ?> draws — put through ten families of
            statistical tests and compared with <?= $n($r['simulated_draws']) ?> simulated draws. Is the machine as random as it should be?</p>
    </header>

    <section class="wrap-wide euro-top">
        <div class="card verdict <?= $sig ? 'alert' : 'ok' ?>">
            <p class="eyebrow">Verdict</p>
            <?php if ($sig === 0): ?>
                <h2>No statistically significant bias</h2>
                <p>None of the <?= count($r['tests']) ?> tests in the battery rejects randomness after Holm–Bonferroni correction (α = 0.05).
                    Small deviations exist, as they always do in random data, but they stay within what chance produces.</p>
            <?php else: ?>
                <h2><?= $sig ?> test<?= $sig > 1 ? 's' : '' ?> flag a possible bias</h2>
                <p>After Holm–Bonferroni correction (α = 0.05), <?= $sig ?> of <?= count($r['tests']) ?> tests reject randomness. See the
                    <a href="#bias">bias section</a>. A significant result is a signal to look closer, not proof that draws are predictable.</p>
            <?php endif; ?>
        </div>
        <div class="card">
            <p class="eyebrow">Latest draw · <?= $date($r['last']['date']) ?></p>
            <p class="balls"><?php foreach ($r['last']['nums'] as $b) echo $ball($b); ?><?php foreach ($r['last']['stars'] as $b) echo $ball($b, true); ?></p>
            <p class="muted small">Data: <a href="https://github.com/LDinisPT/euromilhoes-api" target="_blank" rel="noopener">euromilhoes-api</a>.
                Analysis updated <?= e(date('j M Y, H:i', strtotime($r['generated_at']))) ?>.</p>
        </div>
    </section>

    <nav class="wrap-wide euro-toc" aria-label="Sections">
        <a href="#frequency">Frequency</a><a href="#correlation">Correlations</a><a href="#pairs">Pairs &amp; trios</a>
        <a href="#gaps">Gaps</a><a href="#repeats">Repeats</a><a href="#entropy">Entropy</a><a href="#chi2">χ² uniformity</a>
        <a href="#autocorr">Autocorrelation</a><a href="#montecarlo">Monte Carlo</a><a href="#bias">Bias</a><a href="#terrain">Impact terrain</a><a href="#keymap">Key map</a><a href="#ml">Machine learning</a>
    </nav>

    <section class="wrap-wide euro-sec" id="frequency">
        <h2><span>01</span> Frequency of numbers and stars</h2>
        <p class="muted">Each number should come out in 1 of every 10 draws: <?= $n($r['freq']['expected_num'], 1) ?> times so far. The line is that
            expectation; the shaded band is the 95% range for a single number. Hot numbers are highlighted.</p>
        <?= $barChart($nums, $r['freq']['expected_num'], $r['freq']['band_num'], $hot, label: 'Times each number was drawn') ?>
        <div class="euro-grid">
            <div><h3>Hottest</h3><p class="balls"><?php foreach ($hot as $b) echo $ball($b) . '<small>' . $nums[$b] . '×</small>'; ?></p></div>
            <div><h3>Coldest</h3><p class="balls"><?php foreach (array_reverse($cold) as $b) echo $ball($b) . '<small>' . $nums[$b] . '×</small>'; ?></p></div>
        </div>
        <h3>Stars (1–12, since <?= $date($r['star_from']) ?>, <?= $n($r['star_draws']) ?> draws)</h3>
        <p class="muted">Stars were 1–9 until 2011 and 1–11 until September 2016, so only the current 12-star period is comparable.</p>
        <?= $barChart($stars, $r['freq']['expected_star'], $r['freq']['band_star'], label: 'Times each star was drawn') ?>
    </section>

    <section class="wrap-wide euro-sec" id="correlation">
        <h2><span>02</span> Correlations between numbers</h2>
        <p class="muted">Phi coefficient between the presence of every pair of numbers (<?= $n($r['correlation']['pairs']) ?> pairs). Because five
            balls are drawn without replacement, the expected value is slightly negative (<?= $r['correlation']['expected_phi'] ?>).
            Map: green = drawn together more often than chance, red = less often; only |z| ≥ 1 is coloured.</p>
        <div class="euro-grid">
            <svg class="heat" viewBox="0 0 510 510" role="img" aria-label="Correlation heatmap of numbers 1 to 50">
                <rect class="heat-bg" x="10" y="10" width="500" height="500"/>
                <?php foreach ($r['correlation']['heat'] as $a => $row): foreach ($row as $b => $z): if (abs($z) < 1) continue; ?>
                    <rect class="<?= $z > 0 ? 'pos' : 'neg' ?>" x="<?= 10 + ($b - 1) * 10 ?>" y="<?= 10 + ($a - 1) * 10 ?>" width="10" height="10"
                          fill-opacity="<?= round(min(1, abs($z) / 3.5), 2) ?>"><title><?= $a ?> &amp; <?= $b ?>: z = <?= $z ?></title></rect>
                <?php endforeach; endforeach; ?>
                <?php for ($i = 10; $i <= 50; $i += 10): ?>
                    <text x="<?= $i * 10 + 5 ?>" y="8" text-anchor="middle"><?= $i ?></text><text x="8" y="<?= $i * 10 + 8 ?>" text-anchor="end"><?= $i ?></text>
                <?php endfor; ?>
            </svg>
            <div>
                <p><strong><?= $r['correlation']['strong'] ?></strong> pairs have |z| &gt; 3; pure chance predicts about
                    <?= $r['correlation']['strong_expected'] ?>.</p>
                <table class="euro-table">
                    <tr><th>Most attracted</th><th>φ</th><th>z</th></tr>
                    <?php foreach (array_slice($r['correlation']['top'], 0, 5) as $c): ?>
                        <tr><td><?= $c['a'] ?> &amp; <?= $c['b'] ?></td><td><?= $c['phi'] ?></td><td><?= $c['z'] ?></td></tr>
                    <?php endforeach; ?>
                    <tr><th>Most repelled</th><th>φ</th><th>z</th></tr>
                    <?php foreach (array_slice($r['correlation']['bottom'], 0, 5) as $c): ?>
                        <tr><td><?= $c['a'] ?> &amp; <?= $c['b'] ?></td><td><?= $c['phi'] ?></td><td><?= $c['z'] ?></td></tr>
                    <?php endforeach; ?>
                </table>
            </div>
        </div>
    </section>

    <section class="wrap-wide euro-sec" id="pairs">
        <h2><span>03</span> Pairs and trios</h2>
        <div class="euro-grid">
            <div>
                <p class="muted">A given pair is expected <?= $r['pairs']['expected'] ?> times. <?= $r['pairs']['never'] ?> pairs have never come out together.</p>
                <table class="euro-table">
                    <tr><th>Pair</th><th>Times</th></tr>
                    <?php foreach ($r['pairs']['top'] as $p): ?>
                        <tr><td class="balls"><?= implode('', array_map($ball, $p['nums'])) ?></td><td><?= $p['count'] ?></td></tr>
                    <?php endforeach; ?>
                </table>
                <p class="muted small">Monte Carlo: the most frequent pair in a random history comes out
                    <?= $mc['max_pair']['p5'] ?>–<?= $mc['max_pair']['p95'] ?> times (95%); here <?= $mc['max_pair']['observed'] ?>.</p>
            </div>
            <div>
                <p class="muted">A given trio is expected <?= $r['trios']['expected'] ?> times; <?= $n($r['trios']['distinct']) ?> of the
                    <?= $n($r['trios']['possible']) ?> possible trios have appeared.</p>
                <table class="euro-table">
                    <tr><th>Trio</th><th>Times</th></tr>
                    <?php foreach ($r['trios']['top'] as $p): ?>
                        <tr><td class="balls"><?= implode('', array_map($ball, $p['nums'])) ?></td><td><?= $p['count'] ?></td></tr>
                    <?php endforeach; ?>
                </table>
                <p class="muted small">Monte Carlo 95% range for the top trio: <?= $mc['max_trio']['p5'] ?>–<?= $mc['max_trio']['p95'] ?>.</p>
            </div>
        </div>
    </section>

    <section class="wrap-wide euro-sec" id="gaps">
        <h2><span>04</span> Gaps between appearances</h2>
        <p class="muted">The number of draws between two appearances of a number should follow a geometric law with mean
            <?= $r['gaps']['expected_mean'] ?>. Bars: observed gaps (30 = 30 or more); line: expected. χ² = <?= $r['gaps']['chi2'] ?>.</p>
        <?php $gh = $r['gaps']['hist']; ?>
        <svg class="chart" viewBox="0 0 720 200" role="img" aria-label="Distribution of gaps">
            <?php $gmax = max(array_merge(array_column($gh, 'observed'), array_column($gh, 'expected'))) * 1.08; $bw = 712 / count($gh); $pts = [];
            foreach (array_values($gh) as $i => $g):
                $x = 4 + $i * $bw; $h = $g['observed'] / $gmax * 152; $pts[] = round($x + $bw / 2, 1) . ',' . round(176 - $g['expected'] / $gmax * 152, 1); ?>
                <rect class="bar" x="<?= round($x + $bw * 0.12, 1) ?>" y="<?= round(176 - $h, 1) ?>" width="<?= round($bw * 0.76, 1) ?>" height="<?= round($h, 1) ?>"><title>gap <?= $i + 1 ?>: <?= $g['observed'] ?> (expected <?= $g['expected'] ?>)</title></rect>
                <?php if ($i % 5 === 0 || $i === count($gh) - 1): ?><text x="<?= round($x + $bw / 2, 1) ?>" y="194" text-anchor="middle"><?= $i + 1 ?></text><?php endif; ?>
            <?php endforeach; ?>
            <polyline class="ref" points="<?= implode(' ', $pts) ?>"/>
        </svg>
        <details>
            <summary>Gaps for every number</summary>
            <table class="euro-table cols">
                <tr><th>No.</th><th>Draws since last</th><th>Mean gap</th><th>Longest gap</th></tr>
                <?php foreach ($r['gaps']['numbers'] as $num => $g): ?>
                    <tr><td><?= $ball((int) $num) ?></td><td><?= $g['current'] ?></td><td><?= $g['mean'] ?></td><td><?= $g['max'] ?></td></tr>
                <?php endforeach; ?>
            </table>
        </details>
    </section>

    <section class="wrap-wide euro-sec" id="repeats">
        <h2><span>05</span> Repeated keys</h2>
        <div class="euro-grid">
            <div>
                <p><strong><?= count($r['repeats']['full']) ?></strong> complete keys (5 numbers + 2 stars) have ever repeated, and
                    <strong><?= $r['repeats']['quints'] ?></strong> sets of 5 numbers. With 2 118 760 possible sets of numbers, a repeat in
                    <?= $n($r['draws']) ?> draws would be a coincidence (Monte Carlo average: <?= $mc['quint_repeats']['mean'] ?>).</p>
                <p><strong><?= $r['repeats']['quad_combos'] ?></strong> groups of 4 numbers came out more than once
                    (simulated 95% range of repeats: <?= $mc['quad_repeats']['p5'] ?>–<?= $mc['quad_repeats']['p95'] ?>, observed <?= $mc['quad_repeats']['observed'] ?>).</p>
                <?php if ($r['repeats']['quads']): ?>
                    <table class="euro-table">
                        <tr><th>Four numbers</th><th>Times</th></tr>
                        <?php foreach (array_slice($r['repeats']['quads'], 0, 6) as $q): ?>
                            <tr><td class="balls"><?= implode('', array_map($ball, $q['nums'])) ?></td><td><?= $q['count'] ?></td></tr>
                        <?php endforeach; ?>
                    </table>
                <?php endif; ?>
            </div>
            <div>
                <p class="muted">Numbers carried over from the previous draw. On average <?= $r['repeats']['overlap_mean'] ?>
                    (expected <?= $r['repeats']['overlap_expected'] ?>).</p>
                <table class="euro-table">
                    <tr><th>Shared with previous draw</th><th>Observed</th><th>Expected</th></tr>
                    <?php foreach ($r['repeats']['overlap'] as $o): ?>
                        <tr><td><?= $o['shared'] ?></td><td><?= $o['observed'] ?></td><td><?= $o['expected'] ?></td></tr>
                    <?php endforeach; ?>
                </table>
            </div>
        </div>
    </section>

    <section class="wrap-wide euro-sec" id="entropy">
        <h2><span>06</span> Entropy and quality of randomness</h2>
        <?php $en = $r['entropy']; ?>
        <div class="euro-kpis">
            <div class="card"><b><?= $en['nums'] ?></b><span>bits — entropy of numbers (max <?= $en['nums_max'] ?>,
                <?= $n($en['nums'] / $en['nums_max'] * 100, 3) ?>%)</span></div>
            <div class="card"><b><?= $en['stars'] ?></b><span>bits — entropy of stars (max <?= $en['stars_max'] ?>,
                <?= $n($en['stars'] / $en['stars_max'] * 100, 3) ?>%)</span></div>
            <div class="card"><b><?= $en['runs'] ?></b><span>runs of the sum above/below its median (expected <?= $en['runs_expected'] ?>, z = <?= $en['runs_z'] ?>)</span></div>
        </div>
        <p class="muted">Shannon entropy measures how evenly the balls are spread; a perfectly uniform history reaches the maximum. Finite
            samples always fall a little short, so the fair comparison is with simulated histories: lower-tail p = <?= $pv($mc['entropy_nums']['p_lower']) ?>.
            The runs test checks that high and low draws alternate as often as chance predicts.</p>
    </section>

    <section class="wrap-wide euro-sec" id="chi2">
        <h2><span>07</span> Uniformity: chi-square tests</h2>
        <?php $t = array_column($r['tests'], null, 'id'); ?>
        <table class="euro-table">
            <tr><th>Test</th><th>χ²</th><th>df</th><th>p-value</th></tr>
            <tr><td>Numbers 1–50</td><td><?= $n($t['chi2_nums']['stat'], 2) ?></td><td>49</td><td><?= $pv($t['chi2_nums']['p']) ?></td></tr>
            <tr><td>Stars 1–12</td><td><?= $n($t['chi2_stars']['stat'], 2) ?></td><td>11</td><td><?= $pv($t['chi2_stars']['p']) ?></td></tr>
            <tr><td>Gap distribution</td><td><?= $n($t['gaps']['stat'], 2) ?></td><td>29</td><td><?= $pv($t['gaps']['p']) ?></td></tr>
            <tr><td>Carry-over from previous draw</td><td><?= $n($t['overlap']['stat'], 2) ?></td><td>3</td><td><?= $pv($t['overlap']['p']) ?></td></tr>
        </table>
        <p class="muted small">The χ² for numbers and stars is scaled by (K−1)/(K−k) because the balls of one draw are taken without replacement;
            the Monte Carlo below confirms the reference distribution.</p>
    </section>

    <section class="wrap-wide euro-sec" id="autocorr">
        <h2><span>08</span> Temporal autocorrelation</h2>
        <p class="muted">Does a draw say anything about the next ones? Autocorrelation of the sum of the five numbers for lags 1–20. Bars inside
            the shaded band (±<?= $r['autocorr']['bound'] ?>) are indistinguishable from zero. Ljung–Box Q(20) = <?= $r['autocorr']['ljung_box'] ?>,
            p = <?= $pv($t['ljung_box']['p']) ?>.</p>
        <?= $barChart($r['autocorr']['sum'], signed: true, bound: $r['autocorr']['bound'], label: 'Autocorrelation of the draw sum by lag') ?>
        <p class="muted">Average autocorrelation of the presence of each number (lags 1–10; band ±<?= $r['autocorr']['presence_bound'] ?>):</p>
        <?= $barChart($r['autocorr']['presence'], signed: true, bound: $r['autocorr']['presence_bound'], label: 'Average autocorrelation of number presence by lag') ?>
    </section>

    <section class="wrap-wide euro-sec" id="montecarlo">
        <h2><span>09</span> Monte Carlo comparison</h2>
        <p class="muted"><?= $n($r['sims']) ?> random histories of the same length (<?= $n($r['simulated_draws']) ?> simulated draws) give the
            distribution each statistic should have if the draw is fair. Highlighted bar = the real value.</p>
        <div class="euro-mc">
            <?php foreach (['chi2_nums' => 'χ² of numbers', 'entropy_nums' => 'Entropy of numbers', 'max_pair' => 'Most frequent pair',
                               'quad_repeats' => 'Repeated groups of 4', 'overlap_mean' => 'Carry-over per draw', 'ljung_box' => 'Ljung–Box Q(20)'] as $k => $label): ?>
                <figure>
                    <?= $mcChart($mc[$k], $label) ?>
                    <figcaption><strong><?= $label ?></strong> — real <?= $mc[$k]['observed'] ?>, simulated mean <?= $mc[$k]['mean'] ?></figcaption>
                </figure>
            <?php endforeach; ?>
        </div>
        <table class="euro-table">
            <tr><th>Statistic</th><th>Real</th><th>Simulated 95% range</th><th>Share of simulations ≥ real</th></tr>
            <?php foreach (['chi2_nums' => 'χ² numbers', 'chi2_stars' => 'χ² stars', 'entropy_nums' => 'Entropy numbers', 'entropy_stars' => 'Entropy stars',
                               'max_count' => 'Hottest number', 'min_count' => 'Coldest number', 'max_pair' => 'Top pair', 'max_trio' => 'Top trio',
                               'quad_repeats' => 'Repeated groups of 4', 'quint_repeats' => 'Repeated sets of 5', 'overlap_mean' => 'Carry-over per draw',
                               'ljung_box' => 'Ljung–Box Q(20)'] as $k => $label): ?>
                <tr><td><?= $label ?></td><td><?= $mc[$k]['observed'] ?></td><td><?= $mc[$k]['p5'] ?> – <?= $mc[$k]['p95'] ?></td>
                    <td><?= $n($mc[$k]['p_upper'] * 100, 1) ?>%</td></tr>
            <?php endforeach; ?>
        </table>
    </section>

    <section class="wrap-wide euro-sec" id="bias">
        <h2><span>10</span> Detecting significant bias</h2>
        <p class="muted">Running many tests guarantees some low p-values by luck. The Holm–Bonferroni method controls that: a test only counts as
            significant if it survives a threshold that tightens with the number of tests.</p>
        <table class="euro-table">
            <tr><th>Test</th><th>Statistic</th><th>p-value</th><th>Result</th></tr>
            <?php foreach ($r['tests'] as $test): ?>
                <tr><td><?= e($test['name']) ?></td><td><?= $test['stat'] ?></td><td><?= $pv($test['p']) ?></td>
                    <td><?= $test['significant'] ? '<strong class="flag">Significant</strong>' : 'Consistent with chance' ?></td></tr>
            <?php endforeach; ?>
        </table>
        <p>Individual numbers outside the Bonferroni limit (p &lt; 0.001):
            <?= $r['bias']['numbers'] ? implode('', array_map($ball, $r['bias']['numbers'])) : '<strong>none</strong>' ?>.
            Stars (p &lt; 0.0042): <?= $r['bias']['stars'] ? implode('', array_map(fn($s) => $ball($s, true), $r['bias']['stars'])) : '<strong>none</strong>' ?>.</p>
        <p class="note">Lottery draws are independent: past results do not change the odds of any future key (1 in 139 838 160 for the jackpot).
            This page is a statistics exercise, not betting advice. Play responsibly.</p>
    </section>

    <?php if ($tr = $r['terrain'] ?? null): $tn = $tr['nums']; $ts = $tr['stars'];
        $hypN = $tn['hypothesis']; $hypS = $ts['hypothesis'];
        /** Histograma dos raios: barras = sorteios reais, linha = média de histórias aleatórias. */
        $radChart = function (array $h, string $label): string {
            $W = 480; $H = 150; $pad = 22; $n = count($h['real']);
            $top = max(array_merge($h['real'], $h['random'])) * 1.1 ?: 1;
            $bw = ($W - 8) / $n;
            $svg = '<svg class="chart" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . e($label) . '">';
            $pts = [];
            foreach ($h['real'] as $i => $v) {
                $bh = $v / $top * ($H - $pad - 6);
                $svg .= '<rect class="bar" x="' . round(5 + $i * $bw, 1) . '" y="' . round($H - $pad - $bh, 1) . '" width="' . round($bw - 2, 1) . '" height="' . round(max($bh, 0.5), 1) . '"/>';
                $pts[] = round(4 + $i * $bw + $bw / 2, 1) . ',' . round($H - $pad - $h['random'][$i] / $top * ($H - $pad - 6), 1);
                if ($i % max(1, intdiv($n, 7)) === 0) {
                    $svg .= '<text x="' . round(4 + $i * $bw + $bw / 2, 1) . '" y="' . ($H - 6) . '" text-anchor="middle">' . ($i * $h['bin']) . ($i === $n - 1 ? '+' : '') . '</text>';
                }
            }
            return $svg . '<polyline class="ref" points="' . implode(' ', $pts) . '"/></svg>';
        };
        $hyper = fn(int $k, int $K, int $size) => euro_comb($size, $k) * euro_comb($K - $size, $size - $k) / euro_comb($K, $size);
        ?>
    <section class="wrap-wide euro-sec terrain-section" id="terrain" data-src="<?= EURO_PATH ?>/draws.json" data-maps="<?= EURO_PATH ?>/maps.json">
        <h2><span>11</span> Impact terrain — like the Moon</h2>
        <p class="muted">Every key is turned into points on a map. For the numbers, each ordered pair of balls (a, b) is a point on a 50×50
            ground (20 points per draw). For the stars, (s1, s2) is a point on a 12×12 ground. Each draw strikes the ground at those points.
            The crater radius is the <strong>minimum distance between the current key and the previous one</strong>: keys landing close
            to the last one leave pinpricks, and keys that jump far away blast wide craters. Two decades of draws sculpt the landscape below.</p>
        <p class="terrain-status muted">Loading draws…</p>
        <div class="terrain-body" hidden>
            <div class="terrain-controls">
                <button type="button" class="button terrain-play">▶ Replay</button>
                <input type="range" class="terrain-slider" min="0" max="1" value="1" aria-label="Number of draws applied">
                <label>Speed <select class="terrain-speed"><option value="1">1 draw/frame</option><option value="3" selected>3 draws/frame</option><option value="12">12 draws/frame</option></select></label>
                <label>View <select class="terrain-view"><option value="relief">Relief</option><option value="hits">Hit count</option><option value="landing">Calm vs expected</option></select></label>
                <label>History <select class="terrain-source"><option value="real">Real draws</option><option value="random">Random draws</option></select></label>
                <button type="button" class="terrain-reroll" title="Generate another random history">↻ New random</button>
            </div>
            <p class="terrain-info"></p>
            <div class="terrain-maps">
                <figure>
                    <canvas data-map="nums" aria-label="Impact terrain of the numbers, 50 by 50"></canvas>
                    <figcaption><strong>Numbers</strong>: x = one ball, y = another (mirrored across the diagonal, which no key can hit).</figcaption>
                </figure>
                <figure>
                    <canvas data-map="stars" aria-label="Impact terrain of the stars, 12 by 12"></canvas>
                    <figcaption><strong>Stars</strong>: x = one star, y = the other (since <?= $date($r['star_from']) ?>).</figcaption>
                </figure>
            </div>
            <div class="mykeys">
                <h3>Your keys: strike out their pairs</h3>
                <p class="muted">Type the 2 or 3 keys you usually play, one per line (five numbers, then <code>+</code> and the two stars).
                    Their pairs are struck out on all four maps as “excluded by you”, and the page checks the idea against every past draw.
                    The keys stay in this browser only.</p>
                <textarea class="mykeys-input" rows="3" spellcheck="false" placeholder="3 12 19 27 44 + 2 9&#10;5 8 21 33 47 + 4 11" aria-label="Your keys, one per line"></textarea>
                <p class="mykeys-error" hidden></p>
                <div class="mykeys-result"></div>
            </div>
        </div>

        <h3>Landing sites: the calmest ground</h3>
        <p class="muted">The edges of the map always collect fewer craters (half of each crater falls outside), so raw depth would just point
            at numbers 1, 2, 49 and 50. Calm is therefore measured <em>against the terrain expected by chance</em> (the average of 20 random
            histories): a landing site is ground that was hit <em>less than it should have been</em>. The keys below are the best of all
            2,118,760 combinations of five numbers, with at most three numbers in common between them.</p>
        <div class="euro-grid">
            <table class="euro-table">
                <tr><th>Calmest keys</th><th>Calm score</th></tr>
                <?php foreach ($tn['landing'] as $i => $k): ?>
                    <tr><td class="balls"><?= implode('', array_map($ball, $k['nums'])) ?><?= isset($ts['landing'][$i]) ? implode('', array_map(fn($s) => $ball($s, true), $ts['landing'][$i]['stars'])) : '' ?></td>
                        <td><?= $n($k['score'], 0) ?></td></tr>
                <?php endforeach; ?>
            </table>
            <div>
                <p><strong>Calmest numbers:</strong></p>
                <p class="balls"><?php foreach (array_keys($tn['calm_numbers']) as $b) echo $ball((int) $b); ?></p>
                <p><strong>Most bombarded numbers:</strong></p>
                <p class="balls"><?php foreach (array_keys($tn['impacted_numbers']) as $b) echo $ball((int) $b); ?></p>
                <p><strong>Calmest stars:</strong></p>
                <p class="balls"><?php foreach (array_slice(array_keys($ts['calm_numbers']), 0, 5) as $b) echo $ball((int) $b, true); ?></p>
            </div>
        </div>

        <h3>Does calm ground attract the next draw?</h3>
        <p class="muted">The idea behind landing sites is that heavily bombarded ground becomes less likely. We tested it the honest way: before
            each draw since <?= $date($hypN['from']) ?> (<?= $n($hypN['tested_draws']) ?> draws), using only the terrain that existed at the time, we
            checked how calm the drawn pairs were and how many numbers the calmest key of that moment would have matched.</p>
        <div class="euro-kpis">
            <div class="card"><b><?= number_format($hypN['mean_calm_rank'] * 100, 1) ?>%</b><span>average calm percentile of drawn pairs
                (chance: 50%) · p = <?= $pv($hypN['p']) ?></span></div>
            <div class="card"><b><?= number_format($hypN['mean_match'], 3) ?></b><span>numbers matched per draw by the calmest key
                (chance: <?= $hypN['expected_match'] ?>) · z = <?= $hypN['match_z'] ?></span></div>
            <div class="card"><b><?= number_format($hypS['mean_match'], 3) ?></b><span>stars matched per draw by the calmest star pair
                (chance: <?= number_format($hypS['expected_match'], 3) ?>) · z = <?= $hypS['match_z'] ?></span></div>
        </div>
        <table class="euro-table">
            <tr><th>Numbers matched by the calmest key</th><?php foreach ($hypN['matches'] as $k => $c): ?><th><?= $k ?></th><?php endforeach; ?></tr>
            <tr><td>Real backtest</td><?php foreach ($hypN['matches'] as $c): ?><td><?= $c ?></td><?php endforeach; ?></tr>
            <tr><td>Expected by chance</td><?php foreach ($hypN['matches'] as $k => $c): ?><td><?= $n($hyper($k, EURO_NUMS, EURO_PICK) * $hypN['tested_draws'], 1) ?></td><?php endforeach; ?></tr>
        </table>
        <p><?= abs($hypN['z']) < 1.96 && abs($hypN['match_z']) < 1.96 && abs($hypS['z']) < 1.96
                ? '<strong>Verdict: no.</strong> Drawn keys land on calm and bombarded ground exactly as often as chance predicts, and following the landing sites matches no more numbers than a random key. The balls have no memory of where they hit.'
                : '<strong>Verdict: a deviation shows up</strong> in at least one measure. Check the bias table above: it only counts if it survives the multiple-testing correction.' ?></p>

        <h3>Records</h3>
        <div class="euro-grid">
            <?php foreach (['nums' => 'Numbers', 'stars' => 'Stars'] as $kind => $label): $rec = $tr[$kind]['records']; $isStar = $kind === 'stars'; ?>
                <div>
                    <p><strong><?= $label ?></strong></p>
                    <ul class="terrain-records">
                        <li><b><?= $rec['mean_radius'] ?></b> average impact radius (random: <?= $tr[$kind]['hist']['random_mean'] ?>), median <?= $rec['median_radius'] ?></li>
                        <li><b><?= $rec['direct_hits'] ?></b> direct hits (radius 0: the key repeated <?= $isStar ? 'both stars' : 'two numbers' ?> of the previous one)</li>
                        <li><b><?= $rec['biggest']['r'] ?></b> biggest impact, <?= $date($rec['biggest']['date']) ?> <?= implode('', array_map(fn($b) => $ball($b, $isStar), $rec['biggest']['key'])) ?></li>
                        <li><b><?= $rec['busiest']['hits'] ?></b> hits on the busiest point (<?= implode(', ', $rec['busiest']['point']) ?>)</li>
                        <li>Deepest crater: (<?= implode(', ', $rec['deepest']['point']) ?>)</li>
                    </ul>
                    <?= $radChart($tr[$kind]['hist'], "Impact radius distribution, $label") ?>
                    <p class="muted small">Impact radius: bars = real draws, line = random histories.</p>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="note">Landing sites are a fun way to pick a key, nothing more: every key has the same 1 in 139,838,160 chance.</p>
    </section>

    <?php if (isset($tr['rank_nums'], $tr['rank_stars'])): $rn = $tr['rank_nums']; $rs = $tr['rank_stars']; $hypR = $rn['hypothesis']; $hypRS = $rs['hypothesis']; ?>
    <section class="wrap-wide euro-sec terrain-section" id="keymap" data-src="<?= EURO_PATH ?>/draws.json" data-maps="<?= EURO_PATH ?>/maps.json">
        <h2><span>12</span> Key-number map: every key is one point</h2>
        <p class="muted">Every possible key has a number in lexicographic order: <span class="balls" style="display:inline-flex">
            <?= implode('', array_map($ball, [1, 2, 3, 4, 5])) ?></span> is key #0 and <span class="balls" style="display:inline-flex">
            <?= implode('', array_map($ball, [46, 47, 48, 49, 50])) ?></span> is key #<?= $n($rn['total'] - 1) ?>. Those
            <?= $n($rn['total']) ?> numbers are laid out row by row on a <?= $rn['side'] ?>×<?= $rn['side'] ?> square, because
            1,455×1,455 = 2,117,025 is <?= $n($rn['total'] - 1455 ** 2) ?> cells short. The last <?= $n($rn['side'] ** 2 - $rn['total']) ?>
            cells stay empty. Stars do the same with their <?= $rs['total'] ?> pairs on a <?= $rs['side'] ?>×<?= $rs['side'] ?> square.
            Each draw is now a single point, and its crater radius is the distance to the previous key's point. Neighbouring keys share
            their first numbers, and the horizontal bands in the <em>Hit count</em> view mark where the first ball changes.</p>
        <p class="terrain-status muted">Loading draws…</p>
        <div class="terrain-body" hidden>
            <div class="terrain-controls">
                <button type="button" class="button terrain-play">▶ Replay</button>
                <input type="range" class="terrain-slider" min="0" max="1" value="1" aria-label="Number of draws applied">
                <label>Speed <select class="terrain-speed"><option value="1">1 draw/frame</option><option value="3" selected>3 draws/frame</option><option value="12">12 draws/frame</option></select></label>
                <label>View <select class="terrain-view"><option value="relief">Relief</option><option value="hits">Hit count</option><option value="landing">Calm vs expected</option></select></label>
                <label>History <select class="terrain-source"><option value="real">Real draws</option><option value="random">Random draws</option></select></label>
                <button type="button" class="terrain-reroll" title="Generate another random history">↻ New random</button>
            </div>
            <p class="terrain-info"></p>
            <div class="terrain-maps keymap-maps">
                <figure>
                    <canvas data-map="rnums" aria-label="Map of all 2,118,760 number keys, 1456 by 1456"></canvas>
                    <figcaption><strong>Numbers</strong>: a <?= $rn['side'] ?>×<?= $rn['side'] ?> window, one pixel per key. Hover to see which key is where.</figcaption>
                </figure>
                <figure>
                    <canvas data-map="rstars" aria-label="Map of the 66 star pairs, 9 by 9"></canvas>
                    <figcaption><strong>Stars</strong>: 66 pairs on 9×9 (since <?= $date($r['star_from']) ?>).</figcaption>
                </figure>
            </div>
        </div>

        <h3>Landing sites on the key map</h3>
        <p class="muted">Same method as above: the terrain is compared with the terrain expected by chance (<?= $rn['block'] ?>×<?= $rn['block'] ?>
            key blocks for the numbers), and the calmest blocks are listed with the key at their centre.</p>
        <div class="euro-grid">
            <table class="euro-table">
                <tr><th>Calmest keys</th><th>Key #</th></tr>
                <?php foreach ($rn['landing'] as $i => $l): ?>
                    <tr><td class="balls"><?= implode('', array_map($ball, $l['nums'])) ?><?= isset($rs['landing'][$i]) ? implode('', array_map(fn($s) => $ball($s, true), $rs['landing'][$i]['stars'])) : '' ?></td>
                        <td><?= $n($l['rank']) ?></td></tr>
                <?php endforeach; ?>
            </table>
            <div class="euro-kpis">
                <div class="card"><b><?= number_format($hypR['mean_calm_rank'] * 100, 1) ?>%</b><span>average calm percentile of drawn keys
                    (chance: 50%) · p = <?= $pv($hypR['p']) ?></span></div>
                <div class="card"><b><?= number_format($hypR['mean_match'], 3) ?></b><span>numbers matched per draw by the calmest key
                    (chance: <?= $hypR['expected_match'] ?>) · z = <?= $hypR['match_z'] ?></span></div>
                <div class="card"><b><?= number_format($hypRS['mean_match'], 3) ?></b><span>stars matched per draw by the calmest pair
                    (chance: <?= number_format($hypRS['expected_match'], 3) ?>) · z = <?= $hypRS['match_z'] ?></span></div>
            </div>
        </div>
        <p><?= abs($hypR['z']) < 1.96 && abs($hypR['match_z']) < 1.96 && abs($hypRS['z']) < 1.96
                ? '<strong>Verdict: no.</strong> On the key map too, draws fall on calm and bombarded ground exactly as often as chance predicts.'
                : '<strong>Verdict: a deviation shows up</strong> in at least one measure. It only counts if it survives the multiple-testing correction in the bias table.' ?></p>

        <h3>Records</h3>
        <div class="euro-grid">
            <?php foreach (['rank_nums' => 'Numbers', 'rank_stars' => 'Stars'] as $kind => $label): $m = $tr[$kind]; $rec = $m['records']; $isStar = $kind === 'rank_stars'; ?>
                <div>
                    <p><strong><?= $label ?></strong></p>
                    <ul class="terrain-records">
                        <li><b><?= $n($rec['mean_radius'], 1) ?></b> average jump between consecutive keys (random: <?= $n($m['hist']['random_mean'], 1) ?>)</li>
                        <li><b><?= $rec['direct_hits'] ?></b> direct hits (the same <?= $isStar ? 'star pair' : 'key' ?> twice in a row)</li>
                        <li><b><?= $n($rec['biggest']['r'], 1) ?></b> biggest jump, <?= $date($rec['biggest']['date']) ?> <?= implode('', array_map(fn($b) => $ball($b, $isStar), $rec['biggest']['key'])) ?></li>
                        <li><b><?= $rec['busiest']['hits'] ?></b> draws in the busiest <?= $isStar ? 'cell' : 'block' ?> (<?= implode(', ', $rec['busiest']['point']) ?>)</li>
                    </ul>
                    <?= $radChart($m['hist'], "Jump distance distribution, $label") ?>
                    <p class="muted small">Distance to the previous key: bars = real draws, line = random histories.</p>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
    <?php endif; ?>
    <?php if (!empty($r['ml'])): $hk = $r['ml']['hawkes']; $lg = $r['ml']['logit']; $sgn = fn(float $v, int $d = 4) => ($v > 0 ? '+' : ($v < 0 ? '−' : '')) . number_format(abs($v), $d); ?>
    <section class="wrap-wide euro-sec" id="ml">
        <h2><span>13</span> Machine learning: can a model predict the next impact?</h2>
        <p class="muted">Two models try to learn from the impacts. Each one is trained only on the draws from
            <?= $date($hk['train'][0]) ?> to <?= $date($hk['train'][1]) ?> (<?= $n($hk['train'][2]) ?> draws). It is then judged on the
            <?= $n($hk['test'][2]) ?> later draws it has never seen (<?= $date($hk['test'][0]) ?> → <?= $date($hk['test'][1]) ?>), one at a time,
            always predicting before the draw. The score is how many <em>bits</em> of information per draw the model gains over pure
            chance: a positive number means it predicts better than chance.</p>
        <table class="euro-table">
            <tr><th>Model</th><th>Gain per draw (unseen draws)</th><th>p-value</th><th>Practical result</th><th>Chance</th></tr>
            <tr><td><strong>Impact model (Hawkes)</strong>: next zone of the key map</td><td><?= $sgn($hk['gain_bits'], 5) ?> bits</td><td><?= $pv($hk['p']) ?></td>
                <td><?= $hk['hits'] ?> zones guessed right</td><td><?= $hk['expected_hits'] ?></td></tr>
            <tr><td></td><td></td><td></td><td><?= number_format($hk['mean_match'], 3) ?> numbers matched per draw</td><td><?= $hk['expected_match'] ?></td></tr>
            <tr><td><strong>Logistic regression</strong>: probability of each number</td><td><?= $sgn($lg['gain_bits'], 5) ?> bits</td><td><?= $pv($lg['p']) ?></td>
                <td><?= number_format($lg['mean_match'], 3) ?> numbers matched per draw (top 5)</td><td><?= $lg['expected_match'] ?></td></tr>
        </table>
        <p><?= ($hk['gain_bits'] > 0 && $hk['p'] < 0.05) || ($lg['gain_bits'] > 0 && $lg['p'] < 0.05)
                ? '<strong>Verdict: a model beats chance</strong> on unseen draws. Check the bias table: it only counts if it survives the multiple-testing correction.'
                : '<strong>Verdict: no model beats chance.</strong> On draws they had not seen, both models do no better than assuming every zone and every number is equally likely.' ?></p>

        <div class="euro-grid">
            <div>
                <h3>Impact model (Hawkes process)</h3>
                <p class="muted">The key map is cut into <?= $hk['zones'] ?>×<?= $hk['zones'] ?> zones of about <?= round($hk['zone_size']) ?>×<?= round($hk['zone_size']) ?> keys.
                    Each past impact leaves a trace that fades with distance (σ) and with time (τ, in draws), and α says what the trace does:
                    α &gt; 0, hit ground attracts the next draw; α &lt; 0, it repels it (the “Moon” idea); α = 0, no memory.</p>
                <ul class="terrain-records">
                    <li>Chosen in training: <b>α = <?= $hk['params']['alpha'] ?></b>, σ = <?= $hk['params']['sigma'] ?> keys, τ = <?= $hk['params']['tau'] ?> draws</li>
                    <li>Gain in training: <b><?= $sgn($hk['train_gain_bits'], 2) ?> bits</b> over <?= $n($hk['train'][2]) ?> draws. On unseen draws: <b><?= $sgn($hk['gain_bits'] * $hk['test'][2], 2) ?> bits</b> over <?= $n($hk['test'][2]) ?> draws.</li>
                </ul>
                <p class="muted small">A model that looks good in training and fails on new data has learned noise. This is called overfitting.</p>
                <p><strong>Next draw, according to the model</strong> (zone probability vs chance):</p>
                <?php $Z = $hk['zones']; ?>
                <svg class="ml-grid" viewBox="0 0 <?= $Z * 40 ?> <?= $Z * 40 ?>" role="img" aria-label="Predicted probability of each key-map zone for the next draw">
                    <?php foreach ($hk['next'] as $z => $p): $rt = $p / $hk['base'][$z] - 1; ?>
                        <rect x="<?= ($z % $Z) * 40 ?>" y="<?= intdiv($z, $Z) * 40 ?>" width="39" height="39" class="<?= $rt >= 0 ? 'pos' : 'neg' ?>"
                              fill-opacity="<?= round(min(1, 0.08 + abs($rt) * 8), 2) ?>"><title>Zone (<?= $z % $Z + 1 ?>, <?= intdiv($z, $Z) + 1 ?>): <?= round($p * 100, 3) ?>% vs <?= round($hk['base'][$z] * 100, 3) ?>% by chance</title></rect>
                        <text x="<?= ($z % $Z) * 40 + 20 ?>" y="<?= intdiv($z, $Z) * 40 + 24 ?>" text-anchor="middle"><?= ($rt >= 0 ? '+' : '−') . round(abs($rt) * 100) ?>%</text>
                    <?php endforeach; ?>
                </svg>
                <table class="euro-table">
                    <tr><th>Favourite zones</th><th>vs chance</th><th>Key at the centre</th></tr>
                    <?php foreach ($hk['next_top'] as $tz): ?>
                        <tr><td>(<?= implode(', ', $tz['zone']) ?>)</td><td><?= $sgn(($tz['ratio'] - 1) * 100, 1) ?>%</td>
                            <td class="balls"><?= implode('', array_map($ball, $tz['key'])) ?></td></tr>
                    <?php endforeach; ?>
                </table>
            </div>
            <div>
                <h3>Logistic regression</h3>
                <p class="muted">For every number before every draw, five facts from the past are used to estimate the chance that it comes out.
                    A coefficient far from zero (|z| &gt; 2) would mean that fact matters.</p>
                <table class="euro-table">
                    <tr><th>Variable</th><th>Coefficient</th><th>z</th><th>p</th></tr>
                    <?php foreach ($lg['coefs'] as $c): ?>
                        <tr><td><?= e($c['name']) ?></td><td><?= $sgn($c['beta']) ?></td><td><?= $c['z'] ?></td><td><?= $pv($c['p']) ?></td></tr>
                    <?php endforeach; ?>
                </table>
                <p><strong>Next draw, according to the model</strong>: every number between <?= number_format($lg['next_range'][0] * 100, 2) ?>% and
                    <?= number_format($lg['next_range'][1] * 100, 2) ?>% (chance: 10%).</p>
                <?= $barChart($lg['next'], 0.1, 0, $lg['next_top'], label: 'Predicted probability of each number for the next draw') ?>
                <p>Model's favourites: <span class="balls" style="display:inline-flex"><?= implode('', array_map($ball, $lg['next_top'])) ?></span></p>
            </div>
        </div>
        <p class="note">Why not a neural network? With only <?= $n($r['draws']) ?> draws and no real pattern, a large model memorises the past,
            looks brilliant on it and fails on the future, like the Hawkes model above but worse. The honest test is always the same: predict draws
            the model has never seen. So far, chance wins.</p>
    </section>
    <?php endif; ?>
    <script src="/assets/euro-terrain.js?v=<?= filemtime(ROOT . '/assets/euro-terrain.js') ?>" defer></script>
    <div class="page-end"></div>
</article>

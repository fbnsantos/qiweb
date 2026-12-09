<?php
declare(strict_types=1);

/*
 * Módulo Euromilhões: importa o histórico de sorteios (JSON da euromilhoes-api) e corre uma bateria
 * de testes estatísticos. A análise é pesada (Monte Carlo), por isso corre no backoffice e o resultado
 * fica em data/euromilhoes.json; a página pública só o lê.
 */

const EURO_SOURCE = 'https://raw.githubusercontent.com/LDinisPT/euromilhoes-api/main/data/draws.json';
const EURO_RESULT = ROOT . '/data/euromilhoes.json';
const EURO_PATH = '/euromilhoes';
const EURO_NUMS = 50;
const EURO_PICK = 5;
const EURO_STARS = 12;
/** As estrelas foram 1–9 até 2011-05-06, 1–11 até 2016-09-23 e são 1–12 desde 2016-09-27. */
const EURO_STAR_ERAS = [['2004-01-01', 9], ['2011-05-10', 11], ['2016-09-27', 12]];
const EURO_SIM_CHOICES = [200, 500, 1000, 2000, 5000];

function euro_enabled(): bool
{
    return setting('euro_enabled', '1') === '1';
}

/** Há análise para mostrar e o módulo está ligado (controla a página pública e o link do rodapé). */
function euro_public(): bool
{
    return euro_enabled() && is_file(EURO_RESULT);
}

function euro_star_pool(string $date): int
{
    $pool = 9;
    foreach (EURO_STAR_ERAS as [$from, $size]) {
        if ($date >= $from) {
            $pool = $size;
        }
    }
    return $pool;
}

function euro_draw_count(): int
{
    return (int) db()->query('SELECT COUNT(*) FROM euro_draws')->fetchColumn();
}

/** Sorteios do mais antigo para o mais recente. */
function euro_draws(): array
{
    $out = [];
    foreach (db()->query('SELECT * FROM euro_draws ORDER BY date') as $r) {
        $out[] = [
            'date' => $r['date'],
            'nums' => [(int) $r['n1'], (int) $r['n2'], (int) $r['n3'], (int) $r['n4'], (int) $r['n5']],
            'stars' => [(int) $r['s1'], (int) $r['s2']],
            'jackpot' => $r['jackpot'] !== null ? (float) $r['jackpot'] : null,
        ];
    }
    return $out;
}

/**
 * Vai buscar o JSON e junta à base de dados os sorteios novos (ou corrigidos).
 * Devolve [novos, total] ou lança RuntimeException com uma mensagem para o backoffice.
 */
function euro_import(?string $url = null): array
{
    $url = $url ?: setting('euro_source_url', EURO_SOURCE);
    if (!preg_match('#^https://#i', $url)) {
        throw new RuntimeException('O endereço da fonte tem de começar por https://');
    }
    $ctx = stream_context_create(['http' => [
        'timeout' => 30,
        'header' => "User-Agent: qiweb-euromilhoes\r\nAccept: application/json\r\n",
        'ignore_errors' => true,
    ]]);
    $raw = @file_get_contents($url, false, $ctx, 0, 30_000_000);
    $status = (int) preg_replace('#^HTTP/\S+ (\d+).*#', '$1', $http_response_header[0] ?? '');
    if ($raw === false || $status !== 200) {
        throw new RuntimeException('Não foi possível descarregar os sorteios' . ($status ? " (HTTP $status)" : '') . '.');
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !array_is_list($data)) {
        throw new RuntimeException('A fonte não devolveu uma lista de sorteios em JSON.');
    }

    $rows = [];
    foreach ($data as $d) {
        $date = (string) ($d['date'] ?? '');
        $nums = array_map('intval', (array) ($d['nums'] ?? []));
        $stars = array_map('intval', (array) ($d['stars'] ?? []));
        sort($nums);
        sort($stars);
        $pool = euro_star_pool($date);
        $valid = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
            && count(array_unique($nums)) === EURO_PICK && min($nums) >= 1 && max($nums) <= EURO_NUMS
            && count(array_unique($stars)) === 2 && min($stars) >= 1 && max($stars) <= $pool;
        if ($valid) {
            $jackpot = isset($d['jackpot']) && is_numeric($d['jackpot']) ? (float) $d['jackpot'] : null;
            $rows[$date] = [$date, ...$nums, ...$stars, $jackpot];
        }
    }
    if (count($rows) < 100) {
        throw new RuntimeException('A fonte só tem ' . count($rows) . ' sorteios válidos; nada foi alterado.');
    }

    $pdo = db();
    $before = euro_draw_count();
    $pdo->beginTransaction();
    $st = $pdo->prepare('INSERT INTO euro_draws (date, n1, n2, n3, n4, n5, s1, s2, jackpot) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT(date) DO UPDATE SET n1 = excluded.n1, n2 = excluded.n2, n3 = excluded.n3, n4 = excluded.n4,
        n5 = excluded.n5, s1 = excluded.s1, s2 = excluded.s2, jackpot = COALESCE(excluded.jackpot, euro_draws.jackpot)');
    foreach ($rows as $r) {
        $st->execute($r);
    }
    $pdo->commit();
    setting_set('euro_updated_at', now());
    return [euro_draw_count() - $before, euro_draw_count()];
}

/* ---------- Funções estatísticas ---------- */

function euro_lngamma(float $x): float
{
    static $c = [676.5203681218851, -1259.1392167224028, 771.32342877765313, -176.61502916214059,
        12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6, 1.5056327351493116e-7];
    if ($x < 0.5) {
        return log(M_PI / abs(sin(M_PI * $x))) - euro_lngamma(1 - $x);
    }
    $x -= 1;
    $a = 0.99999999999980993;
    $t = $x + 7.5;
    foreach ($c as $i => $ci) {
        $a += $ci / ($x + $i + 1);
    }
    return 0.5 * log(2 * M_PI) + ($x + 0.5) * log($t) - $t + log($a);
}

/** Função gama incompleta superior regularizada Q(a, x). */
function euro_gammq(float $a, float $x): float
{
    if ($x <= 0) {
        return 1.0;
    }
    $gln = euro_lngamma($a);
    if ($x < $a + 1) { // série
        $sum = $del = 1 / $a;
        $ap = $a;
        for ($n = 0; $n < 1000; $n++) {
            $ap += 1;
            $del *= $x / $ap;
            $sum += $del;
            if (abs($del) < abs($sum) * 1e-14) {
                break;
            }
        }
        return max(0.0, 1 - $sum * exp(-$x + $a * log($x) - $gln));
    }
    // fração contínua (Lentz)
    $b = $x + 1 - $a;
    $c = 1 / 1e-300;
    $d = 1 / $b;
    $h = $d;
    for ($i = 1; $i < 1000; $i++) {
        $an = -$i * ($i - $a);
        $b += 2;
        $d = $an * $d + $b;
        $d = abs($d) < 1e-300 ? 1e-300 : $d;
        $c = $b + $an / $c;
        $c = abs($c) < 1e-300 ? 1e-300 : $c;
        $d = 1 / $d;
        $del = $d * $c;
        $h *= $del;
        if (abs($del - 1) < 1e-14) {
            break;
        }
    }
    return min(1.0, exp(-$x + $a * log($x) - $gln) * $h);
}

function euro_chi2_p(float $chi2, int $df): float
{
    return euro_gammq($df / 2, $chi2 / 2);
}

/** Valor-p bilateral de uma normal padrão. */
function euro_z_p(float $z): float
{
    $x = abs($z) / M_SQRT2;
    // erfc (Numerical Recipes, erro < 1.2e-7)
    $t = 1 / (1 + 0.5 * $x);
    $r = $t * exp(-$x * $x - 1.26551223 + $t * (1.00002368 + $t * (0.37409196 + $t * (0.09678418 + $t * (-0.18628806
        + $t * (0.27886807 + $t * (-1.13520398 + $t * (1.48851587 + $t * (-0.82215223 + $t * 0.17087277)))))))));
    return min(1.0, $r);
}

function euro_entropy(array $counts): float
{
    $total = array_sum($counts);
    $h = 0.0;
    foreach ($counts as $c) {
        if ($c > 0) {
            $p = $c / $total;
            $h -= $p * log($p, 2);
        }
    }
    return $h;
}

/**
 * Qui-quadrado de uniformidade para contagens de k bolas tiradas sem reposição de K por sorteio.
 * Como as bolas de um mesmo sorteio são dependentes, o qui-quadrado clássico é multiplicado por (K−1)/(K−k)
 * para seguir de facto uma χ² com K−1 graus de liberdade.
 */
function euro_chi2_uniform(array $counts, int $draws, int $K, int $k): float
{
    $e = $draws * $k / $K;
    $s = 0.0;
    foreach ($counts as $c) {
        $s += ($c - $e) ** 2;
    }
    return $s / $e * ($K - 1) / ($K - $k);
}

function euro_acf(array $x, int $maxLag): array
{
    $n = count($x);
    $mean = array_sum($x) / $n;
    $d = array_map(fn($v) => $v - $mean, $x);
    $den = 0.0;
    foreach ($d as $v) {
        $den += $v * $v;
    }
    $out = [];
    for ($k = 1; $k <= $maxLag; $k++) {
        $num = 0.0;
        for ($t = $k; $t < $n; $t++) {
            $num += $d[$t] * $d[$t - $k];
        }
        $out[$k] = $den > 0 ? $num / $den : 0.0;
    }
    return $out;
}

function euro_ljung_box(array $acf, int $n): float
{
    $q = 0.0;
    foreach ($acf as $k => $r) {
        $q += $r * $r / ($n - $k);
    }
    return $n * ($n + 2) * $q;
}

function euro_comb(int $n, int $k): float
{
    if ($k < 0 || $k > $n) {
        return 0.0;
    }
    $r = 1.0;
    for ($i = 1; $i <= $k; $i++) {
        $r = $r * ($n - $k + $i) / $i;
    }
    return $r;
}

/**
 * Estatísticas de uma história de sorteios (reais ou simulados) usadas na comparação Monte Carlo.
 * $nums: lista de [a,b,c,d,e] ordenados; $stars: lista de [s1,s2] ordenados (só o período de 12 estrelas).
 */
function euro_history_stats(array $nums, array $stars, bool $full = false): array
{
    $N = count($nums);
    $cnt = array_fill(1, EURO_NUMS, 0);
    $pairs = array_fill(0, (EURO_NUMS + 1) * (EURO_NUMS + 1), 0);
    $trios = [];
    $quads = [];
    $quints = [];
    $overlap = 0;
    $sums = [];
    $prev = null;
    foreach ($nums as $d) {
        [$a, $b, $c, $e, $f] = $d;
        $cnt[$a]++; $cnt[$b]++; $cnt[$c]++; $cnt[$e]++; $cnt[$f]++;
        $pairs[$a * 51 + $b]++; $pairs[$a * 51 + $c]++; $pairs[$a * 51 + $e]++; $pairs[$a * 51 + $f]++;
        $pairs[$b * 51 + $c]++; $pairs[$b * 51 + $e]++; $pairs[$b * 51 + $f]++;
        $pairs[$c * 51 + $e]++; $pairs[$c * 51 + $f]++; $pairs[$e * 51 + $f]++;
        $ab = $a * 2601 + $b * 51;
        foreach ([$ab + $c, $ab + $e, $ab + $f, $a * 2601 + $c * 51 + $e, $a * 2601 + $c * 51 + $f, $a * 2601 + $e * 51 + $f,
                     $b * 2601 + $c * 51 + $e, $b * 2601 + $c * 51 + $f, $b * 2601 + $e * 51 + $f, $c * 2601 + $e * 51 + $f] as $k) {
            $trios[$k] = ($trios[$k] ?? 0) + 1;
        }
        $abc = ($ab + $c) * 51;
        foreach ([$abc + $e, $abc + $f, ($ab + $e) * 51 + $f, (($a * 51 + $c) * 51 + $e) * 51 + $f, (($b * 51 + $c) * 51 + $e) * 51 + $f] as $k) {
            $quads[$k] = ($quads[$k] ?? 0) + 1;
        }
        $k5 = ($abc + $e) * 51 + $f;
        $quints[$k5] = ($quints[$k5] ?? 0) + 1;
        if ($prev !== null) {
            $overlap += count(array_intersect($d, $prev));
        }
        $prev = $d;
        $sums[] = $a + $b + $c + $e + $f;
    }
    $collisions = fn(array $m) => array_sum(array_map(fn($v) => $v * ($v - 1) / 2, $m));

    $scnt = array_fill(1, EURO_STARS, 0);
    foreach ($stars as [$s1, $s2]) {
        $scnt[$s1]++;
        $scnt[$s2]++;
    }
    $acf = euro_acf($sums, 20);

    $out = [
        'chi2_nums' => euro_chi2_uniform($cnt, $N, EURO_NUMS, EURO_PICK),
        'chi2_stars' => $stars ? euro_chi2_uniform($scnt, count($stars), EURO_STARS, 2) : 0.0,
        'entropy_nums' => euro_entropy($cnt),
        'entropy_stars' => $stars ? euro_entropy($scnt) : 0.0,
        'max_count' => max($cnt),
        'min_count' => min($cnt),
        'max_pair' => max($pairs),
        'max_trio' => $trios ? max($trios) : 0,
        'quad_repeats' => $collisions($quads),
        'quint_repeats' => $collisions($quints),
        'overlap_mean' => $N > 1 ? $overlap / ($N - 1) : 0.0,
        'ljung_box' => euro_ljung_box($acf, $N),
    ];
    if ($full) {
        $out += compact('cnt', 'scnt', 'pairs', 'trios', 'quads', 'quints', 'sums', 'acf');
    }
    return $out;
}

/** Um sorteio aleatório de k bolas distintas em 1..K, ordenado. */
function euro_random_pick(int $K, int $k): array
{
    $seen = [];
    while (count($seen) < $k) {
        $seen[mt_rand(1, $K)] = true;
    }
    $out = array_keys($seen);
    sort($out);
    return $out;
}

/* ---------- Análise completa ---------- */

function euro_analyze(int $sims = 1000): array
{
    $t0 = microtime(true);
    @set_time_limit(900);
    $draws = euro_draws();
    $N = count($draws);
    if ($N < 100) {
        throw new RuntimeException('Ainda não há sorteios suficientes. Atualize as chaves primeiro.');
    }
    $nums = array_column($draws, 'nums');
    $starDraws = array_values(array_filter($draws, fn($d) => euro_star_pool($d['date']) === EURO_STARS));
    $stars = array_column($starDraws, 'stars');
    $M = count($stars);
    $obs = euro_history_stats($nums, $stars, true);
    $p = EURO_PICK / EURO_NUMS;

    // 1. Frequências
    $sd = sqrt($N * $p * (1 - $p));
    $freq = [];
    foreach ($obs['cnt'] as $n => $c) {
        $z = ($c - $N * $p) / $sd;
        $freq[$n] = ['count' => $c, 'z' => round($z, 3), 'p' => euro_z_p($z)];
    }
    $ps = 2 / EURO_STARS;
    $ssd = sqrt($M * $ps * (1 - $ps));
    $sfreq = [];
    foreach ($obs['scnt'] as $s => $c) {
        $z = ($c - $M * $ps) / $ssd;
        $sfreq[$s] = ['count' => $c, 'z' => round($z, 3), 'p' => euro_z_p($z)];
    }

    // 2. Correlações entre números (coeficiente phi das presenças; sem reposição o esperado é −1/49)
    $phiExpected = -1 / (EURO_NUMS - 1);
    $corr = [];
    $strong = 0;
    for ($i = 1; $i <= EURO_NUMS; $i++) {
        for ($j = $i + 1; $j <= EURO_NUMS; $j++) {
            $ni = $obs['cnt'][$i];
            $nj = $obs['cnt'][$j];
            $n11 = $obs['pairs'][$i * 51 + $j];
            $den = sqrt($ni * ($N - $ni) * $nj * ($N - $nj));
            $phi = $den > 0 ? ($n11 * $N - $ni * $nj) / $den : 0.0;
            $z = ($phi - $phiExpected) * sqrt($N);
            $strong += abs($z) > 3 ? 1 : 0;
            $corr[] = ['a' => $i, 'b' => $j, 'phi' => round($phi, 4), 'z' => round($z, 2), 'count' => $n11];
        }
    }
    usort($corr, fn($x, $y) => $y['phi'] <=> $x['phi']);
    $pairCount = count($corr);
    $corrTop = array_slice($corr, 0, 8);
    $corrBottom = array_reverse(array_slice($corr, -8));
    // Matriz completa para o mapa de calor (z arredondado a 1 casa).
    $heat = [];
    foreach ($corr as $c) {
        $heat[$c['a']][$c['b']] = round($c['z'], 1);
    }

    // 3. Pares e trios mais frequentes
    $pairExp = $N * euro_comb(EURO_PICK, 2) / euro_comb(EURO_NUMS, 2);
    $trioExp = $N * euro_comb(EURO_PICK, 3) / euro_comb(EURO_NUMS, 3);
    $topPairs = [];
    foreach ($corr as $c) {
        $topPairs[] = ['nums' => [$c['a'], $c['b']], 'count' => $c['count']];
    }
    usort($topPairs, fn($x, $y) => $y['count'] <=> $x['count']);
    $topPairs = array_slice($topPairs, 0, 10);
    arsort($obs['trios']);
    $topTrios = [];
    foreach (array_slice($obs['trios'], 0, 10, true) as $k => $c) {
        $topTrios[] = ['nums' => [intdiv($k, 2601), intdiv($k % 2601, 51), $k % 51], 'count' => $c];
    }
    $pairsNever = count(array_filter($corr, fn($c) => $c['count'] === 0));

    // 4. Intervalos entre ocorrências
    $last = array_fill(1, EURO_NUMS, null);
    $gaps = array_fill(1, EURO_NUMS, []);
    foreach ($nums as $t => $d) {
        foreach ($d as $n) {
            if ($last[$n] !== null) {
                $gaps[$n][] = $t - $last[$n];
            }
            $last[$n] = $t;
        }
    }
    $gapRows = [];
    $pooled = [];
    foreach ($gaps as $n => $g) {
        $gapRows[$n] = [
            'mean' => $g ? round(array_sum($g) / count($g), 2) : null,
            'max' => $g ? max($g) : null,
            'current' => $N - 1 - $last[$n],
        ];
        foreach ($g as $v) {
            $pooled[] = $v;
        }
    }
    // Qui-quadrado dos intervalos contra a distribuição geométrica (p = 1/10).
    $bins = 30;
    $obsBins = array_fill(1, $bins, 0);
    foreach ($pooled as $v) {
        $obsBins[min($v, $bins)]++;
    }
    $G = count($pooled);
    $gapChi2 = 0.0;
    $gapHist = [];
    for ($k = 1; $k <= $bins; $k++) {
        $prob = $k < $bins ? (1 - $p) ** ($k - 1) * $p : (1 - $p) ** ($bins - 1);
        $e = $G * $prob;
        $gapChi2 += ($obsBins[$k] - $e) ** 2 / $e;
        $gapHist[$k] = ['observed' => $obsBins[$k], 'expected' => round($e, 1)];
    }

    // 5. Repetições
    $fullKeys = [];
    foreach ($draws as $d) {
        $k = implode('-', $d['nums']) . '+' . implode('-', $d['stars']);
        $fullKeys[$k][] = $d['date'];
    }
    $fullRepeats = array_values(array_filter($fullKeys, fn($v) => count($v) > 1));
    $repeatedQuints = [];
    foreach ($obs['quints'] as $k => $c) {
        if ($c > 1) {
            $repeatedQuints[] = $k;
        }
    }
    $repeatedQuads = [];
    foreach ($obs['quads'] as $k => $c) {
        if ($c > 1) {
            $repeatedQuads[] = ['nums' => [intdiv($k, 132651), intdiv($k % 132651, 2601), intdiv($k % 2601, 51), $k % 51], 'count' => $c];
        }
    }
    usort($repeatedQuads, fn($x, $y) => $y['count'] <=> $x['count']);
    // Números repetidos do sorteio anterior, contra a hipergeométrica.
    $ovObs = [0, 0, 0, 0];
    for ($t = 1; $t < $N; $t++) {
        $ovObs[min(3, count(array_intersect($nums[$t], $nums[$t - 1])))]++;
    }
    $hyper = fn(int $k) => euro_comb(EURO_PICK, $k) * euro_comb(EURO_NUMS - EURO_PICK, EURO_PICK - $k) / euro_comb(EURO_NUMS, EURO_PICK);
    $ovExp = [$hyper(0), $hyper(1), $hyper(2), 1 - $hyper(0) - $hyper(1) - $hyper(2)];
    $ovChi2 = 0.0;
    $overlapRows = [];
    foreach ($ovObs as $k => $o) {
        $e = ($N - 1) * $ovExp[$k];
        $ovChi2 += ($o - $e) ** 2 / $e;
        $overlapRows[] = ['shared' => $k === 3 ? '3+' : (string) $k, 'observed' => $o, 'expected' => round($e, 1)];
    }

    // 6. Entropia e teste de sequências (runs) da soma acima/abaixo da mediana
    $sorted = $obs['sums'];
    sort($sorted);
    $median = $sorted[intdiv($N, 2)];
    $seq = array_values(array_filter(array_map(fn($s) => $s > $median ? 1 : ($s < $median ? 0 : null), $obs['sums']), fn($v) => $v !== null));
    $n1 = array_sum($seq);
    $n0 = count($seq) - $n1;
    $runs = 1;
    for ($i = 1; $i < count($seq); $i++) {
        $runs += $seq[$i] !== $seq[$i - 1] ? 1 : 0;
    }
    $nn = $n0 + $n1;
    $runsExp = 2 * $n0 * $n1 / $nn + 1;
    $runsVar = 2 * $n0 * $n1 * (2 * $n0 * $n1 - $nn) / ($nn * $nn * ($nn - 1));
    $runsZ = ($runs - $runsExp) / sqrt($runsVar);

    // 7. Autocorrelação temporal: soma dos números e presença de cada número (média dos 50)
    $presenceAcf = array_fill(1, 10, 0.0);
    for ($n = 1; $n <= EURO_NUMS; $n++) {
        $series = array_map(fn($d) => in_array($n, $d, true) ? 1 : 0, $nums);
        foreach (euro_acf($series, 10) as $k => $r) {
            $presenceAcf[$k] += $r / EURO_NUMS;
        }
    }

    // 8. Monte Carlo
    $keys = ['chi2_nums', 'chi2_stars', 'entropy_nums', 'entropy_stars', 'max_count', 'min_count', 'max_pair',
        'max_trio', 'quad_repeats', 'quint_repeats', 'overlap_mean', 'ljung_box'];
    $sim = array_fill_keys($keys, []);
    for ($s = 0; $s < $sims; $s++) {
        $hn = [];
        for ($t = 0; $t < $N; $t++) {
            $hn[] = euro_random_pick(EURO_NUMS, EURO_PICK);
        }
        $hs = [];
        for ($t = 0; $t < $M; $t++) {
            $hs[] = euro_random_pick(EURO_STARS, 2);
        }
        foreach (euro_history_stats($hn, $hs) as $k => $v) {
            $sim[$k][] = $v;
        }
    }
    $mc = [];
    foreach ($keys as $k) {
        $vals = $sim[$k];
        sort($vals);
        $o = $obs[$k];
        $ge = count(array_filter($vals, fn($v) => $v >= $o - 1e-9));
        $le = count(array_filter($vals, fn($v) => $v <= $o + 1e-9));
        $mc[$k] = [
            'observed' => is_float($o) ? round($o, 4) : $o,
            'mean' => round(array_sum($vals) / $sims, 4),
            'p5' => round($vals[(int) floor(0.025 * ($sims - 1))], 4),
            'p95' => round($vals[(int) ceil(0.975 * ($sims - 1))], 4),
            'p_upper' => ($ge + 1) / ($sims + 1),
            'p_lower' => ($le + 1) / ($sims + 1),
            'hist' => euro_histogram($vals, $o),
        ];
    }

    // 9. Terreno de impactos e teste da hipótese "zonas calmas saem mais"
    $terrain = euro_terrain($draws, $starDraws);
    // Mapa por número de ordem: 1456×1456 (blocos de 28 = grelha 52×52) e 9×9 nas estrelas.
    $terrain['rank_nums'] = euro_rank_terrain($draws, 'nums', EURO_NUMS, EURO_PICK, 28, 8);
    // Modelos de machine learning, treinados no passado e avaliados em sorteios que não viram.
    $ml = ['hawkes' => euro_ml_hawkes($draws), 'logit' => euro_ml_logit($draws)];
    $terrain['rank_stars'] = euro_rank_terrain($starDraws, 'stars', EURO_STARS, 2, 1, 20);

    // 10. Bateria de testes com correção de Holm-Bonferroni
    $two = fn(string $k) => min(1.0, 2 * min($mc[$k]['p_upper'], $mc[$k]['p_lower']));
    $tests = [
        ['id' => 'chi2_nums', 'name' => 'Uniformity of numbers (χ², 49 df)', 'stat' => $obs['chi2_nums'], 'p' => euro_chi2_p($obs['chi2_nums'], EURO_NUMS - 1)],
        ['id' => 'chi2_stars', 'name' => 'Uniformity of stars (χ², 11 df)', 'stat' => $obs['chi2_stars'], 'p' => euro_chi2_p($obs['chi2_stars'], EURO_STARS - 1)],
        ['id' => 'gaps', 'name' => 'Gaps follow a geometric law (χ², 29 df)', 'stat' => $gapChi2, 'p' => euro_chi2_p($gapChi2, $bins - 1)],
        ['id' => 'overlap', 'name' => 'Numbers repeated from previous draw (χ², 3 df)', 'stat' => $ovChi2, 'p' => euro_chi2_p($ovChi2, 3)],
        ['id' => 'runs', 'name' => 'Runs test on the sum (above/below median)', 'stat' => $runsZ, 'p' => euro_z_p($runsZ)],
        ['id' => 'ljung_box', 'name' => 'Autocorrelation of the sum, lags 1–20 (Ljung–Box)', 'stat' => $obs['ljung_box'], 'p' => euro_chi2_p($obs['ljung_box'], 20)],
        ['id' => 'entropy_nums', 'name' => 'Entropy of numbers vs Monte Carlo (lower tail)', 'stat' => $obs['entropy_nums'], 'p' => $mc['entropy_nums']['p_lower']],
        ['id' => 'max_pair', 'name' => 'Most frequent pair vs Monte Carlo', 'stat' => $obs['max_pair'], 'p' => $mc['max_pair']['p_upper']],
        ['id' => 'max_trio', 'name' => 'Most frequent trio vs Monte Carlo', 'stat' => $obs['max_trio'], 'p' => $mc['max_trio']['p_upper']],
        ['id' => 'quad_repeats', 'name' => 'Repeated 4-number combinations vs Monte Carlo', 'stat' => $obs['quad_repeats'], 'p' => $two('quad_repeats')],
        ['id' => 'max_count', 'name' => 'Hottest number vs Monte Carlo', 'stat' => $obs['max_count'], 'p' => $mc['max_count']['p_upper']],
        ['id' => 'terrain_nums', 'name' => 'Impact terrain: drawn pairs land in calm zones (numbers)', 'stat' => $terrain['nums']['hypothesis']['z'], 'p' => $terrain['nums']['hypothesis']['p']],
        ['id' => 'terrain_stars', 'name' => 'Impact terrain: drawn stars land in calm zones', 'stat' => $terrain['stars']['hypothesis']['z'], 'p' => $terrain['stars']['hypothesis']['p']],
        ['id' => 'rank_nums', 'name' => 'Key-number map: drawn keys land in calm zones (numbers)', 'stat' => $terrain['rank_nums']['hypothesis']['z'], 'p' => $terrain['rank_nums']['hypothesis']['p']],
        ['id' => 'rank_stars', 'name' => 'Key-number map: drawn star pairs land in calm zones', 'stat' => $terrain['rank_stars']['hypothesis']['z'], 'p' => $terrain['rank_stars']['hypothesis']['p']],
        ['id' => 'ml_hawkes', 'name' => 'Machine learning: impact model (Hawkes) beats chance out of sample', 'stat' => $ml['hawkes']['z'], 'p' => $ml['hawkes']['p']],
        ['id' => 'ml_logit', 'name' => 'Machine learning: logistic regression beats chance out of sample', 'stat' => $ml['logit']['z'], 'p' => $ml['logit']['p']],
        ['id' => 'min_count', 'name' => 'Coldest number vs Monte Carlo', 'stat' => $obs['min_count'], 'p' => $mc['min_count']['p_lower']],
    ];
    $order = array_keys($tests);
    usort($order, fn($a, $b) => $tests[$a]['p'] <=> $tests[$b]['p']);
    $m = count($tests);
    $stop = false;
    foreach ($order as $rank => $i) {
        $threshold = 0.05 / ($m - $rank);
        $stop = $stop || $tests[$i]['p'] > $threshold;
        $tests[$i]['significant'] = !$stop;
        $tests[$i]['stat'] = round((float) $tests[$i]['stat'], 4);
    }
    // Números/estrelas individuais com desvio significativo após Bonferroni.
    $biasedNums = array_keys(array_filter($freq, fn($f) => $f['p'] < 0.05 / EURO_NUMS));
    $biasedStars = array_keys(array_filter($sfreq, fn($f) => $f['p'] < 0.05 / EURO_STARS));

    $lastDraw = end($draws);
    return [
        'generated_at' => now(),
        'seconds' => round(microtime(true) - $t0, 1),
        'sims' => $sims,
        'simulated_draws' => $sims * ($N + $M),
        'draws' => $N,
        'star_draws' => $M,
        'first_date' => $draws[0]['date'],
        'star_from' => $starDraws[0]['date'] ?? null,
        'last' => $lastDraw,
        'recent' => array_slice(array_reverse($draws), 0, 10),
        'freq' => ['nums' => $freq, 'stars' => $sfreq, 'expected_num' => $N * $p, 'expected_star' => $M * $ps,
            'band_num' => 1.96 * $sd, 'band_star' => 1.96 * $ssd],
        'correlation' => ['top' => $corrTop, 'bottom' => $corrBottom, 'expected_phi' => round($phiExpected, 4),
            'strong' => $strong, 'strong_expected' => round($pairCount * 0.0027, 1), 'pairs' => $pairCount, 'heat' => $heat],
        'pairs' => ['top' => $topPairs, 'expected' => round($pairExp, 2), 'never' => $pairsNever],
        'trios' => ['top' => $topTrios, 'expected' => round($trioExp, 3), 'distinct' => count($obs['trios']),
            'possible' => (int) euro_comb(EURO_NUMS, 3)],
        'gaps' => ['numbers' => $gapRows, 'hist' => $gapHist, 'chi2' => round($gapChi2, 2), 'expected_mean' => EURO_NUMS / EURO_PICK],
        'repeats' => ['full' => $fullRepeats, 'quints' => count($repeatedQuints), 'quads' => array_slice($repeatedQuads, 0, 10),
            'quad_combos' => count($repeatedQuads), 'overlap' => $overlapRows, 'overlap_mean' => round($obs['overlap_mean'], 4),
            'overlap_expected' => EURO_PICK * EURO_PICK / EURO_NUMS],
        'entropy' => ['nums' => round($obs['entropy_nums'], 5), 'nums_max' => round(log(EURO_NUMS, 2), 5),
            'stars' => round($obs['entropy_stars'], 5), 'stars_max' => round(log(EURO_STARS, 2), 5),
            'runs' => $runs, 'runs_expected' => round($runsExp, 1), 'runs_z' => round($runsZ, 3)],
        'autocorr' => ['sum' => array_map(fn($v) => round($v, 4), $obs['acf']), 'presence' => array_map(fn($v) => round($v, 4), $presenceAcf),
            'bound' => round(1.96 / sqrt($N), 4), 'presence_bound' => round(1.96 / sqrt(EURO_NUMS * $N), 4),
            'ljung_box' => round($obs['ljung_box'], 2)],
        'montecarlo' => $mc,
        'tests' => $tests,
        'terrain' => $terrain,
        'ml' => $ml,
        'bias' => ['numbers' => $biasedNums, 'stars' => $biasedStars,
            'significant_tests' => count(array_filter($tests, fn($t) => $t['significant']))],
    ];
}

/** Histograma de 24 classes dos valores simulados, com a classe onde cai o valor observado. */
function euro_histogram(array $sorted, float|int $observed): array
{
    $lo = min($sorted[0], $observed);
    $hi = max(end($sorted), $observed);
    $bins = 24;
    $w = ($hi - $lo) / $bins ?: 1;
    $h = array_fill(0, $bins, 0);
    foreach ($sorted as $v) {
        $h[min($bins - 1, (int) floor(($v - $lo) / $w))]++;
    }
    return ['lo' => $lo, 'hi' => $hi, 'bins' => $h, 'obs_bin' => min($bins - 1, (int) floor(($observed - $lo) / $w))];
}

/** Corre a análise e guarda-a; devolve o resultado. */
function euro_run(?int $sims = null): array
{
    $sims ??= (int) setting('euro_sims', '1000');
    $sims = in_array($sims, EURO_SIM_CHOICES, true) ? $sims : 1000;
    $result = euro_analyze($sims);
    if (!is_dir(dirname(EURO_RESULT))) {
        mkdir(dirname(EURO_RESULT), 0775, true);
    }
    $tmp = EURO_RESULT . '.tmp';
    file_put_contents($tmp, json_encode($result, JSON_UNESCAPED_UNICODE));
    rename($tmp, EURO_RESULT);
    setting_set('euro_analyzed_at', $result['generated_at']);
    return $result;
}

function euro_result(): ?array
{
    if (!is_file(EURO_RESULT)) {
        return null;
    }
    $r = json_decode((string) file_get_contents(EURO_RESULT), true);
    return is_array($r) ? $r : null;
}

/* ---------- Páginas ---------- */

function euro_page(): void
{
    $r = euro_public() ? euro_result() : null;
    if (!$r) {
        not_found();
        return;
    }
    track_view('euromilhoes');
    $meta = [
        'og_title' => 'Euromilhões statistics',
        'title' => 'Euromilhões — statistical analysis of every draw — ' . setting('site_name'),
        'description' => 'Frequencies, pairs, gaps, entropy, χ² and autocorrelation tests and a Monte Carlo comparison '
            . 'of all ' . $r['draws'] . ' Euromilhões draws since 2004. Is there any bias?',
        'path' => EURO_PATH,
        'crumb' => 'Euromilhões',
    ];
    render('euromilhoes', compact('r', 'meta'));
}

function admin_euro(string $method): void
{
    if ($method === 'POST') {
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'settings') {
                $url = trim((string) ($_POST['euro_source_url'] ?? ''));
                if ($url !== '' && !preg_match('#^https://\S+$#i', $url)) {
                    throw new RuntimeException('O endereço da fonte tem de começar por https://');
                }
                setting_set('euro_source_url', $url === EURO_SOURCE ? '' : $url);
                setting_set('euro_enabled', isset($_POST['euro_enabled']) ? '1' : '0');
                $sims = (int) ($_POST['euro_sims'] ?? 1000);
                setting_set('euro_sims', (string) (in_array($sims, EURO_SIM_CHOICES, true) ? $sims : 1000));
                flash('Definições guardadas.');
            } elseif ($action === 'import') {
                [$new, $total] = euro_import();
                $r = euro_run();
                flash(($new ? "$new sorteio(s) novo(s)" : 'Sem sorteios novos') . " — $total no total. "
                    . "Análise refeita em {$r['seconds']} s.");
            } elseif ($action === 'analyze') {
                $r = euro_run();
                flash('Análise concluída em ' . $r['seconds'] . ' s (' . number_format($r['simulated_draws'], 0, ',', ' ')
                    . ' sorteios simulados).');
            }
        } catch (Throwable $e) {
            flash($e instanceof RuntimeException ? $e->getMessage() : 'Erro: ' . $e->getMessage(), 'error');
        }
        redirect('/admin/euromilhoes');
    }
    $recent = db()->query('SELECT * FROM euro_draws ORDER BY date DESC LIMIT 10')->fetchAll();
    admin_render('euromilhoes', ['title' => 'Euromilhões', 'count' => euro_draw_count(), 'recent' => $recent, 'r' => euro_result()]);
}

/** Histórico compacto para o terreno de impactos: [data, n1..n5, s1, s2], do mais antigo para o mais recente. */
function euro_draws_json(): void
{
    if (!euro_public()) {
        not_found();
        return;
    }
    $rows = db()->query('SELECT date, n1, n2, n3, n4, n5, s1, s2 FROM euro_draws ORDER BY date')->fetchAll(PDO::FETCH_NUM);
    $etag = '"' . md5(count($rows) . '|' . ($rows ? end($rows)[0] : '')) . '"';
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    header('ETag: ' . $etag);
    header('X-Robots-Tag: noindex');
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        return;
    }
    echo json_encode(['star_from' => EURO_STAR_ERAS[2][0],
        'draws' => array_map(fn($r) => [$r[0], ...array_map('intval', array_slice($r, 1))], $rows)]);
}

/* ---------- Terreno de impactos ---------- */

/*
 * Cada chave é um conjunto de pontos num mapa: nos números, cada par ordenado (a, b) de bolas diferentes
 * (20 pontos num mapa 50×50); nas estrelas, (s1, s2) e (s2, s1) num mapa 12×12. Cada sorteio cava crateras
 * nesses pontos com raio igual à distância mínima entre os pontos da chave atual e os da anterior.
 * O mesmo modelo é animado em assets/euro-terrain.js (lá ao píxel, aqui ao centro de cada célula).
 */
const EURO_CRATER_DEPTH = 0.35; // profundidade = 0,35 × raio
const EURO_CRATER_RIM = 1.35;   // o rebordo vai até 1,35 × raio
const EURO_TERRAIN_WARMUP = 50; // sorteios antes de começar a testar a hipótese

function euro_points(array $balls): array
{
    $p = [];
    foreach ($balls as $a) {
        foreach ($balls as $b) {
            if ($a !== $b) {
                $p[] = [$a, $b];
            }
        }
    }
    return $p;
}

/** Distância mínima entre duas chaves no mapa (o mapa é simétrico, por isso basta metade dos pontos atuais). */
function euro_min_dist(array $balls, array $prevPts): float
{
    $m = PHP_INT_MAX;
    $n = count($balls);
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            $x = $balls[$i];
            $y = $balls[$j];
            foreach ($prevPts as [$px, $py]) {
                $d = ($x - $px) ** 2 + ($y - $py) ** 2;
                if ($d < $m) {
                    if ($d === 0) {
                        return 0.0;
                    }
                    $m = $d;
                }
            }
        }
    }
    return sqrt($m);
}

/** Raios de impacto de uma sequência de chaves (o primeiro sorteio não tem anterior: raio 1). */
function euro_radii(array $keys): array
{
    $out = [];
    $prev = null;
    foreach ($keys as $k) {
        $out[] = $prev === null ? 1.0 : euro_min_dist($k, $prev);
        $prev = euro_points($k);
    }
    return $out;
}

/** Cava as crateras de um sorteio no terreno $h (K×K, índice (y−1)·K + x−1, valor no centro de cada célula). */
function euro_crater(array &$h, int $K, array $pts, float $r): void
{
    $R = max($r, 0.5);
    $depth = $R * EURO_CRATER_DEPTH;
    $outer = $R * EURO_CRATER_RIM;
    foreach ($pts as [$x, $y]) {
        $x0 = max(1, (int) ceil($x - $outer));
        $x1 = min($K, (int) floor($x + $outer));
        $y0 = max(1, (int) ceil($y - $outer));
        $y1 = min($K, (int) floor($y + $outer));
        for ($cy = $y0; $cy <= $y1; $cy++) {
            for ($cx = $x0; $cx <= $x1; $cx++) {
                $d = sqrt(($cx - $x) ** 2 + ($cy - $y) ** 2);
                if ($d < $R) {
                    $h[($cy - 1) * $K + $cx - 1] -= $depth * (1 - ($d / $R) ** 2);
                } elseif ($d < $outer) {
                    $h[($cy - 1) * $K + $cx - 1] += $depth * 0.25 * (1 - ($d - $R) / ($outer - $R)) ** 2;
                }
            }
        }
    }
}

/** Percentil de calma de um valor: fração dos pares mais atingidos (mais baixos) do que ele; empates contam metade. */
function euro_calm_rank(array $sorted, float $v): float
{
    $n = count($sorted);
    $lo = 0;
    $hi = $n;
    while ($lo < $hi) { // primeiro índice com valor >= v
        $mid = ($lo + $hi) >> 1;
        $sorted[$mid] < $v - 1e-12 ? $lo = $mid + 1 : $hi = $mid;
    }
    $below = $lo;
    $hi = $n;
    while ($lo < $hi) { // primeiro índice com valor > v
        $mid = ($lo + $hi) >> 1;
        $sorted[$mid] <= $v + 1e-12 ? $lo = $mid + 1 : $hi = $mid;
    }
    return ($below + ($lo - $below) / 2) / $n;
}

/** Chave "mais calma" aproximada (gulosa): o par mais calmo e depois, um a um, o número que menos impacto soma. */
function euro_greedy_key(array $h, int $K, int $size): array
{
    $best = -INF;
    $key = [1, 2];
    for ($a = 1; $a <= $K; $a++) {
        for ($b = $a + 1; $b <= $K; $b++) {
            $v = $h[($b - 1) * $K + $a - 1];
            if ($v > $best) {
                $best = $v;
                $key = [$a, $b];
            }
        }
    }
    while (count($key) < $size) {
        $best = -INF;
        $pickN = 0;
        for ($c = 1; $c <= $K; $c++) {
            if (in_array($c, $key, true)) {
                continue;
            }
            $s = 0.0;
            foreach ($key as $k) {
                $s += $h[($c - 1) * $K + $k - 1];
            }
            if ($s > $best) {
                $best = $s;
                $pickN = $c;
            }
        }
        $key[] = $pickN;
    }
    sort($key);
    return $key;
}

/**
 * Pesquisa exaustiva das chaves de 5 números com menos impacto (soma do terreno nos seus 10 pares).
 * Devolve as $want melhores com, no máximo, 3 números em comum entre si, para dar alternativas reais.
 */
function euro_landing_keys(array $h, int $want = 5): array
{
    $K = EURO_NUMS;
    $H = [];
    for ($a = 1; $a <= $K; $a++) {
        for ($b = 1; $b <= $K; $b++) {
            $H[$a][$b] = $h[($b - 1) * $K + $a - 1];
        }
    }
    $heap = new SplMinHeap();
    $keep = 300;
    $floor = -INF;
    for ($a = 1; $a <= $K - 4; $a++) {
        $Ha = $H[$a];
        for ($b = $a + 1; $b <= $K - 3; $b++) {
            $s2 = $Ha[$b];
            $Hb = $H[$b];
            for ($c = $b + 1; $c <= $K - 2; $c++) {
                $s3 = $s2 + $Ha[$c] + $Hb[$c];
                $Hc = $H[$c];
                for ($d = $c + 1; $d <= $K - 1; $d++) {
                    $s4 = $s3 + $Ha[$d] + $Hb[$d] + $Hc[$d];
                    $Hd = $H[$d];
                    for ($e = $d + 1; $e <= $K; $e++) {
                        $s5 = $s4 + $Ha[$e] + $Hb[$e] + $Hc[$e] + $Hd[$e];
                        if ($s5 > $floor) {
                            $heap->insert([$s5, [$a, $b, $c, $d, $e]]);
                            if ($heap->count() > $keep) {
                                $heap->extract();
                                $floor = $heap->top()[0];
                            }
                        }
                    }
                }
            }
        }
    }
    $all = [];
    while (!$heap->isEmpty()) {
        $all[] = $heap->extract();
    }
    $all = array_reverse($all); // melhor primeiro
    $out = [];
    foreach ($all as [$score, $key]) {
        foreach ($out as $o) {
            if (count(array_intersect($o['nums'], $key)) > 3) {
                continue 2;
            }
        }
        $out[] = ['nums' => $key, 'score' => round($score, 3)];
        if (count($out) >= $want) {
            break;
        }
    }
    return [$out, round($all[0][0] ?? 0, 3), round(end($all)[0] ?? 0, 3)];
}

function euro_radius_hist(array $radii, float $binW, int $bins): array
{
    $h = array_fill(0, $bins, 0);
    foreach ($radii as $r) {
        $h[min($bins - 1, (int) floor($r / $binW + 1e-9))]++;
    }
    $n = max(1, count($radii));
    return array_map(fn($v) => round($v / $n, 5), $h);
}

/**
 * Terreno completo + teste da hipótese "zonas muito atingidas saem menos": antes de cada sorteio (depois de
 * EURO_TERRAIN_WARMUP), vê em que percentil de calma caem os pares sorteados e quantos números acertaria
 * a chave mais calma desse momento.
 */
function euro_terrain(array $draws, array $starDraws): array
{
    $out = [];
    foreach (['nums' => [$draws, EURO_NUMS, 5], 'stars' => [$starDraws, EURO_STARS, 2]] as $kind => [$list, $K, $size]) {
        $keys = array_column($list, $kind);
        $N = count($keys);
        $radii = euro_radii($keys);
        // Terreno esperado ao acaso (média de 20 histórias aleatórias): as bordas do mapa levam menos crateras
        // só por geometria, por isso a "calma" mede-se em relação a isto e não ao terreno em bruto.
        $exp = array_fill(0, $K * $K, 0.0);
        for ($s = 0; $s < 20; $s++) {
            $sim = [];
            for ($t = 0; $t < $N; $t++) {
                $sim[] = euro_random_pick($K, $size);
            }
            foreach (euro_radii($sim) as $t => $r) {
                euro_crater($exp, $K, euro_points($sim[$t]), $r);
            }
        }
        $exp = array_map(fn($v) => $v / 20, $exp);
        // A forma do terreno esperado é posta à escala do real (mesma soma), para a calma ser relativa:
        // conta onde caíram as crateras, não se no total foram maiores ou menores.
        $sumExp = array_sum($exp) ?: -1.0;
        $h = array_fill(0, $K * $K, 0.0);
        $hits = array_fill(0, $K * $K, 0);
        $ranks = [];
        $matches = array_fill(0, $size + 1, 0);
        for ($t = 0; $t < $N; $t++) {
            $key = $keys[$t];
            if ($t >= EURO_TERRAIN_WARMUP) {
                $f = array_sum($h) / $sumExp;
                $an = [];
                foreach ($h as $i => $v) {
                    $an[$i] = $v - $exp[$i] * $f;
                }
                $pairVals = [];
                for ($a = 1; $a <= $K; $a++) {
                    for ($b = $a + 1; $b <= $K; $b++) {
                        $pairVals[] = $an[($b - 1) * $K + $a - 1];
                    }
                }
                sort($pairVals);
                for ($i = 0; $i < $size; $i++) {
                    for ($j = $i + 1; $j < $size; $j++) {
                        $ranks[] = euro_calm_rank($pairVals, $an[($key[$j] - 1) * $K + $key[$i] - 1]);
                    }
                }
                $matches[count(array_intersect(euro_greedy_key($an, $K, $size), $key))]++;
            }
            $pts = euro_points($key);
            foreach ($pts as [$x, $y]) {
                $hits[($y - 1) * $K + $x - 1]++;
            }
            euro_crater($h, $K, $pts, $radii[$t]);
        }

        // Teste: sob o acaso, o percentil de calma dos pares sorteados é uniforme (média 0,5, variância 1/12).
        $nr = count($ranks);
        $meanRank = $nr ? array_sum($ranks) / $nr : 0.5;
        $pairsPerDraw = $size * ($size - 1) / 2;
        $z = $nr ? ($meanRank - 0.5) / sqrt(1 / 12 / $nr) : 0.0;
        $played = array_sum($matches);
        $expMatch = $size * $size / $K;
        $varMatch = $size * ($size / $K) * (1 - $size / $K) * ($K - $size) / ($K - 1);
        $meanMatch = $played ? array_sum(array_map(fn($k, $c) => $k * $c, array_keys($matches), $matches)) / $played : 0.0;

        // Recordes
        $tail = array_slice($radii, 1, null, true);
        $bigT = $tail ? array_search(max($tail), $tail, true) : 0;
        $busy = array_search(max($hits), $hits, true);
        $minH = min($h);
        $deep = array_search($minH, $h, true);

        // Raios em 30 histórias aleatórias (linha de referência do histograma).
        $rnd = [];
        for ($s = 0; $s < 30; $s++) {
            $sim = [];
            for ($t = 0; $t < $N; $t++) {
                $sim[] = euro_random_pick($K, $size);
            }
            array_push($rnd, ...array_slice(euro_radii($sim), 1));
        }
        [$binW, $bins] = $kind === 'nums' ? [0.5, 21] : [1.0, 10];

        // Zonas calmas: pares e números, medidos pela anomalia final (real − esperado).
        $an = [];
        $f = array_sum($h) / $sumExp;
        foreach ($h as $i => $v) {
            $an[$i] = $v - $exp[$i] * $f;
        }
        $pairs = [];
        for ($a = 1; $a <= $K; $a++) {
            for ($b = $a + 1; $b <= $K; $b++) {
                $pairs[] = ['pair' => [$a, $b], 'h' => round($an[($b - 1) * $K + $a - 1], 3)];
            }
        }
        usort($pairs, fn($x, $y) => $y['h'] <=> $x['h']);
        $row = [];
        for ($n = 1; $n <= $K; $n++) {
            $s = 0.0;
            for ($m = 1; $m <= $K; $m++) {
                $s += $n === $m ? 0 : $an[($m - 1) * $K + $n - 1];
            }
            $row[$n] = round($s / ($K - 1), 3);
        }
        arsort($row);

        $out[$kind] = [
            'draws' => $N,
            'records' => [
                'mean_radius' => round(array_sum($tail) / max(1, count($tail)), 3),
                'median_radius' => round((function ($v) { sort($v); return $v[intdiv(count($v), 2)] ?? 0; })(array_values($tail)), 3),
                'direct_hits' => count(array_filter($tail, fn($r) => $r == 0)),
                'biggest' => ['r' => round($radii[$bigT] ?? 0, 2), 'date' => $list[$bigT]['date'] ?? '', 'key' => $keys[$bigT] ?? []],
                'busiest' => ['point' => [$busy % $K + 1, intdiv($busy, $K) + 1], 'hits' => $hits[$busy]],
                'deepest' => ['point' => [$deep % $K + 1, intdiv($deep, $K) + 1], 'depth' => round(-$minH, 2)],
            ],
            // Mapa da anomalia por célula, para a vista "locais de aterragem" da página.
            'anomaly' => array_map(fn($v) => round($v, 1), $an),
            'hist' => ['bin' => $binW, 'real' => euro_radius_hist($tail, $binW, $bins), 'random' => euro_radius_hist($rnd, $binW, $bins),
                'random_mean' => round(array_sum($rnd) / max(1, count($rnd)), 3)],
            'calm_pairs' => array_slice($pairs, 0, 10),
            'impacted_pairs' => array_reverse(array_slice($pairs, -5)),
            'calm_numbers' => array_slice($row, 0, 10, true),
            'impacted_numbers' => array_reverse(array_slice($row, -5, null, true), true),
            'hypothesis' => [
                'from' => $list[min(EURO_TERRAIN_WARMUP, $N - 1)]['date'] ?? '',
                'tested_draws' => $played, 'tested_pairs' => $nr, 'pairs_per_draw' => $pairsPerDraw,
                'mean_calm_rank' => round($meanRank, 4), 'z' => round($z, 3), 'p' => euro_z_p($z),
                'matches' => $matches, 'mean_match' => round($meanMatch, 4), 'expected_match' => round($expMatch, 4),
                'match_z' => $played ? round(($meanMatch - $expMatch) / sqrt($varMatch / $played), 3) : 0.0,
            ],
        ];
        if ($kind === 'nums') {
            [$landing, $bestScore, ] = euro_landing_keys($an);
            $out[$kind]['landing'] = $landing;
            $out[$kind]['landing_best'] = $bestScore;
        } else {
            $out[$kind]['landing'] = array_map(fn($p) => ['stars' => $p['pair'], 'score' => $p['h']], array_slice($pairs, 0, 5));
        }
    }
    return $out;
}

/* ---------- Mapa por número de ordem da chave ---------- */

/*
 * Cada chave recebe o seu número de ordem lexicográfico (1-2-3-4-5 → 0, …, 46-47-48-49-50 → 2 118 759; nas estrelas
 * 1-2 → 0, …, 11-12 → 65) e é colocada linha a linha num quadrado de lado ⌈√total⌉: 1456×1456 nos números
 * (1455² = 2 117 025 não chega) e 9×9 nas estrelas. Cada sorteio é um ponto; o raio da cratera é a distância
 * ao ponto da chave anterior. O terreno é calculado em blocos (block × block píxeis) para caber no tempo da análise.
 */

function euro_key_rank(array $key, int $n): int
{
    $k = count($key);
    $rank = 0;
    $prev = 0;
    foreach (array_values($key) as $i => $a) {
        for ($v = $prev + 1; $v < $a; $v++) {
            $rank += (int) euro_comb($n - $v, $k - $i - 1);
        }
        $prev = $a;
    }
    return $rank;
}

function euro_key_unrank(int $rank, int $n, int $k): array
{
    $key = [];
    $v = 1;
    for ($i = 0; $i < $k; $i++) {
        while (($c = (int) euro_comb($n - $v, $k - $i - 1)) <= $rank) {
            $rank -= $c;
            $v++;
        }
        $key[] = $v++;
    }
    return $key;
}

/** Cratera num terreno de G×G células (centro e raio já em unidades de célula). */
function euro_crater_grid(array &$h, int $G, float $gx, float $gy, float $R): void
{
    $depth = $R * EURO_CRATER_DEPTH;
    $outer = $R * EURO_CRATER_RIM;
    $x0 = max(0, (int) floor($gx - $outer));
    $x1 = min($G - 1, (int) ceil($gx + $outer));
    $y0 = max(0, (int) floor($gy - $outer));
    $y1 = min($G - 1, (int) ceil($gy + $outer));
    for ($j = $y0; $j <= $y1; $j++) {
        $dy2 = ($j + 0.5 - $gy) ** 2;
        for ($i = $x0; $i <= $x1; $i++) {
            $d = sqrt(($i + 0.5 - $gx) ** 2 + $dy2);
            if ($d < $R) {
                $h[$j * $G + $i] -= $depth * (1 - ($d / $R) ** 2);
            } elseif ($d < $outer) {
                $h[$j * $G + $i] += $depth * 0.25 * (1 - ($d - $R) / ($outer - $R)) ** 2;
            }
        }
    }
}

function euro_rank_terrain(array $list, string $kind, int $n, int $k, int $block, int $expSims): array
{
    $total = (int) euro_comb($n, $k);
    $side = (int) ceil(sqrt($total));
    $G = (int) ceil($side / $block);
    $keys = array_column($list, $kind);
    $N = count($keys);
    $xy = fn(int $rank) => [$rank % $side, intdiv($rank, $side)];
    $radiiOf = function (array $pts): array {
        $r = [1.0];
        for ($t = 1; $t < count($pts); $t++) {
            $r[] = hypot($pts[$t][0] - $pts[$t - 1][0], $pts[$t][1] - $pts[$t - 1][1]);
        }
        return $r;
    };
    $dig = function (array &$h, array $p, float $r) use ($G, $block): void {
        euro_crater_grid($h, $G, ($p[0] + 0.5) / $block, ($p[1] + 0.5) / $block, max($r, 0.5) / $block);
    };
    $cell = fn(array $p) => intdiv($p[1], $block) * $G + intdiv($p[0], $block);
    // Células com pelo menos uma chave (o fim da última linha fica vazio).
    $valid = [];
    for ($j = 0; $j < $G; $j++) {
        for ($i = 0; $i < $G; $i++) {
            if ($j * $block * $side + $i * $block < $total) {
                $valid[] = $j * $G + $i;
            }
        }
    }

    // Terreno esperado ao acaso (média de histórias aleatórias) e raios aleatórios para o histograma.
    $exp = array_fill(0, $G * $G, 0.0);
    $rnd = [];
    for ($s = 0; $s < $expSims; $s++) {
        $pts = [];
        for ($t = 0; $t < $N; $t++) {
            $pts[] = $xy(mt_rand(0, $total - 1));
        }
        $radii = $radiiOf($pts);
        foreach ($pts as $t => $p) {
            $dig($exp, $p, $radii[$t]);
        }
        array_push($rnd, ...array_slice($radii, 1));
    }
    $exp = array_map(fn($v) => $v / $expSims, $exp);
    $sumExp = array_sum($exp) ?: -1.0;

    $ranks = array_map(fn($key) => euro_key_rank($key, $n), $keys);
    $pts = array_map($xy, $ranks);
    $radii = $radiiOf($pts);
    $h = array_fill(0, $G * $G, 0.0);
    $hits = array_fill(0, $G * $G, 0);
    $calm = [];
    $matches = array_fill(0, $k + 1, 0);
    $centerKey = function (int $c) use ($G, $block, $side, $total, $n, $k): array {
        $px = min($side - 1, ($c % $G) * $block + intdiv($block, 2));
        $py = min($side - 1, intdiv($c, $G) * $block + intdiv($block, 2));
        $rank = $py * $side + $px;
        if ($rank >= $total) {
            $rank = intdiv($c, $G) * $block * $side + ($c % $G) * $block;
        }
        return [euro_key_unrank($rank, $n, $k), $rank];
    };
    for ($t = 0; $t < $N; $t++) {
        if ($t >= EURO_TERRAIN_WARMUP) {
            $f = array_sum($h) / $sumExp;
            $vals = [];
            $bestC = $valid[0];
            $best = -INF;
            foreach ($valid as $c) {
                $v = $h[$c] - $exp[$c] * $f;
                $vals[] = $v;
                if ($v > $best) {
                    $best = $v;
                    $bestC = $c;
                }
            }
            sort($vals);
            $c = $cell($pts[$t]);
            $calm[] = euro_calm_rank($vals, $h[$c] - $exp[$c] * $f);
            $matches[count(array_intersect($centerKey($bestC)[0], $keys[$t]))]++;
        }
        $hits[$cell($pts[$t])]++;
        $dig($h, $pts[$t], $radii[$t]);
    }

    $f = array_sum($h) / $sumExp;
    $an = [];
    foreach ($h as $c => $v) {
        $an[$c] = $v - $exp[$c] * $f;
    }
    $validSet = array_flip($valid);
    $byCalm = $valid;
    usort($byCalm, fn($a, $b) => $an[$b] <=> $an[$a]);
    // Locais de aterragem: as células mais calmas, afastadas pelo menos 3 células umas das outras.
    $landing = [];
    foreach ($byCalm as $c) {
        foreach ($landing as $l) {
            if (max(abs($l['cell'][0] - 1 - $c % $G), abs($l['cell'][1] - 1 - intdiv($c, $G))) < 3 && $block > 1) {
                continue 2;
            }
        }
        [$key, $rank] = $centerKey($c);
        $landing[] = [$kind => $key, 'rank' => $rank, 'cell' => [$c % $G + 1, intdiv($c, $G) + 1], 'score' => round($an[$c], 2)];
        if (count($landing) >= 5) {
            break;
        }
    }

    $nr = count($calm);
    $meanRank = $nr ? array_sum($calm) / $nr : 0.5;
    $z = $nr ? ($meanRank - 0.5) / sqrt(1 / 12 / $nr) : 0.0;
    $played = array_sum($matches);
    $varMatch = $k * ($k / $n) * (1 - $k / $n) * ($n - $k) / ($n - 1);
    $meanMatch = $played ? array_sum(array_map(fn($m, $c) => $m * $c, array_keys($matches), $matches)) / $played : 0.0;
    $tail = array_slice($radii, 1, null, true);
    $bigT = $tail ? array_search(max($tail), $tail, true) : 0;
    $busy = array_search(max($hits), $hits, true);
    $deepVal = INF;
    $deep = 0;
    foreach ($valid as $c) {
        if ($h[$c] < $deepVal) {
            $deepVal = $h[$c];
            $deep = $c;
        }
    }
    $sortedTail = array_values($tail);
    sort($sortedTail);
    $binW = $block > 1 ? 100.0 : 1.0;
    $bins = (int) ceil($side * M_SQRT2 / $binW) + 1;

    return [
        'total' => $total, 'side' => $side, 'block' => $block, 'grid' => $G, 'draws' => $N,
        'last_rank' => end($ranks),
        'anomaly' => array_map(fn($c) => isset($validSet[$c]) ? round($an[$c], 1) : null, range(0, $G * $G - 1)),
        'records' => [
            'mean_radius' => round(array_sum($tail) / max(1, count($tail)), 2),
            'median_radius' => round($sortedTail[intdiv(count($sortedTail), 2)] ?? 0, 2),
            'direct_hits' => count(array_filter($tail, fn($r) => $r == 0)),
            'biggest' => ['r' => round($radii[$bigT] ?? 0, 1), 'date' => $list[$bigT]['date'] ?? '', 'key' => $keys[$bigT] ?? []],
            'busiest' => ['point' => [$busy % $G + 1, intdiv($busy, $G) + 1], 'hits' => $hits[$busy]],
            'deepest' => ['point' => [$deep % $G + 1, intdiv($deep, $G) + 1], 'depth' => round(-$deepVal, 1)],
        ],
        'hist' => ['bin' => $binW, 'real' => euro_radius_hist($tail, $binW, $bins), 'random' => euro_radius_hist($rnd, $binW, $bins),
            'random_mean' => round(array_sum($rnd) / max(1, count($rnd)), 2)],
        'landing' => $landing,
        'hypothesis' => [
            'from' => $list[min(EURO_TERRAIN_WARMUP, $N - 1)]['date'] ?? '',
            'tested_draws' => $played, 'mean_calm_rank' => round($meanRank, 4), 'z' => round($z, 3), 'p' => euro_z_p($z),
            'matches' => $matches, 'mean_match' => round($meanMatch, 4), 'expected_match' => round($k * $k / $n, 4),
            'match_z' => $played ? round(($meanMatch - $k * $k / $n) / sqrt($varMatch / $played), 3) : 0.0,
        ],
    ];
}

/** Mapas calculados na análise (calma vs esperado e locais de aterragem) para as vistas da página. */
function euro_maps_json(): void
{
    $r = euro_public() ? euro_result() : null;
    if (!$r || empty($r['terrain'])) {
        not_found();
        return;
    }
    $t = $r['terrain'];
    $pairsOf = function (array $key): array {
        $out = [];
        foreach ($key as $a) {
            foreach ($key as $b) {
                if ($a !== $b) {
                    $out[] = [$a, $b];
                }
            }
        }
        return $out;
    };
    $maps = [
        'nums' => ['grid' => EURO_NUMS, 'anomaly' => $t['nums']['anomaly'], 'marks' => $pairsOf($t['nums']['landing'][0]['nums'] ?? []),
            'key' => $t['nums']['landing'][0]['nums'] ?? []],
        'stars' => ['grid' => EURO_STARS, 'anomaly' => $t['stars']['anomaly'], 'marks' => $pairsOf($t['stars']['landing'][0]['stars'] ?? []),
            'key' => $t['stars']['landing'][0]['stars'] ?? []],
    ];
    foreach (['rank_nums' => ['rnums', 'nums'], 'rank_stars' => ['rstars', 'stars']] as $src => [$name, $kind]) {
        if (isset($t[$src])) {
            $m = $t[$src];
            $maps[$name] = ['grid' => $m['grid'], 'anomaly' => $m['anomaly'], 'marks' => array_column($m['landing'], 'cell'),
                'key' => $m['landing'][0][$kind] ?? []];
        }
    }
    $body = json_encode(['generated_at' => $r['generated_at'], 'maps' => $maps]);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    header('X-Robots-Tag: noindex');
    echo $body;
}

/* ---------- Machine learning: dá para prever a próxima zona de impacto? ---------- */

/*
 * Dois modelos, ambos treinados só com o passado: nos primeiros EURO_ML_TRAIN dos sorteios (depois do aquecimento)
 * escolhem-se os parâmetros; nos restantes, que o modelo nunca viu, mede-se se prevê melhor do que o acaso.
 */
const EURO_ML_TRAIN = 0.6;
const EURO_ML_ZONES = 8; // o Key map de 1456×1456 dividido em 8×8 zonas de 182×182 chaves

/** Média, desvio-padrão da média, z e valor-p (bilateral) de uma lista de diferenças por sorteio. */
function euro_mean_z(array $d): array
{
    $n = count($d);
    if ($n < 2) {
        return ['mean' => 0.0, 'z' => 0.0, 'p' => 1.0, 'n' => $n];
    }
    $mean = array_sum($d) / $n;
    $var = 0.0;
    foreach ($d as $v) {
        $var += ($v - $mean) ** 2;
    }
    $se = sqrt($var / ($n - 1) / $n) ?: 1e-12;
    $z = $mean / $se;
    return ['mean' => $mean, 'z' => round($z, 3), 'p' => euro_z_p($z), 'n' => $n];
}

/**
 * Modelo de impactos tipo Hawkes no Key map. Cada zona z tem uma probabilidade base μz (fração das chaves que lá estão)
 * e uma "memória" dos impactos anteriores: Sz = Σ núcleo gaussiano(distância, σ) × e^(−idade/τ), normalizada.
 * P(z) ∝ μz · e^(α·Sz). α > 0: zonas atingidas atraem; α < 0: repelem (a hipótese da Lua); α = 0: sem memória.
 */
function euro_ml_hawkes(array $draws): array
{
    $n = EURO_NUMS;
    $k = EURO_PICK;
    $total = (int) euro_comb($n, $k);
    $side = (int) ceil(sqrt($total));
    $Z = EURO_ML_ZONES;
    $zs = $side / $Z;
    $lastX = ($total - 1) % $side;
    $lastY = intdiv($total - 1, $side);
    // Probabilidade base de cada zona = chaves válidas na zona / total.
    $mu = [];
    $centers = [];
    for ($j = 0; $j < $Z; $j++) {
        for ($i = 0; $i < $Z; $i++) {
            $x0 = (int) round($i * $zs); $x1 = (int) round(($i + 1) * $zs) - 1;
            $y0 = (int) round($j * $zs); $y1 = (int) round(($j + 1) * $zs) - 1;
            $cells = ($x1 - $x0 + 1) * ($y1 - $y0 + 1);
            if ($lastY >= $y0 && $lastY <= $y1) {
                $cells -= max(0, $x1 - max($x0, $lastX + 1) + 1); // fim da última linha, sem chaves
            }
            $cells -= max(0, $y1 - max($y0, $lastY + 1) + 1) * ($x1 - $x0 + 1);
            $mu[] = $cells / $total;
            $centers[] = [($x0 + $x1) / 2, ($y0 + $y1) / 2];
        }
    }
    $Nz = count($mu);
    $logMu = array_map(fn($m) => log($m), $mu);
    $pts = [];
    $zone = [];
    foreach ($draws as $d) {
        $r = euro_key_rank($d['nums'], $n);
        $p = [$r % $side, intdiv($r, $side)];
        $pts[] = $p;
        $zone[] = min($Z - 1, (int) floor($p[1] / $zs)) * $Z + min($Z - 1, (int) floor($p[0] / $zs));
    }
    $N = count($draws);
    $start = EURO_TERRAIN_WARMUP;
    $split = $start + (int) floor(($N - $start) * EURO_ML_TRAIN);

    // Núcleos por σ: w[σ][t][z].
    $sigmas = [120, 250, 500];
    $taus = [3, 15, 60];
    $alphas = [-4, -2, -1, -0.5, -0.25, 0, 0.25, 0.5, 1, 2, 4];
    $kernels = [];
    foreach ($sigmas as $s) {
        foreach ($pts as $t => [$px, $py]) {
            foreach ($centers as $z => [$cx, $cy]) {
                $kernels[$s][$t][$z] = exp(-(($px - $cx) ** 2 + ($py - $cy) ** 2) / (2 * $s * $s));
            }
        }
    }
    // Percorre a história com (σ, τ, α) e devolve, para cada t ≥ $start, o log da probabilidade dada à zona sorteada.
    $run = function (int $s, float $tau, float $alpha, int $from, int $to, bool $detail = false) use ($kernels, $zone, $logMu, $Nz, $mu) {
        $decay = exp(-1 / $tau);
        $norm = 1 - $decay; // S fica na escala de "média ponderada" dos núcleos
        $S = array_fill(0, $Nz, 0.0);
        $out = [];
        for ($t = 0; $t < $to; $t++) {
            if ($t >= $from) {
                $logits = [];
                $max = -INF;
                for ($z = 0; $z < $Nz; $z++) {
                    $logits[$z] = $logMu[$z] + $alpha * $S[$z] * $norm;
                    $max = max($max, $logits[$z]);
                }
                $sum = 0.0;
                foreach ($logits as $l) {
                    $sum += exp($l - $max);
                }
                $lse = $max + log($sum);
                $row = ['ll' => $logits[$zone[$t]] - $lse, 'base' => $logMu[$zone[$t]]];
                if ($detail) {
                    $best = array_search(max($logits), $logits, true);
                    $row += ['best' => $best, 'hit' => $best === $zone[$t], 'mu_best' => $mu[$best]];
                }
                $out[] = $row;
            }
            for ($z = 0; $z < $Nz; $z++) {
                $S[$z] = $S[$z] * $decay + $kernels[$s][$t][$z];
            }
        }
        return [$out, $S];
    };

    // Treino: melhor (σ, τ, α) pela verosimilhança nos sorteios de treino.
    $best = null;
    $grid = [];
    foreach ($sigmas as $s) {
        foreach ($taus as $tau) {
            foreach ($alphas as $a) {
                [$rows] = $run($s, $tau, $a, $start, $split);
                $ll = array_sum(array_column($rows, 'll'));
                if ($best === null || $ll > $best['ll']) {
                    $best = ['sigma' => $s, 'tau' => $tau, 'alpha' => $a, 'll' => $ll];
                }
                if ($a == 0) {
                    $grid['ll0'] = $ll;
                }
            }
        }
    }
    // Teste fora da amostra.
    [$rows] = $run($best['sigma'], $best['tau'], $best['alpha'], $split, $N, true);
    $diff = array_map(fn($r) => ($r['ll'] - $r['base']) / M_LN2, $rows); // bits ganhos por sorteio vs. acaso
    $stat = euro_mean_z($diff);
    $hits = count(array_filter($rows, fn($r) => $r['hit']));
    $expHits = array_sum(array_column($rows, 'mu_best'));
    $varHits = array_sum(array_map(fn($r) => $r['mu_best'] * (1 - $r['mu_best']), $rows));
    $matches = [];
    $centerKey = function (int $z) use ($centers, $side, $total, $n, $k): array {
        $rank = (int) round($centers[$z][1]) * $side + (int) round($centers[$z][0]);
        return euro_key_unrank(min($rank, $total - 1), $n, $k);
    };
    foreach ($rows as $i => $r) {
        $matches[] = count(array_intersect($centerKey($r['best']), $draws[$split + $i]['nums']));
    }
    // Previsão para o próximo sorteio, com toda a história.
    [, $S] = $run($best['sigma'], $best['tau'], $best['alpha'], $N, $N);
    $decay = exp(-1 / $best['tau']);
    $logits = [];
    foreach ($S as $z => $v) {
        $logits[$z] = $logMu[$z] + $best['alpha'] * $v * (1 - $decay);
    }
    $max = max($logits);
    $sum = array_sum(array_map(fn($l) => exp($l - $max), $logits));
    $next = array_map(fn($l) => exp($l - $max) / $sum, $logits);
    $ratio = [];
    foreach ($next as $z => $p) {
        $ratio[$z] = $p / $mu[$z];
    }
    arsort($ratio);
    $top = [];
    foreach (array_slice($ratio, 0, 3, true) as $z => $rt) {
        $top[] = ['zone' => [$z % $Z + 1, intdiv($z, $Z) + 1], 'p' => round($next[$z], 5), 'base' => round($mu[$z], 5),
            'ratio' => round($rt, 4), 'key' => $centerKey($z)];
    }
    $varMatch = $k * ($k / $n) * (1 - $k / $n) * ($n - $k) / ($n - 1);
    $meanMatch = array_sum($matches) / max(1, count($matches));
    return [
        'zones' => $Z, 'zone_size' => round($zs, 1), 'train' => [$draws[$start]['date'], $draws[$split - 1]['date'], $split - $start],
        'test' => [$draws[$split]['date'], $draws[$N - 1]['date'], $N - $split],
        'params' => ['sigma' => $best['sigma'], 'tau' => $best['tau'], 'alpha' => $best['alpha']],
        'train_gain_bits' => round(($best['ll'] - $grid['ll0']) / M_LN2, 3),
        'gain_bits' => round($stat['mean'], 5), 'z' => $stat['z'], 'p' => $stat['p'],
        'hits' => $hits, 'expected_hits' => round($expHits, 2), 'hits_z' => round(($hits - $expHits) / sqrt($varHits ?: 1), 3),
        'mean_match' => round($meanMatch, 4), 'expected_match' => $k * $k / $n,
        'match_z' => round(($meanMatch - $k * $k / $n) / sqrt($varMatch / max(1, count($matches))), 3),
        'next' => array_map(fn($p) => round($p, 5), $next), 'base' => array_map(fn($m) => round($m, 5), $mu), 'next_top' => $top,
    ];
}

/** Resolve A·x = b (sistema pequeno, eliminação de Gauss com pivô). */
function euro_solve(array $A, array $b): array
{
    $n = count($b);
    for ($i = 0; $i < $n; $i++) {
        $A[$i][] = $b[$i];
    }
    for ($c = 0; $c < $n; $c++) {
        $p = $c;
        for ($r = $c + 1; $r < $n; $r++) {
            if (abs($A[$r][$c]) > abs($A[$p][$c])) {
                $p = $r;
            }
        }
        [$A[$c], $A[$p]] = [$A[$p], $A[$c]];
        $piv = $A[$c][$c] ?: 1e-12;
        for ($r = 0; $r < $n; $r++) {
            if ($r !== $c) {
                $f = $A[$r][$c] / $piv;
                for ($j = $c; $j <= $n; $j++) {
                    $A[$r][$j] -= $f * $A[$c][$j];
                }
            }
        }
    }
    $x = [];
    for ($i = 0; $i < $n; $i++) {
        $x[$i] = $A[$i][$n] / ($A[$i][$i] ?: 1e-12);
    }
    return $x;
}

/**
 * Regressão logística: probabilidade de cada número sair no próximo sorteio a partir de 5 variáveis do passado.
 * Treino por IRLS (Newton) nos sorteios de treino; avaliação fora da amostra contra p = 0,1.
 */
function euro_ml_logit(array $draws): array
{
    $n = EURO_NUMS;
    $N = count($draws);
    $start = EURO_TERRAIN_WARMUP;
    $split = $start + (int) floor(($N - $start) * EURO_ML_TRAIN);
    $names = ['Draws since last appearance (log)', 'Times drawn in the last 10 draws', 'Long-run frequency so far',
        'Was in the previous draw', 'Recent activity of neighbours (±1, ±2)'];
    // Variáveis de cada número antes de cada sorteio t (só com sorteios < t).
    $X = [];
    $Y = [];
    $last = array_fill(1, $n, -1);
    $count = array_fill(1, $n, 0);
    $recent = array_fill(1, $n, []);
    $neigh = array_fill(1, $n, 0.0);
    $prev = [];
    for ($t = 0; $t <= $N; $t++) {
        if ($t >= $start) {
            $drawn = $t < $N ? array_flip($draws[$t]['nums']) : [];
            for ($b = 1; $b <= $n; $b++) {
                $gap = $last[$b] < 0 ? $t + 1 : $t - $last[$b];
                $X[$t][$b] = [log(1 + $gap), count(array_filter($recent[$b], fn($i) => $i >= $t - 10)), $count[$b] / max(1, $t),
                    isset($prev[$b]) ? 1.0 : 0.0, $neigh[$b]];
                $Y[$t][$b] = isset($drawn[$b]) ? 1 : 0;
            }
        }
        if ($t === $N) {
            break;
        }
        $prev = array_flip($draws[$t]['nums']);
        for ($b = 1; $b <= $n; $b++) {
            $neigh[$b] *= exp(-1 / 10);
        }
        foreach ($draws[$t]['nums'] as $b) {
            $last[$b] = $t;
            $count[$b]++;
            $recent[$b][] = $t;
            foreach ([-2, -1, 1, 2] as $o) {
                if ($b + $o >= 1 && $b + $o <= $n) {
                    $neigh[$b + $o] += 1;
                }
            }
        }
    }
    // Normalização com média e desvio do treino.
    $F = count($names);
    $mean = array_fill(0, $F, 0.0);
    $sd = array_fill(0, $F, 0.0);
    $m = 0;
    for ($t = $start; $t < $split; $t++) {
        foreach ($X[$t] as $x) {
            foreach ($x as $f => $v) {
                $mean[$f] += $v;
            }
            $m++;
        }
    }
    $mean = array_map(fn($v) => $v / $m, $mean);
    for ($t = $start; $t < $split; $t++) {
        foreach ($X[$t] as $x) {
            foreach ($x as $f => $v) {
                $sd[$f] += ($v - $mean[$f]) ** 2;
            }
        }
    }
    $sd = array_map(fn($v) => sqrt($v / $m) ?: 1.0, $sd);
    $row = fn(array $x) => array_merge([1.0], array_map(fn($v, $f) => ($v - $mean[$f]) / $sd[$f], $x, array_keys($x)));
    $sig = fn(float $z) => 1 / (1 + exp(-$z));

    // IRLS
    $beta = array_merge([log(0.1 / 0.9)], array_fill(0, $F, 0.0));
    $P = $F + 1;
    $H = [];
    for ($it = 0; $it < 12; $it++) {
        $g = array_fill(0, $P, 0.0);
        $H = array_fill(0, $P, array_fill(0, $P, 0.0));
        for ($t = $start; $t < $split; $t++) {
            foreach ($X[$t] as $b => $x) {
                $r = $row($x);
                $z = 0.0;
                foreach ($r as $i => $v) {
                    $z += $beta[$i] * $v;
                }
                $p = $sig($z);
                $w = $p * (1 - $p);
                $e = $Y[$t][$b] - $p;
                for ($i = 0; $i < $P; $i++) {
                    $g[$i] += $e * $r[$i];
                    for ($j = $i; $j < $P; $j++) {
                        $H[$i][$j] += $w * $r[$i] * $r[$j];
                    }
                }
            }
        }
        for ($i = 0; $i < $P; $i++) {
            $H[$i][$i] += 1e-6;
            for ($j = 0; $j < $i; $j++) {
                $H[$i][$j] = $H[$j][$i];
            }
        }
        $step = euro_solve($H, $g);
        foreach ($step as $i => $v) {
            $beta[$i] += $v;
        }
        if (max(array_map('abs', $step)) < 1e-8) {
            break;
        }
    }
    // Erros-padrão: diagonal da inversa do Hessiano.
    $coefs = [];
    for ($i = 1; $i < $P; $i++) {
        $e = array_fill(0, $P, 0.0);
        $e[$i] = 1.0;
        $se = sqrt(max(1e-18, euro_solve($H, $e)[$i]));
        $z = $beta[$i] / $se;
        $coefs[] = ['name' => $names[$i - 1], 'beta' => round($beta[$i], 4), 'z' => round($z, 2), 'p' => euro_z_p($z)];
    }
    $predict = function (int $t) use ($X, $row, $beta, $sig): array {
        $out = [];
        foreach ($X[$t] as $b => $x) {
            $z = 0.0;
            foreach ($row($x) as $i => $v) {
                $z += $beta[$i] * $v;
            }
            $out[$b] = $sig($z);
        }
        return $out;
    };
    // Teste fora da amostra: bits ganhos por sorteio vs. p = 0,1 e números certos com os 5 mais prováveis.
    $diff = [];
    $matches = [];
    $base = 0.1;
    for ($t = $split; $t < $N; $t++) {
        $p = $predict($t);
        $d = 0.0;
        foreach ($p as $b => $pb) {
            $y = $Y[$t][$b];
            $d += ($y ? log($pb) - log($base) : log(1 - $pb) - log(1 - $base)) / M_LN2;
        }
        $diff[] = $d;
        arsort($p);
        $matches[] = count(array_intersect(array_slice(array_keys($p), 0, 5), $draws[$t]['nums']));
    }
    $stat = euro_mean_z($diff);
    $k = EURO_PICK;
    $varMatch = $k * ($k / $n) * (1 - $k / $n) * ($n - $k) / ($n - 1);
    $meanMatch = array_sum($matches) / max(1, count($matches));
    $next = $predict($N);
    $nextSorted = $next;
    arsort($nextSorted);
    return [
        'train' => [$draws[$start]['date'], $draws[$split - 1]['date'], $split - $start],
        'test' => [$draws[$split]['date'], $draws[$N - 1]['date'], $N - $split],
        'coefs' => $coefs,
        'gain_bits' => round($stat['mean'], 5), 'z' => $stat['z'], 'p' => $stat['p'],
        'mean_match' => round($meanMatch, 4), 'expected_match' => $k * $k / $n,
        'match_z' => round(($meanMatch - $k * $k / $n) / sqrt($varMatch / max(1, count($matches))), 3),
        'next' => array_map(fn($v) => round($v, 5), $next),
        'next_top' => array_map('intval', array_slice(array_keys($nextSorted), 0, 5)),
        'next_range' => [round(min($next), 4), round(max($next), 4)],
    ];
}

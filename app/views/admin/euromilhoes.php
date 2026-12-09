<?php
/** @var int $count @var array $recent @var array|null $r */
$n = fn(int|float $v) => number_format((float) $v, 0, ',', ' ');
$sims = (int) setting('euro_sims', '1000');
$perSim = $r ? $r['draws'] + $r['star_draws'] : 3000; // sorteios simulados por história
$busy = "this.querySelectorAll('button').forEach(b => { b.disabled = true; }); this.querySelector('button').textContent = 'A trabalhar…';";
?>
<div class="head">
    <h1>Euromilhões</h1>
    <?php if (euro_public()): ?><a class="btn" href="<?= EURO_PATH ?>" target="_blank">Ver página pública ↗</a><?php endif; ?>
</div>

<div class="stats">
    <div class="stat"><b><?= $n($count) ?></b><span>sorteios guardados</span></div>
    <div class="stat"><b><?= $recent ? e(date('d/m/Y', strtotime($recent[0]['date']))) : '—' ?></b><span>último sorteio</span></div>
    <div class="stat"><b><?= setting('euro_updated_at') ? e(format_date(setting('euro_updated_at'))) : '—' ?></b><span>chaves atualizadas</span></div>
    <div class="stat"><b><?= $r ? e(format_date($r['generated_at'])) : '—' ?></b><span>última análise<?= $r ? ' · ' . $r['seconds'] . ' s' : '' ?></span></div>
</div>

<?php if ($r): ?>
    <div class="card">
        <h2>Resultado da última análise</h2>
        <p><?= $n($r['draws']) ?> sorteios (<?= e($r['first_date']) ?> → <?= e($r['last']['date']) ?>),
            <?= $n($r['sims']) ?> histórias simuladas (<?= $n($r['simulated_draws']) ?> sorteios Monte Carlo).</p>
        <?php $sig = $r['bias']['significant_tests']; ?>
        <p><?= $sig === 0
                ? '<strong class="ok-text">Nenhum enviesamento estatisticamente significativo</strong> em ' . count($r['tests']) . ' testes (Holm-Bonferroni, α = 0,05).'
                : '<strong class="danger-text">' . $sig . ' teste(s) significativo(s)</strong> após correção de Holm-Bonferroni — veja a página pública.' ?></p>
        <?php if (!empty($r['terrain'])): $tn = $r['terrain']['nums']; $ts = $r['terrain']['stars']; ?>
            <p><strong>Terreno de impactos.</strong> Chave mais calma (menos atingida do que o acaso previa):
                <?= implode(' · ', $tn['landing'][0]['nums'] ?? []) ?> + <?= implode(' · ', $ts['landing'][0]['stars'] ?? []) ?>.
                Hipótese “zonas calmas saem mais”: percentil médio dos pares sorteados <?= number_format($tn['hypothesis']['mean_calm_rank'] * 100, 1, ',', ' ') ?> %
                (acaso: 50 %, p = <?= number_format($tn['hypothesis']['p'], 3, ',', ' ') ?>); a chave mais calma acertaria
                <?= number_format($tn['hypothesis']['mean_match'], 3, ',', ' ') ?> números por sorteio (acaso: 0,5).</p>
        <?php endif; ?>
        <?php if (!empty($r['ml'])): $hk = $r['ml']['hawkes']; $lg = $r['ml']['logit']; ?>
            <p><strong>Machine learning</strong> (treino até ao sorteio de <?= e($hk['train'][1]) ?>, avaliado em <?= $hk['test'][2] ?> sorteios que os modelos não viram):
                modelo de impactos (Hawkes, α = <?= $hk['params']['alpha'] ?>) <?= number_format($hk['gain_bits'], 5, ',', ' ') ?> bits/sorteio vs. acaso (p = <?= number_format($hk['p'], 3, ',', ' ') ?>);
                regressão logística <?= number_format($lg['gain_bits'], 5, ',', ' ') ?> bits/sorteio (p = <?= number_format($lg['p'], 3, ',', ' ') ?>).
                Valores negativos ou não significativos = não preveem melhor do que o acaso.</p>
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="card">
    <h2>Atualizar e analisar</h2>
    <p class="hint">“Atualizar chaves” descarrega o histórico da fonte, junta os sorteios novos e refaz a análise.
        “Executar análise” só refaz os cálculos com os sorteios que já estão guardados.</p>
    <div class="actions">
        <form method="post" onsubmit="<?= $busy ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="import">
            <button class="btn primary">Atualizar chaves</button>
        </form>
        <form method="post" onsubmit="<?= $busy ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="analyze">
            <button class="btn"<?= $count < 100 ? ' disabled title="Atualize as chaves primeiro"' : '' ?>>Executar análise agora</button>
        </form>
    </div>
</div>

<form class="card" method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="settings">
    <h2>Definições</h2>
    <label><input type="checkbox" name="euro_enabled" value="1"<?= euro_enabled() ? ' checked' : '' ?>>
        Mostrar a página pública <code><?= EURO_PATH ?></code> e o link “Euromilhões” no rodapé</label>
    <p class="hint">A página só aparece depois da primeira análise.</p>
    <label>Simulações Monte Carlo
        <select name="euro_sims">
            <?php foreach (EURO_SIM_CHOICES as $c): ?>
                <option value="<?= $c ?>"<?= $c === $sims ? ' selected' : '' ?>><?= $n($c) ?> histórias (≈ <?= number_format($c * $perSim / 1e6, 1, ',', ' ') ?> milhões de sorteios)</option>
            <?php endforeach; ?>
        </select>
    </label>
    <p class="hint">Cada história simula tantos sorteios como os reais. Mais simulações dão valores-p mais precisos mas demoram mais
        (com 1 000 histórias, a análise completa com o terreno leva cerca de 25 segundos).</p>
    <label>Fonte dos sorteios (JSON)
        <input type="url" name="euro_source_url" value="<?= e(setting('euro_source_url', EURO_SOURCE)) ?>">
    </label>
    <p class="hint">Formato da <a href="https://github.com/LDinisPT/euromilhoes-api" target="_blank" rel="noopener">euromilhoes-api</a>:
        lista de <code>{"date", "nums", "stars", "jackpot"}</code>. Vazio repõe a fonte por omissão.</p>
    <button class="btn primary">Guardar</button>
</form>

<?php if ($recent): ?>
    <section class="card">
        <h2>Últimos sorteios</h2>
        <table class="table">
            <tr><th>Data</th><th>Números</th><th>Estrelas</th><th>Jackpot</th></tr>
            <?php foreach ($recent as $d): ?>
                <tr>
                    <td class="nowrap"><?= e($d['date']) ?></td>
                    <td><?= implode(' · ', [$d['n1'], $d['n2'], $d['n3'], $d['n4'], $d['n5']]) ?></td>
                    <td><?= $d['s1'] ?> · <?= $d['s2'] ?></td>
                    <td class="nowrap"><?= $d['jackpot'] !== null ? $n((float) $d['jackpot']) . ' €' : '—' ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </section>
<?php endif; ?>

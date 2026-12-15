<?php

namespace App\Services;

use App\Models\Concurso;
use App\Models\GeneratedGame;

class GameGeneratorService
{
    public function __construct(
        private FrequencyAnalyzer $frequency,
        private CycleAnalyzer $cycle,
        private PatternFilter $filter
    ) {}

    private function weights(): array
    {
        // Pesos recalibrados: soma e pares ainda dominam,
        // mas terminações e sequência ganham peso (relevância real na Lotofácil)
        return [
            'soma'         => 0.18,
            'pares'        => 0.14,
            'faixas'       => 0.14,
            'primos'       => 0.08,
            'fibonacci'    => 0.06,
            'sequencia'    => 0.10,
            'terminacoes'  => 0.10,
        ];
    }

    public function generateDiverse(int $quantidade = 10, int $candidatosBase = 5000): array
    {
        return $this->generateDiverseForTarget($quantidade, $candidatosBase, null);
    }

    public function generateDiverseForTarget(
        int $quantidade = 10,
        int $candidatosBase = 5000,
        ?int $ateConcurso = null
    ): array {
        $weights = $this->weights();

        // 1) Sinais estatísticos do histórico (sem vazamento: filtrado por ateConcurso)
        $lifts = $this->frequency->getThermalLift(50, $ateConcurso);
        $emRetorno = $this->cycle->getDezenasEmRetorno($ateConcurso);
        $mediaRep = $this->cycle->getAverageRepetitions(100, $ateConcurso);

        // 2) Último concurso anterior ao alvo
        $ultimoQuery = Concurso::orderByDesc('numero_concurso');
        if ($ateConcurso !== null) {
            $ultimoQuery->where('numero_concurso', '<', $ateConcurso);
        }
        $ultimoConcurso = $ultimoQuery->first();
        $ultimasDezenas = $ultimoConcurso
            ? array_map('intval', (array) $ultimoConcurso->dezenas)
            : [];

        // 3) Co-ocorrência (opcional — custo alto; use janela 200)
        $coOcc = $this->frequency->getCoOccurrence(200, $ateConcurso);
        // Normaliza co-ocorrência para [0,1]
        $maxCo = 0;
        foreach ($coOcc as $row) {
            $m = max($row);
            if ($m > $maxCo) $maxCo = $m;
        }

        $candidatos = $this->filter->generateCandidates($candidatosBase);

        $pontuados = [];
        foreach ($candidatos as $dezenas) {
            $scoreBase = $this->filter->scoreGame($dezenas, $weights);

            // Bônus hot: lift suavizado, apenas acima de 1.15
            $bonusHot = 0.0;
            foreach ($dezenas as $d) {
                $l = $lifts[$d] ?? 1.0;
                if ($l > 1.15) {
                    $bonusHot += ($l - 1.15) * 0.25; // até ~0.05 por dezena
                }
            }
            // Normaliza para não dominar
            $bonusHot = min(0.10, $bonusHot / 15);

            // Bônus ciclo: dezenas atrasadas
            $bonusCiclo = 0.0;
            foreach ($dezenas as $d) {
                if (in_array($d, $emRetorno, true)) {
                    $bonusCiclo += 0.02;
                }
            }
            $bonusCiclo = min(0.08, $bonusCiclo);

            // Repetição do último concurso: curva gaussiana em torno da média histórica
            $bonusRepeticao = 0.0;
            if (!empty($ultimasDezenas)) {
                $repetidas = count(array_intersect($dezenas, $ultimasDezenas));
                $z = ($repetidas - $mediaRep) / 1.5; // σ ~1.5 na Lotofácil
                $bonusRepeticao = 0.06 * exp(-0.5 * $z * $z);
            }

            // Co-ocorrência: soma a força dos pares
            $bonusCo = 0.0;
            if ($maxCo > 0) {
                $n = count($dezenas);
                $somaCo = 0;
                $paresN = 0;
                for ($i = 0; $i < $n; $i++) {
                    for ($j = $i + 1; $j < $n; $j++) {
                        $somaCo += $coOcc[$dezenas[$i]][$dezenas[$j]] ?? 0;
                        $paresN++;
                    }
                }
                $bonusCo = $paresN > 0 ? ($somaCo / $paresN) / $maxCo * 0.06 : 0;
            }

            $scoreTotal = $scoreBase + $bonusHot + $bonusCiclo + $bonusRepeticao + $bonusCo;

            $pontuados[] = [
                'dezenas'          => $dezenas,
                'score_total'      => round($scoreTotal, 4),
                'score_frequencia' => round($bonusHot, 4),
                'score_ciclo'      => round($bonusCiclo, 4),
                'score_repeticao'  => round($bonusRepeticao, 4),
                'score_soma'       => round(
                    $weights['soma'] * exp(-0.5 * ((array_sum($dezenas) - 195) / 28) ** 2),
                    4
                ),
                'score_coocorrencia' => round($bonusCo, 4),
            ];
        }

        usort($pontuados, fn($a, $b) => $b['score_total'] <=> $a['score_total']);

        return $this->selecionarDiversos($pontuados, $quantidade);
    }

    /**
     * Seleção com penalidade de sobreposição progressiva.
     * Evita jogos quase idênticos e promove diversidade real.
     */
    private function selecionarDiversos(array $pontuados, int $quantidade): array
    {
        $selecionados = [];
        $pool = $pontuados;

        while (count($selecionados) < $quantidade && !empty($pool)) {
            $melhorIdx = null;
            $melhorScoreAjustado = -INF;

            foreach ($pool as $i => $cand) {
                $penalidade = 0.0;
                foreach ($selecionados as $sel) {
                    $overlap = count(array_intersect($cand['dezenas'], $sel['dezenas']));
                    // Penalidade quadrática: overlap 11 → 0.2; 12 → 0.8; 13 → 1.8
                    if ($overlap > 10) {
                        $penalidade += (($overlap - 10) ** 2) * 0.2;
                    }
                }
                $scoreAjustado = $cand['score_total'] - $penalidade;

                if ($scoreAjustado > $melhorScoreAjustado) {
                    $melhorScoreAjustado = $scoreAjustado;
                    $melhorIdx = $i;
                }
            }

            $selecionados[] = $pool[$melhorIdx];
            unset($pool[$melhorIdx]);
        }

        return $selecionados;
    }

    public function saveGames(array $jogos, string $estrategia = 'hibrida'): void
    {
        foreach ($jogos as $jogo) {
            GeneratedGame::create([
                'dezenas'            => $jogo['dezenas'],
                'score_total'        => $jogo['score_total'],
                'score_frequencia'   => $jogo['score_frequencia'],
                'score_ciclo'        => $jogo['score_ciclo'],
                'score_repeticao'    => $jogo['score_repeticao'],
                'score_soma'         => $jogo['score_soma'],
                'score_coocorrencia' => $jogo['score_coocorrencia'] ?? 0,
                'estrategia'         => $estrategia,
            ]);
        }
    }
}

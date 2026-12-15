<?php

namespace App\Services;

class PatternFilter
{
    private const PRIMOS = [2, 3, 5, 7, 11, 13, 17, 19, 23];
    private const FIBONACCI = [1, 2, 3, 5, 8, 13, 21];

    // Estatísticas reais da Lotofácil (calibradas empiricamente)
    private const SOMA_MEDIA = 195.0;
    private const SOMA_SIGMA = 28.0;   // não 100!
    private const PARES_MEDIA = 7.5;
    private const PARES_SIGMA = 1.6;
    private const PRIMOS_MEDIA = 5.4;
    private const PRIMOS_SIGMA = 1.4;
    private const FIB_MEDIA = 4.2;
    private const FIB_SIGMA = 1.1;

    public function generateCandidates(int $quantidade): array
    {
        $candidatos = [];
        $vistos = [];
        $tentativas = 0;
        $maxTentativas = $quantidade * 30;

        while (count($candidatos) < $quantidade && $tentativas < $maxTentativas) {
            $tentativas++;
            $pool = range(1, 25);
            shuffle($pool);
            $dezenas = array_slice($pool, 0, 15);
            sort($dezenas);

            $chave = implode('-', $dezenas);
            if (isset($vistos[$chave])) {
                continue;
            }
            $vistos[$chave] = true;
            $candidatos[] = $dezenas;
        }

        return $candidatos;
    }

    /**
     * Score gaussiano: quanto mais próximo da média real, maior o score.
     * Usa exp(-z²/2) normalizado, que é a verossimilhança gaussiana.
     */
    private function gaussianScore(float $valor, float $media, float $sigma): float
    {
        $z = ($valor - $media) / $sigma;
        return exp(-0.5 * $z * $z); // 1.0 no centro, ~0.14 em 2σ, ~0.01 em 3σ
    }

    public function scoreGame(array $dezenas, array $weights): float
    {
        $score = 0.0;
        $wTotal = array_sum($weights);
        if ($wTotal <= 0) {
            return 0.0;
        }

        // Soma
        if (isset($weights['soma'])) {
            $score += $weights['soma'] * $this->gaussianScore(
                array_sum($dezenas), self::SOMA_MEDIA, self::SOMA_SIGMA
            );
        }

        // Pares
        if (isset($weights['pares'])) {
            $pares = count(array_filter($dezenas, fn($d) => $d % 2 === 0));
            $score += $weights['pares'] * $this->gaussianScore(
                $pares, self::PARES_MEDIA, self::PARES_SIGMA
            );
        }

        // Distribuição por faixas (5 faixas de 5 dezenas)
        if (isset($weights['faixas'])) {
            $faixas = [0, 0, 0, 0, 0];
            foreach ($dezenas as $d) {
                $faixas[(int) floor(($d - 1) / 5)]++;
            }
            // Ideal: 3 por faixa; desvio absoluto médio
            $desvioMedio = array_sum(array_map(fn($c) => abs($c - 3), $faixas)) / 5;
            $score += $weights['faixas'] * $this->gaussianScore($desvioMedio, 0.0, 1.0);
        }

        // Primos
        if (isset($weights['primos'])) {
            $primos = count(array_intersect($dezenas, self::PRIMOS));
            $score += $weights['primos'] * $this->gaussianScore(
                $primos, self::PRIMOS_MEDIA, self::PRIMOS_SIGMA
            );
        }

        // Fibonacci
        if (isset($weights['fibonacci'])) {
            $fib = count(array_intersect($dezenas, self::FIBONACCI));
            $score += $weights['fibonacci'] * $this->gaussianScore(
                $fib, self::FIB_MEDIA, self::FIB_SIGMA
            );
        }

        // Sequências consecutivas (máximo de runs)
        if (isset($weights['sequencia'])) {
            $runs = 1;
            for ($i = 1; $i < count($dezenas); $i++) {
                if ($dezenas[$i] === $dezenas[$i - 1] + 1) {
                    $runs++;
                }
            }
            // Média real: ~2 runs consecutivos em 15 dezenas
            $score += $weights['sequencia'] * $this->gaussianScore($runs, 2.0, 1.0);
        }

        // Terminações (últimos dígitos) — importante na Lotofácil
        if (isset($weights['terminacoes'])) {
            $terminacoes = array_fill(0, 10, 0);
            foreach ($dezenas as $d) {
                $terminacoes[$d % 10]++;
            }
            $desvioTerm = array_sum(array_map(fn($c) => abs($c - 1.5), $terminacoes)) / 10;
            $score += $weights['terminacoes'] * $this->gaussianScore($desvioTerm, 0.0, 0.8);
        }

        return $score / $wTotal;
    }
}

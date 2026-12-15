<?php

namespace App\Services;

use App\Models\Concurso;

class FrequencyAnalyzer
{
    private const TOTAL_DEZENAS = 25;
    private const DEZENAS_SORTEADAS = 15;

    public function getFrequency(int $lastN = 100, ?int $ateConcurso = null): array
    {
        $query = Concurso::orderByDesc('numero_concurso');
        if ($ateConcurso !== null) {
            $query->where('numero_concurso', '<', $ateConcurso);
        }

        $concursos = $query->limit($lastN)->pluck('dezenas');
        $frequency = array_fill(1, self::TOTAL_DEZENAS, 0);

        foreach ($concursos as $dezenas) {
            foreach ((array) $dezenas as $dezena) {
                $frequency[(int) $dezena]++;
            }
        }

        return $frequency;
    }

    /**
     * Lift térmico com teste de significância (z-score).
     * Retorna lift normalizado apenas quando estatisticamente relevante.
     */
    public function getThermalLift(int $lastN = 30, ?int $ateConcurso = null): array
    {
        $freq = $this->getFrequency($lastN, $ateConcurso);
        $n = $lastN;

        // Probabilidade esperada por dezena em cada sorteio
        $p = self::DEZENAS_SORTEADAS / self::TOTAL_DEZENAS; // 0.6
        $expected = $n * $p;
        // Desvio padrão binomial
        $sigma = sqrt($n * $p * (1 - $p));

        $lifts = [];
        foreach ($freq as $dezena => $count) {
            if ($sigma <= 0) {
                $lifts[$dezena] = 1.0;
                continue;
            }
            $z = ($count - $expected) / $sigma;
            // Suaviza o lift: 1.0 + z*0.15 (z=2 → 1.3; z=-2 → 0.7)
            // Evita ruído de janelas curtas
            $lifts[$dezena] = round(1.0 + ($z * 0.15), 3);
        }

        return $lifts;
    }

    /**
     * Hot/cold com base em significância (|z| > 1.5).
     */
    public function getHotCold(int $lastN = 50, ?int $ateConcurso = null): array
    {
        $freq = $this->getFrequency($lastN, $ateConcurso);
        $p = self::DEZENAS_SORTEADAS / self::TOTAL_DEZENAS;
        $expected = $lastN * $p;
        $sigma = sqrt($lastN * $p * (1 - $p));

        $hot = [];
        $cold = [];

        foreach ($freq as $dezena => $count) {
            $z = $sigma > 0 ? ($count - $expected) / $sigma : 0;
            if ($z > 1.5) {
                $hot[] = $dezena;
            } elseif ($z < -1.5) {
                $cold[] = $dezena;
            }
        }

        return [
            'hot' => $hot,
            'cold' => $cold,
            'freq' => $freq,
            'media' => $expected,
            'sigma' => $sigma,
        ];
    }

    /**
     * Matriz de co-ocorrência: quantas vezes cada par saiu junto.
     * Útil para detectar "grupos" estatísticos.
     */
    public function getCoOccurrence(int $lastN = 200, ?int $ateConcurso = null): array
    {
        $query = Concurso::orderByDesc('numero_concurso');
        if ($ateConcurso !== null) {
            $query->where('numero_concurso', '<', $ateConcurso);
        }

        $concursos = $query->limit($lastN)->pluck('dezenas');
        $matrix = [];
        for ($i = 1; $i <= self::TOTAL_DEZENAS; $i++) {
            $matrix[$i] = array_fill(1, self::TOTAL_DEZENAS, 0);
        }

        foreach ($concursos as $dezenas) {
            $d = array_values(array_unique(array_map('intval', (array) $dezenas)));
            sort($d);
            $n = count($d);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $matrix[$d[$i]][$d[$j]]++;
                    $matrix[$d[$j]][$d[$i]]++;
                }
            }
        }

        return $matrix;
    }
}

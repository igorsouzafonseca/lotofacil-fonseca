<?php

namespace App\Services;

use App\Models\Concurso;

class CycleAnalyzer
{
    public function getCurrentAtraso(?int $ateConcurso = null): array
    {
        $query = Concurso::orderByDesc('numero_concurso');
        if ($ateConcurso !== null) {
            $query->where('numero_concurso', '<', $ateConcurso);
        }

        $concursos = $query->limit(60)->get();

        $encontrados = [];
        foreach ($concursos as $index => $concurso) {
            foreach ((array) $concurso->dezenas as $dezena) {
                $d = (int) $dezena;
                if (!isset($encontrados[$d])) {
                    $encontrados[$d] = $index;
                }
            }
        }

        $atraso = [];
        for ($i = 1; $i <= 25; $i++) {
            $atraso[$i] = $encontrados[$i] ?? 60;
        }

        return $atraso;
    }

    public function getAverageRepetitions(int $lastN = 100, ?int $ateConcurso = null): float
    {
        $query = Concurso::orderByDesc('numero_concurso');
        if ($ateConcurso !== null) {
            $query->where('numero_concurso', '<', $ateConcurso);
        }

        $concursos = $query->limit($lastN)->get()->reverse()->values();

        if ($concursos->count() < 2) {
            return 9.0;
        }

        $total = 0;
        $pares = 0;
        for ($i = 1; $i < $concursos->count(); $i++) {
            $total += count(array_intersect(
                (array) $concursos[$i - 1]->dezenas,
                (array) $concursos[$i]->dezenas
            ));
            $pares++;
        }

        return $pares > 0 ? round($total / $pares, 2) : 9.0;
    }

    /**
     * Dezenas "em retorno": atraso acima do esperado geometricamente.
     * Usa distribuição geométrica: P(atraso ≥ k) = (0.4)^k para ausência.
     */
    public function getDezenasEmRetorno(?int $ateConcurso = null): array
    {
        $atraso = $this->getCurrentAtraso($ateConcurso);

        // Probabilidade de uma dezena NÃO sair em um concurso: 0.4
        // P(atraso ≥ k) = 0.4^k. k=5 → 1%, k=3 → 6.4%
        $emRetorno = [];
        foreach ($atraso as $dezena => $dias) {
            if ($dias >= 4) { // top ~10% de atraso esperado
                $emRetorno[] = $dezena;
            }
        }

        return $emRetorno;
    }

    /**
     * Retorna dezenas com atraso extremo (>5) — candidatas a "bolão estatístico".
     */
    public function getDezenasAtrasadas(?int $ateConcurso = null, int $limite = 5): array
    {
        $atraso = $this->getCurrentAtraso($ateConcurso);
        arsort($atraso);
        return array_slice(array_keys($atraso), 0, $limite);
    }
}

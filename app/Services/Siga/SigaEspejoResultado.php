<?php

namespace App\Services\Siga;

/** Resultado de validar una copia de SIGA (SigaEspejoValidador). */
final class SigaEspejoResultado
{
    /**
     * @param  list<array{regla: string, mensaje: string, cantidad: int, ejemplos: list<string>}>  $errores
     * @param  bool  $umbralForzado  la copia no llegaba al umbral y se aceptó con --forzar-umbral
     */
    public function __construct(
        public readonly array $errores,
        public readonly int $filas,
        public readonly int $filasAnteriores,
        public readonly bool $umbralForzado,
    ) {}

    public function valido(): bool
    {
        return $this->errores === [];
    }

    /** @return list<string> reglas que fallaron */
    public function reglasFallidas(): array
    {
        return array_column($this->errores, 'regla');
    }

    /** Texto para consola, log y correo de alerta. */
    public function resumen(): string
    {
        if ($this->valido()) {
            return "Copia válida: {$this->filas} filas (espejo actual: {$this->filasAnteriores}).";
        }

        $lineas = ["Copia de SIGA rechazada ({$this->filas} filas; espejo actual: {$this->filasAnteriores}). El espejo se dejó como estaba."];
        foreach ($this->errores as $e) {
            $lineas[] = "- {$e['mensaje']}" . ($e['cantidad'] > 0 && $e['ejemplos'] !== [] ? " Casos: {$e['cantidad']}." : '');
            foreach ($e['ejemplos'] as $ejemplo) {
                $lineas[] = "    · {$ejemplo}";
            }
        }

        return implode(PHP_EOL, $lineas);
    }
}

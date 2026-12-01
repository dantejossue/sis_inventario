<?php

namespace App\Services\Siga;

use RuntimeException;

/** La copia de SIGA no pasó la validación; el espejo no se tocó. */
class SigaEspejoRechazado extends RuntimeException
{
    public function __construct(public readonly SigaEspejoResultado $resultado)
    {
        parent::__construct($resultado->resumen());
    }
}

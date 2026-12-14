<?php

namespace App\Services\Api;

use App\Models\Letra;
use App\Models\PredioObservacion;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Corrige el anticipo de una venta y, si se pide, cuántas letras lleva pagadas,
 * dejando consistentes la letra de anticipo, el enganche de la venta, los saldos
 * y el estado de cada letra y el saldo de la venta.
 *
 * Editar la letra de anticipo con PUT /letras/{id} sólo cambia el campo enviado:
 * el saldo, el estado y el enganche quedan desfasados y los pagos siguientes se
 * reparten mal (se van primero a tapar el anticipo). Esta operación es la forma
 * soportada de corregir un contrato y deja constancia en las observaciones del predio.
 *
 * Con $simular = true se calcula todo dentro de una transacción que se revierte:
 * sirve para mostrar el antes y el después sin tocar la base.
 */
class AjusteAnticipoService
{
    private const TOLERANCIA = 0.01;

    /**
     * @param  array{anticipo: float|int|string, anticipo_pagado: float|int|string, letras_pagadas?: int|string|null, motivo: string}  $datos
     * @return array{aplicado: bool, antes: array<string, mixed>, despues: array<string, mixed>, avisos: array<int, string>}
     */
    public function ajustar(Venta $venta, array $datos, ?User $usuario, bool $simular = false): array
    {
        $montoAnticipo = round((float) $datos['anticipo'], 2);
        $pagadoAnticipo = round((float) $datos['anticipo_pagado'], 2);
        $letrasPagadas = isset($datos['letras_pagadas']) && $datos['letras_pagadas'] !== ''
            ? (int) $datos['letras_pagadas']
            : null;
        $motivo = trim((string) $datos['motivo']);

        $this->validar($venta, $montoAnticipo, $pagadoAnticipo, $letrasPagadas);

        DB::beginTransaction();

        try {
            $venta->refresh();
            $antes = $this->resumen($venta);

            $avisos = $this->ajustarLetraAnticipo($venta, $montoAnticipo, $pagadoAnticipo);

            if ($letrasPagadas !== null) {
                $avisos = [...$avisos, ...$this->ajustarLetrasPagadas($venta, $letrasPagadas)];
            }

            $venta->enganche = $montoAnticipo;
            $venta->save();

            $venta->calcularIntereses();
            $venta->calcularCache();
            $venta->refresh();

            // calcularCache sólo marca la venta como pagada; si el ajuste deja letras
            // pendientes en una venta que estaba liquidada, vuelve a «pagando».
            if ($venta->estado === 'pagado' && $venta->letras()->where('estado', 'pendiente')->exists()) {
                $venta->update(['estado' => 'pagando']);
            }

            $despues = $this->resumen($venta->refresh());
            $avisos = [...$this->avisoPagadoFueraDelSistema($despues), ...$avisos, ...$this->avisoCuadreContrato($despues)];

            if (! $simular) {
                PredioObservacion::create([
                    'predio_id' => $venta->predio_id,
                    'observacion' => $this->textoObservacion($antes, $despues, $usuario, $motivo),
                ]);
            }
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $simular ? DB::rollBack() : DB::commit();

        return [
            'aplicado' => ! $simular,
            'antes' => $antes,
            'despues' => $despues,
            'avisos' => array_values($avisos),
        ];
    }

    /**
     * Estado de la venta en el formato que se muestra en la previsualización.
     *
     * @return array<string, mixed>
     */
    public function resumen(Venta $venta): array
    {
        $letras = $this->letrasVigentes($venta);
        $anticipo = $letras->firstWhere('tipo', 'anticipo');
        $mensualidades = $letras->where('tipo', 'letra')->values();

        return [
            'venta_id' => $venta->id,
            'folio' => $venta->folio,
            'comprador' => $venta->comprador?->fullname,
            'estado' => $venta->estado,
            'costo_lote' => round((float) $venta->costo_lote, 2),
            'enganche' => round((float) $venta->enganche, 2),
            'saldo_venta' => round((float) $venta->saldo_venta, 2),
            'anticipo' => $anticipo ? $this->filaLetra($anticipo) : null,
            'letras_pagadas' => $mensualidades->where('estado', 'pagado')->count(),
            'letras_pendientes' => $mensualidades->where('estado', 'pendiente')->count(),
            'letras_vencidas' => $mensualidades
                ->where('estado', 'pendiente')
                ->filter(fn (Letra $l) => $l->fecha_vencimiento->lt(now()->startOfDay()))
                ->count(),
            'primera_pendiente' => $mensualidades->firstWhere('estado', 'pendiente')?->consecutivo,
            'suma_letras' => round((float) $letras->sum('monto'), 2),
            'letras' => $mensualidades->map(fn (Letra $l) => $this->filaLetra($l))->all(),
        ];
    }

    private function validar(Venta $venta, float $monto, float $pagado, ?int $letrasPagadas): void
    {
        $errores = [];

        if ($venta->estado === 'cancelado') {
            $errores['venta'] = 'La venta está cancelada.';
        }

        if ($monto < 0) {
            $errores['anticipo'] = 'El anticipo no puede ser negativo.';
        }

        if ($monto > (float) $venta->costo_lote + self::TOLERANCIA) {
            $errores['anticipo'] = 'El anticipo no puede ser mayor al costo del lote.';
        }

        if ($pagado < 0 || $pagado > $monto + self::TOLERANCIA) {
            $errores['anticipo_pagado'] = 'Lo pagado del anticipo debe estar entre 0 y el monto del anticipo.';
        }

        $letraAnticipo = $venta->letras()
            ->where('tipo', 'anticipo')
            ->where('estado', '!=', 'cancelado')
            ->orderBy('id')
            ->first();

        if (! $letraAnticipo) {
            $errores['anticipo'] = 'La venta no tiene letra de anticipo.';
        }

        // Un anticipo con saldo es una letra pendiente y vencida: al calcular intereses su
        // saldo se recalcula como monto − abonos activos. Si lo pagado no coincide con esos
        // abonos, el ajuste se perdería en el siguiente cálculo.
        if ($letraAnticipo && ! isset($errores['anticipo_pagado']) && $monto - $pagado > self::TOLERANCIA) {
            $abonado = $this->abonado($letraAnticipo);

            if (abs($pagado - $abonado) > self::TOLERANCIA) {
                $errores['anticipo_pagado'] = sprintf(
                    'Si el anticipo queda con saldo, lo pagado debe coincidir con los abonos registrados en el sistema (%s). Registra el pago que falta o marca el anticipo como pagado completo.',
                    $this->dinero($abonado)
                );
            }
        }

        if ($letrasPagadas !== null) {
            $total = $venta->letras()->where('tipo', 'letra')->where('estado', '!=', 'cancelado')->count();

            if ($letrasPagadas < 0 || $letrasPagadas > $total) {
                $errores['letras_pagadas'] = "Las letras pagadas deben estar entre 0 y {$total}.";
            }
        }

        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }
    }

    /**
     * @return array<int, string>
     */
    private function ajustarLetraAnticipo(Venta $venta, float $monto, float $pagado): array
    {
        /** @var Letra $anticipo */
        $anticipo = $venta->letras()
            ->where('tipo', 'anticipo')
            ->where('estado', '!=', 'cancelado')
            ->orderBy('id')
            ->firstOrFail();

        $saldo = round(max(0, $monto - $pagado), 2);

        $anticipo->monto = $monto;
        $anticipo->saldo = $saldo;
        $anticipo->estado = $saldo <= self::TOLERANCIA ? 'pagado' : 'pendiente';
        $anticipo->save();

        $abonado = $this->abonado($anticipo);
        $avisos = [];

        if ($abonado - $pagado > self::TOLERANCIA) {
            $avisos[] = sprintf(
                'El anticipo tiene abonos activos por %s, más que lo que se marca como pagado (%s). Revisa esos pagos.',
                $this->dinero($abonado),
                $this->dinero($pagado)
            );
        }

        return $avisos;
    }

    /**
     * Deja pagadas las primeras $n mensualidades y pendientes las demás. Las pendientes
     * conservan lo que ya tengan abonado en el sistema.
     *
     * @return array<int, string>
     */
    private function ajustarLetrasPagadas(Venta $venta, int $n): array
    {
        $avisos = [];

        $letras = $venta->letras()
            ->where('tipo', 'letra')
            ->where('estado', '!=', 'cancelado')
            ->orderBy('consecutivo')
            ->orderBy('fecha_vencimiento')
            ->orderBy('id')
            ->get();

        foreach ($letras->values() as $i => $letra) {
            if ($i < $n) {
                $letra->saldo = 0;
                $letra->estado = 'pagado';
                $letra->save();

                $letra->intereses()->update(['monto_bruto' => 0, 'monto_neto' => 0]);

                continue;
            }

            $abonado = $this->abonado($letra);
            $saldo = round(max(0, (float) $letra->monto - $abonado), 2);

            if ($abonado > self::TOLERANCIA) {
                $avisos[] = sprintf(
                    '%s queda pendiente pero ya tiene abonos por %s; se respeta ese abono.',
                    $letra->descripcion ?: 'Letra '.$letra->consecutivo,
                    $this->dinero($abonado)
                );
            }

            $letra->saldo = $saldo;
            $letra->estado = $saldo <= self::TOLERANCIA ? 'pagado' : 'pendiente';
            $letra->save();
        }

        return $avisos;
    }

    /**
     * Lo que el contrato da por pagado contra lo que hay en abonos activos. Las ventas
     * importadas de padrón no traen pagos, así que ahí la diferencia es normal.
     *
     * @param  array<string, mixed>  $resumen
     * @return array<int, string>
     */
    private function avisoPagadoFueraDelSistema(array $resumen): array
    {
        $filas = collect($resumen['letras']);

        if ($resumen['anticipo']) {
            $filas->push($resumen['anticipo']);
        }

        $pagado = round((float) $filas->sum('pagado'), 2);
        $abonado = round((float) $filas->sum('abonado_en_sistema'), 2);

        if ($pagado - $abonado <= self::TOLERANCIA) {
            return [];
        }

        return [sprintf(
            'Con el ajuste el contrato queda con %s pagado, pero en el sistema hay pagos registrados por %s: %s se toma como pagado fuera del sistema (no genera ticket ni entra a caja).',
            $this->dinero($pagado),
            $this->dinero($abonado),
            $this->dinero($pagado - $abonado)
        )];
    }

    /**
     * @param  array<string, mixed>  $resumen
     * @return array<int, string>
     */
    private function avisoCuadreContrato(array $resumen): array
    {
        $diferencia = round($resumen['costo_lote'] - $resumen['suma_letras'], 2);

        if (abs($diferencia) <= 1) {
            return [];
        }

        return [sprintf(
            'El anticipo más las mensualidades suman %s y el costo del lote es %s (diferencia de %s). Los montos de las letras no se modifican; revisa si hay que recalcularlas.',
            $this->dinero($resumen['suma_letras']),
            $this->dinero($resumen['costo_lote']),
            $this->dinero($diferencia)
        )];
    }

    /**
     * @param  array<string, mixed>  $antes
     * @param  array<string, mixed>  $despues
     */
    private function textoObservacion(array $antes, array $despues, ?User $usuario, string $motivo): string
    {
        $texto = sprintf(
            'Ajuste de anticipo del contrato %s: de %s (pagado %s) a %s (pagado %s). Letras pagadas: de %d a %d; pendientes desde la %s.',
            $despues['folio'] ?? $despues['venta_id'],
            $this->dinero($antes['anticipo']['monto'] ?? 0),
            $this->dinero($antes['anticipo']['pagado'] ?? 0),
            $this->dinero($despues['anticipo']['monto'] ?? 0),
            $this->dinero($despues['anticipo']['pagado'] ?? 0),
            $antes['letras_pagadas'],
            $despues['letras_pagadas'],
            $despues['primera_pendiente'] ?? '—'
        );

        if ($usuario) {
            $texto .= ' Hecho por '.($usuario->name ?? $usuario->email ?? 'usuario '.$usuario->id).'.';
        }

        if ($motivo !== '') {
            $texto .= ' Motivo: '.$motivo;
        }

        return $texto;
    }

    /**
     * @return Collection<int, Letra>
     */
    private function letrasVigentes(Venta $venta): Collection
    {
        return $venta->letras()
            ->where('estado', '!=', 'cancelado')
            ->orderBy('consecutivo')
            ->orderBy('fecha_vencimiento')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function filaLetra(Letra $letra): array
    {
        $monto = round((float) $letra->monto, 2);
        $saldo = round((float) $letra->saldo, 2);

        return [
            'id' => $letra->id,
            'consecutivo' => $letra->consecutivo,
            'descripcion' => $letra->descripcion,
            'fecha_vencimiento' => $letra->fecha_vencimiento?->toDateString(),
            'monto' => $monto,
            'pagado' => round(max(0, $monto - $saldo), 2),
            'saldo' => $saldo,
            'estado' => $letra->estado,
            'abonado_en_sistema' => $this->abonado($letra),
        ];
    }

    private function abonado(Letra $letra): float
    {
        return round((float) $letra->abonos()->where('estado', 'activo')->sum('monto'), 2);
    }

    private function dinero(float|int $monto): string
    {
        return '$'.number_format((float) $monto, 2);
    }
}

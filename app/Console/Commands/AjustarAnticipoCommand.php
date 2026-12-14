<?php

namespace App\Console\Commands;

use App\Models\Venta;
use App\Services\Api\AjusteAnticipoService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class AjustarAnticipoCommand extends Command
{
    protected $signature = 'ventas:ajustar-anticipo
                            {venta : Folio del contrato o id de la venta}
                            {--anticipo= : Monto correcto del anticipo}
                            {--pagado= : Cuánto del anticipo está pagado (por omisión, todo)}
                            {--letras-pagadas= : Cuántas mensualidades quedan pagadas (opcional)}
                            {--motivo= : Motivo del ajuste; queda en las observaciones del predio}
                            {--aplicar : Guarda el ajuste. Sin esta opción sólo muestra la vista previa}';

    protected $description = 'Corrige el anticipo de una venta (y opcionalmente las letras pagadas) recalculando saldos';

    public function handle(AjusteAnticipoService $ajustes): int
    {
        $venta = $this->buscarVenta((string) $this->argument('venta'));

        if (! $venta) {
            $this->error('No se encontró la venta '.$this->argument('venta').'.');

            return self::FAILURE;
        }

        if ($this->option('anticipo') === null) {
            $this->mostrar($ajustes->resumen($venta));
            $this->line('Indica --anticipo para calcular el ajuste.');

            return self::SUCCESS;
        }

        $aplicar = (bool) $this->option('aplicar');

        if ($aplicar && ! $this->option('motivo')) {
            $this->error('Para aplicar el ajuste indica --motivo.');

            return self::FAILURE;
        }

        try {
            $resultado = $ajustes->ajustar($venta, [
                'anticipo' => $this->option('anticipo'),
                'anticipo_pagado' => $this->option('pagado') ?? $this->option('anticipo'),
                'letras_pagadas' => $this->option('letras-pagadas'),
                'motivo' => (string) ($this->option('motivo') ?? ''),
            ], null, simular: ! $aplicar);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $mensajes) {
                foreach ($mensajes as $mensaje) {
                    $this->error($mensaje);
                }
            }

            return self::FAILURE;
        }

        $this->info('ANTES');
        $this->mostrar($resultado['antes']);
        $this->info('DESPUÉS');
        $this->mostrar($resultado['despues']);

        foreach ($resultado['avisos'] as $aviso) {
            $this->warn('• '.$aviso);
        }

        $aplicar
            ? $this->info('Ajuste guardado.')
            : $this->comment('Vista previa: no se guardó nada. Repite con --aplicar --motivo="..." para guardar.');

        return self::SUCCESS;
    }

    private function buscarVenta(string $clave): ?Venta
    {
        return Venta::where('folio', $clave)->first()
            ?? (ctype_digit($clave) ? Venta::find((int) $clave) : null);
    }

    /**
     * @param  array<string, mixed>  $resumen
     */
    private function mostrar(array $resumen): void
    {
        $anticipo = $resumen['anticipo'];

        $this->line(sprintf(
            'Contrato %s · %s · %s · costo %s · enganche %s · saldo %s',
            $resumen['folio'],
            $resumen['comprador'] ?? 'sin comprador',
            $resumen['estado'],
            number_format($resumen['costo_lote'], 2),
            number_format($resumen['enganche'], 2),
            number_format($resumen['saldo_venta'], 2)
        ));

        $filas = [];

        if ($anticipo) {
            $filas[] = $this->fila($anticipo);
        }

        foreach ($resumen['letras'] as $letra) {
            $filas[] = $this->fila($letra);
        }

        $this->table(['#', 'Descripción', 'Vence', 'Monto', 'Pagado', 'Saldo', 'Estado', 'Abonos en sistema'], $filas);

        $this->line(sprintf(
            'Letras pagadas: %d · pendientes: %d · vencidas: %d · primera pendiente: %s',
            $resumen['letras_pagadas'],
            $resumen['letras_pendientes'],
            $resumen['letras_vencidas'],
            $resumen['primera_pendiente'] ?? '—'
        ));
        $this->newLine();
    }

    /**
     * @param  array<string, mixed>  $letra
     * @return array<int, mixed>
     */
    private function fila(array $letra): array
    {
        return [
            $letra['consecutivo'],
            $letra['descripcion'],
            $letra['fecha_vencimiento'],
            number_format($letra['monto'], 2),
            number_format($letra['pagado'], 2),
            number_format($letra['saldo'], 2),
            $letra['estado'],
            number_format($letra['abonado_en_sistema'], 2),
        ];
    }
}

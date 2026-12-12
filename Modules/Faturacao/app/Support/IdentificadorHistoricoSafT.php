<?php

namespace Modules\Faturacao\Support;

use InvalidArgumentException;
use JsonException;

/**
 * Gera identificadores SAF-T estáveis a partir dos dados fiscais congelados.
 *
 * O serviço não consulta modelos nem o cadastro actual. O mesmo retrato histórico
 * e a mesma versão do algoritmo produzem sempre o mesmo identificador.
 */
final class IdentificadorHistoricoSafT
{
    public const VERSAO = 'sha256-v2';

    /**
     * @param  array<string, mixed>  $adquirente
     *
     * @throws JsonException
     */
    public static function customerId(int $empresaId, array $adquirente): string
    {
        if ($empresaId < 1 || ! isset($adquirente['cliente_id'])) {
            throw new InvalidArgumentException('Não é possível gerar CustomerID sem empresa e cliente persistido.');
        }

        $entrada = [
            self::VERSAO,
            $empresaId,
            (int) $adquirente['cliente_id'],
            trim((string) ($adquirente['nome'] ?? '')),
            trim((string) ($adquirente['nif'] ?? '')),
            strtoupper(trim((string) ($adquirente['pais'] ?? '')) === 'ANGOLA' ? 'AO' : trim((string) ($adquirente['pais'] ?? ''))),
            trim((string) ($adquirente['morada'] ?? '')),
            trim((string) ($adquirente['saft_account_id'] ?? '')) ?: 'Desconhecido',
            trim((string) ($adquirente['morada_detalhe'] ?? '')),
            trim((string) ($adquirente['morada_cidade'] ?? '')),
            trim((string) ($adquirente['morada_codigo_postal'] ?? '')),
            trim((string) ($adquirente['morada_provincia'] ?? '')),
            trim((string) ($adquirente['telefone'] ?? '')),
            trim((string) ($adquirente['email'] ?? '')),
            (int) ($adquirente['saft_self_billing_indicator'] ?? 0),
        ];

        return 'C'.substr(self::hash($entrada), 0, 29);
    }

    /**
     * @param  array<string, mixed>  $produto
     *
     * @throws JsonException
     */
    public static function productCode(int $empresaId, array $produto): ?string
    {
        if ($empresaId < 1) {
            throw new InvalidArgumentException('A empresa é obrigatória para gerar ProductCode.');
        }

        if (! isset($produto['id'])) {
            return null;
        }

        $entrada = [
            self::VERSAO,
            $empresaId,
            (int) $produto['id'],
            trim((string) ($produto['codigo'] ?? '')),
            trim((string) ($produto['descricao'] ?? '')),
            trim((string) ($produto['unidade'] ?? '')),
            strtoupper(trim((string) ($produto['saft_product_type'] ?? ''))),
            trim((string) ($produto['saft_product_number_code'] ?? '')),
        ];

        return 'P'.substr(self::hash($entrada), 0, 59);
    }

    /**
     * @param  list<mixed>  $entrada
     *
     * @throws JsonException
     */
    private static function hash(array $entrada): string
    {
        $entrada = self::normalizarUnicode($entrada);
        $serializado = json_encode(
            $entrada,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        return hash('sha256', $serializado);
    }

    /**
     * Canonicaliza texto em NFC para que grafias Unicode equivalentes
     * produzam o mesmo identificador histórico.
     */
    private static function normalizarUnicode(mixed $valor): mixed
    {
        if (is_string($valor)) {
            if (! class_exists(\Normalizer::class)) {
                throw new \RuntimeException('A extensão intl é obrigatória para gerar identificadores SAF-T canónicos.');
            }

            $normalizado = \Normalizer::normalize($valor, \Normalizer::FORM_C);

            if ($normalizado === false) {
                throw new InvalidArgumentException('Não foi possível normalizar um campo do identificador SAF-T.');
            }

            return $normalizado;
        }

        if (is_array($valor)) {
            foreach ($valor as $chave => $item) {
                $valor[$chave] = self::normalizarUnicode($item);
            }
        }

        return $valor;
    }
}
